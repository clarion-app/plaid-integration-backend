<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB: three consented
 * links that have never been asked, so two different links are claimed for
 * the first time at once. Eight forked `plaid:check-investments` runs, forked
 * `queue:work --once` workers taking the links' queued downloads (pages that
 * change rows) and two forked investments consent completions for one of the
 * links are released at a barrier together. Plaid is asked for
 * /investments/holdings/get exactly once per link (a request log shared
 * through a file), no child meets a deadlock or a lock timeout, and every
 * child exits 0. Then, inside the hour, eight more runs ask nothing.
 *
 * The consent step of the first link was started while its record named
 * transactions only, and the record has since gained investments (a health
 * check), so the two completions contend for the link's sync-state lock with
 * the claims and the downloads. Children reconnect on their own connections,
 * keep the inherited PDO handles alive and end with SIGKILL (see
 * MakesHealthLinks). The cache is per process, so no uniqueness lock can be
 * what keeps the requests to one: only the claim can.
 */
#[Group('real-db')]
class InvestmentClaimConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    private const KEYS = ['q1', 'q2', 'q3'];

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    /** @param list<string> $roles */
    private function runForkedCommands(string $dir, array $roles): void
    {
        // A fresh barrier: the earlier release must not let these through early.
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($roles as $role) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                self::awaitGo($dir, $role);

                return Artisan::call('plaid:check-investments');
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
    }

    private function keyOfToken(string $token): string
    {
        return substr($token, strlen(self::SECRET_PREFIX));
    }

    #[Test]
    public function eight_runs_the_downloads_and_two_completions_at_a_barrier_make_exactly_one_request_per_link_and_none_inside_the_hour(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');

        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->investmentLinkOnMariaDb($key, 'transactions');
        }
        $first = $ids[self::KEYS[0]];

        $dir = $this->tempDir('plaid-investment-claim');
        $log = "{$dir}/calls.log";
        $keyOf = fn (RequestInterface $request) => $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function () {
            return PlaidResponses::itemGet(consentedProducts: ['investments', 'transactions']);
        });
        // Every download brings a new row (a change), whichever process runs it.
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'sync|'.$key);
            usleep(150_000);
            $unique = bin2hex(random_bytes(4));

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('txn-'.$key.'-'.$unique, 'acc-'.$key.'-checking', amount: 5, date: '2026-12-01', name: 'CHANGE '.$unique)],
                nextCursor: 'cursor-'.$key.'-'.$unique,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) use ($keyOf) {
            $key = $keyOf($request);

            return PlaidResponses::accountsGet([
                PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null),
                PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: '0000'),
            ], 'item-'.$key);
        });
        // Nothing to read in the transactions window: each check ends after one empty page.
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions([], 0, [], []));
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'holdings|'.$key);
            usleep(300_000); // long enough for the other runs to reach the same candidate

            return $this->holdingsBodyFor($key, 2, prefix: $key);
        });

        $pids = [];
        try {
            $before = $this->deadlocks();
            // The first link's step is started while its record names transactions only; every record then names investments.
            $this->startInvestmentConsentOf($first)->assertOk();
            $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $first)->where('product', 'investments')->value('state'), 'premise: the step is started');
            DB::table('plaid_items')->whereIn('id', array_values($ids))->update(['consented_products' => 'investments,transactions', 'consented_products_at' => Carbon::now()]);
            $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: no link has a check row, so two different links are claimed for the first time at once');
            foreach ($ids as $itemId) {
                $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
            }
            $this->assertSame(3, DB::table('jobs')->count(), 'premise: three downloads are queued');

            $roles = [];
            foreach (range(1, 8) as $n) {
                $roles[] = $role = "run{$n}";
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-investments');
                });
            }
            foreach (self::KEYS as $key) {
                $roles[] = $role = "worker-{$key}";
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                });
            }
            foreach (['complete-1', 'complete-2'] as $role) {
                $roles[] = $role;
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $first) {
                    self::awaitGo($dir, $role);
                    $response = $this->finishInvestmentConsentOf($first);

                    return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome')];
                });
            }
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);

            foreach ($roles as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                if (str_starts_with($role, 'complete')) {
                    $this->assertSame(200, $result['value']['status'], "{$role}: the completion answered 200");
                    $this->assertNotNull($result['value']['outcome'], "{$role}: with an outcome");
                } else {
                    $this->assertSame(0, $result['value'], "{$role}: exited 0 (no deadlock, no lock timeout)");
                }
            }
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while eight runs, three downloads and two completions met');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no download failed');
            $this->assertSame(0, DB::table('jobs')->count(), 'the three downloads were taken');

            $counts = array_count_values(self::readLines($log));
            foreach (self::KEYS as $key) {
                $this->assertSame(1, $counts['sync|'.$key] ?? 0, "premise: the download of {$key} ran");
                $this->assertSame(1, $counts['holdings|'.$key] ?? 0, "exactly one /investments/holdings/get for {$key}, whatever the eight runs, the downloads and the completions did");
            }

            $this->assertSame(3, DB::table('plaid_investment_checks')->where('state', 'idle')->whereNotNull('completed_at')->count(), 'every check recorded and finished');
            $this->assertSame(3, DB::table('plaid_investment_accounts')->count(), 'one holdings row per link stored');
            $threshold = Carbon::now()->subHour();
            foreach ($ids as $key => $itemId) {
                $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertNotNull($check, "{$key}: has a check row");
                $this->assertTrue(Carbon::parse($check->requested_at)->greaterThan($threshold), "{$key}: asked just now");
                $this->assertCount(1, self::claimTimesOf((string) $check->recent_requests), "{$key}: recent_requests holds one entry");
            }

            // Inside the hour: eight more runs ask nothing.
            $this->runForkedCommands($dir, array_map(fn (int $n) => "again{$n}", range(1, 8)));
            $counts = array_count_values(self::readLines($log));
            foreach (self::KEYS as $key) {
                $this->assertSame(1, $counts['holdings|'.$key] ?? 0, "{$key}: no further request inside the hour");
            }
            foreach ($ids as $key => $itemId) {
                $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertCount(1, self::claimTimesOf((string) $check->recent_requests), "{$key}: still exactly one entry in recent_requests");
            }
            $this->assertSame($before, $this->deadlocks(), 'and no deadlock in the second round either');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
