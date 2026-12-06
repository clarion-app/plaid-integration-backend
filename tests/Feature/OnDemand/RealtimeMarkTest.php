<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Spec 142 T044: a real-time reading against the next cached download (research
 * R6 table, G13, FR-012, user story 2 scenario 4). Every case drives the real
 * SyncPlaidItemJob through the database queue after a real reading made through
 * POST /accounts/{id}/realtime-balance and its job. B is Plaid's cache the
 * reading found (the stored pair before it), R the reading, C what the next
 * download's /accounts/get says.
 *
 * Checking account `acc-1` starts at B = 110.00 / 100.00; the reading R is
 * 120.50 / 118.00.
 */
class RealtimeMarkTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private int $page = 0;

    private RecordingMultiChain $bridge;

    private function reading(float $current = 120.5, float $available = 118.0): void
    {
        $this->readBalance('acc-1', $current, $available);
        $this->assertSame('realtime', $this->sourceOf('acc-1'), 'premise: the reading is shown');
    }

    /** One later download whose /accounts/get says C for the checking account, through the queue. */
    private function download(float $current, float $available, ?float $cardCurrent = null): void
    {
        $this->page++;
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-mark-'.$this->page)],
            $this->balanceAccounts($current, $available, $cardCurrent ?? 250.0));
    }

    /** @return list<array> the plaid_accounts payloads published since the last reset, for one account */
    private function published(string $plaidAccountId): array
    {
        return array_values(array_filter(
            $this->bridge->payloadsFor('plaid_accounts'),
            fn (array $entry) => ($entry['tableData']['id'] ?? null) === $this->accountId($plaidAccountId)
        ));
    }

    private function baseline(string $plaidAccountId = 'acc-1'): array
    {
        $row = PlaidBalanceRead::where('plaid_account_id', $this->accountId($plaidAccountId))->firstOrFail();

        return [$row->baseline_current, $row->baseline_available];
    }

    private function link(): void
    {
        $this->setUpBalanceLink();
        $this->bridge = $this->enableRecordingBridge();
    }

    #[Test]
    public function while_plaids_cache_has_not_moved_the_reading_stays_and_nothing_is_written(): void
    {
        $this->link();
        $this->reading();
        $this->assertSame(['110.0000', '100.0000'], $this->baseline(), 'premise: the baseline is the cached pair the reading replaced');
        $before = $this->accountRow('acc-1');
        $this->bridge->reset();

        $this->download(110.0, 100.0); // C = B

        $this->assertEquals($before, $this->accountRow('acc-1'), 'the account row is byte-identical');
        $this->assertSame([], $this->published('acc-1'), 'no bridged publish');
        $account = $this->accountJson('acc-1');
        $this->assertSame('realtime', $account['balance_source'] ?? null);
        $this->assertSame('120.5000', $account['current_balance']);
        $this->assertSame(['110.0000', '100.0000'], $this->baseline(), 'the baseline did not move');
    }

    #[Test]
    public function when_the_cache_catches_up_with_the_reading_the_mark_and_time_stay_and_only_the_baseline_moves(): void
    {
        $this->link();
        $this->reading();
        $before = $this->accountRow('acc-1');
        $this->bridge->reset();

        $this->download(120.5, 118.0); // C != B, C = R

        $this->assertEquals($before, $this->accountRow('acc-1'), 'the account row, mark and time included, is byte-identical');
        $this->assertSame([], $this->published('acc-1'), 'no bridged publish');
        $this->assertSame('realtime', $this->sourceOf('acc-1'));
        $this->assertSame(['120.5000', '118.0000'], $this->baseline(), 'the baseline follows the cache');
    }

    #[Test]
    public function when_the_cache_moved_somewhere_else_it_replaces_the_reading_and_the_mark_is_cleared(): void
    {
        $this->link();
        $this->reading();
        $this->bridge->reset();

        $this->download(130.0, 125.0); // C != B, C != R

        $account = $this->accountJson('acc-1');
        $this->assertSame('130.0000', $account['current_balance']);
        $this->assertSame('125.0000', $account['available_balance']);
        $this->assertSame('cached', $account['balance_source'] ?? null);
        $this->assertNull($account['balance_realtime_at']);
        $this->assertTrue(Carbon::parse($account['balance_updated_at'])->equalTo(Carbon::now()), 'balance_updated_at is the time the download saw the change');
        $this->assertSame(['130.0000', '125.0000'], $this->baseline());
        $published = $this->published('acc-1');
        $this->assertCount(1, $published, 'one bridged publish');
        $payload = end($published)['tableData'];
        $this->assertArrayHasKey('balance_realtime_at', $payload, 'the published account carries the mark column');
        $this->assertNull($payload['balance_realtime_at'], 'and it is cleared');
    }

    #[Test]
    public function a_second_reading_on_a_marked_account_keeps_the_baseline(): void
    {
        $this->link();
        $this->reading(120.5, 118.0);
        $this->travel(6)->minutes();

        $this->reading(130.25, 128.0);

        $this->assertSame(['110.0000', '100.0000'], $this->baseline(), 'the baseline is the cache the FIRST reading replaced');
        $this->assertSame('130.2500', $this->accountJson('acc-1')['current_balance']);
        $before = $this->accountRow('acc-1');
        $this->bridge->reset();

        $this->download(110.0, 100.0); // C = B still

        $this->assertEquals($before, $this->accountRow('acc-1'), 'the later reading stays over an unchanged cache');
        $this->assertSame([], $this->published('acc-1'));
    }

    #[Test]
    public function an_unmarked_account_behaves_exactly_as_it_always_did_in_the_same_download_as_a_marked_one(): void
    {
        $this->link();
        $this->reading(120.5, 118.0);
        // A control link of another owner, never read, with identical data.
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $controlItem = $this->linkAndSync($other, $this->plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], $this->balanceAccounts(),
            null, 'item-fixture-0002');
        $this->travel(2)->minutes();
        $moment = Carbon::now();
        $this->bridge->reset();

        // The same download for both links: acc-1 is C = B, the card changed.
        $this->travelTo($moment);
        $this->download(110.0, 100.0, 260.0);
        $mine = $this->published('acc-2');
        $this->travelTo($moment);
        $this->page++;
        $this->syncAgain($controlItem, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-control')], $this->balanceAccounts(110.0, 100.0, 260.0));

        $strip = fn (array $row) => array_diff_key($row, array_flip(['id', 'user_id', 'plaid_item_id', 'created_at', 'updated_at']));
        $this->assertSame(
            $strip((array) $this->accountRow('acc-2')),
            $strip((array) DB::table('plaid_accounts')->where('id', $this->accountId('acc-2', $other))->first()),
            'the unmarked card is byte-identical to the control'
        );
        $this->assertSame('260.0000', $this->accountJson('acc-2')['current_balance'], 'today: a changed balance is written');
        $this->assertNull($this->accountRow('acc-2')->balance_realtime_at);
        $this->assertNull($this->readingRow('acc-2'), 'an unmarked account never gets a reading row from a download');
        $theirs = array_values(array_filter(
            $this->bridge->payloadsFor('plaid_accounts'),
            fn (array $entry) => ($entry['tableData']['id'] ?? null) === $this->accountId('acc-2', $other)
        ));
        $this->assertCount(1, $mine, 'one publish for the changed card');
        $this->assertCount(1, $theirs);
        $stripPayload = fn (array $entry) => array_diff_key($entry['tableData'], array_flip(['id', 'user_id', 'plaid_item_id', 'created_at', 'updated_at']));
        $this->assertSame($stripPayload($theirs[0]), $stripPayload($mine[0]), 'the published payload equals the control run');
        $this->assertSame('realtime', $this->sourceOf('acc-1'), 'and the marked account in the same download kept its reading');
    }

    #[Test]
    public function an_unchanged_download_leaves_unmarked_accounts_untouched_and_publishes_nothing(): void
    {
        $this->link();
        $before = [$this->accountRow('acc-1'), $this->accountRow('acc-2')];
        $this->bridge->reset();

        $this->download(110.0, 100.0);

        $this->assertEquals($before, [$this->accountRow('acc-1'), $this->accountRow('acc-2')], 'byte-identical rows');
        $this->assertSame([], $this->bridge->payloadsFor('plaid_accounts'), 'no publish');
        $this->assertSame(0, DB::table('plaid_balance_reads')->count(), 'a download creates no reading row');
    }

    #[Test]
    public function a_marked_account_with_no_reading_row_takes_todays_path_and_the_mark_is_cleared(): void
    {
        $this->link();
        $this->reading();
        DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId('acc-1'))->delete();
        $this->bridge->reset();

        $this->download(130.0, 125.0);

        $account = $this->accountJson('acc-1');
        $this->assertSame('130.0000', $account['current_balance'], 'the cached pair is written');
        $this->assertSame('cached', $account['balance_source'] ?? null);
        $this->assertNull($account['balance_realtime_at']);
    }

    #[Test]
    public function a_marked_account_with_a_null_baseline_takes_todays_path_and_the_mark_is_cleared(): void
    {
        $this->link();
        $this->reading();
        DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId('acc-1'))
            ->update(['baseline_current' => null, 'baseline_available' => null]);
        $this->bridge->reset();

        $this->download(130.0, 125.0);

        $account = $this->accountJson('acc-1');
        $this->assertSame('130.0000', $account['current_balance']);
        $this->assertSame('cached', $account['balance_source'] ?? null);
        $this->assertNull($account['balance_realtime_at']);
    }

    /**
     * Stored timestamps are whole seconds (research R6, data-model): a cached pair
     * read in the SAME second as the reading, or earlier, counts as read before it,
     * so the reading and its mark are kept and only the baseline moves.
     */
    #[Test]
    public function a_pair_read_in_the_same_second_as_the_reading_is_treated_as_read_before_it(): void
    {
        $this->link();
        $this->reading(120.5, 118.0);
        $readingAt = Carbon::parse($this->accountJson('acc-1')['balance_realtime_at']);
        $this->page++;
        $this->requestSync($this->itemId); // travels a minute on
        $this->travelTo($readingAt->copy()->addMilliseconds(400)); // the download reads in the reading's second
        $this->assertTrue(Carbon::now()->format('Y-m-d H:i:s') === $readingAt->format('Y-m-d H:i:s'), 'premise: the same second');
        DB::table('jobs')->update(['available_at' => Carbon::now()->getTimestamp()]); // the clock went back: let the worker take it
        $this->bridge->reset();

        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-same-second')], $this->balanceAccounts(130.0, 125.0)); // C differs from B and R

        $this->assertNoFailedJobs();
        $account = $this->accountJson('acc-1');
        $this->assertSame('120.5000', $account['current_balance'], 'the reading is kept');
        $this->assertSame('118.0000', $account['available_balance']);
        $this->assertSame('realtime', $account['balance_source']);
        $this->assertSame(['130.0000', '125.0000'], $this->baseline(), 'the baseline becomes the pair the download read');
        $this->assertSame([], $this->published('acc-1'), 'no bridged publish of the account');
    }

    /**
     * R6, not pinned by its table: a marked account with no reading row whose download
     * brings the pair already stored. Plaid's cache has not changed, so the reading and
     * its mark stay (nothing is written).
     */
    #[Test]
    public function a_marked_account_with_no_reading_row_keeps_the_reading_when_the_cached_pair_equals_the_stored_pair(): void
    {
        $this->link();
        $this->reading(120.5, 118.0);
        DB::table('plaid_balance_reads')->where('plaid_account_id', $this->accountId('acc-1'))->delete();
        $before = $this->accountRow('acc-1');
        $this->bridge->reset();

        $this->download(120.5, 118.0); // C = the stored (reading) pair

        $this->assertEquals($before, $this->accountRow('acc-1'), 'the account row, mark included, is byte-identical');
        $this->assertSame('realtime', $this->sourceOf('acc-1'));
        $this->assertSame([], $this->published('acc-1'), 'no bridged publish');
        $this->assertSame(0, DB::table('plaid_balance_reads')->count(), 'a download creates no reading row');
    }

    /**
     * R6 read time (I2), order (a): the download's /accounts/get is answered through a
     * transport callback that first lets a real worker run the queued reading, so the
     * reading commits after the download read Plaid's cache and before the download commits.
     */
    #[Test]
    public function a_pair_read_before_the_reading_keeps_it_when_the_reading_commits_first(): void
    {
        $this->link();
        $this->assertSame('110.0000', $this->accountJson('acc-1')['current_balance'], 'premise: B');
        $this->assertSame('100.0000', $this->accountJson('acc-1')['available_balance']);
        // Plaid's cache C = 115 / 105 differs from B (110 / 100) and from the reading R (120.5 / 118).
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(nextCursor: 'cursor-order-a'));
        $this->plaid->route('/accounts/get', function (RequestInterface $request) {
            $this->travel(10)->seconds(); // the reading is taken after the download's read time
            $this->scriptReading('acc-1', 120.5, 118.0);
            $this->runReadingJob();

            return PlaidResponses::accountsGet($this->balanceAccounts(115.0, 105.0));
        });
        $this->requestSync($this->itemId); // the download is queued first ...
        $this->requestReading('acc-1');     // ... the reading second, so the worker takes the download
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: both jobs wait');
        $this->bridge->reset();

        $this->workQueueOnce();

        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the download and the reading both ran');
        $this->assertSame(1, $this->balanceCalls(), 'premise: the reading was made inside the download');
        $account = $this->accountJson('acc-1');
        $this->assertSame('120.5000', $account['current_balance'], 'the reading is kept');
        $this->assertSame('118.0000', $account['available_balance']);
        $this->assertSame('realtime', $account['balance_source'] ?? null);
        $this->assertNotNull($account['balance_realtime_at']);
        $this->assertSame(['115.0000', '105.0000'], $this->baseline(), 'the baseline becomes the pair the download read');

        // A following download that reads the same C leaves the reading and publishes nothing.
        $before = $this->accountRow('acc-1');
        $this->bridge->reset();
        $this->download(115.0, 105.0);
        $this->assertEquals($before, $this->accountRow('acc-1'));
        $this->assertSame([], $this->published('acc-1'));
        $this->assertSame('realtime', $this->sourceOf('acc-1'));
    }

    /** Order (b): the download completes first, then the reading is taken. */
    #[Test]
    public function a_pair_read_before_the_reading_keeps_it_when_the_download_commits_first(): void
    {
        $this->link();
        $this->download(115.0, 105.0); // C != B: the download stores it, no mark yet
        $this->assertSame('115.0000', $this->accountJson('acc-1')['current_balance'], 'premise: the download stored C');
        $this->assertSame('cached', $this->sourceOf('acc-1'));
        $this->bridge->reset();

        $this->travel(1)->minutes();
        $this->reading(120.5, 118.0);

        $account = $this->accountJson('acc-1');
        $this->assertSame('120.5000', $account['current_balance']);
        $this->assertSame('realtime', $account['balance_source'] ?? null);
        $this->assertSame(['115.0000', '105.0000'], $this->baseline(), 'the baseline is what the download stored');

        $before = $this->accountRow('acc-1');
        $this->bridge->reset();
        $this->download(115.0, 105.0);
        $this->assertEquals($before, $this->accountRow('acc-1'), 'a following download answering the same C leaves the reading and its mark');
        $this->assertSame([], $this->published('acc-1'), 'and publishes nothing');
    }
}
