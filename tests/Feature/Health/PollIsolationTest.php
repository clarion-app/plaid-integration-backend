<?php

namespace Tests\Feature\Health;

use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * The health poll cannot hurt downloads: a failing or slow Plaid answer never
 * delays or fails the sweep's downloads, a link is retried at most once per
 * cadence however long the failure lasts, the command pushes nothing onto the
 * queue, and one run never makes more calls than its cap.
 */
class PollIsolationTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    private function timeout(): \Throwable
    {
        return new ConnectException('cURL error 28: Operation timed out', new Request('POST', 'https://sandbox.plaid.com/item/get'));
    }

    #[Test]
    public function with_every_health_call_timing_out_the_sweep_still_queues_the_due_download_and_it_succeeds(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $id = $this->linkPollable($owner, $plaid, 'slow');
        $this->scriptHealth($plaid, fn () => $this->timeout(), fn () => $this->timeout());

        $interval = (int) config('plaid-integration.sync_interval_hours');
        $this->travelTo(Carbon::parse(self::T0)->addHours($interval)->addMinute());
        $requestedBefore = PlaidItemSyncState::where('plaid_item_id', $id)->sole()->sync_requested_at;

        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, $this->itemCallCount('slow'), 'premise: the check ran and timed out');
        $this->assertEquals($requestedBefore, PlaidItemSyncState::where('plaid_item_id', $id)->sole()->sync_requested_at, 'the health command never requests a download');

        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-slow-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-slow', mask: $this->maskFor('slow'))]);

        $state = PlaidItemSyncState::where('plaid_item_id', $id)->sole();
        $this->assertSame('active', $state->status);
        $this->assertSame('cursor-slow-2', $state->cursor, 'the download ran to the end');
        $this->assertTrue($state->last_success_at->equalTo(Carbon::now()), 'and succeeded');
        $this->assertSame('network', $this->pollRow($id)->last_error_code, 'the poll recorded the failure');
    }

    #[Test]
    public function under_continuous_failure_each_link_is_called_once_per_twelve_hours(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $ids = ['one' => $this->linkPollable($owner, $plaid, 'one'), 'two' => $this->linkPollable($owner, $plaid, 'two')];
        $this->scriptHealth($plaid, fn () => $this->timeout(), fn () => $this->timeout());

        $this->runHealthEveryFiveMinutes(48 * 60);

        foreach (['one', 'two'] as $key) {
            $times = $this->callTimes('/item/get', $key);
            $this->assertCount(4, $times, "{$key}: calls at +0, +12 h, +24 h and +36 h and no others in 48 h");
            for ($i = 1; $i < count($times); $i++) {
                $this->assertGreaterThanOrEqual(12 * 3600, $times[$i - 1]->diffInSeconds($times[$i]));
            }
            $this->assertSame(4, (int) $this->pollRow($ids[$key])->consecutive_failures, "{$key}: four failures in a row are counted");
        }
    }

    #[Test]
    public function the_command_pushes_nothing_onto_the_queue(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkPollable($owner, $plaid, 'quiet');
        $this->linkPollable($owner, $plaid, 'quieter');
        $this->scriptHealth($plaid);

        Queue::fake();
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(2, $this->itemCallCount('quiet') + $this->itemCallCount('quieter'), 'premise: both links were checked');
        Queue::assertNothingPushed();
    }

    #[Test]
    public function one_run_makes_at_most_ten_calls_nine_for_links_oldest_due_first_and_one_for_an_institution(): void
    {
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);

        // 25 links to one institution, made a minute apart.
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $this->travelTo(Carbon::parse(self::T0)->addMinutes($i));
            $ids[$i] = $this->linkPollable($owner, $plaid, sprintf('k%02d', $i), 'ins_x');
        }
        $this->travelTo(Carbon::parse(self::T0)->addHours(2));
        // Links 15..24 were checked before: their rows are due, 24 the longest ago.
        for ($i = 15; $i < 25; $i++) {
            PlaidItemHealthPoll::create([
                'plaid_item_id' => $ids[$i],
                'user_id'       => $owner->id,
                'next_check_at' => Carbon::now()->subMinutes($i),
            ]);
        }
        $this->assertSame(10, config('plaid-integration.health_calls_per_run'), 'premise: the default cap');

        $this->assertSame(0, $this->runHealthCheck());

        $called = fn () => array_map(fn (array $c) => $c['key'], array_filter($this->healthCallLog, fn (array $c) => $c['path'] === '/item/get'));
        $first = array_map(fn (string $t) => (int) substr($t, -2), $called());
        $this->assertSame(range(0, 8), array_values($first), 'links with no poll row come first, oldest created first');
        $this->assertSame(1, $this->institutionCallCount('ins_x'), 'the reserved tenth call went to the institution');
        $this->assertCount(10, $this->healthCallLog);
        $this->assertSame('/institutions/get_by_id', end($this->healthCallLog)['path'], 'institution checks run after the item checks');

        // Five minutes later: the rest of the links without a row, then the oldest due rows.
        $this->healthCallLog = [];
        $this->travelTo(Carbon::now()->addMinutes(5));
        $this->assertSame(0, $this->runHealthCheck());
        $second = array_map(fn (string $t) => (int) substr($t, -2), $called());
        $this->assertSame([9, 10, 11, 12, 13, 14, 24, 23, 22], array_values($second), 'then the oldest next_check_at');
        $this->assertSame(0, $this->institutionCallCount('ins_x'), 'the institution is not due again, so no tenth call');
        $this->assertCount(9, $this->healthCallLog);
    }

    #[Test]
    public function a_run_that_has_used_its_time_budget_starts_no_further_call(): void
    {
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        foreach (['a', 'b', 'c'] as $i => $key) {
            $this->travelTo(Carbon::parse(self::T0)->addMinutes($i));
            $this->linkPollable($owner, $plaid, $key);
        }
        $this->travelTo(Carbon::parse(self::T0)->addHour());
        $this->scriptHealth($plaid, function (array $body) {
            // Plaid is slow: this one answer takes longer than the whole run's budget.
            $this->travelTo(Carbon::now()->addSeconds((int) config('plaid-integration.health_run_seconds') + 1));

            return $this->healthyItemAnswer($body);
        });

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertCount(1, $this->healthCallLog, 'one call, and nothing is started after the budget is spent');
    }
}
