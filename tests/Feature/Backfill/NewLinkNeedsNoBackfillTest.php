<?php

namespace Tests\Feature\Backfill;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * A link made after the detail is kept already downloads it, so it is done
 * from the start and no sweep ever downloads its history again.
 */
class NewLinkNeedsNoBackfillTest extends TestCase
{
    use DetailBackfillJourney;

    #[Test]
    public function a_new_link_is_done_when_created_stores_the_detail_on_its_first_download_and_is_never_reset(): void
    {
        $this->beginJourney();

        $response = $this->postItem($this->user, $this->plaid);
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');
        $this->assertSame('done', $this->marker($itemId), 'done at creation, before any download');
        $this->assertNull($this->state($itemId)->detail_backfill_started_at);

        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-new-1', 'acc-1', detail: PlaidResponses::fullDetail())],
                nextCursor: 'cursor-new-1',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], [PlaidResponses::account('acc-1')]);

        $this->assertSame('online', DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-new-1')->value('payment_channel'),
            'the first download stores the detail');
        $this->assertSame('done', $this->marker($itemId));
        $this->assertSame(1, $this->nullCursorRequests(), 'its one download from the beginning is the first one');
        $calls = $this->plaid->requestCount();
        $cursor = $this->state($itemId)->cursor;

        foreach ([11, 11, 11] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->sweep();

            $this->assertSame(0, $this->queuedSyncJobs(), 'no sweep queues anything for it');
            $this->assertSame($cursor, $this->state($itemId)->cursor, 'the cursor is never reset');
            $this->assertSame('done', $this->marker($itemId));
            $this->assertNull($this->state($itemId)->detail_backfill_started_at);
        }
        $this->assertSame($calls, $this->plaid->requestCount(), 'and no Plaid call is made');
    }

    #[Test]
    public function a_link_whose_first_download_is_still_ahead_is_never_sent_back_by_the_sweep(): void
    {
        $this->beginJourney();
        $itemId = (string) $this->postItem($this->user, $this->plaid)->assertStatus(201)->json('data.id');

        $this->travel(2)->minutes();
        $this->sweep();

        $this->assertSame('done', $this->marker($itemId));
        $this->assertSame([$itemId], $this->queuedSyncItemIds(), 'only its own first download is queued');
    }
}
