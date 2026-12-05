<?php

namespace Tests\Feature\Console;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T049 — the every-minute `plaid:sync-items` sweep (research R2, R5; plan
 * D2, D5; MISTAKES L-3).
 *
 * Due rule (orchestrator decision, tasks.md Phase 3 Implementation log): a
 * link is due when `next_retry_at <= now`, or, when no retry is scheduled,
 * when COALESCE(last_success_at, last_attempt_at) is null or older than
 * sync_interval_hours. So a link whose first download failed at the
 * readiness deadline (last_success_at null) is retried once per interval,
 * not every minute.
 */
class SyncSweepCommandTest extends TestCase
{
    use LinksInstitutions;

    private const T0 = '2026-12-04 10:00:00';

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
    }

    /** @return list<string> the item ids of the queued sync jobs, sorted */
    private function queuedItemIds(): array
    {
        // Only downloads: since T078 a due `removing` link gets a
        // RemovePlaidItemJob (RemoveItemTest covers it), never a sync.
        $syncs = array_filter($this->queuedCommands(), fn (object $command) => $command instanceof SyncPlaidItemJob);
        $ids = array_values(array_map(fn (object $command) => $command->itemId, $syncs));
        sort($ids);

        return $ids;
    }

    private function link(User $user, ScriptedPlaidTransport $plaid, string $key): string
    {
        return $this->linkAndSync(
            $user,
            $plaid,
            [PlaidResponses::transaction('tx-'.$key, 'acc-'.$key)],
            [PlaidResponses::account('acc-'.$key)],
            $this->linkRequestBody(institutionId: 'ins_'.$key, institutionName: 'Fixture Bank '.$key,
                accounts: [['id' => 'acc-'.$key, 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']]),
            'item-'.$key,
        );
    }

    private function setState(string $itemId, array $values): void
    {
        PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->forceFill($values)->save();
    }

    #[Test]
    public function it_requests_exactly_the_due_links_through_the_dispatcher(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $ids = [];
        foreach (['stale', 'fresh', 'retry_due', 'retry_later', 'attention', 'removing', 'disconnected', 'window', 'window_over'] as $key) {
            $ids[$key] = $this->link($user, $plaid, $key);
        }

        // Another user whose keys changed after linking (the keys_changed overlay).
        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $ids['keys_changed'] = $this->link($changer, $plaid, 'keys_changed');
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        $interval = (int) config('plaid-integration.sync_interval_hours');
        $this->travelTo(Carbon::parse(self::T0)->addHours($interval)->addMinute());
        $now = Carbon::now();

        // stale: last success older than the interval, nothing scheduled → due.
        $this->setState($ids['fresh'], ['last_success_at' => $now->copy()->subMinutes(intdiv($interval * 60, 2))]);
        $this->setState($ids['retry_due'], ['status' => 'failed', 'last_success_at' => $now->copy()->subHour(), 'next_retry_at' => $now->copy()->subMinute()]);
        // A scheduled retry decides on its own: not due yet, even though the last success is old.
        $this->setState($ids['retry_later'], ['status' => 'failed', 'next_retry_at' => $now->copy()->addMinutes(5)]);
        foreach (['attention' => 'needs_attention', 'removing' => 'removing', 'disconnected' => 'disconnected'] as $key => $status) {
            $this->setState($ids[$key], ['status' => $status, 'next_retry_at' => $now->copy()->subMinute()]);
        }
        // syncing_history with nothing recorded yet: skipped inside the readiness window, due after it.
        $never = ['status' => 'syncing_history', 'last_success_at' => null, 'last_attempt_at' => null, 'next_retry_at' => null, 'update_status' => null];
        $this->setState($ids['window'], $never + ['readiness_deadline' => $now->copy()->addMinutes(5)]);
        $this->setState($ids['window_over'], $never + ['readiness_deadline' => $now->copy()->subMinute()]);

        $before = $plaid->requestCount();
        $this->sweep();

        $expected = [$ids['stale'], $ids['retry_due'], $ids['window_over']];
        sort($expected);
        $this->assertSame($expected, $this->queuedItemIds());
        $others = array_values(array_filter($this->queuedCommands(), fn (object $command) => !$command instanceof SyncPlaidItemJob));
        $this->assertCount(1, $others, 'besides downloads, only the due removal is queued');
        $this->assertInstanceOf(RemovePlaidItemJob::class, $others[0]);
        $this->assertSame($ids['removing'], $others[0]->itemId, 'the removing link gets its revoke retried, not a download');
        $this->assertSame($before, $plaid->requestCount(), 'the sweep only enqueues; it never calls Plaid itself');

        foreach (['stale', 'retry_due', 'window_over'] as $key) {
            $this->assertSame($now->toDateTimeString(),
                PlaidItemSyncState::where('plaid_item_id', $ids[$key])->sole()->sync_requested_at?->toDateTimeString(),
                "{$key} is requested through SyncDispatcher, which stamps sync_requested_at");
        }

        // A second sweep in the same minute adds nothing.
        $this->sweep();
        $this->assertSame($expected, $this->queuedItemIds());
    }

    #[Test]
    public function a_link_whose_first_download_failed_at_the_readiness_deadline_is_retried_once_per_interval(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->postItem($user, $plaid)->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();
        $state = fn () => PlaidItemSyncState::where('plaid_item_id', $item->id)->sole();
        $notReady = PlaidResponses::syncPage(nextCursor: '', updateStatus: 'NOT_READY');

        // The real path: NOT_READY until the readiness deadline passes.
        for ($runs = 0; $runs < 20 && $state()->status === 'syncing_history'; $runs++) {
            $this->runQueuedSync($plaid, [$notReady]);
            if ($state()->status === 'syncing_history') {
                $this->travelTo($state()->next_retry_at);
                $this->sweep();
            }
        }
        $this->assertSame('failed', $state()->status, 'premise: the first download failed at the readiness deadline');
        $this->assertNull($state()->last_success_at, 'premise: it never succeeded');
        $lastAttempt = $state()->last_attempt_at->copy();

        $interval = (int) config('plaid-integration.sync_interval_hours');

        $this->travel(1)->minutes();
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'not every minute');

        $this->travelTo($lastAttempt->copy()->addHours($interval)->subMinute());
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'not before the interval since the last attempt');

        $this->travelTo($lastAttempt->copy()->addHours($interval)->addMinute());
        $this->sweep();
        $this->assertSame([$item->id], $this->queuedItemIds(), 'last_success_at null: due once the interval since the last attempt has passed');

        // That attempt is NOT_READY again; the next one is an interval later.
        $this->runQueuedSync($plaid, [$notReady]);
        $this->travel(1)->minutes();
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'measured again from the new attempt');
    }

    /** @return list<Event> the scheduled events that run plaid:sync-items */
    private function sweepEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event) => str_contains((string) $event->command, 'plaid:sync-items')
        ));
    }

    #[Test]
    public function the_sweep_is_scheduled_every_minute_with_a_mutex_that_expires_in_minutes(): void
    {
        $events = $this->sweepEvents();

        $this->assertCount(1, $events, 'plaid:sync-items is on the schedule once');
        $event = $events[0];
        $this->assertSame('* * * * *', $event->expression, 'every minute (R2)');
        $this->assertTrue($event->withoutOverlapping, 'withoutOverlapping (R5)');
        $this->assertSame((int) config('plaid-integration.sweep_mutex_minutes'), $event->expiresAt,
            'the mutex expires after sweep_mutex_minutes');
        $this->assertNotSame(1440, $event->expiresAt, 'never the 24-hour default (MISTAKES L-3)');
        $this->assertLessThanOrEqual(60, $event->expiresAt);
    }

    #[Test]
    public function registering_the_schedule_does_no_io(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkAndSync($user, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], [PlaidResponses::account('acc-1')]);
        $this->travel((int) config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $before = $plaid->requestCount();

        $events = $this->sweepEvents();

        $this->assertCount(1, $events, 'premise: the sweep is registered');
        $this->assertSame(0, $queries, 'the schedule callback runs no query');
        $this->assertSame($before, $plaid->requestCount(), 'the schedule callback calls no Plaid');
        $this->assertSame([], $this->queuedJobPayloads(), 'the schedule callback queues nothing itself');
    }
}
