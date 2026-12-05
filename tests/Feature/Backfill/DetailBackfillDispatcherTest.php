<?php

namespace Tests\Feature\Backfill;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\TestCase;

/**
 * SyncDispatcher::requestDetailBackfill: the one place that resets a link's
 * cursor. Each answer of its outcome table, in the order the table checks
 * them, on a link made through POST /items and its first download.
 */
class DetailBackfillDispatcherTest extends TestCase
{
    use DetailBackfillJourney;

    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->beginJourney();
        $this->itemId = $this->linkPreFeature();
        $this->assertSame('pending', $this->marker($this->itemId), 'premise: the link predates the detail');
        $this->assertNotNull($this->state($this->itemId)->cursor, 'premise: its first download stored a cursor');
    }

    private function dispatcher(): SyncDispatcher
    {
        return $this->app->make(SyncDispatcher::class);
    }

    private function untouched(string $outcome, string $expected): void
    {
        $before = $this->state($this->itemId)->getAttributes();

        $this->assertSame($expected, $this->dispatcher()->requestDetailBackfill($this->itemId));

        $this->assertSame($before, $this->state($this->itemId)->getAttributes(), "{$outcome} writes nothing");
        $this->assertSame(0, $this->queuedSyncJobs(), "{$outcome} queues nothing");
    }

    #[Test]
    public function a_link_with_no_sync_state_answers_missing(): void
    {
        $this->assertSame(SyncDispatcher::MISSING, $this->dispatcher()->requestDetailBackfill((string) Str::uuid()));
        $this->assertSame(0, $this->queuedSyncJobs());
    }

    /** @return array<string, array{string}> */
    public static function unsyncableStatuses(): array
    {
        return [
            'needs_attention' => [PlaidItemSyncState::STATUS_NEEDS_ATTENTION],
            'removing'        => [PlaidItemSyncState::STATUS_REMOVING],
            'disconnected'    => [PlaidItemSyncState::STATUS_DISCONNECTED],
        ];
    }

    #[Test]
    #[DataProvider('unsyncableStatuses')]
    public function a_link_in_a_state_no_download_may_run_in_answers_not_syncable(string $status): void
    {
        $this->state($this->itemId)->forceFill(['status' => $status])->save();

        $this->untouched($status, SyncDispatcher::NOT_SYNCABLE);
        $this->assertSame('pending', $this->marker($this->itemId));
    }

    #[Test]
    public function not_syncable_wins_over_already_syncing_and_not_pending(): void
    {
        $this->state($this->itemId)->forceFill([
            'status'            => PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
            'detail_backfill'   => 'done',
            'sync_requested_at' => Carbon::now(),
        ])->save();

        $this->assertSame(SyncDispatcher::NOT_SYNCABLE, $this->dispatcher()->requestDetailBackfill($this->itemId));
    }

    #[Test]
    public function a_download_that_is_queued_answers_already_syncing_and_leaves_the_cursor_alone(): void
    {
        $cursor = $this->state($this->itemId)->cursor;
        $this->requestSync($this->itemId);
        $this->assertSame(1, $this->queuedSyncJobs(), 'premise: a download is queued');
        $before = $this->state($this->itemId)->getAttributes();

        $this->assertSame(SyncDispatcher::ALREADY_SYNCING, $this->dispatcher()->requestDetailBackfill($this->itemId));

        $this->assertSame($before, $this->state($this->itemId)->getAttributes());
        $this->assertSame($cursor, $this->state($this->itemId)->cursor, 'a queued download keeps its cursor');
        $this->assertSame(1, $this->queuedSyncJobs(), 'no second download is queued');
        $this->assertSame('pending', $this->marker($this->itemId));
    }

    #[Test]
    public function a_download_that_is_running_answers_already_syncing(): void
    {
        $cursor = $this->state($this->itemId)->cursor;
        $now = Carbon::now();
        $this->state($this->itemId)->forceFill([
            'sync_requested_at' => $now->copy()->subSeconds(30),
            'sync_started_at'   => $now->copy()->subSeconds(20),
            'sync_heartbeat_at' => $now->copy()->subSeconds(5),
            'sync_finished_at'  => null,
        ])->save();

        $this->assertSame(SyncDispatcher::ALREADY_SYNCING, $this->dispatcher()->requestDetailBackfill($this->itemId));
        $this->assertSame($cursor, $this->state($this->itemId)->cursor, 'a running download keeps its cursor');
        $this->assertSame('pending', $this->marker($this->itemId));
    }

    #[Test]
    public function already_syncing_is_checked_before_the_marker(): void
    {
        $this->state($this->itemId)->forceFill(['detail_backfill' => 'done'])->save();
        $this->requestSync($this->itemId);

        $this->assertSame(SyncDispatcher::ALREADY_SYNCING, $this->dispatcher()->requestDetailBackfill($this->itemId));
    }

    #[Test]
    public function a_download_that_died_long_ago_no_longer_counts_as_syncing(): void
    {
        $this->requestSync($this->itemId);
        DB::table('jobs')->delete();
        $this->travel((int) config('plaid-integration.lock_seconds') + 60)->seconds();

        $this->assertSame(SyncDispatcher::QUEUED, $this->dispatcher()->requestDetailBackfill($this->itemId));
    }

    /** @return array<string, array{string}> */
    public static function markersThatAreNotPending(): array
    {
        return ['running' => ['running'], 'done' => ['done']];
    }

    #[Test]
    #[DataProvider('markersThatAreNotPending')]
    public function a_marker_that_is_not_pending_answers_not_pending_and_changes_nothing(string $marker): void
    {
        $this->state($this->itemId)->forceFill(['detail_backfill' => $marker])->save();

        $this->untouched($marker, SyncDispatcher::NOT_PENDING);
    }

    #[Test]
    public function a_pending_link_is_reset_marked_running_and_queued_once(): void
    {
        $before = $this->state($this->itemId);
        $this->assertNotNull($before->cursor, 'premise');
        $this->assertNotNull($before->readiness_deadline, 'premise: the link-time readiness deadline is still stored');
        $this->travel(7)->minutes();
        $now = Carbon::now();

        $this->assertSame(SyncDispatcher::QUEUED, $this->dispatcher()->requestDetailBackfill($this->itemId));

        $after = $this->state($this->itemId);
        $this->assertNull($after->cursor, 'the cursor is reset');
        $this->assertNull($after->readiness_deadline, 'the old readiness deadline is cleared');
        $this->assertSame('running', $after->detail_backfill);
        $this->assertSame($now->toDateTimeString(), $after->detail_backfill_started_at?->toDateTimeString());
        $this->assertSame($now->toDateTimeString(), $after->sync_requested_at?->toDateTimeString());

        $commands = $this->queuedCommands();
        $this->assertCount(1, $commands, 'exactly one job is queued');
        $this->assertInstanceOf(SyncPlaidItemJob::class, $commands[0]);
        $this->assertSame($this->itemId, $commands[0]->itemId);
    }

    #[Test]
    public function the_job_is_queued_only_after_the_surrounding_transaction_commits(): void
    {
        $outcome = null;
        DB::transaction(function () use (&$outcome) {
            $outcome = $this->dispatcher()->requestDetailBackfill($this->itemId);
            $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued before the commit');
        });

        $this->assertSame(SyncDispatcher::QUEUED, $outcome);
        $this->assertSame(1, $this->queuedSyncJobs(), 'the job is queued once the commit is done');
    }

    #[Test]
    public function a_second_request_after_a_start_answers_already_syncing_and_never_resets_again(): void
    {
        // The clock is frozen at the first download's finish; a request in that
        // same second is not "after" it (SyncStamps: requested > finished).
        $this->travel(1)->minutes();
        $this->assertSame(SyncDispatcher::QUEUED, $this->dispatcher()->requestDetailBackfill($this->itemId));

        $this->assertSame(SyncDispatcher::ALREADY_SYNCING, $this->dispatcher()->requestDetailBackfill($this->itemId));
        $this->assertSame(1, $this->queuedSyncJobs());
    }

    #[Test]
    public function a_sweep_while_a_download_is_queued_leaves_the_cursor_untouched(): void
    {
        $cursor = $this->state($this->itemId)->cursor;
        $this->requestSync($this->itemId);
        $this->assertSame(1, $this->queuedSyncJobs(), 'premise: a download is queued');

        $this->sweep();

        $this->assertSame($cursor, $this->state($this->itemId)->cursor, 'the sweep does not reset the cursor under a queued download');
        $this->assertSame('pending', $this->marker($this->itemId));
        $this->assertSame(1, $this->queuedSyncJobs(), 'and queues nothing more');
    }

    #[Test]
    public function a_sweep_starts_the_backfill_through_the_dispatcher(): void
    {
        $this->travel(5)->minutes();

        $this->sweep();

        $this->assertNull($this->state($this->itemId)->cursor, 'premise: the sweep reset the cursor');
        $this->assertSame('running', $this->marker($this->itemId));
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'one download for the link');
    }
}
