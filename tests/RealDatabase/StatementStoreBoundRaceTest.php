<?php

namespace Tests\RealDatabase;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\DB;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\RealDatabase\Concerns\RunsStatementDownloadsOnMariaDb;

/**
 * The store bound, enforced exactly where it must be (G22, G36), on strict
 * MariaDB: two links' downloads both pass the claim's conservative gate with
 * the room of one document, both finish their transfer and both reach the
 * record together. One document is stored, the other is refused as
 * `storage_full` with its file deleted, usage stays within the bound and no
 * deadlock is counted. The case starts with no `plaid_statement_store_locks`
 * row, so the lock row is created by the race itself. Once for two links of
 * one owner, once for two owners.
 */
#[Group('real-db')]
class StatementStoreBoundRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks, RunsStatementDownloadsOnMariaDb;

    private const CAP = 1048576;

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function race(bool $twoOwners, bool $holdBeforeTheLock = false): void
    {
        $this->requireForkOnMariaDb();
        config(['plaid-integration.statements_max_document_bytes' => self::CAP]);
        $overhead = 68 + 21 * ((int) ceil(self::CAP / 65536) + 1);
        $bound = self::CAP + $overhead;
        config(['plaid-integration.statements_storage_bytes' => $bound]);

        $this->ownerWithKeys();
        $a = $this->standInLinkOnMariaDb('r'.($twoOwners ? '2a' : '1a'), ['checking']);
        if ($twoOwners) {
            $this->ownerWithKeys();
        }
        $b = $this->standInLinkOnMariaDb('r'.($twoOwners ? '2b' : '1b'), ['savings']);
        $this->assertSame($twoOwners ? 2 : 1, DB::table('plaid_items')->distinct()->count('user_id'), 'premise: the owners');
        $dir = $this->tempDir('plaid-statement-bound');
        $server = $this->startStandInOnMariaDb(['mode' => 'statement_pdf', 'size' => 600000]);

        try {
            $this->listStatementsOnMariaDb();
            $this->assertSame(0, DB::table('plaid_statement_store_locks')->where('name', 'store')->count(), 'premise: no store lock row exists yet');
            $this->assertSame(0, (int) DB::table('plaid_statement_downloads')->where('outcome', 'stored')->sum('file_bytes'), 'premise: nothing is stored, so both claims pass the gate');
            $this->pushDownloadJobs($a, 1);
            $this->pushDownloadJobs($b, 1);
            $this->meetWhenAnswered(['/statements/download'], 2);
            $before = $this->deadlockCount();

            $worker = $holdBeforeTheLock ? $this->workerHeldBeforeTheStoreLock($dir) : $this->workerCallable();
            $values = $this->forkTogether($dir, ['first' => $worker, 'second' => $worker], meet: true);

            $this->assertSame(['first' => 0, 'second' => 0], $values, 'both workers exited 0');
            $this->assertCount(2, glob("{$dir}/answered-*") ?: [], 'premise: both documents had arrived when the records began');
            if ($holdBeforeTheLock) {
                $this->assertCount(2, glob("{$dir}/beforelock-*") ?: [], 'premise: both records were held at the store lock together');
            }
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock between the two records');
            $this->assertSame([], $this->childErrors($dir), 'nothing was logged as an error or a warning');
            $outcomes = DB::table('plaid_statement_downloads')->pluck('outcome')->all();
            sort($outcomes);
            $this->assertSame(['storage_full', 'stored'], $outcomes, 'one stored, one refused for room');
            $this->assertSame(1, DB::table('plaid_statements')->where('document_state', 'stored')->count());
            $this->assertSame(4, DB::table('plaid_statements')->where('document_state', 'waiting')->count(), 'the refused statement and the three unasked stay waiting');
            $usage = (int) DB::table('plaid_statement_downloads')->where('outcome', 'stored')->sum('file_bytes');
            $this->assertGreaterThan(0, $usage);
            $this->assertLessThanOrEqual($bound, $usage, 'usage is within the bound');
            $this->assertCount(1, $this->storeFileNames(), 'the refused file was deleted');
            $this->assertSame(1, DB::table('plaid_statement_store_locks')->where('name', 'store')->count(), 'the lock row was made by the race');
            $refused = DB::table('plaid_statement_downloads')->where('outcome', 'storage_full')->first();
            $this->assertNotNull($refused);
            $this->assertSame(0, (int) $refused->attempts, 'waiting for room is not an attempt');
            $this->assertNotNull($refused->next_attempt_at, 'it is due again in an hour');
            $this->assertSame(2, array_sum($server->statementDownloads()), 'each document was asked for once');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    /**
     * A worker that stops at its first statement on the store lock's table until the
     * other worker has reached its own (a bounded wait, since the right order makes the
     * second worker wait for the first at that very statement). A record that has read
     * anything before it takes the lock is then holding a snapshot older than the other's
     * commit, so the race no longer depends on timing.
     */
    private function workerHeldBeforeTheStoreLock(string $dir): callable
    {
        return function () use ($dir) {
            $met = false;
            $role = (string) getmypid();
            DB::connection()->beforeExecuting(function (string $query) use (&$met, $dir, $role) {
                if ($met || !str_contains($query, 'plaid_statement_store_locks')) {
                    return;
                }
                $met = true;
                self::meetAt($dir, 'beforelock', $role, 2, 3.0);
            });

            return \Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
        };
    }

    #[Test]
    public function the_store_lock_is_taken_before_any_plain_read_so_a_record_held_until_the_other_is_ready_still_sees_the_other_one_stored_one_owner(): void
    {
        $this->race(false, true);
    }

    #[Test]
    public function the_store_lock_is_taken_before_any_plain_read_so_a_record_held_until_the_other_is_ready_still_sees_the_other_one_stored_two_owners(): void
    {
        $this->race(true, true);
    }

    #[Test]
    public function two_links_of_one_owner_finishing_at_once_with_room_for_one_store_one_and_refuse_the_other(): void
    {
        $this->race(false);
    }

    #[Test]
    public function two_links_of_two_owners_finishing_at_once_with_room_for_one_store_one_and_refuse_the_other(): void
    {
        $this->race(true);
    }
}
