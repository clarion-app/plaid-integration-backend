<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * How investment data stays current without the owner asking: the routine
 * check a day after the last complete one, what a later answer replaces and
 * what it leaves alone, the retry an hour after a failed or not-ready answer,
 * and every comparison that is decided on a whole second (each tested a
 * second either side of its edge). The links are made through POST /items and
 * the queued first download; the command under test is the real
 * `plaid:check-investments`; Plaid is scripted at the HTTP transport, and
 * every failure goes through the production client.
 */
class InvestmentCadenceTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private const DAY = 86400;

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private Carbon $t0;

    /** @var array what /investments/holdings/get answers now (a success or a failure) */
    private array $holdings = [];

    /** @var list<array> the entries /investments/transactions/get serves now */
    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->t0 = Carbon::now()->startOfSecond();
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function serverFailure(): array
    {
        return PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);
    }

    private function notReady(): array
    {
        return PlaidResponses::error('ITEM_ERROR', 'PRODUCT_NOT_READY', null, 400);
    }

    /** The link with its history complete and consent recorded; Plaid answers from $this->holdings and $this->entries. */
    private function consentedLink(?array $holdings = null): string
    {
        $itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->holdings = $holdings ?? $this->fullHoldingsAnswer();
        $this->answerHoldingsWith(fn () => $this->holdings);
        $this->answerInvestmentEntries($this->plaid, fn () => $this->entries);

        return $itemId;
    }

    /** @param \Closure(): array $answer */
    private function answerHoldingsWith(\Closure $answer): void
    {
        $this->plaid->routeAlways(self::HOLDINGS_PATH, function () use ($answer) {
            $this->investmentRequestLog[] = ['path' => self::HOLDINGS_PATH, 'at' => Carbon::now()->getTimestamp()];

            return $answer();
        });
    }

    private function at(int $secondsAfterT0): void
    {
        $this->travelTo($this->t0->copy()->addSeconds($secondsAfterT0));
    }

    private function asked(): int
    {
        return count($this->investmentRequests($this->plaid, self::HOLDINGS_PATH));
    }

    /** @return list<array> the transaction-page requests made so far */
    private function pageRequests(): array
    {
        return $this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH);
    }

    private function checkRow(string $itemId): array
    {
        $row = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($row, 'premise: the link has a check row');

        return (array) $row;
    }

    private function utc(Carbon $at): string
    {
        return $at->copy()->setTimezone('UTC')->toDateString();
    }

    /** The consent step, as the owner does it, after the record stopped naming investments. */
    private function grantConsentAgain(string $id): void
    {
        $this->recordInvestmentConsent([$id], 'transactions');
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: ['investments', 'transactions'],
        ));
        $response = $this->completeConsent($this->owner, $id, 'investments');
        $response->assertOk();
        $this->assertSame('granted', $response->json('consent.outcome'), 'premise: the consent was granted');
    }

    // ------------------------------------------------------------------ rule d and what a later answer changes

    #[Test]
    public function the_routine_check_is_made_at_exactly_twenty_four_hours_after_the_last_complete_one_and_not_a_second_before(): void
    {
        $this->consentedLink();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'premise: the first check asked once');
        $completedAt = Carbon::parse((string) DB::table('plaid_investment_checks')->value('completed_at'));
        $this->assertSame($this->t0->getTimestamp(), $completedAt->getTimestamp(), 'premise: completed at T0');

        $this->at(self::DAY - 1);
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'one second before the day is over: nothing is asked');

        $this->at(self::DAY);
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked(), 'at +24 h: asked once');

        $this->at(self::DAY + 300);
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked(), 'five minutes later nothing is owed again');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function a_sold_position_is_gone_a_changed_one_is_shown_a_covered_empty_account_has_no_holdings_and_an_uncovered_one_keeps_its_set_and_time(): void
    {
        $itemId = $this->consentedLink();
        $this->runInvestmentCheck();
        $first = $this->listInvestments($this->owner);
        $brokerage = $this->investmentAccountIn($first, $this->owner, 'acc-brokerage');
        $crypto = $this->investmentAccountIn($first, $this->owner, 'acc-crypto');
        $this->assertCount(4, $brokerage['holdings'], 'premise: four holdings at first');
        $this->assertCount(1, $crypto['holdings'], 'premise: the crypto holding');
        $firstTime = $this->t0->toIso8601ZuluString();
        $this->assertSame($firstTime, $brokerage['holdings_received_at']);

        // A day later: the cash and the lots of the null security were sold, the fund changed, the 401k is answered empty,
        // the crypto account is not part of the answer, and a dividend arrived.
        $this->holdings = PlaidResponses::investmentHoldings(
            array_slice($this->holdingsAccounts(), 0, 2),
            [PlaidResponses::investmentHolding('acc-brokerage', 'sec-fund', ['quantity' => 12.0, 'institution_price' => 105.0, 'institution_value' => 1260.0, 'cost_basis' => 900.0])],
            [PlaidResponses::investmentSecurity('sec-fund', ['name' => 'Fixture Index Fund'])],
        );
        $this->entries = [PlaidResponses::investmentTransaction('itx-dividend', 'acc-brokerage', 'sec-fund', '2026-12-07', ['type' => 'cash', 'subtype' => 'dividend', 'quantity' => 0.0, 'price' => 0.0, 'amount' => -15.5])];
        $this->at(self::DAY);
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked(), 'premise: the routine check ran');
        $secondTime = $this->t0->copy()->addDay()->toIso8601ZuluString();

        $second = $this->listInvestments($this->owner);
        $brokerage = $this->investmentAccountIn($second, $this->owner, 'acc-brokerage');
        $this->assertCount(1, $brokerage['holdings'], 'the sold positions are gone');
        $this->assertSame(['12.0000000000', '105.0000000000', '1260.000000', '900.000000'], [
            $brokerage['holdings'][0]['quantity'], $brokerage['holdings'][0]['price'], $brokerage['holdings'][0]['value'], $brokerage['holdings'][0]['cost_basis'],
        ], 'the changed quantity and price are shown');
        $this->assertSame($secondTime, $brokerage['holdings_received_at']);

        $retirement = $this->investmentAccountIn($second, $this->owner, 'acc-401k');
        $this->assertArrayHasKey('holdings', $retirement);
        $this->assertSame([], $retirement['holdings'], 'a covered account answered empty shows no holdings');
        $this->assertSame($secondTime, $retirement['holdings_received_at'], 'and the time of the answer');

        $kept = $this->investmentAccountIn($second, $this->owner, 'acc-crypto');
        $this->assertSame($crypto['holdings'], $kept['holdings'], 'an account the answer does not cover keeps its set');
        $this->assertSame($firstTime, $kept['holdings_received_at'], 'and its time');

        $account = $this->investmentAccountIn($second, $this->owner, 'acc-brokerage');
        $rows = $this->listInvestmentTransactions($this->owner, $account['id'])['data'];
        $this->assertCount(1, $rows, 'the dividend is listed');
        $this->assertSame(['cash', 'dividend'], [$rows[0]['type'], $rows[0]['subtype']]);
        $this->assertSame(1, count($this->investmentSnapshot($itemId)['transactions']), 'stored once');
    }

    // ------------------------------------------------------------------ the retry after a failure or a not-ready answer

    /** @return array<string, array{0: string}> */
    public static function retryableAnswers(): array
    {
        return ['a temporary failure' => ['serverFailure'], 'not ready' => ['notReady']];
    }

    #[Test]
    #[DataProvider('retryableAnswers')]
    public function a_failed_or_not_ready_check_of_a_completed_link_is_retried_after_more_than_an_hour_and_not_again_once_it_succeeds(string $answer): void
    {
        $id = $this->consentedLink();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'premise: the first check completed');
        $completedAt = Carbon::parse((string) $this->checkRow($id)['completed_at']);

        // The owner completes the consent step again two hours later (rule b), and Plaid cannot answer.
        $this->at(7200);
        $this->grantConsentAgain($id);
        $this->holdings = $this->{$answer}();
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked(), 'premise: the consent made the check owed');
        $row = $this->checkRow($id);
        $this->assertSame($answer === 'notReady' ? 'not_ready' : 'partial', $row['outcome'], 'premise: the check did not succeed');
        $this->assertSame($completedAt->getTimestamp(), Carbon::parse((string) $row['completed_at'])->getTimestamp(), 'premise: so only the retry rule owes the next one, not the daily one');

        $this->holdings = $this->fullHoldingsAnswer();
        $this->at(7200 + 3600);
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked(), 'at exactly one hour after: nothing');

        $this->at(7200 + 3601);
        $this->runInvestmentCheck();
        $this->assertSame(3, $this->asked(), 'one second more than an hour after: asked again');
        $this->assertSame('ok', $this->checkRow($id)['outcome'], 'and it succeeded');

        $this->at(7200 + 3601 + 7200);
        $this->runInvestmentCheck();
        $this->at(7200 + 3601 + 36000);
        $this->runInvestmentCheck();
        $this->assertSame(3, $this->asked(), 'a success is not retried and the daily rule is not yet due');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    /**
     * A read accepted as possibly incomplete leaves the gap sentence for a
     * month, but it must not switch the retry off: a later check whose
     * holdings failed is retried an hour later like any other.
     */
    #[Test]
    public function a_failed_holdings_part_is_retried_after_an_hour_also_while_an_accepted_incomplete_read_is_noted(): void
    {
        $id = $this->consentedLink();
        // One entry served twice on the page: every read of the window repeats an id and ends incomplete.
        $twice = PlaidResponses::investmentTransaction('itx-twice', 'acc-brokerage', 'sec-fund', '2026-12-01');
        $this->entries = [$twice, $twice];

        $this->runInvestmentCheck();
        $this->at(3601);
        $this->runInvestmentCheck();
        $this->assertSame(2, (int) $this->checkRow($id)['incomplete_reads'], 'premise: two incomplete reads');
        // The third read, more than a day after the first, is accepted as possibly incomplete.
        $this->at(self::DAY + 10);
        $this->runInvestmentCheck();
        $this->assertSame(3, $this->asked(), 'premise: three checks');
        $row = $this->checkRow($id);
        $this->assertNotNull($row['gap_noted_at'], 'premise: the read was accepted with the gap noted');
        $this->assertNull($row['window_start'], 'premise: nothing is left to resume');
        $this->assertSame('ok', $row['outcome'], 'premise: the check completed');
        $this->assertSame((self::DAY + 10), Carbon::parse((string) $row['completed_at'])->getTimestamp() - $this->t0->getTimestamp(), 'premise: completed at the third check');

        // The owner completes the consent step again an hour later (rule b), and the holdings fail.
        $this->at(self::DAY + 3700);
        $this->grantConsentAgain($id);
        $this->holdings = $this->serverFailure();
        $this->runInvestmentCheck();
        $this->assertSame(4, $this->asked(), 'premise: the consent made the check owed');
        $row = $this->checkRow($id);
        $this->assertSame(['partial', 'holdings'], [$row['outcome'], $row['failed_part']], 'premise: the holdings part failed and the read was accepted');
        $this->assertNotNull($row['gap_noted_at'], 'premise: the gap is still noted');
        $this->assertNull($row['window_start'], 'premise: nothing is left to resume');
        $this->assertSame('failed', $this->investmentLinkOf($this->owner, $id)['investments']['state'], 'premise: the screen shows the failure');

        $this->holdings = $this->fullHoldingsAnswer();
        $this->at(self::DAY + 3700 + 3600);
        $this->runInvestmentCheck();
        $this->assertSame(4, $this->asked(), 'at exactly one hour after: nothing');

        $this->at(self::DAY + 3700 + 3601);
        $this->runInvestmentCheck();
        $this->assertSame(5, $this->asked(), 'one second more than an hour after: the failed holdings are asked again');
        $this->assertSame('ok', $this->checkRow($id)['outcome'], 'and the retry succeeded');
    }

    // ------------------------------------------------------------------ each comparison decided on a whole second

    #[Test]
    public function the_interval_between_two_claims_is_strictly_more_than_an_hour(): void
    {
        $this->consentedLink();
        $this->holdings = $this->serverFailure();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'premise: the first request failed');

        $this->at(3600);
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'at exactly requested_at + 3600 s: nothing');

        $this->at(3601);
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked(), 'one second more: the retry');
    }

    #[Test]
    public function the_fifth_claim_waits_until_the_first_is_more_than_twenty_four_hours_old(): void
    {
        $this->consentedLink();
        $this->holdings = $this->serverFailure();
        foreach ([0, 3601, 7202, 10803] as $second) {
            $this->at($second);
            $this->runInvestmentCheck();
        }
        $this->assertSame(4, $this->asked(), 'premise: four requests, each more than an hour after the one before');

        $this->at(self::DAY - 1);
        $this->runInvestmentCheck();
        $this->assertSame(4, $this->asked(), 'the first is still inside the window');

        $this->at(self::DAY);
        $this->runInvestmentCheck();
        $this->assertSame(4, $this->asked(), 'at exactly 86400 s the first still counts: at most four in the window');

        $this->at(self::DAY + 1);
        $this->runInvestmentCheck();
        $this->assertSame(5, $this->asked(), 'one second more: the first has left the window');
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function consentSeconds(): array
    {
        return ['in the same second as the last request' => [0, 1], 'in the next second' => [1, 2]];
    }

    #[Test]
    #[DataProvider('consentSeconds')]
    public function a_consent_confirmed_in_the_same_second_as_the_last_request_owes_nothing_and_one_second_later_owes_a_check(int $afterRequest, int $expectedAsked): void
    {
        $id = $this->consentedLink();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'premise: the first check completed');

        $this->at($afterRequest);
        $this->grantConsentAgain($id);
        $confirmed = Carbon::parse((string) DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', 'investments')->value('confirmed_at'));
        $this->assertSame($this->t0->getTimestamp() + $afterRequest, $confirmed->getTimestamp(), 'premise: the confirmation time');

        $this->at(3601);
        $this->runInvestmentCheck();
        $this->assertSame($expectedAsked, $this->asked());
    }

    /** @return array<string, array{0: int, 1: int}> */
    public static function memoSeconds(): array
    {
        return ['a grant in the second the refusal was answered' => [0, 1], 'a grant one second later' => [1, 2]];
    }

    #[Test]
    #[DataProvider('memoSeconds')]
    public function a_consent_granted_in_the_second_the_refusal_was_answered_does_not_lift_the_hold_and_one_second_later_does(int $afterAnswer, int $expectedAsked): void
    {
        $id = $this->consentedLink();
        $this->holdings = PlaidResponses::error('ITEM_ERROR', 'ADDITIONAL_CONSENT_REQUIRED', null, 400);
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked(), 'premise: the first request was refused');
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'investments')->first();
        $this->assertNotNull($memo, 'premise: the refusal was remembered');
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $memo->answered_at)->getTimestamp(), 'premise: answered in the claim\'s second');

        $this->holdings = $this->fullHoldingsAnswer();
        $this->at($afterAnswer);
        $this->grantConsentAgain($id);

        $this->at(3601);
        $this->runInvestmentCheck();
        $this->assertSame($expectedAsked, $this->asked());
    }

    #[Test]
    public function a_check_that_has_moved_within_its_bound_counts_as_running_up_to_the_second_before_the_bound_and_not_at_it(): void
    {
        $id = $this->consentedLink();
        // 1234 entries are three pages; the first page's answer takes the clock 3500 s forward.
        $entries = [];
        for ($i = 1; $i <= 1234; $i++) {
            $entries[] = PlaidResponses::investmentTransaction('itx-'.$i, 'acc-brokerage', 'sec-fund', '2026-12-01', ['amount' => 100 + $i]);
        }
        $this->entries = $entries;
        $this->advanceClockWhenAnswered(self::INVESTMENT_TRANSACTIONS_PATH, 3500);
        $killed = false;
        Event::listen(TransactionCommitted::class, function () use (&$killed, $id): void {
            if ($killed) {
                return;
            }
            $row = DB::table('plaid_investment_checks')->where('plaid_item_id', $id)->first();
            if ($row !== null && (int) $row->next_offset === 500) {
                $killed = true;
                throw new RuntimeException('the run was killed after page one');
            }
        });

        $this->runInvestmentCheck();

        $this->assertTrue($killed, 'premise: the run was killed after the first page was recorded');
        $row = $this->checkRow($id);
        $this->assertSame('requesting', $row['state'], 'premise: the check is in progress');
        $progressAt = Carbon::parse((string) $row['progress_at'])->getTimestamp();
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $row['requested_at'])->getTimestamp(), 'premise: claimed at T0');
        $this->assertSame($this->t0->getTimestamp() + 3500, $progressAt, 'premise: the page moved it 3500 s on');
        $bound = (int) config('plaid-integration.investments_transactions_timeout_seconds') + (int) config('plaid-integration.investments_http_connect_timeout_seconds') + 60;
        $asked = $this->asked();

        $this->travelTo(Carbon::createFromTimestampUTC($progressAt + $bound - 1));
        $this->runInvestmentCheck();
        $this->assertSame($asked, $this->asked(), 'one second before the bound: the check is still running, nothing is asked');

        $this->travelTo(Carbon::createFromTimestampUTC($progressAt + $bound));
        $this->runInvestmentCheck();
        $this->assertSame($asked + 1, $this->asked(), 'at the bound it has not moved for long enough: the next claim reads on');
    }

    // ------------------------------------------------------------------ the provisional first read and the monthly full read

    /** @return array<string, array{0: int, 1: bool}> */
    public static function settleSeconds(): array
    {
        return ['a second before seven days' => [-1, false], 'exactly seven days' => [0, true]];
    }

    #[Test]
    #[DataProvider('settleSeconds')]
    public function the_history_settles_at_the_first_complete_full_read_on_or_after_seven_days_and_not_a_second_before(int $offset, bool $settles): void
    {
        $id = $this->consentedLink();
        $this->runInvestmentCheck();
        $row = $this->checkRow($id);
        $this->assertNotNull($row['first_complete_at'], 'premise: the first read completed');
        $this->assertNull($row['history_settled_at'], 'premise: not settled by the first read');
        $this->assertSame($this->utc($this->t0->copy()->subMonthsNoOverflow(24)), $this->pageRequests()[0]['start_date'], 'premise: the first read asked the full window');

        $this->at(7 * self::DAY + $offset);
        $this->runInvestmentCheck();

        $requests = $this->pageRequests();
        $this->assertCount(2, $requests, 'premise: the check read');
        $this->assertSame($this->utc($this->t0->copy()->addSeconds(7 * self::DAY + $offset)->subMonthsNoOverflow(24)), $requests[1]['start_date'], 'an unsettled link reads the full window');
        $row = $this->checkRow($id);
        $this->assertSame($settles, $row['history_settled_at'] !== null, $settles ? 'settled by the read at +7 days' : 'not settled a second before');
        if ($settles) {
            $this->assertSame(Carbon::now()->getTimestamp(), Carbon::parse((string) $row['history_settled_at'])->getTimestamp());
        }
    }

    /** @return array<string, array{0: int, 1: bool}> */
    public static function fullReadSeconds(): array
    {
        return ['exactly thirty days after the full read' => [0, false], 'one second more' => [1, true]];
    }

    #[Test]
    #[DataProvider('fullReadSeconds')]
    public function the_narrow_window_is_read_until_exactly_thirty_days_after_the_last_full_read_and_the_first_check_after_it_reads_in_full(int $after, bool $full): void
    {
        $id = $this->consentedLink();
        $this->runInvestmentCheck();
        $this->at(7 * self::DAY);
        $this->runInvestmentCheck();
        $row = $this->checkRow($id);
        $this->assertNotNull($row['history_settled_at'], 'premise: the history settled');
        $lastFull = Carbon::parse((string) $row['last_full_read_at']);
        $this->assertSame($this->t0->getTimestamp() + 7 * self::DAY, $lastFull->getTimestamp(), 'premise: the settling read was a full one');
        $through = substr((string) $row['complete_through'], 0, 10);
        $this->assertSame('2026-12-13', $through, 'premise: read through the day of the settling read');

        $this->travelTo($lastFull->copy()->addDays(30)->addSeconds($after));
        $this->runInvestmentCheck();

        $requests = $this->pageRequests();
        $this->assertCount(3, $requests, 'premise: the check read');
        $row = $this->checkRow($id);
        if ($full) {
            $this->assertSame($this->utc(Carbon::now()->subMonthsNoOverflow(24)), $requests[2]['start_date'], 'the full window');
            $this->assertSame(Carbon::now()->getTimestamp(), Carbon::parse((string) $row['last_full_read_at'])->getTimestamp(), 'and the full read time moved');
        } else {
            $this->assertSame('2026-11-13', $requests[2]['start_date'], 'the narrow window: the day read through minus 30 days');
            $this->assertSame($lastFull->getTimestamp(), Carbon::parse((string) $row['last_full_read_at'])->getTimestamp(), 'the full read time did not move');
        }
    }

    #[Test]
    public function a_read_accepted_with_a_gap_never_settles_the_history_even_after_the_settle_days(): void
    {
        $id = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-cadence', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet(PlaidResponses::investmentAccountList())['body']]);
        $server->bind($this->app, 10.0);
        $today = $this->t0->toDateString();
        $clean = ['mode' => 'investment_transactions', 'anchor' => $today, 'total' => 1234];
        $shifted = $clean + ['shift_after_page' => 1];
        $server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, $clean, $shifted, $clean, $shifted, $clean, $shifted, $clean, $shifted);

        foreach ([0, 3601, 7202] as $second) {
            $this->at($second);
            $this->runInvestmentCheck();
        }
        $row = $this->checkRow($id);
        $this->assertNotNull($row['gap_noted_at'], 'premise: the third incomplete read was accepted');
        $this->assertNull($row['history_settled_at']);
        $first = Carbon::parse((string) $row['first_complete_at']);

        // The next daily check is again incomplete, accepted at once, on a day past the settle days.
        $this->travelTo($first->copy()->addDays(7));
        $this->runInvestmentCheck();
        $row = $this->checkRow($id);
        $this->assertNotNull($row['last_full_read_at'], 'premise: that was a full read');
        $this->assertSame(Carbon::now()->getTimestamp(), Carbon::parse((string) $row['last_full_read_at'])->getTimestamp(), 'premise: the accepted read was made at +7 days');
        $this->assertNull($row['history_settled_at'], 'an accepted read never settles the history');
    }
}
