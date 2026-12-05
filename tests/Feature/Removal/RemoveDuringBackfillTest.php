<?php

namespace Tests\Feature\Removal;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * The owner removes a link while its one-time re-download is between pages:
 * the removal wins, nothing is written for the link afterwards, the marker
 * never reaches done and nothing starts it again.
 */
class RemoveDuringBackfillTest extends TestCase
{
    use DetailBackfillJourney;

    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->beginJourney();
        $this->itemId = $this->linkPreFeature();
    }

    /** @return array<string, array{string}> */
    public static function removals(): array
    {
        return ['deleting the data' => ['false'], 'keeping the data' => ['true']];
    }

    #[Test]
    #[DataProvider('removals')]
    public function a_removal_between_two_backfill_pages_stops_every_later_write_and_the_marker_never_completes(string $keepData): void
    {
        $this->travel(5)->minutes();
        $this->sweep();
        $this->assertSame('running', $this->marker($this->itemId), 'premise: the backfill started');
        $before = $this->storedRows();

        $pages = $this->fullPages('a');
        $removal = null;
        $this->plaid->route('/transactions/sync', $pages[0], function () use (&$removal, $pages, $keepData) {
            $removal = $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data='.$keepData));

            return $pages[1];
        });
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-a')], 'item-a'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertNotNull($removal, 'premise: the removal ran between page 1 and page 2');
        $removal->assertStatus(202);
        $this->assertSame('removing', $this->state($this->itemId)->status);

        $rows = PlaidTransaction::withTrashed()->orderBy('plaid_transaction_id')->get()->keyBy('plaid_transaction_id');
        $this->assertTrue($rows->has('tx-a-1'));
        $this->assertNotNull($rows['tx-a-1']->payment_channel, 'page 1 committed before the removal');
        $this->assertFalse($rows->has('tx-a-new'), 'page 2 added nothing');
        $this->assertNull($rows['tx-a-2']->payment_channel, 'page 2 gave tx-a-2 no detail');
        $this->assertFalse($rows['tx-a-gone']->trashed(), 'page 2 removed nothing');
        $this->assertSame(array_keys($before), $rows->keys()->all());
        $this->assertNull($this->state($this->itemId)->cursor, 'no cursor was written');
        $this->assertSame('running', $this->marker($this->itemId), 'the marker did not reach done');

        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('running', $this->marker($this->itemId), 'finishing the removal does not complete it');

        // Nothing starts it again, now or later.
        $calls = $this->plaid->requestCount();
        foreach ([1, 2, 3] as $round) {
            $this->pastSpacing(70);
            $this->sweep();
            $this->assertSame(0, $this->queuedSyncJobs(), "sweep {$round}");
        }
        $this->assertSame($calls, $this->plaid->requestCount(), 'no Plaid call after the removal');
        $this->assertSame('running', $this->marker($this->itemId));
        $this->assertNull($this->state($this->itemId)->cursor);
        if ($keepData === 'false') {
            $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed());
        } else {
            $this->assertSame('disconnected', $this->state($this->itemId)->status);
        }
    }

    #[Test]
    public function a_removal_before_the_backfill_starts_leaves_the_marker_pending(): void
    {
        $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data=true'))->assertStatus(202);

        $this->travel(5)->minutes();
        $this->sweep();

        $this->assertSame('pending', $this->marker($this->itemId));
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%SyncPlaidItemJob%')->count());
    }
}
