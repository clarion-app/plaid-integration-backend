<?php

namespace Tests\Feature\Backfill;

use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * A link that existed before the detail was kept gains it once: the sweep
 * starts one full re-download, a real worker runs the queued job, and the
 * stored history survives. Plaid's answers are the only scripted part.
 */
class DetailBackfillJourneyTest extends TestCase
{
    use DetailBackfillJourney;

    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->beginJourney();
        $this->itemId = $this->linkPreFeature();
    }

    #[Test]
    public function the_history_is_downloaded_again_once_with_its_detail_and_nothing_is_lost_or_duplicated(): void
    {
        $rowsBefore = $this->storedRows();
        $orderBefore = $this->listedIds();
        $countsBefore = $this->countPerAccount();
        $this->assertCount(4, $rowsBefore, 'premise: four stored transactions');
        foreach ($rowsBefore as $plaidId => $row) {
            $this->assertFalse($row['has_detail'], "premise: {$plaidId} was stored without detail");
        }
        $nullCursorBefore = $this->nullCursorRequests();

        $this->travel(5)->minutes();
        $this->sweep();

        $this->assertSame('running', $this->marker($this->itemId), 'the sweep started the re-download');
        $this->assertNull($this->state($this->itemId)->cursor);
        $this->assertSame([$this->itemId], $this->queuedSyncItemIds());

        $this->workDownload('a');

        $requests = $this->plaid->bodiesFor('/transactions/sync');
        $this->assertSame($nullCursorBefore + 1, $this->nullCursorRequests(), 'exactly one download from the beginning');
        $this->assertSame(['full-a-p1'], array_values(array_filter(array_map(fn (array $b) => $b['cursor'] ?? null, array_slice($requests, -2)))),
            'the second page continues from the first page\'s cursor');
        foreach (array_slice($requests, -2) as $body) {
            $this->assertTrue($body['options']['include_original_description'] ?? false, 'the re-download asks for the original description');
        }

        $this->assertSame('done', $this->marker($this->itemId));
        $this->assertSame('active', $this->state($this->itemId)->status);
        $this->assertSame('full-a-p2', $this->state($this->itemId)->cursor, 'the final page stored its cursor');

        $rows = $this->storedRows();
        $expected = array_keys($rowsBefore);
        $expected = array_values(array_diff($expected, ['tx-a-gone']));
        $expected[] = 'tx-a-new';
        sort($expected);
        $this->assertSame($expected, array_keys($rows), 'the same transactions, plus the new one, minus the one Plaid removed');
        $this->assertSame($countsBefore, $this->countPerAccount(), 'removed and new cancel out: the count per account is unchanged');
        $this->assertSame(1, PlaidTransaction::withTrashed()->where('plaid_transaction_id', 'tx-a-1')->count(), 'no duplicate row');

        foreach (['tx-a-1', 'tx-a-2', 'tx-a-new'] as $plaidId) {
            $this->assertTrue($rows[$plaidId]['has_detail'], "{$plaidId} has its detail");
        }
        $one = PlaidTransaction::where('plaid_transaction_id', 'tx-a-1')->sole();
        $this->assertSame('online', $one->payment_channel);
        $this->assertSame('FIXTURE COFFEE #12 SEATTLE WA 4521', $one->original_description);
        $this->assertSame('Seattle', $one->location_city);
        $this->assertFalse($rows['tx-a-old']['has_detail'], 'the older row Plaid no longer returns survives, still without detail');

        foreach (['tx-a-1', 'tx-a-2'] as $plaidId) {
            $this->assertSame($rowsBefore[$plaidId]['date'], $rows[$plaidId]['date'], "{$plaidId} keeps its date");
            $this->assertSame($rowsBefore[$plaidId]['created_at'], $rows[$plaidId]['created_at'], "{$plaidId} keeps its creation time");
        }
        $this->assertSame($rowsBefore['tx-a-old']['created_at'], $rows['tx-a-old']['created_at']);

        $this->assertSame(
            ['tx-a-new', 'tx-a-2', 'tx-a-1', 'tx-a-old'],
            $this->plaidIdsInListOrder(),
            'listed newest date first; the re-downloaded rows kept their places'
        );
        $this->assertSame(
            array_values(array_intersect($orderBefore, $this->listedIds())),
            array_values(array_intersect($this->listedIds(), $orderBefore)),
            'the rows listed before keep their relative order'
        );
    }

    /** @return list<string> Plaid ids in the order GET /transactions lists them */
    private function plaidIdsInListOrder(): array
    {
        $byId = PlaidTransaction::all()->mapWithKeys(fn (PlaidTransaction $t) => [$t->id => $t->plaid_transaction_id])->all();

        return array_map(fn (string $id) => $byId[$id], $this->listedIds());
    }

    #[Test]
    public function a_second_and_third_sweep_after_the_spacing_make_no_plaid_call(): void
    {
        $this->travel(5)->minutes();
        $this->sweep();
        $this->workDownload('a');
        $this->assertSame('done', $this->marker($this->itemId), 'premise: the re-download completed');
        $calls = $this->plaid->requestCount();
        $cursor = $this->state($this->itemId)->cursor;

        foreach ([1, 2] as $round) {
            $this->pastSpacing();
            $this->sweep();

            $this->assertSame(0, $this->queuedSyncJobs(), "sweep {$round} queues nothing");
            $this->assertSame($calls, $this->plaid->requestCount(), "sweep {$round} makes no Plaid call");
            $this->assertSame($cursor, $this->state($this->itemId)->cursor, "sweep {$round} leaves the cursor");
            $this->assertSame('done', $this->marker($this->itemId));
        }
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function the_re_download_that_is_still_queued_is_never_started_a_second_time_by_later_sweeps(): void
    {
        $nullCursorBefore = $this->nullCursorRequests();
        $this->travel(5)->minutes();
        $this->sweep();
        $this->assertSame(1, $this->queuedSyncJobs(), 'premise: started');

        $this->pastSpacing();
        $this->sweep();
        $this->pastSpacing();
        $this->sweep();

        $this->assertSame(1, $this->queuedSyncJobs(), 'still only the one queued download');
        $this->workDownload('a');
        $this->assertSame($nullCursorBefore + 1, $this->nullCursorRequests(), 'one download from the beginning in total');
        $this->assertSame('done', $this->marker($this->itemId));
    }
}
