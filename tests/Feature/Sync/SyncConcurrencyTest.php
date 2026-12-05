<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T047 — overlapping scheduled and manual downloads never race (research R5,
 * plan D5, D11; FR-012, FR-027). Refresh goes through the real endpoint and
 * SyncDispatcher; jobs run on a real queue worker.
 */
class SyncConcurrencyTest extends TestCase
{
    use LinksInstitutions;

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-04 10:00:00');
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], $this->accounts());
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing queued after the first download');
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1')];
    }

    private function refresh(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'));
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
    }

    private function jobCount(): int
    {
        return DB::table('jobs')->count();
    }

    #[Test]
    public function dispatching_the_job_twice_for_one_item_queues_one_job(): void
    {
        SyncPlaidItemJob::dispatch($this->itemId);
        SyncPlaidItemJob::dispatch($this->itemId);

        $this->assertSame(1, $this->jobCount(), 'ShouldBeUnique by item id (R5)');
    }

    #[Test]
    public function a_job_that_cannot_take_the_sync_lock_returns_without_calling_plaid(): void
    {
        $held = Cache::lock('plaid-sync:'.$this->itemId, (int) config('plaid-integration.lock_seconds'));
        $this->assertTrue($held->get(), 'premise: another owner holds the lock');

        $this->requestSync($this->itemId);
        $before = $this->plaid->requestCount();
        $cursor = $this->state()->cursor;
        $this->workQueueOnce();

        $this->assertNoFailedJobs();
        $this->assertSame($before, $this->plaid->requestCount(), 'no Plaid call while the lock is held elsewhere');
        $this->assertSame($cursor, $this->state()->cursor);
        $this->assertSame(0, $this->jobCount(), 'the job does not re-queue itself');

        $held->release();
    }

    #[Test]
    public function refresh_queues_once_and_reports_already_syncing_until_the_run_finishes(): void
    {
        $lockSeconds = (int) config('plaid-integration.lock_seconds');
        $this->travel(1)->minutes();

        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->assertSame(1, $this->jobCount());
        $this->assertNotNull($this->state()->sync_requested_at, 'refresh goes through SyncDispatcher, which stamps the request');

        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => false, 'reason' => 'already_syncing']);
        $this->assertSame(1, $this->jobCount(), 'a second refresh before the job runs queues nothing');

        // While the job runs: a refresh during page 1 (just started), and one
        // during page 2 after more than lock_seconds since the request but
        // with a fresh heartbeat.
        $during = [];
        $this->plaid->route('/transactions/sync',
            function () use (&$during, $lockSeconds) {
                $during['started'] = $this->refresh();
                $this->travel($lockSeconds + 60)->seconds();

                return PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-2', 'acc-1')], hasMore: true, nextCursor: 'cursor-a');
            },
            function () use (&$during) {
                $during['heartbeat'] = $this->refresh();

                return PlaidResponses::syncPage(nextCursor: 'cursor-b');
            },
        );
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertCount(2, $during, 'premise: both refreshes ran inside the job');
        $during['started']->assertStatus(202)->assertExactJson(['queued' => false, 'reason' => 'already_syncing']);
        $during['heartbeat']->assertStatus(202)->assertExactJson(['queued' => false, 'reason' => 'already_syncing']);
        $this->assertSame(0, $this->jobCount(), 'nothing was queued while the job ran');

        // After sync_finished_at a new refresh is accepted.
        $this->travel(1)->minutes();
        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->assertSame(1, $this->jobCount());

        // That job is lost (a crashed worker): no start, no finish. Once the
        // request is older than lock_seconds, refresh is accepted again.
        DB::table('jobs')->delete();
        $this->travel($lockSeconds - 60)->seconds();
        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => false, 'reason' => 'already_syncing']);
        $this->travel(61)->seconds();
        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->assertSame(1, $this->jobCount(), 'the stale request no longer blocks a new one');
    }

    #[Test]
    public function the_sweep_and_a_refresh_in_the_same_second_produce_one_job(): void
    {
        $interval = (int) config('plaid-integration.sync_interval_hours') * 60 + 1;

        // Sweep first, then refresh.
        $this->travel($interval)->minutes();
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->assertSame(1, $this->jobCount(), 'premise: the link is due');
        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => false, 'reason' => 'already_syncing']);
        $this->assertSame(1, $this->jobCount());

        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-2')], $this->accounts());

        // Refresh first, then the sweep.
        $this->travel($interval)->minutes();
        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->assertSame(1, $this->jobCount(), 'the sweep sees the refresh\'s request through the same dispatcher');
    }

    public static function unsyncableStatuses(): array
    {
        return [
            'needs_attention' => ['needs_attention'],
            'removing'        => ['removing'],
            'disconnected'    => ['disconnected'],
        ];
    }

    #[DataProvider('unsyncableStatuses')]
    #[Test]
    public function refresh_on_a_link_that_cannot_sync_is_409(string $status): void
    {
        $this->state()->forceFill(['status' => $status])->save();
        $requested = $this->state()->sync_requested_at?->toDateTimeString();
        $this->travel(1)->minutes();

        $this->refresh()->assertStatus(409);

        $this->assertSame(0, $this->jobCount());
        $this->assertSame($requested, $this->state()->sync_requested_at?->toDateTimeString(), 'nothing was requested');
    }

    #[Test]
    public function refresh_under_the_keys_changed_overlay_is_409(): void
    {
        $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::SENTINEL_CLIENT_ID.'-OTHER',
            'secret'       => '',
            'redirect_uri' => null,
        ])->assertOk();
        $this->travel(1)->minutes();

        $this->refresh()->assertStatus(409);
        $this->assertSame(0, $this->jobCount());
    }

    #[Test]
    public function refresh_on_a_failed_link_is_accepted(): void
    {
        $this->state()->forceFill(['status' => 'failed'])->save();
        $this->travel(1)->minutes();

        $this->refresh()->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->assertSame(1, $this->jobCount());
    }

    #[Test]
    public function another_user_refreshing_my_link_gets_404_and_nothing_is_queued(): void
    {
        $other = $this->makeUser();
        $this->sentinelCredentials($other);

        $this->refresh($other)->assertStatus(404);
        $this->assertSame(0, $this->jobCount());
        $this->assertSame(1, PlaidTransaction::count());
    }

    #[Test]
    public function refresh_needs_authentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(401);
    }
}
