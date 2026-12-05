<?php

namespace Tests\Feature\Backfill;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DetailBackfillJourney;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Many pending links are re-downloaded one at a time, spaced, oldest first,
 * while the ordinary downloads of other links carry on.
 */
class DetailBackfillSpacingTest extends TestCase
{
    use DetailBackfillJourney;

    /** @var array<string, string> key => item id, oldest first */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->beginJourney();

        foreach (['a', 'b', 'c'] as $key) {
            $this->items[$key] = $this->linkPreFeature($key);
            $this->travel(1)->minutes();
        }
    }

    /** @return list<string> the markers of a, b, c in that order */
    private function markers(): array
    {
        return array_map(fn (string $id) => $this->marker($id), array_values($this->items));
    }

    #[Test]
    public function the_default_spacing_is_ten_minutes(): void
    {
        $this->assertSame(10, config('plaid-integration.detail_backfill_spacing_minutes'));
    }

    #[Test]
    public function one_link_starts_per_spacing_window_oldest_first(): void
    {
        $this->assertSame(['pending', 'pending', 'pending'], $this->markers(), 'premise');

        $this->sweep();
        $this->assertSame(['running', 'pending', 'pending'], $this->markers(), 'the oldest link starts first');
        $this->assertSame([$this->items['a']], $this->queuedSyncItemIds());
        $this->workDownload('a');
        $this->assertSame(['done', 'pending', 'pending'], $this->markers());

        // Inside the window nothing else starts, however often the sweep runs.
        foreach ([1, 4, 4] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->sweep();
            $this->assertSame(['done', 'pending', 'pending'], $this->markers(), "{$minutes} minutes on, still inside the window");
            $this->assertSame(0, $this->queuedSyncJobs());
        }

        $this->pastSpacing(3);
        $this->sweep();
        $this->assertSame(['done', 'running', 'pending'], $this->markers(), 'the next window starts the next link');
        $this->assertSame([$this->items['b']], $this->queuedSyncItemIds());
        $this->workDownload('b');

        $this->pastSpacing();
        $this->sweep();
        $this->assertSame(['done', 'done', 'running'], $this->markers(), 'and the one after that');
        $this->assertSame([$this->items['c']], $this->queuedSyncItemIds());
        $this->workDownload('c');
        $this->assertSame(['done', 'done', 'done'], $this->markers());

        $this->pastSpacing();
        $calls = $this->plaid->requestCount();
        $this->sweep();
        $this->assertSame(0, $this->queuedSyncJobs());
        $this->assertSame($calls, $this->plaid->requestCount());
    }

    #[Test]
    public function the_window_is_measured_from_the_last_start_even_if_that_download_is_still_waiting(): void
    {
        $this->sweep();
        $this->assertSame(['running', 'pending', 'pending'], $this->markers());

        $this->travel(9)->minutes();
        $this->sweep();

        $this->assertSame(['running', 'pending', 'pending'], $this->markers());
        $this->assertSame([$this->items['a']], $this->queuedSyncItemIds(), 'only the first download is waiting');
    }

    #[Test]
    public function a_held_start_lock_prevents_a_start_and_a_released_one_allows_it(): void
    {
        $lock = Cache::lock('plaid-detail-backfill-start', 60);
        $this->assertTrue($lock->get(), 'premise: the test holds the lock');

        $this->sweep();
        $this->assertSame(['pending', 'pending', 'pending'], $this->markers(), 'a sweep that cannot take the lock starts nothing');
        $this->assertSame(0, $this->queuedSyncJobs());

        $lock->release();
        $this->sweep();
        $this->assertSame(['running', 'pending', 'pending'], $this->markers());
    }

    #[Test]
    public function the_ordinary_downloads_of_other_links_are_still_queued_in_the_same_sweep(): void
    {
        // A fourth link made after the feature, whose hourly download is due.
        $other = $this->linkAndSync(
            $this->user,
            $this->plaid,
            [PlaidResponses::transaction('tx-d-1', 'acc-d')],
            [PlaidResponses::account('acc-d')],
            $this->linkRequestBody(
                institutionId: 'ins_d',
                institutionName: 'Fixture Bank d',
                accounts: [['id' => 'acc-d', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']],
                publicToken: 'public-sandbox-fixture-d',
            ),
            'item-d',
        );
        $this->assertSame('done', $this->marker($other), 'premise: a new link needs no backfill');
        $this->state($other)->forceFill(['last_success_at' => Carbon::now()->subHours(2)])->save();

        $lock = Cache::lock('plaid-detail-backfill-start', 60);
        $this->assertTrue($lock->get());
        $this->sweep();
        $this->assertSame([$other], $this->queuedSyncItemIds(), 'with the start lock held only the ordinary download is queued');
        $this->workDownloadOrdinary($other);
        $lock->release();

        $this->state($other)->forceFill(['last_success_at' => Carbon::now()->subHours(2)])->save();
        $this->sweep();
        $expected = [$other, $this->items['a']];
        sort($expected);
        $this->assertSame($expected, $this->queuedSyncItemIds(), 'the ordinary download and one backfill start together');
        $this->assertSame(['running', 'pending', 'pending'], $this->markers());
    }

    private function workDownloadOrdinary(string $itemId): void
    {
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-d-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-d')]);
        $this->assertSame('done', $this->marker($itemId));
    }

    #[Test]
    public function the_configured_spacing_sets_the_window(): void
    {
        config(['plaid-integration.detail_backfill_spacing_minutes' => 30]);
        $this->sweep();
        $this->workDownload('a');

        $this->pastSpacing(11);
        $this->sweep();
        $this->assertSame(['done', 'pending', 'pending'], $this->markers(), 'a thirty minute window is still open after eleven minutes');

        config(['plaid-integration.detail_backfill_spacing_minutes' => 5]);
        $this->sweep();
        $this->assertSame(['done', 'running', 'pending'], $this->markers(), 'with a five minute window the same moment starts the next link');
    }
}
