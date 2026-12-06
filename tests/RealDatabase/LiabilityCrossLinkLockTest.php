<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Two DIFFERENT links claimed for liabilities for the first time at the same
 * moment never deadlock each other on strict MariaDB.
 *
 * Writers of one link serialise at that link's sync-state lock, but two links
 * share the index gap of plaid_liability_checks (and of plaid_consent_steps).
 * A transaction that runs SELECT ... FOR UPDATE on a row that does not exist
 * yet takes a gap lock, and its INSERT then needs that gap free: two such
 * transactions for two links in one gap deadlock, and InnoDB rolls one back.
 * The claim therefore inserts the check row first and locks it after.
 *
 * The same holds for two links starting the consent step: the step row is
 * inserted before it is locked.
 *
 * Both tests run real processes: forked `plaid:check-liabilities` runs, and
 * forked consent starts through the HTTP kernel. Each child stops once, right
 * after the locking read of its check (or step) row, until the other child
 * has run the same statement for the other link, so the two transactions
 * overlap exactly there. In the claim test the first link's sync-state row is
 * held by whichever child got it, so the other child's claim of that link gives up
 * after a short lock wait and moves on to the second link (that one logged
 * failure is expected). A deadlock is read from the engine's own counter.
 */
#[Group('real-db')]
class LiabilityCrossLinkLockTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    private const KEYS = ['x1', 'x2'];

    /** How long a child waits for the other at the statement under test. */
    private const MEET_SECONDS = 20.0;

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    #[Test]
    public function two_links_claimed_for_the_first_time_at_the_same_moment_do_not_deadlock_on_the_check_rows(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');

        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->cardLinkOnMariaDb($key);
        }
        DB::table('plaid_items')->whereIn('id', array_values($ids))->update(['consented_products' => 'liabilities,transactions', 'consented_products_at' => now()]);
        $this->assertSame(0, DB::table('plaid_liability_checks')->count(), 'premise: neither link has a check row yet');

        $dir = $this->tempDir('plaid-liability-crosslink');
        $log = "{$dir}/calls.log";
        $keyOf = fn (RequestInterface $request) => substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/liabilities/get', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'liabilities|'.$key);

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$key.'-card')]);
        });

        $roles = ['c1', 'c2'];
        $pids = [];
        try {
            $before = $this->deadlocks();
            foreach ($roles as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);
                    // A claim of a link the other child holds gives up quickly.
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
                    $met = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                        // Right after the claim reads its check row FOR UPDATE.
                        if ($met || !str_contains($query->sql, 'plaid_liability_checks') || !str_contains($query->sql, 'for update')) {
                            return;
                        }
                        $met = true;
                        touch("{$dir}/at-{$role}");
                        $deadline = microtime(true) + self::MEET_SECONDS;
                        while (microtime(true) < $deadline) {
                            clearstatcache();
                            if (count(glob("{$dir}/at-*") ?: []) >= 2) {
                                return;
                            }
                            usleep(5_000);
                        }
                    });

                    return Artisan::call('plaid:check-liabilities');
                });
            }
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);

            foreach ($roles as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
            }
            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the check row lock, one link each');

            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links were claimed together');
            $counts = array_count_values(self::readLines($log));
            foreach ($ids as $key => $itemId) {
                $this->assertSame(1, $counts['liabilities|'.$key] ?? 0, "{$key}: asked exactly once");
                $check = DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertNotNull($check, "{$key}: a check row exists");
                $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], "{$key}: the answer was recorded");
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_starting_the_consent_step_at_the_same_moment_do_not_deadlock_on_the_step_rows(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');

        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->cardLinkOnMariaDb($key);
        }
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'premise: neither link has a step row yet');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());

        $dir = $this->tempDir('plaid-consent-crosslink');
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
                        touch("{$dir}/at-{$key}");
                        $deadline = microtime(true) + self::MEET_SECONDS;
                        while (microtime(true) < $deadline) {
                            clearstatcache();
                            if (count(glob("{$dir}/at-*") ?: []) >= 2) {
                                return;
                            }
                            usleep(5_000);
                        }
                    });

                    return $this->startConsentOf($ids[$key])->getStatusCode();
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
                $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->value('state'), "{$key}: the step is started");
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
