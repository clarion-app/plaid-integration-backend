<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Locks across links on strict MariaDB. Each
 * case runs real processes (forked `plaid:check-investments` runs, forked
 * consent starts through the HTTP kernel) and reads deadlocks from the
 * engine's own counter. Each child is held at one statement or request until
 * the other has reached the same point, so the two transactions overlap
 * exactly where a bad lock order or a gap lock would bite:
 *
 * 1. two different links, never claimed, claim for the first time at once
 *    (held right after the locking read of the check row);
 * 2. two links of one owner whose holdings answers bring the same new
 *    security, each held after its claim until the other arrives: no
 *    deadlock, no duplicate-key error, one security row, both links stored;
 * 3. the same for two different owners, neither with an owner-lock row yet:
 *    two security rows and no lock wait between them;
 * 4. two links of one owner starting the investments consent step at once;
 * 5. an existing owner-lock row (a second round of 2): both writers only wait.
 */
#[Group('real-db')]
class InvestmentCrossLinkLockTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    private const KEYS = ['x1', 'x2'];

    /** How long a child waits for the other at the point under test. */
    private const MEET_SECONDS = 20.0;

    protected array $seedTables = [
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

    /**
     * Holdings answers for every link: each brings the security $shared (one
     * id for every link, so the links' securities collide). While the file
     * "{$dir}/hold" exists a request is held until the other link's request
     * has arrived too.
     */
    private function scriptHoldings(string $dir, string $shared): ScriptedPlaidTransport
    {
        $log = "{$dir}/calls.log";
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        // Nothing to read in the transactions window: each check ends after one empty page.
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions([], 0, [], []));
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($dir, $log, $shared) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'holdings|'.$key);
            if (is_file("{$dir}/hold")) {
                self::meet($dir, 'answer', $key);
                // The lock waits so far: the claims of the two copies of the command queue on one link's sync state, which is not what the owner case measures.
                file_put_contents("{$dir}/waits-{$key}", (string) $this->counter('Innodb_row_lock_waits'));
            }

            $account = 'acc-'.$key.'-brokerage';
            $own = 'sec-own-'.$key;
            $both = is_file("{$dir}/round2") ? $shared.'-2' : $shared;

            return PlaidResponses::investmentHoldings(
                [PlaidResponses::account($account, name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [
                    PlaidResponses::investmentHolding($account, $own, ['quantity' => 1.0, 'institution_price' => 10.0, 'institution_value' => 10.0, 'cost_basis' => 8.0]),
                    PlaidResponses::investmentHolding($account, $both, ['quantity' => 2.0, 'institution_price' => 10.0, 'institution_value' => 20.0, 'cost_basis' => 16.0]),
                ],
                [PlaidResponses::investmentSecurity($own, ['name' => 'Own '.$key]), PlaidResponses::investmentSecurity($both, ['name' => 'Shared'])],
            );
        });

        return $plaid;
    }

    /**
     * Fork one `plaid:check-investments` per role; each logs its error-level
     * messages to "{$dir}/errors-{role}". Waits for both and returns the
     * exit codes after asserting every child reported.
     *
     * @param list<string> $roles
     * @param ?callable(string $role): void $before runs in the child before the command
     */
    private function runChecks(string $dir, array $roles, ?callable $before = null): void
    {
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($roles as $role) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $before) {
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

                return Artisan::call('plaid:check-investments');
            });
        }
        try {
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);
        } finally {
            $this->waitForChildren($pids);
        }

        foreach ($roles as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
        }
    }

    /** The links x1 and x2 of the current owner, never claimed. */
    private function twoLinks(): array
    {
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->investmentLinkOnMariaDb($key);
        }
        $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: neither link has a check row yet');

        return $ids;
    }

    private function assertStored(array $ids, string $dir, bool $allowLoggedFailure = false): void
    {
        $counts = array_count_values(self::readLines("{$dir}/calls.log"));
        foreach ($ids as $key => $itemId) {
            $this->assertSame(1, $counts['holdings|'.$key] ?? 0, "{$key}: asked exactly once");
            $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertNotNull($check, "{$key}: a check row exists");
            $this->assertSame('idle', $check->state, "{$key}: the check finished");
            $this->assertNotNull($check->completed_at, "{$key}: and was recorded");
            $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $itemId)->count(), "{$key}: its holdings are stored");
            $this->assertSame(1, DB::table('plaid_investment_receipts')->where('plaid_item_id', $itemId)->whereNotNull('holdings_received_at')->count(), "{$key}: with its receipt");
        }
        foreach ($allowLoggedFailure ? [] : (glob("{$dir}/errors-*") ?: []) as $file) {
            $this->assertSame('', trim((string) file_get_contents($file)), basename($file).': no error or warning was logged (a duplicate-key or lock error is swallowed by the command and logged)');
        }
    }

    #[Test]
    public function two_links_claimed_for_the_first_time_at_the_same_moment_do_not_deadlock_on_the_check_rows(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = $this->twoLinks();
        $dir = $this->tempDir('plaid-investment-crosslink');
        $this->scriptHoldings($dir, 'sec-shared');

        $pids = [];
        try {
            $before = $this->deadlocks();
            $this->runChecks($dir, ['c1', 'c2'], function (string $role) use ($dir) {
                $met = false;
                Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                    // Right after the claim reads its check row FOR UPDATE.
                    if ($met || !str_contains($query->sql, 'plaid_investment_checks') || !str_contains($query->sql, 'for update')) {
                        return;
                    }
                    $met = true;
                    self::meet($dir, 'at', $role);
                });
            });

            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the check row lock, one link each');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links were claimed together');
            // The child that lost the first link's sync-state lock gives up after its short wait and logs one failure: expected.
            $this->assertStored($ids, $dir, allowLoggedFailure: true);
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_of_one_owner_bringing_the_same_new_security_at_once_store_it_once_and_both_links_store_their_holdings(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = $this->twoLinks();
        $dir = $this->tempDir('plaid-investment-security');
        $this->scriptHoldings($dir, 'sec-shared');
        touch("{$dir}/hold");
        $this->assertSame(0, DB::table('plaid_securities')->count(), 'premise: the security is new');
        $this->assertSame(0, DB::table('plaid_investment_owner_locks')->count(), 'premise: the owner has no lock row yet');

        try {
            $before = $this->deadlocks();
            $this->runChecks($dir, ['s1', 's2']);

            $this->assertCount(2, glob("{$dir}/answer-*") ?: [], 'premise: both answers were held after their claims until the other arrived');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertStored($ids, $dir);
            $this->assertSame(1, DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->count(), 'one security row for the shared security');
            $this->assertSame(1, DB::table('plaid_investment_owner_locks')->where('user_id', $this->userId)->count(), 'and the owner\'s lock row');
            $this->assertSame(3, DB::table('plaid_securities')->count(), 'each link also brought its own security');
            $this->assertSame(2, DB::table('plaid_securities')->where('plaid_security_id', 'like', 'sec-own-%')->count());
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_different_owners_bringing_the_same_new_security_at_once_get_two_rows_and_wait_for_nothing(): void
    {
        $this->requireFork();
        $firstOwner = $this->ownerWithKeys();
        $ids = ['x1' => $this->investmentLinkOnMariaDb('x1')];
        $secondOwner = $this->ownerWithKeys();
        $ids['x2'] = $this->investmentLinkOnMariaDb('x2');
        $this->assertNotSame($firstOwner, $secondOwner, 'premise: two owners');
        $this->assertSame(0, DB::table('plaid_investment_owner_locks')->count(), 'premise: neither owner has a lock row yet');
        $dir = $this->tempDir('plaid-investment-owners');
        $this->scriptHoldings($dir, 'sec-shared');
        touch("{$dir}/hold");

        try {
            $deadlocks = $this->deadlocks();
            $this->runChecks($dir, ['o1', 'o2']);

            $this->assertCount(2, glob("{$dir}/answer-*") ?: [], 'premise: both answers were held until the other arrived');
            $this->assertSame($deadlocks, $this->deadlocks(), 'no deadlock');
            $atBarrier = array_map(fn (string $file) => (int) file_get_contents($file), glob("{$dir}/waits-*") ?: []);
            $this->assertCount(2, $atBarrier, 'premise: each child noted the lock waits when both answers were in');
            $this->assertSame(max($atBarrier), $this->counter('Innodb_row_lock_waits'), 'no lock wait between the two owners after their claims (no gap lock)');
            $this->assertStored($ids, $dir);
            $this->assertSame(2, DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->count(), 'two security rows, one per owner');
            $this->assertSame(2, DB::table('plaid_investment_owner_locks')->count(), 'and two lock rows');
            $this->assertSame(4, DB::table('plaid_securities')->count(), 'each owner holds the shared security and the link\'s own');
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_of_one_owner_starting_the_investments_consent_step_at_the_same_moment_do_not_deadlock_on_the_step_rows(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->investmentLinkOnMariaDb($key, 'transactions');
        }
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'premise: neither link has a step row yet');
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());

        $dir = $this->tempDir('plaid-investment-consent');
        $pids = [];
        try {
            $before = $this->deadlocks();
            foreach (self::KEYS as $key) {
                $pids[$key] = $this->forkChild($dir, $key, function () use ($dir, $key, $ids) {
                    self::awaitGo($dir, $key);
                    $met = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $key, &$met) {
                        // Right after the start reads its step row FOR UPDATE.
                        if ($met || !str_contains($query->sql, 'plaid_consent_steps') || !str_contains($query->sql, 'for update')) {
                            return;
                        }
                        $met = true;
                        self::meet($dir, 'at', $key);
                    });

                    return $this->startInvestmentConsentOf($ids[$key])->getStatusCode();
                });
            }
            $this->releaseWhenReady($dir, self::KEYS);
            $this->waitForChildren($pids);

            foreach (self::KEYS as $key) {
                $result = $this->childResult($dir, $key);
                $this->assertIsArray($result, "{$key} finished and reported");
                $this->assertTrue($result['ok'], "{$key}: ".($result['error'] ?? ''));
                $this->assertSame(200, $result['value'], "{$key}: the start answered 200");
            }
            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the step row lock, one link each');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links started together');
            foreach ($ids as $key => $itemId) {
                $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', 'investments')->value('state'), "{$key}: the step is started");
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function with_the_owners_lock_row_already_there_two_writers_of_one_security_only_wait_for_each_other(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = $this->twoLinks();
        $dir = $this->tempDir('plaid-investment-existing');
        $this->scriptHoldings($dir, 'sec-shared');
        touch("{$dir}/hold");

        try {
            // Round one creates the lock row and the first security.
            $this->runChecks($dir, ['r1a', 'r1b']);
            $this->assertStored($ids, $dir);
            $this->assertSame(1, DB::table('plaid_investment_owner_locks')->where('user_id', $this->userId)->count(), 'premise: the lock row exists now');
            $this->assertSame(1, DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->count(), 'premise: and the shared security');

            // Both links are owed again; the answers now bring a second new shared security.
            $old = Carbon::now()->subHours(26);
            $moved = DB::table('plaid_investment_checks')->update(['requested_at' => $old, 'progress_at' => $old, 'completed_at' => $old, 'recent_requests' => '']);
            $this->assertSame(2, $moved, 'premise: both checks were moved a day back');
            touch("{$dir}/round2");
            array_map('unlink', glob("{$dir}/answer-*") ?: []);
            array_map('unlink', glob("{$dir}/errors-*") ?: []);
            @unlink("{$dir}/calls.log");

            $before = $this->deadlocks();
            $this->runChecks($dir, ['r2a', 'r2b'], function (string $role) use ($dir) {
                $met = false;
                Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                    // Only a lock row taken by an insert that ignores the existing row would be held here (the single upsert never is):
                    // both writers then hold it shared before either asks to lock it, which is what deadlocks.
                    if ($met || !str_contains($query->sql, 'plaid_investment_owner_locks') || stripos($query->sql, 'insert ignore') !== 0) {
                        return;
                    }
                    $met = true;
                    self::meet($dir, 'owner', $role);
                });
            });

            $this->assertCount(2, glob("{$dir}/answer-*") ?: [], 'premise: both second-round answers were held until the other arrived');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock on the existing lock row');
            $this->assertStored($ids, $dir);
            $this->assertSame(1, DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared-2')->count(), 'the second shared security is stored once');
            $this->assertSame(1, DB::table('plaid_investment_owner_locks')->where('user_id', $this->userId)->count(), 'still one lock row');
        } finally {
            $this->removeDir($dir);
        }
    }
}
