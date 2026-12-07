<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\RealDatabase\Concerns\RunsStatementDownloadsOnMariaDb;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Locks across links on strict MariaDB, the claims half. Each case runs real
 * processes (forked `plaid:check-statements` runs, forked consent starts
 * through the HTTP kernel) and reads deadlocks from the engine's own counter.
 * Each child is held at one statement until the other has reached the same
 * point, so the two transactions overlap exactly where a bad lock order or a
 * gap lock would bite:
 *
 * 1. two different links of one owner, never claimed, claim for the first
 *    time at once (held right after the locking read of the check row);
 * 2. the same for two different owners;
 * 3. two links of one owner starting the statements consent step at once;
 * 4. two links of two owners starting it at once;
 * 5. a statements claim, a liabilities check and an investments check of one
 *    link at once: they queue on the link's sync-state lock in one order.
 *
 * The records half (the end of the class) adds the document records: two
 * links' records under the store lock, a record beside a list record of
 * another link, a record beside a transaction download of its own link, and
 * two links asking for a download job at once. Their children hold at the
 * moment their answer has arrived, against the stand-in Plaid.
 */
#[Group('real-db')]
class StatementCrossLinkLockTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks, RunsStatementDownloadsOnMariaDb;

    private const KEYS = ['x1', 'x2'];

    /** How long a child waits for the other at the point under test. */
    private const MEET_SECONDS = 20.0;

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_liabilities', 'plaid_liability_checks',
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function counter(string $name): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE '{$name}'")->Value ?? -1);
    }

    private function deadlocks(): int
    {
        return $this->counter('Innodb_deadlocks');
    }

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');
    }

    /** In a child: stop until $count files named "{prefix}-*" exist in $dir. */
    private static function meet(string $dir, string $prefix, string $role, int $count = 2): void
    {
        touch("{$dir}/{$prefix}-{$role}");
        $deadline = microtime(true) + self::MEET_SECONDS;
        while (microtime(true) < $deadline) {
            clearstatcache();
            if (count(glob("{$dir}/{$prefix}-*") ?: []) >= $count) {
                return;
            }
            usleep(5_000);
        }
    }

    private function keyOfRequest(RequestInterface $request): string
    {
        return substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
    }

    private function scriptStatements(string $dir): ScriptedPlaidTransport
    {
        $log = "{$dir}/calls.log";
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/statements/list', function (RequestInterface $request) use ($log) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'list|'.$key);

            return $this->statementsBodyFor($key);
        });

        return $plaid;
    }

    /**
     * Fork one command per role; each logs its error-level messages to
     * "{$dir}/errors-{role}". Waits for all and asserts every child reported
     * and exited 0.
     *
     * @param array<string, string> $commands role => artisan command
     * @param ?callable(string $role): void $before runs in the child before the command
     */
    private function runCommands(string $dir, array $commands, ?callable $before = null): void
    {
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($commands as $role => $command) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $command, $before) {
                self::awaitGo($dir, $role);
                // A claim of a link the other child holds gives up quickly and moves on.
                DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
                Log::listen(function (MessageLogged $event) use ($dir, $role) {
                    if (in_array($event->level, ['error', 'critical', 'warning'], true)) {
                        file_put_contents("{$dir}/errors-{$role}", $event->message."\n", FILE_APPEND);
                    }
                });
                if ($before !== null) {
                    $before($role);
                }

                return Artisan::call($command);
            });
        }
        try {
            $this->releaseWhenReady($dir, array_keys($commands));
            $this->waitForChildren($pids);
        } finally {
            $this->waitForChildren($pids);
        }

        foreach (array_keys($commands) as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
        }
    }

    /** Hold the child right after its claim reads the check row FOR UPDATE until the other has done the same. */
    private function holdAtCheckRow(string $dir): callable
    {
        return function (string $role) use ($dir) {
            $met = false;
            Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                if ($met || !str_contains($query->sql, 'plaid_statement_checks') || !str_contains($query->sql, 'for update')) {
                    return;
                }
                $met = true;
                self::meet($dir, 'at', $role);
            });
        };
    }

    private function assertListed(array $ids, string $dir): void
    {
        $counts = array_count_values(self::readLines("{$dir}/calls.log"));
        foreach ($ids as $key => $itemId) {
            $this->assertSame(1, $counts['list|'.$key] ?? 0, "{$key}: asked exactly once");
            $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertNotNull($check, "{$key}: a check row exists");
            $this->assertSame('idle', $check->state, "{$key}: the check finished");
            $this->assertNotNull($check->completed_at, "{$key}: and was recorded");
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(), "{$key}: its statement is stored");
        }
    }

    #[Test]
    public function two_links_of_one_owner_claimed_for_the_first_time_at_the_same_moment_do_not_deadlock_on_the_check_rows(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->statementLinkOnMariaDb($key);
        }
        $this->assertSame(0, DB::table('plaid_statement_checks')->count(), 'premise: neither link has a check row yet');
        $dir = $this->tempDir('plaid-statement-crosslink');
        $this->scriptStatements($dir);

        try {
            $before = $this->deadlocks();
            $this->runCommands($dir, ['c1' => 'plaid:check-statements', 'c2' => 'plaid:check-statements'], $this->holdAtCheckRow($dir));

            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the check row lock, one link each');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links were claimed together');
            // The child that lost the first link's sync-state lock gives up after its short wait and logs one failure: expected.
            $this->assertListed($ids, $dir);
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_of_two_owners_claimed_for_the_first_time_at_the_same_moment_do_not_deadlock_either(): void
    {
        $this->requireFork();
        $first = $this->ownerWithKeys();
        $ids = ['x1' => $this->statementLinkOnMariaDb('x1')];
        $second = $this->ownerWithKeys();
        $ids['x2'] = $this->statementLinkOnMariaDb('x2');
        $this->assertNotSame($first, $second, 'premise: two owners');
        $dir = $this->tempDir('plaid-statement-owners');
        $this->scriptStatements($dir);

        try {
            $before = $this->deadlocks();
            $this->runCommands($dir, ['o1' => 'plaid:check-statements', 'o2' => 'plaid:check-statements'], $this->holdAtCheckRow($dir));

            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the check row lock');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock between the two owners');
            $this->assertListed($ids, $dir);
            $this->assertSame(2, DB::table('plaid_statements')->distinct()->count('user_id'), 'one owner each');
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * @param array<string, string> $itemsByRole role => link id
     * @param array<string, string> $ownersByRole role => owner id, when the links have different owners
     */
    private function startConsentsTogether(array $itemsByRole, array $ownersByRole = []): void
    {
        $dir = $this->tempDir('plaid-statement-consent');
        $pids = [];
        try {
            foreach ($itemsByRole as $role => $itemId) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $itemId, $ownersByRole) {
                    self::awaitGo($dir, $role);
                    // The start is made by the link's own owner.
                    if (isset($ownersByRole[$role])) {
                        $this->userId = $ownersByRole[$role];
                    }
                    $met = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                        // Right after the start reads its step row FOR UPDATE.
                        if ($met || !str_contains($query->sql, 'plaid_consent_steps') || !str_contains($query->sql, 'for update')) {
                            return;
                        }
                        $met = true;
                        self::meet($dir, 'at', $role);
                    });

                    return $this->startStatementConsentOf($itemId)->getStatusCode();
                });
            }
            $before = $this->deadlocks();
            $this->releaseWhenReady($dir, array_keys($itemsByRole));
            $this->waitForChildren($pids);

            foreach (array_keys($itemsByRole) as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(200, $result['value'], "{$role}: the start answered 200");
            }
            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the step row lock, one link each');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links started together');
            foreach ($itemsByRole as $role => $itemId) {
                $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', 'statements')->value('state'), "{$role}: the step is started");
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_of_one_owner_starting_the_statements_consent_step_at_the_same_moment_do_not_deadlock_on_the_step_rows(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->statementLinkOnMariaDb($key, 'transactions');
        }
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'premise: neither link has a step row yet');
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());

        $this->startConsentsTogether($ids);
    }

    #[Test]
    public function two_links_of_two_owners_starting_the_statements_consent_step_at_the_same_moment_do_not_deadlock_either(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $owners = ['x1' => $this->userId];
        $ids = ['x1' => $this->statementLinkOnMariaDb('x1', 'transactions')];
        $this->ownerWithKeys();
        $owners['x2'] = $this->userId;
        $ids['x2'] = $this->statementLinkOnMariaDb('x2', 'transactions');
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->assertSame(2, DB::table('plaid_items')->distinct()->count('user_id'), 'premise: two owners');

        $this->startConsentsTogether($ids, $owners);
    }

    #[Test]
    public function a_statements_claim_and_a_liabilities_and_an_investments_check_of_one_link_at_once_each_ask_once_and_do_not_deadlock(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->statementLinkOnMariaDb('z1', 'statements,liabilities,investments,transactions', [
            ['checking', 'depository', 'checking', '0000'], ['card', 'credit', 'credit card', '4444'], ['brokerage', 'investment', 'brokerage', '8801'],
        ]);
        $dir = $this->tempDir('plaid-statement-samelink');
        $log = "{$dir}/calls.log";
        $plaid = $this->scriptStatements($dir);
        $plaid->routeAlways('/liabilities/get', function () use ($log) {
            self::logLine($log, 'liabilities|z1');
            usleep(200_000);

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-z1-card')]);
        });
        $plaid->routeAlways('/investments/holdings/get', function () use ($log) {
            self::logLine($log, 'holdings|z1');
            usleep(200_000);

            return PlaidResponses::investmentHoldings(
                [PlaidResponses::account('acc-z1-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentHolding('acc-z1-brokerage', 'sec-z1', ['quantity' => 1.0, 'institution_price' => 10.0, 'institution_value' => 10.0, 'cost_basis' => 8.0])],
                [PlaidResponses::investmentSecurity('sec-z1', ['name' => 'Security z1'])],
            );
        });
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions([], 0, [], []));

        try {
            $before = $this->deadlocks();
            $this->runCommands($dir, [
                'statements'   => 'plaid:check-statements',
                'liabilities'  => 'plaid:check-liabilities',
                'investments'  => 'plaid:check-investments',
            ]);

            $this->assertSame($before, $this->deadlocks(), 'no deadlock between the three claims of one link');
            $counts = array_count_values(self::readLines($log));
            $this->assertSame(1, $counts['list|z1'] ?? 0, 'one statements list');
            $this->assertSame(1, $counts['liabilities|z1'] ?? 0, 'one liabilities request');
            $this->assertSame(1, $counts['holdings|z1'] ?? 0, 'one holdings request');
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(), 'the statement is stored');
            $this->assertSame('ok', DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('outcome'));
            foreach ((glob("{$dir}/errors-*") ?: []) as $file) {
                $this->assertSame('', trim((string) file_get_contents($file)), basename($file).': nothing was logged as an error or warning');
            }
        } finally {
            $this->removeDir($dir);
        }
    }

    // ---- the records half ------------------------------------------------------------------------

    /** @return array{0: string, 1: string} two links of two owners, never listed, holding the stand-in's accounts */
    private function recordLinks(): array
    {
        $this->ownerWithKeys();
        $a = $this->standInLinkOnMariaDb('k1', ['checking']);
        $this->ownerWithKeys();
        $b = $this->standInLinkOnMariaDb('k2', ['savings']);

        return [$a, $b];
    }

    #[Test]
    public function two_links_document_records_at_once_under_the_store_lock_both_first_time_do_not_deadlock(): void
    {
        $this->requireFork();
        [$a, $b] = $this->recordLinks();
        $dir = $this->tempDir('plaid-statement-records');
        $server = $this->startStandInOnMariaDb();

        try {
            $this->listStatementsOnMariaDb();
            $this->assertSame(0, DB::table('plaid_statement_store_locks')->count(), 'premise: no store lock row');
            $this->pushDownloadJobs($a, 1);
            $this->pushDownloadJobs($b, 1);
            $this->meetWhenAnswered(['/statements/download'], 2);
            $before = $this->deadlocks();

            $values = $this->forkTogether($dir, ['first' => $this->workerCallable(), 'second' => $this->workerCallable()], meet: true);

            $this->assertSame(['first' => 0, 'second' => 0], $values);
            $this->assertCount(2, glob("{$dir}/answered-*") ?: [], 'premise: both records began together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], $this->childErrors($dir));
            $this->assertSame(2, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'both stored');
            $this->assertCount(2, $this->storeFileNames());
            $this->assertSame(1, DB::table('plaid_statement_store_locks')->where('name', 'store')->count(), 'one lock row, made by whichever record came first');
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_document_records_at_once_when_the_store_lock_row_already_exists_do_not_deadlock_on_it(): void
    {
        $this->requireFork();
        [$a, $b] = $this->recordLinks();
        $dir = $this->tempDir('plaid-statement-records-existing');
        $server = $this->startStandInOnMariaDb();

        try {
            $this->listStatementsOnMariaDb();
            DB::table('plaid_statement_store_locks')->insert(['name' => 'store', 'locked_at' => now()]);
            $this->assertSame(1, DB::table('plaid_statement_store_locks')->where('name', 'store')->count(), 'premise: the store lock row exists');
            $this->pushDownloadJobs($a, 1);
            $this->pushDownloadJobs($b, 1);
            $this->meetWhenAnswered(['/statements/download'], 2);
            $before = $this->deadlocks();

            // Each record is held right after its first statement on the lock table until the other has
            // run its own (a bounded wait: the right way of taking the lock makes the other wait for it).
            $worker = function () use ($dir) {
                $met = false;
                $role = (string) getmypid();
                Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                    if ($met || !str_contains($query->sql, 'plaid_statement_store_locks')) {
                        return;
                    }
                    $met = true;
                    self::meetAt($dir, 'lockrow', $role, 2, 3.0);
                });

                return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            };
            $values = $this->forkTogether($dir, ['first' => $worker, 'second' => $worker], meet: true);

            $this->assertSame(['first' => 0, 'second' => 0], $values);
            $this->assertCount(2, glob("{$dir}/lockrow-*") ?: [], 'premise: both records reached the lock row');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock on the existing lock row');
            $this->assertSame([], $this->childErrors($dir));
            $this->assertSame(2, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'both stored');
            $this->assertCount(2, $this->storeFileNames());
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_document_record_and_a_list_record_of_another_link_at_once_do_not_deadlock(): void
    {
        $this->requireFork();
        [$a, $b] = $this->recordLinks();
        $dir = $this->tempDir('plaid-statement-record-list');
        $server = $this->startStandInOnMariaDb();

        try {
            // Link A is listed; link B is not.
            DB::table('plaid_statement_checks')->delete();
            DB::table('plaid_items')->where('id', $b)->update(['consented_products' => 'transactions']);
            $this->listStatementsOnMariaDb();
            DB::table('plaid_items')->where('id', $b)->update(['consented_products' => 'statements,transactions']);
            $this->assertSame(0, DB::table('plaid_statements')->where('plaid_item_id', $b)->count(), 'premise: link B has not been listed');
            $this->assertGreaterThan(0, DB::table('plaid_statements')->where('plaid_item_id', $a)->count(), 'premise: link A has');
            $this->pushDownloadJobs($a, 1);
            $this->meetWhenAnswered(['/statements/download', '/statements/list'], 2);
            $before = $this->deadlocks();

            $values = $this->forkTogether($dir, ['record' => $this->workerCallable(), 'list' => fn () => Artisan::call('plaid:check-statements')], meet: true);

            $this->assertSame(['record' => 0, 'list' => 0], $values);
            $this->assertCount(2, glob("{$dir}/answered-*") ?: [], 'premise: the record and the list record began together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], $this->childErrors($dir));
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $a)->where('document_state', 'stored')->count(), 'the document of link A is stored');
            $this->assertGreaterThan(0, DB::table('plaid_statements')->where('plaid_item_id', $b)->count(), 'the list of link B is recorded');
            $lists = array_filter($server->requests(), fn (array $r) => $r['path'] === '/statements/list');
            $this->assertCount(2, $lists, 'one list for each link, no more');
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_document_record_and_a_transaction_download_of_the_same_link_at_once_do_not_deadlock(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $a = $this->standInLinkOnMariaDb('k3', ['checking']);
        $dir = $this->tempDir('plaid-statement-record-sync');
        $server = $this->startStandInOnMariaDb();
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-k3-next', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet([
            PlaidResponses::account('acc-checking', name: 'Fixture checking', mask: '0000'),
        ], 'item-k3')['body']]);

        try {
            $this->listStatementsOnMariaDb();
            $this->pushDownloadJobs($a, 1);
            $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($a), 'premise: a transaction download is queued behind it');
            $this->assertSame(2, DB::table('jobs')->count());
            $this->meetWhenAnswered(['/statements/download', '/transactions/sync'], 2);
            $before = $this->deadlocks();

            $values = $this->forkTogether($dir, ['one' => $this->workerCallable(), 'two' => $this->workerCallable()], meet: true);

            $this->assertSame(['one' => 0, 'two' => 0], $values);
            $this->assertCount(2, glob("{$dir}/answered-*") ?: [], 'premise: the record and the transaction download were together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], $this->childErrors($dir));
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $a)->where('document_state', 'stored')->count(), 'the document is stored');
            $syncs = array_filter($server->requests(), fn (array $r) => $r['path'] === '/transactions/sync');
            $this->assertCount(1, $syncs, 'and the transaction download ran');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_asking_for_a_download_job_at_once_with_no_queue_row_queue_exactly_one(): void
    {
        $this->requireFork();
        [$a, $b] = $this->recordLinks();
        $dir = $this->tempDir('plaid-statement-request');
        $server = $this->startStandInOnMariaDb();

        try {
            $this->listStatementsOnMariaDb();
            $before = $this->deadlocks();
            for ($round = 1; $round <= 5; $round++) {
                $this->clearDownloadQueue();
                if ($round === 1) {
                    $this->assertSame(0, DB::table('plaid_statement_store_locks')->where('name', 'queue')->count(), 'premise: no queue row yet');
                }
                $this->assertSame(0, DB::table('jobs')->count(), "round {$round}: premise: an empty queue");

                $values = $this->forkTogether($dir, [
                    'a' => fn () => $this->app->make(SyncDispatcher::class)->requestStatementDownload($a),
                    'b' => fn () => $this->app->make(SyncDispatcher::class)->requestStatementDownload($b),
                ]);

                $answers = array_values($values);
                sort($answers);
                $this->assertSame(['already_queued', 'queued'], $answers, "round {$round}: one request went through, the other was refused");
                $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->count(), "round {$round}: exactly one job queued");
                $this->assertSame($before, $this->deadlocks(), "round {$round}: no deadlock");
            }
            $this->assertSame([], $this->childErrors($dir));
        } finally {
            $server->stop();
            $this->removeDir($dir);
        }
    }
}
