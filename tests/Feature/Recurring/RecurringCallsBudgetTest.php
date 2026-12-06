<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Spec 143 T047 (G4, G24, FR-012, SC-005, QS §1): the cost ceiling over a
 * simulated day with every automatic path running for two links: the sweep
 * every minute, the health command and `plaid:check-recurring` every five
 * minutes, the logo tender every minute, hourly downloads that each bring a
 * changed transaction, Refresh every ten minutes, one spec 142 bank fetch
 * with its follow-ups, and the screen polling GET /recurring every minute.
 *
 * Everything is counted at the scripted Plaid transport, with the time each
 * request was made. The same day is first run for two other links without the
 * command (the baseline), so "downloads untouched" is a comparison, not a
 * number written into the test. The INVALID_PRODUCT part is added in T071.
 */
class RecurringCallsBudgetTest extends TestCase
{
    use ChecksRecurring;

    private const DAY_MINUTES = 1440;

    private User $user;
    private ScriptedPlaidTransport $plaid;

    /** @var array<string, string> access token => link key */
    private array $keysByToken = [];

    /** @var array<string, array<string, list<Carbon>>> path => key => the times Plaid was asked */
    private array $calls = [];

    /** @var list<int> streams requests made by each run of the command */
    private array $perRun = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-05 09:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptDay();
    }

    private function keyOf(RequestInterface $request): string
    {
        $body = json_decode((string) $request->getBody(), true) ?? [];

        return $this->keysByToken[$body['access_token'] ?? ''] ?? 'unknown';
    }

    private function log(string $path, string $key): void
    {
        $this->calls[$path][$key][] = Carbon::now();
    }

    /** Every download brings one new transaction (so it changes a row); streams succeed. */
    private function scriptDay(): void
    {
        $this->scriptHealth($this->plaid);
        $this->plaid->routeAlways('/transactions/sync', function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->log('/transactions/sync', $key);
            $n = count($this->calls['/transactions/sync'][$key]);

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction("txn-{$key}-{$n}", 'acc-'.$key, amount: 5, date: '2026-12-01', name: 'DAY '.$n)],
                nextCursor: "cursor-{$key}-{$n}",
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->log('/accounts/get', $key);

            return PlaidResponses::accountsGet([PlaidResponses::account('acc-'.$key, mask: $this->maskFor($key))]);
        });
        $this->plaid->routeAlways('/transactions/refresh', fn () => PlaidResponses::transactionsRefresh());
        $this->plaid->routeAlways(self::STREAMS_PATH, function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->log(self::STREAMS_PATH, $key);

            return PlaidResponses::recurringGet([], [PlaidResponses::stream([
                'stream_id' => 'STREAM-'.$key, 'account_id' => 'acc-'.$key, 'description' => 'DAY BILL', 'transaction_ids' => ['tx-'.$key],
            ])]);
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

    /**
     * One simulated day for two links of their own (keys $a and $b), with or
     * without `plaid:check-recurring` on its five-minute schedule.
     *
     * @return array{0: string, 1: string} the two link ids
     */
    private function simulateDay(string $a, string $b, bool $withCommand): array
    {
        // Whatever the previous day left queued runs first, so the worker that makes these links takes their own first download.
        $this->workDueJobs();
        $ids = [$this->linkPollable($this->user, $this->plaid, $a, 'ins_'.$a), $this->linkPollable($this->user, $this->plaid, $b, 'ins_'.$b)];
        foreach ([$a, $b] as $key) {
            $this->keysByToken[$this->accessTokenFor($key)] = $key;
        }
        $start = Carbon::now();
        // The link-making calls are over; only the day is measured.
        $this->calls = [];

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));

            if ($minute === 1) {
                // One spec 142 bank fetch for the first link, with its follow-up checks.
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$ids[0].'/bank-fetch'))->assertStatus(202);
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runHealthCheck());
                if ($withCommand) {
                    $before = count($this->calls[self::STREAMS_PATH][$a] ?? []) + count($this->calls[self::STREAMS_PATH][$b] ?? []);
                    $this->runRecurringCheck();
                    $this->perRun[] = count($this->calls[self::STREAMS_PATH][$a] ?? []) + count($this->calls[self::STREAMS_PATH][$b] ?? []) - $before;
                }
            }
            $this->assertSame(0, Artisan::call('plaid:tend-logos'));
            $this->workDueJobs();

            if ($minute % 10 === 0) {
                foreach ($ids as $id) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202, "refresh at minute {$minute}");
                }
            }
            $this->actingAs($this->user, 'api')->getJson($this->api('/recurring'))->assertOk();
        }
        $this->assertNoFailedJobs();

        return $ids;
    }

    /** @return list<Carbon> */
    private function times(string $path, string $key): array
    {
        return $this->calls[$path][$key] ?? [];
    }

    #[Test]
    public function over_a_simulated_day_each_link_is_asked_at_most_24_times_never_twice_within_an_hour_and_downloads_are_untouched(): void
    {
        // The baseline day: two links, the same day, the command never runs.
        $this->simulateDay('a', 'b', withCommand: false);
        $baseline = [
            'sync'     => [count($this->times('/transactions/sync', 'a')), count($this->times('/transactions/sync', 'b'))],
            'accounts' => [count($this->times('/accounts/get', 'a')), count($this->times('/accounts/get', 'b'))],
        ];
        $this->assertGreaterThanOrEqual(20, $baseline['sync'][0], 'premise: the baseline day downloaded hourly or more');
        $this->assertSame([], $this->times(self::STREAMS_PATH, 'a'), 'premise: no streams request without the command');

        // The day under test: two other links, the command every five minutes.
        $this->perRun = [];
        $this->simulateDay('c', 'd', withCommand: true);

        $this->assertSame([], $this->plaid->unscriptedCalls());

        foreach (['c', 'd'] as $key) {
            $times = $this->times(self::STREAMS_PATH, $key);
            $this->assertGreaterThanOrEqual(18, count($times), "link {$key}: every hour's change was asked for once the hour passed");
            $this->assertLessThanOrEqual(24, count($times), "link {$key}: at most 24 in the day");
            for ($i = 1; $i < count($times); $i++) {
                $gap = $times[$i]->getTimestamp() - $times[$i - 1]->getTimestamp();
                $this->assertGreaterThan(3600, $gap, "link {$key}: requests {$i} and ".($i + 1).' are more than 3600 s apart');
            }
            // Any 24-hour window.
            foreach ($times as $i => $from) {
                $inWindow = count(array_filter($times, fn (Carbon $at) => $at->getTimestamp() >= $from->getTimestamp() && $at->getTimestamp() < $from->getTimestamp() + 86400));
                $this->assertLessThanOrEqual(24, $inWindow, "link {$key}: a 24-hour window from request ".($i + 1));
            }
        }

        $this->assertNotSame([], $this->perRun);
        $this->assertLessThanOrEqual(10, max($this->perRun), 'no run asks for more than recurring_calls_per_run links');

        // Downloads and account reads are exactly what they are without the command.
        $this->assertSame($baseline['sync'], [count($this->times('/transactions/sync', 'c')), count($this->times('/transactions/sync', 'd'))], '/transactions/sync counts equal the baseline day');
        $this->assertSame($baseline['accounts'], [count($this->times('/accounts/get', 'c')), count($this->times('/accounts/get', 'd'))], '/accounts/get counts equal the baseline day');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Recurring%')->count(), 'the command queued nothing of its own');
    }
}
