<?php

namespace Tests\Feature\Health;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * How much Plaid is asked, over three days of real use: the health command
 * every five minutes, the download sweep, the queue worked, the user pressing
 * Refresh and the screen polling the list. Plaid calls are counted per link
 * from the bodies the real client sent, with the time each was made.
 *
 * Time advances in five-minute steps, the cadence of the health command.
 * Each step runs the health command, the sweep and the queue; every second
 * step presses Refresh on each link, and every step reads the list.
 */
class HealthBudgetTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 00:00:00';
    private const HOURS = 72;
    private const MAX_SECONDS = 30;

    /** @var array<string, array{account: string, mask: string}> access token => its account */
    private array $accountsByToken = [];

    private function scriptDownloads($plaid, array $keys): void
    {
        foreach ($keys as $key) {
            $this->accountsByToken[$this->accessTokenFor($key)] = ['account' => 'acc-'.$key, 'mask' => $this->maskFor($key)];
        }
        $page = 0;
        $plaid->routeAlways('/transactions/sync', function () use (&$page) {
            return PlaidResponses::syncPage(nextCursor: 'cursor-sim-'.(++$page), updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
        });
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $account = $this->accountsByToken[$body['access_token'] ?? ''] ?? ['account' => 'acc-x', 'mask' => '0000'];

            return PlaidResponses::accountsGet([PlaidResponses::account($account['account'], mask: $account['mask'])]);
        });
    }

    private function workDueJobs(): void
    {
        for ($guard = 0; $guard < 10; $guard++) {
            $due = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', Carbon::now()->getTimestamp())->count();
            if ($due === 0) {
                return;
            }
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]);
        }
    }

    #[Test]
    public function over_72_hours_no_link_costs_more_than_four_health_calls_in_any_24_hours_and_a_shared_institution_one_a_day(): void
    {
        $started = microtime(true);
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);

        $links = ['a' => 'ins_shared', 'b' => 'ins_shared', 'c' => 'ins_solo'];
        $ids = [];
        foreach ($links as $key => $institution) {
            $ids[$key] = $this->linkPollable($owner, $plaid, $key, $institution);
        }
        $this->scriptDownloads($plaid, array_keys($links));
        $this->healthCallLog = [];

        $start = Carbon::now();
        $minutes = self::HOURS * 60;
        for ($elapsed = 0, $step = 0; $elapsed < $minutes; $elapsed += 5, $step++) {
            $this->travelTo($start->copy()->addMinutes($elapsed));
            $this->assertSame(0, $this->runHealthCheck());
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->workDueJobs();

            if ($step % 2 === 0) {
                foreach ($ids as $id) {
                    $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202);
                }
            }
            $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk();
        }
        $this->assertNoFailedJobs();
        $this->assertSame([], $plaid->unscriptedCalls());

        $this->assertNotSame([], $this->healthCallLog, 'premise: the health command made calls');
        foreach ($links as $key => $institution) {
            $times = array_merge($this->callTimes('/item/get', $key), $this->callTimes('/institutions/get_by_id', $institution));
            usort($times, fn (Carbon $x, Carbon $y) => $x <=> $y);
            foreach ($times as $i => $from) {
                $window = array_filter($times, fn (Carbon $t) => $t >= $from && $t < $from->copy()->addDay());
                $this->assertLessThanOrEqual(4, count($window), "link {$key}: at most 4 health calls in the 24 h from ".$from->toDateTimeString());
            }
            $this->assertGreaterThanOrEqual(6, $this->itemCallCount($key), "link {$key} is still checked (twice a day)");
        }

        $shared = $this->callTimes('/institutions/get_by_id', 'ins_shared');
        $this->assertCount(3, $shared, 'the shared institution is called once a day for three days, not once per link');
        for ($i = 1; $i < count($shared); $i++) {
            $this->assertGreaterThanOrEqual(24 * 3600, $shared[$i - 1]->diffInSeconds($shared[$i]));
        }

        $elapsedSeconds = microtime(true) - $started;
        $this->assertLessThan(self::MAX_SECONDS, $elapsedSeconds, sprintf('the simulation took %.1f s', $elapsedSeconds));
    }

    #[Test]
    public function expiring_links_repaired_every_hour_still_cost_at_most_four_health_calls_in_any_24_hours_and_one_recheck_a_day(): void
    {
        $started = microtime(true);
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        // Every answer puts the expiry three days ahead of the moment it is asked.
        $this->scriptHealth($plaid, function (array $body) {
            return PlaidResponses::itemGet(
                Carbon::now()->addDays(3)->toIso8601ZuluString(),
                Carbon::now()->subHour()->toIso8601ZuluString(),
                null,
                $this->healthInstitutions[$body['access_token'] ?? ''] ?? 'ins_fixture_1',
            );
        });
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());

        $links = ['a' => 'ins_shared', 'b' => 'ins_shared', 'c' => 'ins_solo'];
        $ids = [];
        foreach ($links as $key => $institution) {
            $ids[$key] = $this->linkPollable($owner, $plaid, $key, $institution);
        }
        $this->scriptDownloads($plaid, array_keys($links));
        $this->healthCallLog = [];

        $start = Carbon::now();
        $this->assertSame(0, $this->runHealthCheck(), 'the first check stores each link\'s expiry');
        foreach ($ids as $id) {
            $this->assertTrue($this->itemRow($id)->consent_expires_at->lessThanOrEqualTo(Carbon::now()->addDays(7)), 'premise: expiring');
        }

        $repairs = [];
        $minutes = self::HOURS * 60;
        for ($elapsed = 5, $step = 1; $elapsed < $minutes; $elapsed += 5, $step++) {
            $this->travelTo($start->copy()->addMinutes($elapsed));
            if ($step % 12 === 0) {
                foreach ($ids as $key => $id) {
                    $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair'])->assertOk();
                    $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
                    $repairs[$key][] = Carbon::now();
                }
            }
            $this->assertSame(0, $this->runHealthCheck());
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->workDueJobs();
        }
        $this->assertNoFailedJobs();

        foreach ($links as $key => $institution) {
            $this->assertNotSame([], $repairs[$key], 'premise: the link was repaired');
            $times = array_merge($this->callTimes('/item/get', $key), $this->callTimes('/institutions/get_by_id', $institution));
            usort($times, fn (Carbon $x, Carbon $y) => $x <=> $y);
            foreach ($times as $from) {
                $window = array_filter($times, fn (Carbon $t) => $t >= $from && $t < $from->copy()->addDay());
                $this->assertLessThanOrEqual(4, count($window), "link {$key}: at most 4 health calls in the 24 h from ".$from->toDateTimeString());
            }

            // A call within ten minutes after a repair is that repair's recheck,
            // unless the link's previous call was already a full check interval
            // earlier: then the scheduled check was due anyway and that call is it.
            $calls = $this->callTimes('/item/get', $key);
            $rechecks = [];
            foreach ($calls as $i => $t) {
                $afterRepair = count(array_filter($repairs[$key], fn (Carbon $r) => $t > $r && $t <= $r->copy()->addMinutes(10))) > 0;
                $scheduledDue = $i > 0 && $calls[$i - 1]->copy()->addHours((int) config('plaid-integration.health_check_hours'))->lessThanOrEqualTo($t);
                if ($afterRepair && !$scheduledDue) {
                    $rechecks[] = $t;
                }
            }
            $this->assertNotSame([], $rechecks, "link {$key}: a repair does schedule a recheck");
            foreach ($rechecks as $from) {
                $this->assertLessThanOrEqual(1, count(array_filter($rechecks, fn (Carbon $t) => $t >= $from && $t < $from->copy()->addDay())), "link {$key}: one recheck per 24 h");
            }
        }

        $elapsedSeconds = microtime(true) - $started;
        $this->assertLessThan(self::MAX_SECONDS, $elapsedSeconds, sprintf('the simulation took %.1f s', $elapsedSeconds));
    }
}
