<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\RealDatabase\Concerns\RunsStatementDownloadsOnMariaDb;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Each statement document is asked for exactly once on strict MariaDB (G14,
 * G15, FR-017, FR-038, SC-004): eight forked `queue:work --once` workers on
 * download jobs for one link and for two links, forked `plaid:check-
 * statements` runs and two forked statements consent completions are
 * released together, over several rounds, until every statement is stored.
 * The stand-in Plaid counts the downloads it served per Plaid statement id;
 * the files on disk are matched to the stored rows both ways; the engine's
 * deadlock counter does not move and no child logged a duplicate key.
 */
#[Group('real-db')]
class StatementDownloadConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks, RunsStatementDownloadsOnMariaDb;

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function assertQuiet(string $dir): void
    {
        $lines = $this->childErrors($dir);
        $this->assertSame([], array_values(array_filter($lines, fn (string $line) => preg_match('/duplicate|deadlock|1062|1213|lock wait/i', $line) === 1)), 'no child met a duplicate key, a deadlock or a lock timeout');
    }

    /** Rounds of eight workers (and two command runs) until nothing is left to download. */
    private function roundsUntilStored(string $dir, array $itemJobs, int $expected, array $extra = []): void
    {
        for ($round = 1; $round <= 8 && DB::table('plaid_statements')->where('document_state', 'stored')->count() < $expected; $round++) {
            DB::table('jobs')->delete();
            foreach ($itemJobs as $itemId => $count) {
                $this->pushDownloadJobs($itemId, $count);
            }
            $work = [];
            for ($n = 1; $n <= 8; $n++) {
                $work["worker{$n}"] = $this->workerCallable();
            }
            $work['run1'] = fn () => Artisan::call('plaid:check-statements');
            $work['run2'] = fn () => Artisan::call('plaid:check-statements');
            $work = array_merge($work, $extra);
            @array_map('unlink', glob("{$dir}/errors-*") ?: []);
            $before = $this->deadlockCount();

            $values = $this->forkTogether($dir, $work);

            $this->assertSame($before, $this->deadlockCount(), "round {$round}: no deadlock");
            foreach ($values as $role => $value) {
                if (str_starts_with($role, 'worker') || str_starts_with($role, 'run')) {
                    $this->assertSame(0, $value, "round {$round}, {$role}: exited 0");
                }
            }
            $this->assertQuiet($dir);
        }
        // Whatever the rounds left, one sequential pass finishes it: the parent is a worker too.
        for ($i = 0; $i < 12 && DB::table('plaid_statements')->where('document_state', 'stored')->count() < $expected; $i++) {
            Artisan::call('plaid:check-statements');
            if (DB::table('jobs')->count() > 0) {
                Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            }
        }
    }

    #[Test]
    public function eight_workers_two_runs_and_two_completions_on_jobs_for_one_link_download_each_statement_exactly_once(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $itemId = $this->standInLinkOnMariaDb('d1', ['checking', 'card', 'brokerage']);
        $plain = DB::table('plaid_items')->where('id', $itemId)->value('consented_products');
        $dir = $this->tempDir('plaid-statement-dl-one');
        $server = $this->startStandInOnMariaDb();
        $server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate()['body']]);
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['statements', 'transactions']]);

        try {
            $this->listStatementsOnMariaDb();
            $statements = DB::table('plaid_statements')->count();
            $this->assertSame(6, $statements, 'premise: six statements are waiting');
            // A statements consent step is started while the record names transactions only; the record then gains statements.
            DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => 'transactions']);
            $this->startStatementConsentOf($itemId)->assertOk();
            DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => $plain]);

            $this->roundsUntilStored($dir, [$itemId => 8], 6, [
                'complete1' => fn () => $this->finishStatementConsentOf($itemId)->getStatusCode(),
                'complete2' => fn () => $this->finishStatementConsentOf($itemId)->getStatusCode(),
            ]);

            $this->assertAskedOnceAndFilesMatchRows([...self::STAND_IN_STATEMENTS['checking'], ...self::STAND_IN_STATEMENTS['card'], ...self::STAND_IN_STATEMENTS['brokerage']]);
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'no job failed');
            $this->assertSame(0, DB::table('plaid_statement_downloads')->whereNotIn('outcome', ['stored'])->count(), 'and no row is left in another state');
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function eight_workers_and_two_runs_on_jobs_for_two_links_download_each_statement_exactly_once(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $a = $this->standInLinkOnMariaDb('d2a', ['checking']);
        $this->ownerWithKeys();
        $b = $this->standInLinkOnMariaDb('d2b', ['card', 'brokerage', 'savings']);
        $dir = $this->tempDir('plaid-statement-dl-two');
        $server = $this->startStandInOnMariaDb();

        try {
            $this->listStatementsOnMariaDb();
            $this->assertSame(7, DB::table('plaid_statements')->count(), 'premise: seven statements across two links');
            $this->assertSame(2, DB::table('plaid_statements')->distinct()->count('user_id'), 'premise: two owners');

            $this->roundsUntilStored($dir, [$a => 4, $b => 4], 7);

            $this->assertAskedOnceAndFilesMatchRows([
                ...self::STAND_IN_STATEMENTS['checking'], ...self::STAND_IN_STATEMENTS['card'], ...self::STAND_IN_STATEMENTS['brokerage'], ...self::STAND_IN_STATEMENTS['savings'],
            ]);
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'no job failed');
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_claimed_for_the_first_time_at_once_with_no_check_and_no_download_rows_download_each_statement_once(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $a = $this->standInLinkOnMariaDb('d3a', ['checking']);
        $this->ownerWithKeys();
        $b = $this->standInLinkOnMariaDb('d3b', ['savings']);
        $dir = $this->tempDir('plaid-statement-dl-first');
        $server = $this->startStandInOnMariaDb();

        try {
            $this->listStatementsOnMariaDb();
            DB::table('plaid_statement_checks')->delete();
            $this->assertSame(0, DB::table('plaid_statement_checks')->count(), 'premise: no check row');
            $this->assertSame(0, DB::table('plaid_statement_downloads')->count(), 'premise: no download row');
            $this->assertSame(5, DB::table('plaid_statements')->count(), 'premise: five waiting statements');
            $this->pushDownloadJobs($a, 1);
            $this->pushDownloadJobs($b, 1);
            $before = $this->deadlockCount();

            $values = $this->forkTogether($dir, ['first' => $this->workerCallable(), 'second' => $this->workerCallable()]);

            $this->assertSame(['first' => 0, 'second' => 0], $values);
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock while two links were claimed for the first time together');
            $this->assertQuiet($dir);
            $counts = $server->statementDownloads();
            ksort($counts);
            $this->assertSame(['stmt-checking-2026-03' => 1, 'stmt-savings-2026-03' => 1], $counts, 'each link\'s newest document was asked for, once');
            $this->assertSame(2, DB::table('plaid_statements')->where('document_state', 'stored')->count());
            $this->assertCount(2, $this->storeFileNames());
            $this->assertSame(2, DB::table('plaid_statement_checks')->count(), 'one check row per link, made by the claims');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }
}
