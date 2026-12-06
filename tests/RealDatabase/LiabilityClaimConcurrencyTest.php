<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Sync\LiabilityCheckClaims;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB (FR-016, FR-032, QS section 2): three consented links
 * that have never been asked. Eight forked `plaid:check-liabilities` runs,
 * forked `queue:work --once` workers taking the links' queued downloads (pages
 * that change rows) and two forked consent completions for one of the links
 * are released at a barrier together. Plaid is asked for /liabilities/get
 * exactly once per link (a counting transport shared through a file), no child
 * meets a deadlock or a lock timeout, and every child exits 0. Then, inside
 * the hour, eight more runs ask nothing, and each link's `recent_requests`
 * holds exactly one entry.
 *
 * The consent step of the first link was started while its record named
 * transactions only, and the record has since gained liabilities (a health
 * check), so the two completions contend for the link's sync-state lock with
 * the claims and the downloads. Children reconnect on their own connections,
 * keep the inherited PDO handles alive and end with SIGKILL (see
 * MakesHealthLinks). The cache is per process, so no uniqueness lock can be
 * what keeps the requests to one: only the claim can.
 */
#[Group('real-db')]
class LiabilityClaimConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    private const KEYS = ['q1', 'q2', 'q3'];

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    /** @param list<string> $roles */
    private function runForkedCommands(string $dir, array $roles): void
    {
        // A fresh barrier: the earlier release must not let these through early.
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($roles as $role) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                self::awaitGo($dir, $role);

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

        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->cardLinkOnMariaDb($key);
        }
        $first = $ids[self::KEYS[0]];

        $dir = $this->tempDir('plaid-liability-claim');
        $log = "{$dir}/calls.log";
        $keyOf = fn (RequestInterface $request) => $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function () use ($log) {
            self::logLine($log, 'item');

            return PlaidResponses::itemGet(consentedProducts: ['liabilities', 'transactions']);
        });
        // Every download brings a new row (a change), whichever process runs it.
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'sync|'.$key);
            usleep(150_000);
            $unique = bin2hex(random_bytes(4));

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('txn-'.$key.'-'.$unique, 'acc-'.$key.'-card', amount: 5, date: '2026-12-01', name: 'CHANGE '.$unique)],
                nextCursor: 'cursor-'.$key.'-'.$unique,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) use ($keyOf) {
            $key = $keyOf($request);

            return PlaidResponses::accountsGet([
                PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: '4444', type: 'credit', subtype: 'credit card'),
                PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: '0000'),
            ], 'item-'.$key);
        });
        $plaid->routeAlways('/liabilities/get', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'liabilities|'.$key);
            usleep(300_000); // long enough for the other runs to reach the same candidate

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$key.'-card')]);
        });

        $pids = [];
        try {
            // The first link's step is started while its record names transactions only; every record then names liabilities.
            $this->startConsentOf($first)->assertOk();
            $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $first)->value('state'), 'premise: the step is started');
            DB::table('plaid_items')->whereIn('id', array_values($ids))->update(['consented_products' => 'liabilities,transactions', 'consented_products_at' => Carbon::now()]);
            $this->assertSame(0, DB::table('plaid_liability_checks')->count(), 'premise: no link has a check row');
            foreach ($ids as $itemId) {
                $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
            }
            $this->assertSame(3, DB::table('jobs')->count(), 'premise: three downloads are queued');

            $roles = [];
            foreach (range(1, 8) as $n) {
                $roles[] = $role = "run{$n}";
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-liabilities');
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
                    $response = $this->finishConsentOf($first);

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
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no download failed');
            $this->assertSame(0, DB::table('jobs')->count(), 'the three downloads were taken');

            $counts = array_count_values(self::readLines($log));
            foreach (self::KEYS as $key) {
                $this->assertSame(1, $counts['sync|'.$key] ?? 0, "premise: the download of {$key} ran");
                $this->assertSame(1, $counts['liabilities|'.$key] ?? 0, "exactly one /liabilities/get for {$key}, whatever the eight runs, the downloads and the completions did");
            }

            $this->assertSame(3, DB::table('plaid_liability_checks')->where('state', 'idle')->where('outcome', 'ok')->count(), 'every check recorded');
            $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'one card per link stored');
            $threshold = Carbon::now()->subHour();
            foreach ($ids as $key => $itemId) {
                $check = DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertNotNull($check, "{$key}: has a check row");
                $this->assertTrue(Carbon::parse($check->requested_at)->greaterThan($threshold), "{$key}: asked just now");
                $this->assertCount(1, LiabilityCheckClaims::recentRequests((string) $check->recent_requests), "{$key}: recent_requests holds one entry");
            }

            // Inside the hour: eight more runs ask nothing.
            $this->runForkedCommands($dir, array_map(fn (int $n) => "again{$n}", range(1, 8)));
            $counts = array_count_values(self::readLines($log));
            foreach (self::KEYS as $key) {
                $this->assertSame(1, $counts['liabilities|'.$key] ?? 0, "{$key}: no further request inside the hour");
            }
            foreach ($ids as $key => $itemId) {
                $check = DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertCount(1, LiabilityCheckClaims::recentRequests((string) $check->recent_requests), "{$key}: still exactly one entry in recent_requests");
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
