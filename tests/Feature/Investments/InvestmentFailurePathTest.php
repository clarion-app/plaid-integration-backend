<?php

namespace Tests\Feature\Investments;

use ClarionApp\PlaidIntegration\Events\PlaidInvestmentsChanged;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\InvestmentCases;
use Tests\TestCase;

/**
 * Each Plaid answer to /investments/holdings/get and to a page of
 * /investments/transactions/get, produced by the package's real Guzzle client
 * against the local Plaid stand-in, never by a hand-written error string
 * (research R7 "Proven through the real client", G11 to G15, FR-021 to
 * FR-026, FR-035, SC-006). The command under test is the real
 * `plaid:check-investments`; downloads are real jobs run by a real worker.
 *
 * Already pinned elsewhere and not repeated here: the memo periods of plan,
 * institution and consent answers under hourly downloads
 * (InvestmentCallsBudgetTest::holdsOffFor), the memo measured from the claim
 * (InvestmentCallsBudgetTest::the_memo_is_measured_from_the_claim_plus_one_second_not_from_the_answer),
 * four requests a day at most (InvestmentCallsBudgetTest::a_temporary_failure_every_time_...)
 * and a failing page 2 or 3 resumed at its offset
 * (InvestmentPagingTest::a_failure_on_a_page_keeps_the_pages_before_it_...).
 */
class InvestmentFailurePathTest extends TestCase
{
    use FailsInvestments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpInvestmentLink();
    }

    public static function storedKindCases(): array
    {
        return InvestmentCases::names(['unavailable', 'keys', 'temporary', 'not_ready']);
    }

    public static function failedCases(): array
    {
        return InvestmentCases::names(['keys', 'temporary', 'not_ready']);
    }

    public static function linkCases(): array
    {
        return InvestmentCases::names(['link']);
    }

    /** Every case on each of the transactions pages the failure can come on. */
    public static function transactionsPageCases(): array
    {
        $out = [];
        foreach (array_keys(InvestmentCases::table()) as $name) {
            foreach ([1, 3] as $page) {
                $out["{$name} on page {$page}"] = [$name, $page];
            }
        }

        return $out;
    }

    public static function malformedTotals(): array
    {
        return InvestmentCases::malformedTotals();
    }

    /** @return array<string, mixed> the link's status fields as the owner lists them */
    private function listedLink(): array
    {
        return array_intersect_key(
            $this->investmentLinkOf($this->owner, $this->itemId),
            array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed', 'consented_products', 'consented_products_at'])
        );
    }

    /** What GET /investments lists, without the times of the transactions part. */
    private function listedHoldings(): array
    {
        return array_map(function (array $account) {
            unset($account['transactions_received_at']);

            return $account;
        }, $this->listInvestments($this->owner)['data']);
    }

    private function retryAtOf(object $memo): int
    {
        return Carbon::parse((string) $memo->retry_at)->getTimestamp();
    }

    #[Test]
    public function the_stand_ins_plaid_shaped_answers_produce_holdings_and_transactions_through_the_real_client(): void
    {
        $this->observe();

        $this->firstSuccessfulCheck();

        $requests = $this->standInRequestsFor(self::HOLDINGS_PATH);
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $requests[0]['body']['access_token'] ?? null, 'the real client sent the link\'s access token');
        $this->assertSame(200, $requests[0]['status']);
        $view = $this->investmentView();
        $this->assertSame(['current', null, null, null, self::zulu($this->t0), self::zulu($this->t0), self::zulu($this->t0), null, false], array_values($view));
        $check = $this->checkRow();
        $this->assertSame(['idle', 'ok', null, null], [$check->state, $check->outcome, $check->message, $check->last_error_code]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a success keeps no memo');
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();
    }

    /** G11 to G15, FR-021, US6.1 to US6.5: each holdings answer, as the owner sees it, and what it leaves untouched. */
    #[DataProvider('storedKindCases')]
    #[Test]
    public function each_holdings_answer_gives_its_sentence_and_changes_only_the_check_row_and_the_memo(string $name): void
    {
        $case = InvestmentCases::table()[$name];
        $this->observe();
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY);
        $this->travelTo($t1);
        $baselineCheck = (array) $this->checkRow();
        $before = $this->investmentRows();
        $holdingsBefore = $this->listedHoldings();
        $statusBefore = $this->listedLink();
        $transactionsBefore = $this->transactionsBody();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $recordBefore = $this->recordOf($this->itemId);
        $holdingsRequests = $this->holdingsAsked();
        $pagesBefore = $this->pagesAsked();
        $this->recorder->reset();

        $this->bindHoldingsFailure($case);
        $this->runInvestmentCheck();

        // One holdings request, or none at all for a refused port; the transactions follow only a temporary failure.
        $this->assertSame($holdingsRequests + ($case['behaviour'] === null ? 0 : 1), $this->holdingsAsked(), 'the real client sent one request to the stand-in');
        $this->assertStandInAnswerCarriedTheText($case, self::HOLDINGS_PATH);
        $this->assertSame($pagesBefore + ($case['proceeds'] ? 1 : 0), $this->pagesAsked(), $case['proceeds'] ? 'the transactions are still read' : 'no transactions request follows');

        // The sentence the owner sees.
        $view = $this->investmentView();
        $this->assertSame($case['state'], $view['state'], "state for {$name}");
        $this->assertSame($case['reason'], $view['reason'], "reason for {$name}");
        $this->assertSame($case['sentence'][0], $view['message'], "the sentence for {$name}");
        $this->assertLessThanOrEqual(255, mb_strlen((string) $view['message']));
        $this->assertSame(in_array($case['kind'], ['keys', 'temporary'], true) ? 'holdings' : null, $view['failed_part'], 'the failed part');
        $this->assertSame(self::zulu($this->t0), $view['holdings_received_at'], 'holdings_received_at stays the last success time');
        $this->assertSame(self::zulu($case['proceeds'] ? $t1 : $this->t0), $view['transactions_received_at'], 'the transactions part has its own time');
        $this->assertSame(self::zulu($this->t0), $view['checked_at'], 'checked_at stays the last complete check');
        $nextCheck = in_array($case['memo'], ['plan', 'institution'], true) ? self::zulu($t1->copy()->addSeconds($case['hours'] * 3600 + 1)) : null;
        $this->assertSame($nextCheck, $view['next_check_at'], 'next_check_at is the memo\'s retry_at for a plan or institution answer, absent otherwise');
        $this->assertSame($case['offered'], $view['consent_offered'], "consent action offered for {$name}");
        $screen = $this->investmentsScreenLink();
        unset($screen['item_id'], $screen['institution_name']);
        $this->assertSame($view, $screen, 'GET /investments says what the Links screen says');

        // The stored outcome.
        $check = $this->checkRow();
        $expectedOutcome = $case['proceeds'] ? ($case['kind'] === 'not_ready' ? 'not_ready' : 'partial') : $case['outcome'];
        $this->assertSame('idle', $check->state);
        $this->assertSame($expectedOutcome, $check->outcome, "outcome for {$name}");
        $this->assertSame($case['sentence'][0], $check->message);
        $this->assertSame($case['code'], $check->last_error_code);
        $this->assertSame($t1->getTimestamp(), Carbon::parse((string) $check->requested_at)->getTimestamp(), 'requested_at is the claim');
        $this->assertSame($baselineCheck['completed_at'], $check->completed_at, 'the check row keeps the last complete time');

        // The memo: only "not available" makes one, from the claim plus one second.
        $memo = $this->memoRow();
        if ($case['memo'] === null) {
            $this->assertNull($memo, 'no other answer is remembered');
            $this->assertSame(0, DB::table('plaid_action_memos')->count());
        } else {
            $this->assertNotNull($memo, 'a not-available answer is remembered');
            $this->assertSame($case['memo'], $memo->kind);
            $this->assertSame($case['sentence'][0], $memo->message);
            $this->assertSame($case['code'], $memo->last_error_code);
            $this->assertSame($t1->getTimestamp() + $case['hours'] * 3600 + 1, $this->retryAtOf($memo), 'retry_at is requested_at + the period + 1 s');
        }

        // Stored data, the link, the record and the other screens: unchanged.
        $after = $this->investmentRows();
        $this->assertSame($before['plaid_investment_accounts'], $after['plaid_investment_accounts'], 'the stored holdings are byte-identical');
        $this->assertSame($before['plaid_liabilities'], $after['plaid_liabilities'], 'stored liabilities are byte-identical');
        $this->assertSame($this->withoutTimes($before['plaid_investment_transactions']), $this->withoutTimes($after['plaid_investment_transactions']), 'the stored investment transactions are as they were');
        $this->assertSame($this->withoutTimes($before['plaid_securities'], ['created_at', 'updated_at', 'described_at']), $this->withoutTimes($after['plaid_securities'], ['created_at', 'updated_at', 'described_at']), 'the securities are as they were');
        $this->assertSame(
            array_column($before['plaid_investment_receipts'], 'holdings_received_at', 'id'),
            array_column($after['plaid_investment_receipts'], 'holdings_received_at', 'id'),
            'no failed holdings request moves a holdings time'
        );
        $this->assertSame($holdingsBefore, $this->listedHoldings(), 'every account\'s holdings are still served as they were');
        $this->assertSame($statusBefore, $this->listedLink(), 'the link\'s status, message and record are as they were');
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link\'s sync state, row, cursor, accounts and transactions are byte-identical');
        $this->assertSame($recordBefore, $this->recordOf($this->itemId), 'the record of consented products is never written from an investment answer');
        $this->assertSame($transactionsBefore, $this->transactionsBody(), 'GET /transactions is byte-identical');
        $sync = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $sync->status, 'the link is never stopped by an investment answer');
        $this->assertNotSame('transactions_unavailable', $sync->attention_reason, 'ErrorCatalog\'s unavailable outcome is never reached');

        // Announced to open screens, never as a link change.
        $announced = $this->broadcastsOf(PlaidInvestmentsChanged::class);
        $this->assertNotEmpty($announced, 'the open screens are told');
        $this->assertSame(array_fill(0, count($announced), ['item_id' => $this->itemId]), $announced, 'only the link id is announced');
        $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class), 'the link did not change');

        // Nothing of Plaid's text, a token or a key anywhere; every column within its bound.
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();
        $this->assertNoFailedJobs();
    }

    /** SC-006, FR-021: the answer never breaks the link's ordinary download, and Refresh still works. */
    #[DataProvider('storedKindCases')]
    #[Test]
    public function refresh_still_works_right_after_and_the_download_succeeds(string $name): void
    {
        $case = InvestmentCases::table()[$name];
        $this->firstSuccessfulCheck();
        $this->travelTo($this->t0->copy()->addSeconds(self::DAY));
        $this->bindHoldingsFailure($case);
        $this->runInvestmentCheck();
        $this->assertSame($this->t0->getTimestamp() + self::DAY, Carbon::parse((string) $this->checkRow()->requested_at)->getTimestamp(), 'premise: the failing request was made');
        $transactionsBefore = $this->transactionsBody();

        $this->scriptDownloads('cursor-after-refresh');
        $this->bindStandIn();
        $this->travel(1)->minutes();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $state->status);
        $this->assertSame('cursor-after-refresh', $state->cursor, 'the download the Refresh queued ran and succeeded');
        $this->assertSame($transactionsBefore, $this->transactionsBody(), 'and changed no transaction');
    }

    /** G15, FR-021: a failure keeps stored detail, is not retried before the hour and a success afterwards clears it. */
    #[DataProvider('failedCases')]
    #[Test]
    public function a_failed_answer_keeps_the_detail_and_is_not_retried_before_the_hour(string $name): void
    {
        $case = InvestmentCases::table()[$name];
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY);
        $this->travelTo($t1);
        $this->bindHoldingsFailure($case);
        $this->runInvestmentCheck();
        $this->assertNotSame('ok', $this->checkRow()->outcome, 'premise: the answer failed as the case says');
        $holdingsBefore = $this->rows('plaid_investment_accounts');
        $this->standInSuccess();
        $before = $this->holdingsAsked();

        for ($second = 300; $second <= 3600; $second += 300) {
            $this->travelTo($t1->copy()->addSeconds($second));
            $this->runInvestmentCheck();
        }
        $this->assertSame($before, $this->holdingsAsked(), 'nothing is asked inside the hour, at +3600 s included');
        $this->assertSame($holdingsBefore, $this->rows('plaid_investment_accounts'), 'the stored holdings are untouched meanwhile');

        $this->travelTo($t1->copy()->addSeconds(3601));
        $this->runInvestmentCheck();
        $this->assertSame($before + 1, $this->holdingsAsked(), 'asked once right after the hour');
        $this->assertSame('ok', $this->checkRow()->outcome);
        $view = $this->investmentView();
        $this->assertSame(['current', null, null], [$view['state'], $view['message'], $view['failed_part']]);
        $this->assertSame(self::zulu($t1->copy()->addSeconds(3601)), $view['holdings_received_at']);
    }

    /** G12, FR-022: no investment accounts is a success with no section, not a failure. */
    #[Test]
    public function a_no_investment_accounts_answer_is_a_success_with_no_detail_and_the_routine_cadence(): void
    {
        $case = InvestmentCases::table()['no accounts NO_INVESTMENT_ACCOUNTS'];
        $this->observe();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $this->bindHoldingsFailure($case);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->holdingsAsked(), 'the real client sent one request to the stand-in');
        $this->assertSame(0, $this->pagesAsked(), 'the transactions are not asked: Plaid gives the same answer for both');
        $this->assertStandInAnswerCarriedTheText($case, self::HOLDINGS_PATH);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'no_accounts', null, null], [$check->state, $check->outcome, $check->message, $check->last_error_code]);
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $check->completed_at)->getTimestamp(), 'the check counts as answered');
        $view = $this->investmentView();
        $this->assertSame(['current', null, null, null, self::zulu($this->t0), null, false], [$view['state'], $view['reason'], $view['failed_part'], $view['message'], $view['checked_at'], $view['next_check_at'], $view['consent_offered']], 'no failure sentence');
        $this->assertNull($view['holdings_received_at'], 'no holdings were ever received');
        $accounts = $this->listInvestments($this->owner)['data'];
        $this->assertNotEmpty($accounts, 'premise: the link\'s investment accounts are listed');
        foreach ($accounts as $account) {
            $this->assertSame([[], null, null, false], [$account['holdings'], $account['holdings_received_at'], $account['transactions_received_at'], $account['holdings_truncated']], 'no account shows holdings or a time');
        }
        $this->assertSame(0, DB::table('plaid_investment_accounts')->count());
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'nothing is remembered');
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link is untouched');
        $this->assertSame([['item_id' => $this->itemId]], $this->broadcastsOf(PlaidInvestmentsChanged::class));
        $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class));
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();

        // With no memo present, no memo delete is issued (a delete of a missing row takes a gap lock).
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, 'plaid_investment_checks')), 'premise: the listener saw the check\'s own writes');
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => preg_match('/delete\s+from\s+["`]?plaid_action_memos/i', $sql) === 1)), 'no memo delete was issued');

        // The next request is the routine one, a day later, and not before.
        for ($hour = 1; $hour <= 23; $hour++) {
            $this->travelTo($this->t0->copy()->addHours($hour));
            $this->runInvestmentCheck();
        }
        $this->travelTo($this->t0->copy()->addSeconds(self::DAY - 1));
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsAsked(), 'nothing is asked before the routine day');
        $this->standInSuccess();
        $this->travelTo($this->t0->copy()->addSeconds(self::DAY));
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->holdingsAsked(), 'asked at the routine 24 hours');
        $this->assertNotEmpty(DB::table('plaid_investment_accounts')->get());
    }

    /** D27: a "no accounts" answer is a success, so it forgets a memo that a grant has lifted. */
    #[Test]
    public function a_no_investment_accounts_answer_forgets_the_memo(): void
    {
        $this->bindHoldingsFailure(InvestmentCases::table()['plan INVALID_PRODUCT']);
        $this->runInvestmentCheck();
        $this->assertNotNull($this->memoRow(), 'premise: remembered');
        $this->travel(61)->minutes();
        DB::table('plaid_consent_steps')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'plaid_item_id' => $this->itemId, 'user_id' => (string) $this->owner->id,
            'product' => 'investments', 'state' => 'idle', 'started_at' => Carbon::now()->subMinute(), 'confirm_attempts' => 1,
            'confirmed_at' => Carbon::now(), 'outcome' => 'granted', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $this->bindHoldingsFailure(InvestmentCases::table()['no accounts NO_INVESTMENT_ACCOUNTS']);

        $this->runInvestmentCheck();

        $this->assertSame(2, $this->holdingsAsked(), 'premise: the lifted memo let the request through');
        $this->assertSame('no_accounts', $this->checkRow()->outcome);
        $this->assertNull($this->memoRow(), 'the memo is forgotten');
        $this->assertSame('current', $this->investmentView()['state']);
    }

    /** G13, FR-021: a refusal for missing consent shows the consent sentence, offers the action although the record includes the product, and a granted step lets the next run ask straight away. */
    #[Test]
    public function a_refusal_for_missing_consent_offers_the_step_and_a_granted_step_lets_the_next_run_ask(): void
    {
        $case = InvestmentCases::table()['consent ADDITIONAL_CONSENT_REQUIRED'];
        $this->bindHoldingsFailure($case);
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsAsked(), 'premise: the first request was made');
        $this->assertSame('consent', $this->memoRow()?->kind, 'premise: the refusal is remembered as consent');
        $this->assertSame('investments,transactions', $this->recordOf($this->itemId)[0], 'premise: the record still names investments (only a health check or a consent writes it)');
        $view = $this->investmentView();
        $this->assertSame(['not_consented', null, InvestmentCases::CONSENT, true], [$view['state'], $view['reason'], $view['message'], $view['consent_offered']]);

        // The owner goes to Link an hour later; the stand-in now grants and answers with detail.
        $this->travel(61)->minutes();
        $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
        $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['investments', 'transactions']]);
        $this->standInSuccess();

        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'investments']);
        $start->assertOk();
        $this->assertSame('link-sandbox-consent-1', $start->json('link_token'), 'the start is 200, not 409 already_consented');
        $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'investments']);
        $finish->assertOk();
        $this->assertSame('granted', $finish->json('consent.outcome'));
        $this->assertFalse($this->investmentView()['consent_offered'], 'the action is no longer offered');

        // The next run asks once, not 24 hours later.
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->holdingsAsked(), 'exactly one request at the next run');
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->holdingsAsked(), 'and not another');
        $view = $this->investmentView();
        $this->assertSame(['current', null, false], [$view['state'], $view['message'], $view['consent_offered']]);
        $this->assertNull($this->memoRow(), 'the success deleted the memo');
        $this->assertNotEmpty(DB::table('plaid_investment_accounts')->get());
    }

    /** G14, FR-021: an answer that describes the link changes it exactly as a download receiving it, and announces it. */
    #[DataProvider('linkCases')]
    #[Test]
    public function an_answer_that_describes_the_link_gives_the_state_a_download_gives_and_announces_it(string $name): void
    {
        $case = InvestmentCases::table()[$name];
        // A second link whose download receives the same answer, made before the stand-in is bound.
        $this->plaid->bind($this->app);
        $second = $this->linkInvestmentsLink($this->owner, $this->plaid, 'second');
        $this->server->scriptFor('/transactions/sync', $case['behaviour']);
        $this->server->scriptFor('/accounts/get', $case['behaviour']);
        $this->bindStandIn();
        $this->requestSync($second);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertNotSame('active', PlaidItemSyncState::where('plaid_item_id', $second)->sole()->status, 'premise: the download of the second link met the answer');

        $this->observe();
        $this->scriptDownloads();
        $this->firstSuccessfulCheck();
        $t1 = Carbon::now()->addSeconds(self::DAY);
        $this->travelTo($t1);
        $this->recorder->reset();
        $before = $this->investmentRows();

        $this->bindHoldingsFailure($case);
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->holdingsAsked());
        $this->assertSame(1, $this->pagesAsked(), 'no transactions request follows a link answer');
        $this->assertStandInAnswerCarriedTheText($case, self::HOLDINGS_PATH);

        // The same state, sentence and retry schedule a download receives.
        $problem = function (string $id): array {
            $state = PlaidItemSyncState::where('plaid_item_id', $id)->sole();

            return [
                'status' => $state->status, 'attention_reason' => $state->attention_reason, 'last_error_code' => $state->last_error_code,
                'last_error_message' => $state->last_error_message, 'retry_count' => $state->retry_count, 'next_retry_at' => $state->next_retry_at,
                'secrets' => $this->secretCount($id),
            ];
        };
        $this->assertNotSame('active', $problem($this->itemId)['status'], 'the link changed state');
        $this->assertSame($problem($second), $problem($this->itemId), 'status, attention reason, message, retry schedule and secret equal what a download writes');
        $view = fn (string $id) => array_intersect_key($this->investmentLinkOf($this->owner, $id), array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed']));
        $this->assertSame($view($second), $view($this->itemId), 'the owner sees the same status, reason and message');

        // The screen: paused; the check row carries the link's own sentence.
        $investments = $this->investmentView();
        $this->assertSame([$case['state'], $case['sentence'][0], $case['offered']], [$investments['state'], $investments['message'], $investments['consent_offered']]);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'link_error', $case['code']], [$check->state, $check->outcome, $check->last_error_code]);
        $this->assertSame($problem($second)['last_error_message'], $check->message, 'the check row holds the link\'s own sentence');
        $this->assertNotSame('', (string) $check->message);
        $this->assertNull($this->memoRow(), 'no memo');
        $this->assertSame($before['plaid_investment_accounts'], $this->investmentRows()['plaid_investment_accounts'], 'stored holdings are untouched');

        // One announcement of the link, and the investments announcement.
        $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'one PlaidItemStatusChanged for the link');
        $this->assertNotEmpty($this->broadcastsOf(PlaidInvestmentsChanged::class, $this->itemId));
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();

        // The link is no longer asked, however long it waits (paused).
        $asked = $this->holdingsAsked();
        $this->travelTo($t1->copy()->addDays(3));
        $this->runInvestmentCheck();
        $this->assertSame($asked, $this->holdingsAsked(), 'a link that cannot download is not asked');
    }

    /**
     * US6.6, FR-021, FR-023: holdings arrive and a page of transactions
     * fails, on the first page and on the third. The holdings are kept with
     * their own time; the failure names the transactions.
     */
    #[DataProvider('transactionsPageCases')]
    #[Test]
    public function a_failing_transactions_page_keeps_the_holdings_and_the_pages_before_it_and_names_the_part(string $name, int $page): void
    {
        $case = InvestmentCases::table()[$name];
        $this->observe();
        $this->bindTransactionsFailure($case, $page);
        $snapshot = $this->linkSnapshot($this->itemId);
        $linkBefore = ['sync_state' => $snapshot['sync_state'], 'item' => $snapshot['item'], 'cursor' => $snapshot['cursor']];
        $this->recorder->reset();

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->holdingsAsked(), 'one holdings request');
        $this->assertSame($page - ($case['behaviour'] === null ? 1 : 0), $this->pagesAsked(), 'the stand-in saw every page that was asked (a refused connection never reaches it)');
        $this->assertStandInAnswerCarriedTheText($case, self::INVESTMENT_TRANSACTIONS_PATH);

        $holdings = DB::table('plaid_investment_accounts')->get();
        $this->assertNotEmpty($holdings, 'the holdings that arrived are stored');
        $this->assertSame(($page - 1) * 500, DB::table('plaid_investment_transactions')->count(), 'the pages before the failure are kept');
        $view = $this->investmentView();
        $this->assertSame(self::zulu($this->t0), $view['holdings_received_at'], 'the holdings have their own last-updated time');
        $this->assertNull($view['transactions_received_at'], 'the transactions part was never received');

        $check = $this->checkRow();
        $kind = $case['kind'];
        if ($kind === 'no_accounts') {
            $this->assertSame('no_accounts', $check->outcome);
            $this->assertSame(['current', null, null], [$view['state'], $view['message'], $view['failed_part']], 'no failure is shown');
        } elseif ($kind === 'link') {
            $this->assertSame(['idle', 'link_error', $case['code']], [$check->state, $check->outcome, $check->last_error_code]);
            $this->assertSame(['paused', InvestmentCases::PAUSED_LINK], [$view['state'], $view['message']]);
            $this->assertNotSame('active', PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole()->status);
            $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'the link change is announced once');
        } elseif ($kind === 'unavailable') {
            $this->assertSame('unavailable', $check->outcome);
            $this->assertSame($case['state'], $view['state']);
            $this->assertSame($case['sentence'][1], $view['message']);
            $this->assertSame($case['offered'], $view['consent_offered']);
            $memo = $this->memoRow();
            $this->assertNotNull($memo, 'the refusal is remembered');
            $this->assertSame([$case['memo'], $case['code']], [$memo->kind, $memo->last_error_code]);
            $this->assertSame($this->t0->getTimestamp() + $case['hours'] * 3600 + 1, $this->retryAtOf($memo), 'from the claim plus one second');
        } elseif ($kind === 'not_ready') {
            $this->assertSame('not_ready', $check->outcome);
            $this->assertSame(['not_ready', InvestmentCases::NOT_READY, null], [$view['state'], $view['message'], $view['failed_part']]);
            $this->assertNull($this->memoRow(), 'a not-ready answer is not remembered');
        } else {
            $this->assertSame('failed', $check->outcome);
            $this->assertSame(['failed', $case['sentence'][1], 'transactions'], [$view['state'], $view['message'], $view['failed_part']], 'the sentence names the transactions');
            $this->assertSame('transactions', $check->failed_part);
            $this->assertSame($case['code'], $check->last_error_code);
            $this->assertNull($this->memoRow());
        }
        if (!in_array($kind, ['link'], true)) {
            $snapshot = $this->linkSnapshot($this->itemId);
            $this->assertSame($linkBefore, ['sync_state' => $snapshot['sync_state'], 'item' => $snapshot['item'], 'cursor' => $snapshot['cursor']], 'the link\'s sync state and row are untouched');
            $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class), 'no link change');
        }

        // The ordinary download still works and nothing is asked again before the next allowed check.
        if (!in_array($kind, ['link'], true)) {
            // Inside the hour for a failure; a no-accounts answer is a success, so its next check is the routine one, a day on.
            $asked = [$this->holdingsAsked(), $this->pagesAsked()];
            $this->travel($kind === 'no_accounts' ? 90 : 30)->minutes();
            $this->runInvestmentCheck();
            $this->assertSame($asked, [$this->holdingsAsked(), $this->pagesAsked()], $kind === 'no_accounts' ? 'nothing is asked again before the routine day' : 'no further request inside the hour');
        }
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();
        $this->assertNoFailedJobs();
    }

    /** US6.6: a later check that succeeds in holdings and fails in transactions shows the holdings' new time and the transactions' old one. */
    #[Test]
    public function holdings_get_their_own_time_when_only_the_transactions_part_fails(): void
    {
        $this->firstSuccessfulCheck();
        $t1 = $this->t0->copy()->addSeconds(self::DAY);
        $this->travelTo($t1);
        $this->bindTransactionsFailure(InvestmentCases::table()['API 500 INTERNAL_SERVER_ERROR'], 1, 30);

        $this->runInvestmentCheck();

        $view = $this->investmentView();
        $this->assertSame(['failed', InvestmentCases::UNREACHABLE['transactions'], 'transactions'], [$view['state'], $view['message'], $view['failed_part']]);
        $this->assertSame(self::zulu($t1), $view['holdings_received_at'], 'the holdings were updated now');
        $this->assertSame(self::zulu($this->t0), $view['transactions_received_at'], 'the transactions part keeps its own last success');
        $this->assertSame(30, DB::table('plaid_investment_transactions')->count(), 'the stored transactions are kept');
    }

    /** FR-021: both parts failing is one failure naming both, with the transactions sentence of the last. */
    #[Test]
    public function both_parts_failing_is_a_failure_naming_both(): void
    {
        $case = InvestmentCases::table()['API 500 INTERNAL_SERVER_ERROR'];
        $this->bindHoldingsFailure($case);
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, $case['behaviour']);

        $this->runInvestmentCheck();

        $this->assertSame([1, 1], [$this->holdingsAsked(), $this->pagesAsked()]);
        $view = $this->investmentView();
        $this->assertSame(['failed', 'both', InvestmentCases::UNREACHABLE['transactions']], [$view['state'], $view['failed_part'], $view['message']]);
        $this->assertSame('failed', $this->checkRow()->outcome);
    }

    /** C2: a total that is not an integer between 0 and 1,000,000 is a malformed answer: failed, nothing from it written, holdings kept. */
    #[DataProvider('malformedTotals')]
    #[Test]
    public function a_malformed_transactions_total_is_a_failure_with_the_plain_sentence_and_nothing_written(mixed $total): void
    {
        $this->observe();
        $this->server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, $this->transactionsAnswer(30) + ['total_raw' => $total]);
        $this->bindStandIn();

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->pagesAsked(), 'premise: the page was asked');
        $this->assertStringContainsString('"total_investment_transactions":', (string) $this->server->lastResponseBody(), 'premise: the answer carried a total');
        $check = $this->checkRow();
        $this->assertSame(['idle', 'failed', 'transactions'], [$check->state, $check->outcome, $check->failed_part]);
        $this->assertSame(InvestmentCases::PLAIN['transactions'], $check->message);
        $this->assertSame(0, DB::table('plaid_investment_transactions')->count(), 'nothing of the malformed answer is written');
        $this->assertNotEmpty(DB::table('plaid_investment_accounts')->get(), 'the holdings are kept');
        $view = $this->investmentView();
        $this->assertSame(['failed', 'transactions', InvestmentCases::PLAIN['transactions']], [$view['state'], $view['failed_part'], $view['message']]);
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();
    }

    /** C2: a currency code of 40 characters is cut to its column on securities, holdings and transactions; the check succeeds. */
    #[Test]
    public function a_forty_character_currency_code_is_cut_and_the_check_succeeds(): void
    {
        $this->standInSuccess(30, ['long_currency' => true]);
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, $this->transactionsAnswer(30) + ['long_currency' => true]);

        $this->runInvestmentCheck();

        $this->assertSame('ok', $this->checkRow()->outcome);
        $codes = array_merge(
            DB::table('plaid_securities')->pluck('currency_code')->all(),
            DB::table('plaid_investment_transactions')->pluck('currency_code')->all(),
        );
        $this->assertNotEmpty($codes);
        foreach ($codes as $code) {
            $this->assertLessThanOrEqual(16, mb_strlen((string) $code), 'a stored currency code fits its column');
        }
        $this->assertInvestmentColumnsWithinBounds();
    }
}
