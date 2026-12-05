<?php

namespace Tests\Feature\Backfill;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Which links the sweep may start a re-download for: only an active link
 * that is neither waiting for the owner, being removed, kept after removal,
 * deleted, under changed keys nor waiting for a retry. A link that is not
 * eligible keeps its marker, and gets its single re-download once it is.
 */
class DetailBackfillEligibilityTest extends TestCase
{
    use DetailBackfillJourney;

    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->beginJourney();
        $this->itemId = $this->linkPreFeature();
    }

    /** Sweep twice, past the spacing each time, and prove the link was left alone. */
    private function assertSweepsLeaveItAlone(string $why): void
    {
        $cursor = $this->state($this->itemId)->cursor;
        $calls = $this->plaid->requestCount();

        foreach ([1, 2] as $round) {
            $this->pastSpacing();
            $this->sweep();

            $this->assertSame([], $this->queuedSyncItemIds(), "{$why}: sweep {$round} queues no download");
            $this->assertSame('pending', $this->marker($this->itemId), "{$why}: the marker stays pending");
            $this->assertSame($cursor, $this->state($this->itemId)->cursor, "{$why}: the cursor is untouched");
            $this->assertNull($this->state($this->itemId)->detail_backfill_started_at, "{$why}: nothing was started");
        }
        $this->assertSame($calls, $this->plaid->requestCount(), "{$why}: no Plaid call");
    }

    private function breakTheLogin(): void
    {
        $this->requestSync($this->itemId);
        $this->plaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('needs_attention', $this->state($this->itemId)->status, 'premise: the institution wants a sign-in');
    }

    private function repair(): void
    {
        $this->actingAs($this->user, 'api')
            ->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair'])
            ->assertOk();
    }

    #[Test]
    public function a_link_that_needs_the_owner_is_never_reset_and_gets_one_backfill_after_repair(): void
    {
        $this->breakTheLogin();
        $this->assertSweepsLeaveItAlone('needs attention');

        // Repair and its ordinary download, from the stored cursor.
        $this->repair();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'premise: the repair queued its download');
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-after-repair', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-a')]);
        $this->assertSame('pending', $this->marker($this->itemId), 'the repair download came from the stored cursor, so it is not the backfill');
        $this->assertSame('active', $this->state($this->itemId)->status);
        $nullCursorBefore = $this->nullCursorRequests();

        // Now a later sweep starts exactly one.
        $this->pastSpacing();
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'exactly one download');
        $this->assertSame('running', $this->marker($this->itemId));
        $this->assertNull($this->state($this->itemId)->cursor);
        $this->workDownload('a');

        $this->assertSame($nullCursorBefore + 1, $this->nullCursorRequests(), 'one download from the beginning');
        $this->assertSame('done', $this->marker($this->itemId));

        $calls = $this->plaid->requestCount();
        $this->pastSpacing();
        $this->sweep();
        $this->assertSame($calls, $this->plaid->requestCount(), 'and no more');
    }

    #[Test]
    public function a_link_that_signs_out_midway_is_repaired_into_the_same_backfill_without_a_second_reset(): void
    {
        $countsBefore = $this->countPerAccount();
        $nullCursorBefore = $this->nullCursorRequests();
        $this->travel(5)->minutes();
        $this->sweep();
        $this->assertSame('running', $this->marker($this->itemId), 'premise: the backfill started');

        // Page 1 is stored, page 2 says the institution wants a sign-in.
        $pages = $this->fullPages('a');
        $this->plaid->route('/transactions/sync', $pages[0], PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $state = $this->state($this->itemId);
        $this->assertSame('needs_attention', $state->status);
        $this->assertSame('running', $this->marker($this->itemId));
        $this->assertNull($state->cursor);

        // Nothing happens to it until the owner repairs it.
        $this->pastSpacing();
        $this->sweep();
        $this->assertSame([], $this->queuedSyncItemIds());

        $this->repair();
        $this->assertSame('running', $this->marker($this->itemId), 'repair does not restart or finish it');
        $this->assertNull($this->state($this->itemId)->cursor);
        $this->workDownload('a');

        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame($countsBefore, $this->countPerAccount(), 'no duplicates, no loss');
        $this->assertSame(1, PlaidTransaction::withTrashed()->where('plaid_transaction_id', 'tx-a-1')->count());
        $afterRepair = $this->nullCursorRequests();
        $this->assertSame($nullCursorBefore + 2, $afterRepair, 'the backfill began once and the repair download began once');

        foreach ([1, 2] as $round) {
            $this->pastSpacing();
            $this->sweep();
            $this->assertSame([], $this->queuedSyncItemIds(), "sweep {$round} queues nothing");
        }
        $this->assertSame($afterRepair, $this->nullCursorRequests(), 'no further reset');
    }

    #[Test]
    public function a_link_being_removed_or_kept_after_removal_is_never_reset(): void
    {
        $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data=true'))->assertStatus(202);
        $this->assertSame('removing', $this->state($this->itemId)->status);
        $this->assertSweepsLeaveItAlone('being removed');

        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workQueueOnce();
        $this->assertSame('disconnected', $this->state($this->itemId)->status, 'premise: removed with its data kept');
        $this->assertSweepsLeaveItAlone('kept after removal');
    }

    #[Test]
    public function a_deleted_link_is_never_reset(): void
    {
        $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data=false'))->assertStatus(202);
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workQueueOnce();
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed(), 'premise: the link is deleted');

        $calls = $this->plaid->requestCount();
        foreach ([1, 2] as $round) {
            $this->pastSpacing();
            $this->sweep();
            $this->assertSame(0, $this->queuedSyncJobs(), "sweep {$round}");
        }
        $this->assertSame($calls, $this->plaid->requestCount());
        $this->assertSame('pending', $this->marker($this->itemId));
    }

    #[Test]
    public function a_link_under_changed_keys_is_never_reset(): void
    {
        PlaidCredential::withTrashed()->where('user_id', $this->user->id)->forceDelete();

        $this->assertSweepsLeaveItAlone('keys changed');

        // With the original keys back the link is eligible again.
        $this->sentinelCredentials($this->user);
        $this->sweep();
        $this->assertSame('running', $this->marker($this->itemId));
    }

    #[Test]
    public function a_link_waiting_for_a_retry_is_not_reset_until_the_wait_is_over(): void
    {
        $this->state($this->itemId)->forceFill(['next_retry_at' => Carbon::now()->addMinutes(30)])->save();
        $this->assertSweepsLeaveItAlone('waiting for a retry');

        $this->state($this->itemId)->forceFill(['next_retry_at' => null])->save();
        $this->sweep();
        $this->assertSame('running', $this->marker($this->itemId), 'with no retry pending it is eligible');
    }

    #[Test]
    public function a_failed_link_waits_and_gets_exactly_one_backfill_once_a_download_returns_it_to_active(): void
    {
        // An ordinary download fails.
        $this->requestSync($this->itemId);
        $this->plaid->route('/transactions/sync', PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('failed', $this->state($this->itemId)->status, 'premise');
        $cursor = $this->state($this->itemId)->cursor;

        $this->sweep();
        $this->assertSame([], $this->queuedSyncItemIds(), 'inside the retry wait nothing is queued');
        $this->assertSame('pending', $this->marker($this->itemId));

        // The sweep that retries the link does not also reset it.
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds(), 'the ordinary retry is queued');
        $this->assertSame('pending', $this->marker($this->itemId), 'the failed link was not started');
        $this->assertSame($cursor, $this->state($this->itemId)->cursor);
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-after-retry', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-a')]);
        $this->assertSame('active', $this->state($this->itemId)->status, 'premise: the retry returned it to active');
        $this->assertSame('pending', $this->marker($this->itemId));
        $nullCursorBefore = $this->nullCursorRequests();

        // Now it is a candidate, once.
        $this->pastSpacing();
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds());
        $this->assertSame('running', $this->marker($this->itemId));
        $this->workDownload('a');
        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame($nullCursorBefore + 1, $this->nullCursorRequests(), 'one download from the beginning');

        $this->pastSpacing();
        $this->sweep();
        $this->assertSame(0, $this->queuedSyncJobs());
        $this->assertSame($nullCursorBefore + 1, $this->nullCursorRequests());
    }

    #[Test]
    public function a_link_whose_first_download_never_finished_completes_the_marker_through_that_download(): void
    {
        // The setUp link is not the subject here.
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['detail_backfill' => 'done']);

        $response = $this->postItem($this->user, $this->plaid, $this->linkRequestBody(
            institutionId: 'ins_n',
            institutionName: 'Fixture Bank n',
            accounts: [['id' => 'acc-n', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']],
            publicToken: 'public-sandbox-fixture-n',
        ), 'item-n');
        $response->assertStatus(201);
        $newId = (string) $response->json('data.id');
        $this->markAsPredatingDetail($newId);
        $this->assertNull($this->state($newId)->cursor, 'premise: no download has finished');
        $nullCursorBefore = $this->nullCursorRequests();

        // The sweep neither resets it nor queues a second download for it.
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame('pending', $this->marker($newId), 'a link with no cursor is not a backfill candidate');
        $this->assertSame(1, count(array_keys($this->queuedSyncItemIds(), $newId, true)), 'only its own first download is queued');

        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-n-1', 'acc-n', detail: PlaidResponses::fullDetail())],
                nextCursor: 'cursor-n',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], [PlaidResponses::account('acc-n')]);

        $this->assertSame('done', $this->marker($newId), 'its ordinary download from the beginning completed the marker');
        $this->assertSame('cursor-n', $this->state($newId)->cursor);
        $this->assertSame($nullCursorBefore + 1, $this->nullCursorRequests());
        $this->assertSame(1, DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-n-1')->count());
    }
}
