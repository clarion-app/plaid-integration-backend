<?php

namespace Tests\Feature\Backfill;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * The re-download survives whatever happens to it: a failing page, a worker
 * that dies, a link whose institution is not ready, an ordinary update in
 * between, and reads while it runs.
 */
class DetailBackfillInterruptionTest extends TestCase
{
    use DetailBackfillJourney;

    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->beginJourney();
        $this->itemId = $this->linkPreFeature();
    }

    /** Start the backfill with a sweep five minutes after the link's last download. */
    private function startBackfill(): void
    {
        $this->travel(5)->minutes();
        $this->sweep();
        $this->assertSame('running', $this->marker($this->itemId), 'premise: the backfill started');
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'premise: its download is queued');
    }

    /** @return array<string, string> Plaid id => 'has detail' or 'no detail' */
    private function detailByRow(): array
    {
        return array_map(fn (array $r) => $r['has_detail'] ? 'detail' : 'none', $this->storedRows());
    }

    #[Test]
    public function a_page_that_fails_leaves_the_marker_running_and_the_next_download_completes_it_once(): void
    {
        $countsBefore = $this->countPerAccount();
        $nullCursorBefore = $this->nullCursorRequests();
        $this->startBackfill();

        // Page 1 is stored; page 2 fails.
        $pages = $this->fullPages('a');
        $this->plaid->route('/transactions/sync', $pages[0], PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $state = $this->state($this->itemId);
        $this->assertSame('failed', $state->status, 'the failure is recorded the ordinary way');
        $this->assertSame('running', $this->marker($this->itemId), 'the marker stays running');
        $this->assertNull($state->cursor, 'the cursor stays null');
        $this->assertNotNull($state->next_retry_at, 'a retry is scheduled');
        $this->assertSame('detail', $this->detailByRow()['tx-a-1'], 'premise: the first page was stored');

        // The next download starts again from the beginning and completes.
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'the sweep queues the retry');
        $this->assertSame('running', $this->marker($this->itemId), 'queueing the retry does not start a second backfill');
        $this->workDownload('a');

        $this->assertSame($nullCursorBefore + 2, $this->nullCursorRequests(), 'the failed run and the retry each began at the start, nothing else did');
        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame('active', $this->state($this->itemId)->status);
        $this->assertSame($countsBefore, $this->countPerAccount(), 'no duplicates, no loss');
        $this->assertSame(1, PlaidTransaction::withTrashed()->where('plaid_transaction_id', 'tx-a-1')->count());

        // Done means done.
        $calls = $this->plaid->requestCount();
        $this->pastSpacing();
        $this->sweep();
        $this->assertSame(0, $this->queuedSyncJobs());
        $this->assertSame($calls, $this->plaid->requestCount());
    }

    #[Test]
    public function a_worker_that_dies_between_pages_is_recovered_by_the_next_download_without_a_second_reset(): void
    {
        $countsBefore = $this->countPerAccount();
        $nullCursorBefore = $this->nullCursorRequests();
        $this->startBackfill();

        // Page 1 is stored; the worker dies while page 2 is fetched, so the
        // job writes no failure and no finish stamp.
        $pages = $this->fullPages('a');
        $this->plaid->route('/transactions/sync', $pages[0], fn () => new \Error('worker killed'));
        try {
            $this->workQueueOnce();
        } catch (\Throwable) {
            // the worker process is gone
        }
        DB::table('failed_jobs')->delete();
        DB::table('jobs')->delete();
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['sync_finished_at' => null]);

        $state = $this->state($this->itemId);
        $this->assertSame('running', $this->marker($this->itemId), 'premise');
        $this->assertNull($state->cursor, 'premise: no cursor was written');
        $this->assertSame('detail', $this->detailByRow()['tx-a-1'], 'premise: page 1 was stored');

        // While the dead job's stamps are fresh, nothing starts or resets.
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame(0, $this->queuedSyncJobs(), 'a download that may still be running is not doubled');
        $this->assertNull($this->state($this->itemId)->cursor);

        // Once its stamps expire, the hourly download runs from the beginning.
        $this->travel((int) config('plaid-integration.lock_seconds') + 3600)->seconds();
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds());
        $this->workDownload('a');

        $this->assertSame($nullCursorBefore + 2, $this->nullCursorRequests(), 'the killed run and the recovery each began at the start');
        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame($countsBefore, $this->countPerAccount(), 'no duplicates, no loss');

        $calls = $this->plaid->requestCount();
        $this->pastSpacing();
        $this->sweep();
        $this->assertSame($calls, $this->plaid->requestCount(), 'completed once');
    }

    #[Test]
    public function an_ordinary_update_from_a_stored_cursor_never_marks_the_backfill_done(): void
    {
        $cursor = $this->state($this->itemId)->cursor;
        $this->assertNotNull($cursor);

        // The interval download of a link whose marker is still pending.
        $this->syncAgain($this->itemId, $this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-a-3', 'acc-a', date: '2026-12-04', name: 'Third a')],
                nextCursor: 'cursor-ordinary',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], [PlaidResponses::account('acc-a')]);

        $this->assertSame('cursor-ordinary', $this->state($this->itemId)->cursor, 'premise: the update stored its cursor');
        $this->assertSame('pending', $this->marker($this->itemId), 'a final page from a stored cursor does not complete the backfill');
        $this->assertNull($this->state($this->itemId)->detail_backfill_started_at);

        // And a paged ordinary update ending on its last page.
        $this->syncAgain($this->itemId, $this->plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-a-4', 'acc-a', date: '2026-12-04', name: 'Fourth a')], hasMore: true, nextCursor: 'cursor-o2a'),
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-a-5', 'acc-a', date: '2026-12-04', name: 'Fifth a')], nextCursor: 'cursor-o2b'),
        ], [PlaidResponses::account('acc-a')]);

        $this->assertSame('pending', $this->marker($this->itemId));
    }

    #[Test]
    public function an_institution_that_is_not_ready_during_the_backfill_does_not_fail_the_link(): void
    {
        $countsBefore = $this->countPerAccount();

        // On a real node the link-time readiness window is long over.
        $this->travel(20)->minutes();
        $this->assertTrue($this->state($this->itemId)->readiness_deadline->lessThan(Carbon::now()), 'premise: the link-time deadline has passed');
        $nullCursorBefore = $this->nullCursorRequests();
        $this->sweep();
        $this->assertSame('running', $this->marker($this->itemId), 'premise: the backfill started');

        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(nextCursor: '', updateStatus: 'NOT_READY'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $state = $this->state($this->itemId);
        $this->assertNotSame('failed', $state->status, 'the link is not failed');
        $this->assertNotSame(SyncPlaidItemJob::READINESS_FAILED_MESSAGE, $state->last_error_message, 'and is not told to link again');
        $this->assertNotNull($state->readiness_deadline, 'a fresh readiness window is open');
        $this->assertTrue($state->readiness_deadline->greaterThan(Carbon::now()), 'and it is in the future');
        $this->assertNotNull($state->next_retry_at, 'a poll is scheduled');
        $this->assertNull($state->cursor);
        $this->assertSame('running', $this->marker($this->itemId));

        // The poll: a ready answer completes the download.
        $this->travelTo($state->next_retry_at->copy()->addSecond());
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'the sweep queues the poll');
        $this->assertSame('running', $this->marker($this->itemId));
        $this->workDownload('a');

        $this->assertSame($nullCursorBefore + 2, $this->nullCursorRequests(),
            'one request from the beginning for the backfill and one for the poll; the backfill was started once');
        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame('active', $this->state($this->itemId)->status);
        $this->assertSame($countsBefore, $this->countPerAccount());
        $this->assertSame(1, PlaidTransaction::withTrashed()->where('plaid_transaction_id', 'tx-a-2')->count(), 'no duplicates');
    }

    /**
     * The stamps have whole-second precision. A download requested in the
     * same second the previous one finished does not count as syncing, so a
     * sweep can start the re-download while that download is running. The
     * running download began from the stored cursor; its last page must not
     * put a cursor back over the reset, or the marker stays running on an
     * incremental cursor and the history never gains its detail.
     */
    #[Test]
    public function a_reset_that_lands_while_an_ordinary_download_runs_is_not_overwritten_by_its_cursor(): void
    {
        $countsBefore = $this->countPerAccount();

        // An ordinary download finishes, and in the same second the owner
        // asks for another one (Refresh now).
        $this->syncAgain($this->itemId, $this->plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-ordinary-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-a')]);
        $this->actingAs($this->user, 'api')->postJson($this->api("/items/{$this->itemId}/refresh"))->assertStatus(202)->assertJsonPath('queued', true);
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'premise: the refresh is queued');

        // While that download is between its two pages, the sweep runs.
        $markerDuringRun = [];
        $this->plaid->route('/transactions/sync',
            function () use (&$markerDuringRun) {
                $this->sweep();
                $markerDuringRun[] = $this->marker($this->itemId);

                return PlaidResponses::syncPage(hasMore: true, nextCursor: 'cursor-ordinary-2a');
            },
            PlaidResponses::syncPage(nextCursor: 'cursor-ordinary-2b', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        );
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-a')], 'item-a'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(['running'], $markerDuringRun, 'premise: the sweep started the re-download during the run');

        $state = $this->state($this->itemId);
        $this->assertSame('running', $this->marker($this->itemId));
        $this->assertNull($state->cursor, 'while the re-download is running the cursor stays null');

        // The next download starts from the beginning and completes it once.
        $this->travel(61)->minutes();
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds());
        $this->workDownload('a');

        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame('detail', $this->detailByRow()['tx-a-1'], 'the history gained its detail');
        $this->assertSame($countsBefore, $this->countPerAccount(), 'no duplicates, no loss');
    }

    #[Test]
    public function reading_between_two_backfill_pages_shows_every_stored_transaction_in_its_place(): void
    {
        $before = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $this->assertCount(4, $before, 'premise');
        $this->startBackfill();

        $pages = $this->fullPages('a');
        $during = [];
        $this->plaid->route('/transactions/sync', $pages[0], function () use (&$during, $pages) {
            $during[] = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');

            return $pages[1];
        });
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-a')], 'item-a'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertCount(1, $during, 'premise: the read ran between page 1 and page 2');
        $this->assertSame(array_column($before, 'id'), array_column($during[0], 'id'), 'every stored transaction is there, in the same order');
        $this->assertSame(array_column($before, 'date'), array_column($during[0], 'date'), 'with the same dates');
        $this->assertSame('done', $this->marker($this->itemId));
    }
}
