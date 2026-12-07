<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Reading a link's investment transactions page by page: the windows, what
 * counts as a complete read, the escape after three incomplete ones, the
 * provisional and monthly full reads, the size of a record transaction and a
 * resumed read. The links are made through POST /items and its queued
 * download; the command under test is `plaid:check-investments`. Plaid's
 * answers, paging included, come from the local stand-in through the real
 * client, or, where a test needs exact entries, from the scripted transport.
 * Each case compares the stored ids with the set Plaid served.
 */
class InvestmentPagingTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private const TODAY = '2026-12-06';

    private const GAP = 'Some investment transactions may be missing; Clarion will re-read them next month.';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private ?PlaidStandInServer $server = null;

    /** @var list<string> every message the application logged */
    private array $logged = [];

    /** @var list<array{saves: int, next_offset: int, requests: int}> one entry per outermost transaction that committed */
    private array $commits = [];

    private int $txRequests = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = (string) $event->message;
        });
    }

    protected function tearDown(): void
    {
        $this->assertNoStoreFailure();
        parent::tearDown();
    }

    /** The link, its first history complete, investments consent recorded. Plaid is not bound to the stand-in yet. */
    private function linked(): string
    {
        $itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);

        return $itemId;
    }

    /**
     * Bind the stand-in: holdings as the stand-in gives them, transactions
     * answered by one behaviour per request (the last one keeps answering).
     * Every behaviour is an `investment_transactions` answer anchored today.
     *
     * @param array<string, mixed> ...$behaviours
     */
    private function standIn(array ...$behaviours): void
    {
        if ($this->server === null) {
            $this->server = $this->startPlaidStandIn();
            $this->server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
            $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-paging', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
            $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet(PlaidResponses::investmentAccountList())['body']]);
            $this->server->bind($this->app, 10.0);
        }
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, ...array_map(
            fn (array $b) => ['mode' => 'investment_transactions', 'anchor' => self::TODAY] + $b,
            $behaviours
        ));
    }

    /** @return list<array> the bodies of the transaction requests the stand-in saw */
    private function standInRequests(): array
    {
        $this->assertNotNull($this->server, 'premise: the stand-in is bound');

        return $this->investmentRequests($this->server, self::INVESTMENT_TRANSACTIONS_PATH);
    }

    /** @return list<int> */
    private function offsets(): array
    {
        return array_map(fn (array $b) => (int) $b['options']['offset'], $this->standInRequests());
    }

    private function later(int $minutes): void
    {
        $this->travelTo(Carbon::now()->addMinutes($minutes));
    }

    private function day(int $n, string $time = '09:00:00'): void
    {
        $this->travelTo(Carbon::parse(self::TODAY.' '.$time)->addDays($n));
    }

    /** @return array<string, mixed> */
    private function checkRow(string $itemId): array
    {
        $row = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($row, 'premise: the link has a check row');

        return (array) $row;
    }

    private function dateOf(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /** @return list<string> */
    private function storedIds(): array
    {
        $ids = DB::table('plaid_investment_transactions')->pluck('plaid_investment_transaction_id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame(count($ids), count(array_unique($ids)), 'each Plaid id is stored once');

        return $ids;
    }

    /** @return list<string> */
    private function ids(int $from, int $to, string $prefix = 'itx-'): array
    {
        $this->assertGreaterThanOrEqual($from, $to, 'premise: a non-empty range');

        return array_map(fn (int $n) => $prefix.$n, range($from, $to));
    }

    private function assertStored(array $expected, string $why): void
    {
        $this->assertNotEmpty($expected, 'premise: the expected set is not empty');
        $stored = $this->storedIds();
        $this->assertCount(count($expected), $stored, $why.': as many ids as Plaid served');
        $this->assertEqualsCanonicalizing($expected, $stored, $why.': the ids are Plaid\'s set exactly');
    }

    private function fullStart(): string
    {
        return Carbon::parse(self::TODAY)->subMonths(24)->toDateString();
    }

    /** The unique index and every other database refusal would be logged by the command as its exception class. */
    private function assertNoStoreFailure(): void
    {
        foreach ($this->logged as $message) {
            $this->assertStringNotContainsString('Illuminate\\Database', $message, 'a database refusal during a check: '.$message);
        }
    }

    /** The first check of a link, then the one that settles its history 8 days later; the clock stays at day 8. */
    private function settledLink(): string
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 250]);
        $this->runInvestmentCheck();
        $this->assertNotNull($this->checkRow($itemId)['first_complete_at'], 'premise: the first read completed');
        $this->day(8);
        $this->runInvestmentCheck();
        $row = $this->checkRow($itemId);
        $this->assertNotNull($row['history_settled_at'], 'premise: a complete full read after the settle days settled the history');
        $this->assertSame('2026-12-14', $this->dateOf($row['complete_through']), 'premise: complete through day 8');

        return $itemId;
    }

    // ------------------------------------------------------------------ windows and pages

    #[Test]
    public function a_window_of_1234_entries_is_read_in_three_pages_of_500_over_the_last_24_months(): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 1234]);

        $this->runInvestmentCheck();

        $requests = $this->standInRequests();
        $this->assertCount(3, $requests, 'three pages');
        $this->assertSame([0, 500, 1000], $this->offsets());
        foreach ($requests as $body) {
            $this->assertSame(500, (int) $body['options']['count']);
            $this->assertSame($this->fullStart(), $body['start_date'], 'the window starts 24 months back');
            $this->assertSame(self::TODAY, $body['end_date'], 'and ends today (UTC)');
        }
        $this->assertStored($this->ids(1, 1234), 'the whole window');
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']));
        $this->assertNull($row['window_start'], 'the window is cleared once read');
        $this->assertSame('ok', $row['transactions_outcome']);
        $this->assertSame('ok', $row['outcome']);
    }

    #[Test]
    public function the_same_window_read_again_saves_and_publishes_no_transaction_or_security(): void
    {
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linked();
        $this->standIn(['total' => 1234]);
        $this->runInvestmentCheck();
        $this->assertStored($this->ids(1, 1234), 'premise: the first read');
        $this->assertNotEmpty($bridge->payloadsFor('plaid_investment_transactions'), 'premise: the first read published its transactions');
        $stamps = DB::table('plaid_investment_transactions')->pluck('updated_at', 'id')->all();
        $described = DB::table('plaid_securities')->pluck('described_at', 'id')->all();
        $this->assertNotEmpty($described, 'premise: securities are stored');
        $bridge->reset();

        $this->day(1);
        $this->runInvestmentCheck();

        $this->assertCount(6, $this->standInRequests(), 'premise: the second day read the window again, three pages');
        $this->assertNotNull($this->checkRow($itemId)['complete_through']);
        $this->assertSame([], $bridge->payloadsFor('plaid_investment_transactions'), 'no transaction published');
        $this->assertSame([], $bridge->payloadsFor('plaid_securities'), 'no security published');
        $this->assertSame($stamps, DB::table('plaid_investment_transactions')->pluck('updated_at', 'id')->all(), 'no transaction saved');
        $this->assertSame($described, DB::table('plaid_securities')->pluck('described_at', 'id')->all(), 'no security described again');
        $this->assertStored($this->ids(1, 1234), 'still exactly the window');
    }

    #[Test]
    public function the_next_days_read_starts_thirty_days_before_complete_through_and_stores_a_late_posted_entry(): void
    {
        $itemId = $this->settledLink();
        $before = count($this->standInRequests());
        $this->assertStored($this->ids(1, 250), 'premise: the history');

        $this->standIn(['total' => 250, 'grow_between_calls' => 1]);
        $this->day(9);
        $this->runInvestmentCheck();

        $requests = array_slice($this->standInRequests(), $before);
        $this->assertCount(1, $requests, 'one page');
        $this->assertSame('2026-11-14', $requests[0]['start_date'], 'complete_through (day 8) minus 30 days');
        $this->assertSame('2026-12-15', $requests[0]['end_date']);
        $this->assertContains('itx-grown-1', $this->storedIds(), 'the entry posted late inside the overlap is stored');
        $this->assertStored(array_merge($this->ids(1, 250), ['itx-grown-1']), 'older history kept, the late entry added');
        $this->assertSame('2026-12-15', $this->dateOf($this->checkRow($itemId)['complete_through']));
    }

    #[Test]
    #[DataProvider('failingPages')]
    public function a_failure_on_a_page_keeps_the_pages_before_it_and_the_next_check_continues_from_that_offset(int $page, int $kept): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 1234, 'fail_on_page' => ['page' => $page, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'status' => 500, 'times' => 1]]);

        $this->runInvestmentCheck();

        $this->assertSame(array_map(fn (int $p) => ($p - 1) * 500, range(1, $page)), $this->offsets(), "pages up to {$page} were asked and the read stopped at the failure");
        $this->assertStored($this->ids(1, $kept), "page {$page} failed: the pages before it are kept");
        $row = $this->checkRow($itemId);
        $this->assertNull($row['complete_through'], 'complete_through did not move');
        $this->assertSame($this->fullStart(), $this->dateOf($row['window_start']), 'the resume point keeps the window start');
        $this->assertSame(self::TODAY, $this->dateOf($row['window_end']), 'and its end');
        $this->assertSame($kept, (int) $row['next_offset'], 'and the offset');
        $this->assertSame('failed', $row['transactions_outcome']);

        $requestsBefore = count($this->standInRequests());
        $this->later(20);
        $this->runInvestmentCheck();
        $this->assertCount($requestsBefore, $this->standInRequests(), 'nothing inside the hour');

        $this->later(61);
        $this->runInvestmentCheck();
        $after = array_slice($this->offsets(), $requestsBefore);
        $this->assertSame($kept, $after[0], 'the next allowed check continues at the stored offset');
        $this->assertStored($this->ids(1, 1234), 'the retry completed the window');
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']));
        $this->assertNull($row['window_start']);
    }

    public static function failingPages(): array
    {
        return [
            'page 2' => [2, 500],
            'page 3' => [3, 1000],
        ];
    }

    #[Test]
    public function a_shift_after_a_page_keeps_the_rows_resets_the_offset_and_the_next_check_completes(): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 1234], ['total' => 1234, 'shift_after_page' => 1], ['total' => 1234]);

        $this->runInvestmentCheck();

        $this->assertSame([0, 500], $this->offsets(), 'the shifted second page ended the read');
        $this->assertStored($this->ids(1, 999), 'the rows of both pages were written');
        $row = $this->checkRow($itemId);
        $this->assertNull($row['complete_through'], 'a shifted read is not complete');
        $this->assertSame('shifted', $row['transactions_outcome']);
        $this->assertSame(0, (int) $row['next_offset'], 'the offset restarts');
        $this->assertSame(1, (int) $row['incomplete_reads']);

        $this->later(61);
        $this->runInvestmentCheck();

        $this->assertSame([0, 500, 0, 500, 1000], $this->offsets(), 'the next check read the window again from its start');
        $this->assertStored($this->ids(1, 1234), 'every id once');
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']));
        $this->assertSame(0, (int) $row['incomplete_reads'], 'a complete read resets the count');
    }

    #[Test]
    public function a_total_that_shrinks_between_pages_with_no_entry_repeated_ends_the_read_as_shifted(): void
    {
        $itemId = $this->linked();
        // From the second request on the newest entry is gone: every later offset moves down by one and no id repeats.
        $this->standIn(['total' => 1234, 'shrink_between_calls' => true]);

        $this->runInvestmentCheck();

        $this->assertSame([0, 500], $this->offsets(), 'the smaller total on page 2 ended the read; no third page was asked');
        $row = $this->checkRow($itemId);
        $this->assertNull($row['complete_through'], 'a shifted read is not complete');
        $this->assertSame('shifted', $row['transactions_outcome']);
        $this->assertSame(0, (int) $row['next_offset'], 'the offset restarts');
        $this->assertSame(1, (int) $row['incomplete_reads']);
    }

    #[Test]
    public function an_entry_repeated_across_pages_is_treated_as_a_shift(): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 1234, 'duplicate_across_pages' => true]);

        $this->runInvestmentCheck();

        $this->assertSame([0, 500], $this->offsets(), 'the repeat on page 2 ended the read');
        $row = $this->checkRow($itemId);
        $this->assertNull($row['complete_through']);
        $this->assertSame('shifted', $row['transactions_outcome']);
        $this->assertSame(1, (int) $row['incomplete_reads']);
        $this->assertNotEmpty($this->storedIds(), 'the rows of both pages were written');

        // The stand-in repeats the first entry of every page the first time that
        // page is served, and page three was not served by the first check: the
        // second check meets a repeat there, ends shifted again, and the third
        // is clean.
        $this->later(61);
        $this->runInvestmentCheck();
        $this->assertSame([0, 500, 0, 500, 1000], $this->offsets(), 'the second check met the repeat on page three');
        $this->assertSame(2, (int) $this->checkRow($itemId)['incomplete_reads']);

        $this->later(61);
        $this->runInvestmentCheck();

        $this->assertStored($this->ids(1, 1234), 'the next clean check completed with every id once');
        $this->assertSame(self::TODAY, $this->dateOf($this->checkRow($itemId)['complete_through']));
    }

    #[Test]
    public function a_window_of_12000_entries_is_capped_at_twenty_pages_and_the_next_check_resumes_it(): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 12000]);

        $this->runInvestmentCheck();

        $this->assertCount(20, $this->standInRequests(), 'at most investments_pages_per_check pages');
        $this->assertSame(range(0, 9500, 500), $this->offsets());
        $this->assertStored($this->ids(1, 10000), 'twenty pages stored');
        $row = $this->checkRow($itemId);
        $this->assertNull($row['complete_through'], 'a capped read is not complete');
        $this->assertSame('capped', $row['transactions_outcome']);
        $this->assertSame(10000, (int) $row['next_offset']);
        $this->assertSame(12000, (int) $row['window_total']);
        $this->assertCount(21, $this->investmentRequestTimes($this->server), 'one holdings request and twenty pages: the calls stay under the per-run cap');

        $this->later(61);
        $this->runInvestmentCheck();

        $this->assertSame([10000, 10500, 11000, 11500], array_slice($this->offsets(), 20), 'the resume continued at the stored offset');
        $this->assertStored($this->ids(1, 12000), 'complete only after the resume');
        $this->assertSame(self::TODAY, $this->dateOf($this->checkRow($itemId)['complete_through']));
    }

    #[Test]
    #[DataProvider('gaps')]
    public function a_node_that_was_off_for_a_while_reads_the_whole_gap_and_the_overlap(int $days, bool $monthly): void
    {
        $itemId = $this->settledLink();
        $before = count($this->standInRequests());
        $completeThrough = $this->dateOf($this->checkRow($itemId)['complete_through']);

        $this->standIn(['total' => 250, 'grow_between_calls' => 3]);
        $this->day(8 + $days);
        $this->runInvestmentCheck();

        $requests = array_slice($this->standInRequests(), $before);
        $this->assertNotEmpty($requests, 'the node read after the gap');
        $overlapStart = Carbon::parse($completeThrough)->subDays(30)->toDateString();
        $this->assertLessThanOrEqual($overlapStart, $requests[0]['start_date'], 'the window starts no later than complete_through minus the overlap: the gap is inside it');
        if (!$monthly) {
            $this->assertSame($overlapStart, $requests[0]['start_date'], 'a gap inside the month reads the narrow window');
        }
        $this->assertSame(Carbon::parse(self::TODAY)->addDays(8 + $days)->toDateString(), $requests[0]['end_date']);
        $this->assertContains('itx-grown-3', $this->storedIds(), 'what Plaid posted during the gap is stored');
    }

    public static function gaps(): array
    {
        return [
            '25 days, inside the month' => [25, false],
            '40 days, past the month' => [40, true],
        ];
    }

    #[Test]
    public function an_entry_plaid_stops_returning_stays_stored_and_a_cancel_is_stored_like_any_other(): void
    {
        $itemId = $this->linked();
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $entries = [
            PlaidResponses::investmentTransaction('itx-keep', 'acc-brokerage', 'sec-fund', self::TODAY),
            PlaidResponses::investmentTransaction('itx-cancel', 'acc-brokerage', 'sec-fund', self::TODAY, ['type' => 'cancel', 'subtype' => 'cancel', 'amount' => -252.5]),
            PlaidResponses::investmentTransaction('itx-gone', 'acc-401k', 'sec-fund', self::TODAY),
        ];
        $this->answerInvestmentEntries($this->plaid, function () use (&$entries) {
            return $entries;
        });

        $this->runInvestmentCheck();
        $this->assertStored(['itx-keep', 'itx-cancel', 'itx-gone'], 'the first read');
        $cancel = (array) DB::table('plaid_investment_transactions')->where('plaid_investment_transaction_id', 'itx-cancel')->first();
        $this->assertSame(['cancel', 'cancel'], [$cancel['type'], $cancel['subtype']], 'a cancel is stored like any other entry');

        array_pop($entries);
        $this->day(1);
        $this->runInvestmentCheck();

        $this->assertNotNull($this->checkRow($itemId)['complete_through']);
        $this->assertCount(2, array_filter($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH), fn (array $b) => (int) $b['options']['offset'] === 0), 'premise: the second read asked again');
        $this->assertStored(['itx-keep', 'itx-cancel', 'itx-gone'], 'the entry Plaid no longer returns is still stored');
        $this->assertNull(DB::table('plaid_investment_transactions')->where('plaid_investment_transaction_id', 'itx-gone')->value('deleted_at'), 'and not soft-deleted');
    }

    #[Test]
    public function entries_for_accounts_clarion_does_not_hold_or_that_the_parser_skips_are_not_stored_and_the_window_still_completes(): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 250, 'skipped_entries' => true]);

        $this->runInvestmentCheck();

        $this->assertNotEmpty($this->standInRequests(), 'premise: the transactions were asked for');
        $answers = array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::INVESTMENT_TRANSACTIONS_PATH));
        $served = json_decode((string) end($answers)['response'], true);
        $this->assertCount(254, $served['investment_transactions'], 'premise: Plaid served the four entries the parser skips on top of the 250');
        $this->assertSame(254, $served['total_investment_transactions'], 'premise: and counted them');
        $this->assertStored($this->ids(1, 250), 'only the readable entries of held accounts');
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']), 'the window completed');
        $this->assertSame('ok', $row['transactions_outcome']);
        $this->assertNull($row['gap_noted_at']);
    }

    // ------------------------------------------------------------------ raw counts (U1)

    /** @return list<array> $n entries: $held for the link's accounts, the rest for an account Clarion does not hold or with an unreadable id */
    private function pageWithSkips(int $n, int $unknownAccount, int $unreadableId, int $start = 1): array
    {
        $entries = [];
        for ($i = $start; $i < $start + $n; $i++) {
            $k = $i - $start;
            if ($k < $unknownAccount) {
                $entries[] = PlaidResponses::investmentTransaction('itx-unknown-'.$i, 'acc-unknown', 'sec-fund', self::TODAY);
            } elseif ($k < $unknownAccount + $unreadableId) {
                $entries[] = PlaidResponses::investmentTransaction('itx bad id! '.$i, 'acc-brokerage', 'sec-fund', self::TODAY);
            } else {
                $entries[] = PlaidResponses::investmentTransaction('itx-'.$i, $i % 2 === 0 ? 'acc-brokerage' : 'acc-401k', 'sec-fund', self::TODAY);
            }
        }

        return $entries;
    }

    #[Test]
    public function a_page_with_skipped_entries_moves_the_offset_and_the_seen_count_by_plaids_raw_count(): void
    {
        $itemId = $this->linked();
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $all = array_merge($this->pageWithSkips(500, 40, 3), $this->pageWithSkips(500, 0, 0, 501));
        $this->assertCount(1000, $all, 'premise: a window of 1000 entries');
        $this->answerInvestmentEntries($this->plaid, fn () => $all);
        config(['plaid-integration.investments_pages_per_check' => 1]);

        $this->runInvestmentCheck();

        $this->assertCount(457, $this->storedIds(), 'the 457 readable rows of the first page are written');
        $row = $this->checkRow($itemId);
        $this->assertSame(500, (int) $row['next_offset'], 'the offset moved by the 500 Plaid sent, not the 457 written');
        $this->assertSame(500, (int) $row['seen_count'], 'and so did the seen count');
        $this->assertSame(1000, (int) $row['window_total']);
        $this->assertSame('capped', $row['transactions_outcome']);

        config(['plaid-integration.investments_pages_per_check' => 20]);
        $this->later(61);
        $this->runInvestmentCheck();

        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']), 'the window completes: seen_count reached the total');
        $this->assertSame('ok', $row['transactions_outcome']);
        $this->assertCount(957, $this->storedIds());
    }

    #[Test]
    public function a_single_page_window_with_skipped_entries_completes_at_once(): void
    {
        $itemId = $this->linked();
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $all = $this->pageWithSkips(500, 40, 3);
        $this->answerInvestmentEntries($this->plaid, fn () => $all);

        $this->runInvestmentCheck();

        $this->assertCount(457, $this->storedIds());
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']), 'seen_count = window_total, so the read is complete, not short');
        $this->assertSame('ok', $row['transactions_outcome']);
        $this->assertSame(0, (int) $row['incomplete_reads']);
    }

    // ------------------------------------------------------------------ three incomplete reads (U1)

    #[Test]
    public function three_incomplete_reads_in_a_row_are_accepted_with_the_gap_sentence_and_the_next_complete_full_read_clears_it(): void
    {
        $owner = $this->owner;
        $itemId = $this->linked();
        $clean = ['total' => 1234];
        $shifted = ['total' => 1234, 'shift_after_page' => 1];
        $this->standIn($clean, $shifted, $clean, $shifted, $clean, $shifted, $clean, $shifted, $clean);

        $this->runInvestmentCheck();
        $row = $this->checkRow($itemId);
        $this->assertSame(['shifted', 1, null], [$row['transactions_outcome'], (int) $row['incomplete_reads'], $row['complete_through']], 'check 1 ends shifted');

        $this->later(61);
        $this->runInvestmentCheck();
        $row = $this->checkRow($itemId);
        $this->assertSame(['shifted', 2, null], [$row['transactions_outcome'], (int) $row['incomplete_reads'], $row['complete_through']], 'check 2 ends shifted');
        $this->assertCount(4, $this->standInRequests());

        $this->later(61);
        $this->runInvestmentCheck();
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']), 'check 3 is accepted: complete_through = the window end');
        $this->assertNotNull($row['gap_noted_at'], 'with the gap noted');
        $this->assertSame(3, (int) $row['incomplete_reads'], 'the count is kept');
        $this->assertNull($row['history_settled_at'], 'an accepted read never settles the history');
        $this->assertNull($row['window_start'], 'the window is cleared');
        $block = $this->investmentLinkOf($owner, $itemId)['investments'];
        $this->assertSame(['current', self::GAP], [$block['state'], $block['message']], 'the link says what may be missing');
        $this->assertCount(6, $this->standInRequests(), 'three reads of two pages in all');

        $this->later(61);
        $this->runInvestmentCheck();
        $this->assertCount(6, $this->standInRequests(), 'rule c no longer owes a re-read: nothing is asked an hour later');

        $this->later(25 * 60);
        $this->runInvestmentCheck();
        $row = $this->checkRow($itemId);
        $this->assertCount(8, $this->standInRequests(), 'the daily check read again');
        $this->assertGreaterThanOrEqual(3, (int) $row['incomplete_reads'], 'a later incomplete read is accepted at once');
        $this->assertNotNull($row['gap_noted_at']);
        $this->assertSame(Carbon::now()->toDateString(), $this->dateOf($row['complete_through']), 'accepted at once: complete_through moved');
        $this->assertSame(self::GAP, $this->investmentLinkOf($owner, $itemId)['investments']['message']);

        $this->later(25 * 60);
        $this->runInvestmentCheck();
        $row = $this->checkRow($itemId);
        $this->assertStored($this->ids(1, 1234), 'the complete read stored the window');
        $this->assertSame(0, (int) $row['incomplete_reads'], 'a complete full read resets the count');
        $this->assertNull($row['gap_noted_at'], 'and clears the note');
        $block = $this->investmentLinkOf($owner, $itemId)['investments'];
        $this->assertSame(['current', null], [$block['state'], $block['message']], 'the sentence is gone');
    }

    // ------------------------------------------------------------------ a resumed read whose total changed (B3)

    #[Test]
    public function a_capped_read_resumed_after_the_total_grew_continues_at_its_offset_and_completes_with_every_id_once(): void
    {
        config(['plaid-integration.investments_pages_per_check' => 2]);
        $itemId = $this->linked();
        $first = ['total' => 1200];
        $this->standIn($first, $first, ['total' => 1200, 'grow_between_calls' => 50]);

        $this->runInvestmentCheck();

        $row = $this->checkRow($itemId);
        $this->assertSame([1000, 1200, 'capped'], [(int) $row['next_offset'], (int) $row['window_total'], $row['transactions_outcome']], 'premise: capped after two pages');
        $this->assertStored($this->ids(1, 1000), 'premise: two pages stored');

        $this->later(61);
        $this->runInvestmentCheck();

        $this->assertSame([0, 500, 1000], $this->offsets(), 'the resumed read continued at offset 1000');
        $this->assertStored($this->ids(1, 1200), 'every id once (the 50 newer entries sit in front of the offset and are read by the next window)');
        $row = $this->checkRow($itemId);
        $this->assertSame(self::TODAY, $this->dateOf($row['complete_through']), 'complete');
        $this->assertSame(0, (int) $row['incomplete_reads'], 'a grown total is not a shift');
    }

    #[Test]
    public function a_capped_read_resumed_after_the_total_shrank_restarts_and_the_next_check_completes(): void
    {
        config(['plaid-integration.investments_pages_per_check' => 2]);
        $itemId = $this->linked();
        $this->standIn(['total' => 1200], ['total' => 1200], ['total' => 1150]);

        $this->runInvestmentCheck();
        $this->assertSame(1000, (int) $this->checkRow($itemId)['next_offset'], 'premise: capped after two pages');

        $this->later(61);
        $this->runInvestmentCheck();

        $row = $this->checkRow($itemId);
        $this->assertSame([0, 500, 1000], $this->offsets());
        $this->assertSame(['shifted', 0, 1], [$row['transactions_outcome'], (int) $row['next_offset'], (int) $row['incomplete_reads']], 'a smaller total is a shift: the offset restarts');
        $this->assertNull($row['complete_through']);

        config(['plaid-integration.investments_pages_per_check' => 20]);
        $this->later(61);
        $this->runInvestmentCheck();

        $this->assertSame([0, 500, 1000, 0, 500, 1000], $this->offsets(), 'the next check read the window again from its start');
        $this->assertStored($this->ids(1, 1150), 'every id once');
        $this->assertSame(self::TODAY, $this->dateOf($this->checkRow($itemId)['complete_through']));
    }

    // ------------------------------------------------------------------ the size of a record transaction (U6)

    /** @return list<array> $n entries, each naming one of $securities new securities */
    private function entriesNaming(int $n, int $securities): array
    {
        $entries = [];
        for ($i = 1; $i <= $n; $i++) {
            $entries[] = PlaidResponses::investmentTransaction('itx-'.$i, $i % 2 === 0 ? 'acc-brokerage' : 'acc-401k', 'sec-new-'.($i % $securities), self::TODAY);
        }

        return $entries;
    }

    /** Count the bridged saves of every outermost transaction that commits, and the stored offset at each commit. */
    private function watchCommits(RecordingMultiChain $bridge, ?\Closure $after = null): void
    {
        $seen = 0;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($bridge, &$seen, $after): void {
            if ($event->connection->transactionLevel() !== 0) {
                return;
            }
            $published = count($bridge->published);
            $this->commits[] = [
                'saves'       => $published - $seen,
                'next_offset' => (int) DB::table('plaid_investment_checks')->value('next_offset'),
                'requests'    => $this->txRequests,
            ];
            $seen = $published;
            if ($after !== null) {
                $after($this->commits);
            }
        });
    }

    private function answerNewSecurities(int $entries, int $securities): void
    {
        $all = $this->entriesNaming($entries, $securities);
        $this->answerInvestmentEntries(
            $this->plaid,
            fn () => $all,
            fn () => array_map(fn (int $i) => PlaidResponses::investmentSecurity('sec-new-'.$i, ['name' => 'New security '.$i, 'ticker_symbol' => 'NEW'.$i]), range(0, $securities - 1)),
            function () {
                $this->txRequests++;
            },
        );
    }

    #[Test]
    public function a_page_of_500_rows_with_30_new_securities_is_written_in_record_transactions_of_at_most_100_saves_and_only_the_last_moves_the_offset(): void
    {
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linked();
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $this->answerNewSecurities(1000, 30);
        config(['plaid-integration.investments_pages_per_check' => 1]);
        $this->watchCommits($bridge);

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->txRequests, 'premise: one page was asked');
        $records = array_values(array_filter($this->commits, fn (array $c) => $c['requests'] === 1 && $c['saves'] > 0));
        $this->assertNotEmpty($records, 'premise: the page was written in record transactions');
        $this->assertGreaterThanOrEqual(6, count($records), '30 securities and 500 rows are 530 saves: at least six record transactions');
        foreach ($records as $record) {
            $this->assertLessThanOrEqual(100, $record['saves'], 'no record transaction makes more than 100 bridged saves');
        }
        $this->assertSame(530, array_sum(array_column($records, 'saves')), 'and together they made the 530 saves of the page');
        $last = array_pop($records);
        foreach ($records as $record) {
            $this->assertSame(0, $record['next_offset'], 'an earlier record transaction does not move the offset');
        }
        $this->assertSame(500, $last['next_offset'], 'the last one moves it');
        $this->assertCount(500, $this->storedIds());
        $this->assertSame(500, (int) $this->checkRow($itemId)['next_offset']);
    }

    #[Test]
    public function a_run_killed_after_the_third_record_transaction_of_page_two_leaves_the_offset_at_its_start_and_the_next_check_rereads_the_page(): void
    {
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linked();
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $this->answerNewSecurities(1000, 30);
        $killed = false;
        $this->watchCommits($bridge, function (array $commits) use (&$killed): void {
            $onPageTwo = array_filter($commits, fn (array $c) => $c['requests'] === 2 && $c['saves'] > 0);
            if (!$killed && count($onPageTwo) === 3) {
                $killed = true;
                throw new RuntimeException('the run was killed');
            }
        });

        $this->runInvestmentCheck();

        $this->assertTrue($killed, 'premise: the run was killed after three record transactions of page two');
        $this->assertSame(500, (int) $this->checkRow($itemId)['next_offset'], 'the offset stayed at the start of page two');
        $this->assertNull($this->checkRow($itemId)['complete_through']);
        $partial = count($this->storedIds());
        $this->assertGreaterThan(500, $partial, 'premise: three record transactions of page two were written');
        $this->assertLessThan(1000, $partial);

        $this->day(1);
        $this->runInvestmentCheck();

        $requests = $this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH);
        $this->assertSame(500, (int) $requests[2]['options']['offset'], 'the next check re-read page two');
        $this->assertStored($this->ids(1, 1000), 'every id once');
        $this->assertSame(self::TODAY, $this->dateOf($this->checkRow($itemId)['complete_through']), 'the read completed through the end of the window it had stored');
    }

    // ------------------------------------------------------------------ provisional first read (U2) and the monthly full read (U4)

    #[Test]
    public function until_the_history_settles_every_routine_check_reads_the_full_window_and_stores_what_plaid_gave_late(): void
    {
        $itemId = $this->linked();
        $this->standIn(['total' => 250, 'recent_only_until' => 1]);

        $this->runInvestmentCheck();

        $requests = $this->standInRequests();
        $this->assertCount(1, $requests);
        $this->assertSame($this->fullStart(), $requests[0]['start_date'], 'the first read asks the full window');
        $recent = count($this->storedIds());
        $this->assertGreaterThan(0, $recent);
        $this->assertLessThan(250, $recent, 'premise: Plaid gave only the recent days at first');
        $row = $this->checkRow($itemId);
        $this->assertNotNull($row['first_complete_at']);
        $this->assertNull($row['history_settled_at'], 'the first read does not settle the history');

        $this->day(1);
        $this->runInvestmentCheck();

        $requests = $this->standInRequests();
        $this->assertCount(2, $requests);
        $this->assertSame(Carbon::parse(self::TODAY)->addDay()->subMonths(24)->toDateString(), $requests[1]['start_date'], 'a day later the window is still the full one');
        $this->assertStored($this->ids(1, 250), 'the older history was stored once Plaid gave it');
        $row = $this->checkRow($itemId);
        $this->assertNull($row['history_settled_at'], 'less than the settle days after the first read: not settled');

        $this->day(8);
        $this->runInvestmentCheck();

        $requests = $this->standInRequests();
        $this->assertSame(Carbon::parse(self::TODAY)->addDays(8)->subMonths(24)->toDateString(), $requests[2]['start_date'], 'still the full window');
        $row = $this->checkRow($itemId);
        $this->assertNotNull($row['history_settled_at'], 'the first complete full read on or after the settle days settles it');

        $this->day(9);
        $this->runInvestmentCheck();

        $requests = $this->standInRequests();
        $this->assertCount(4, $requests);
        $this->assertSame('2026-11-14', $requests[3]['start_date'], 'only now does a check read the narrow window: complete_through (day 8) minus 30 days');
    }

    #[Test]
    public function the_full_window_is_read_again_only_once_the_last_full_read_is_more_than_the_full_read_days_old(): void
    {
        $itemId = $this->settledLink();
        $fullRead = Carbon::parse((string) $this->checkRow($itemId)['last_full_read_at']);
        $this->assertSame(Carbon::now()->getTimestamp(), $fullRead->getTimestamp(), 'premise: day 8 was a full read');

        $this->day(9);
        $this->runInvestmentCheck();
        $requests = $this->standInRequests();
        $this->assertSame('2026-11-14', end($requests)['start_date'], 'day 9: the narrow window');
        $narrowThrough = $this->dateOf($this->checkRow($itemId)['complete_through']);

        $this->travelTo($fullRead->copy()->addDays(30));
        $this->runInvestmentCheck();
        $requests = $this->standInRequests();
        $this->assertSame(Carbon::parse($narrowThrough)->subDays(30)->toDateString(), end($requests)['start_date'], 'exactly 30 days after the full read is not more than 30 days: still narrow');
        $this->assertSame($fullRead->getTimestamp(), Carbon::parse((string) $this->checkRow($itemId)['last_full_read_at'])->getTimestamp(), 'the full read time did not move');

        $this->travelTo($fullRead->copy()->addDays(31));
        $this->runInvestmentCheck();
        $requests = $this->standInRequests();
        $this->assertSame(Carbon::now()->subMonths(24)->toDateString(), end($requests)['start_date'], 'more than 30 days after: the full window');
        $this->assertSame(Carbon::now()->getTimestamp(), Carbon::parse((string) $this->checkRow($itemId)['last_full_read_at'])->getTimestamp(), 'the full read time moved');
    }
}
