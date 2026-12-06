<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidLiabilitiesChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LiabilityCases;
use Tests\TestCase;

/**
 * Each Plaid answer to /liabilities/get, produced by the package's real
 * Guzzle client against the local Plaid stand-in, never by a hand-written
 * error string (research R7 "Proven through the real client", G13 to G16,
 * G17 in part, FR-018, FR-019, FR-021, FR-022, FR-032, SC-005, quickstart
 * section 8). The command under test is the real `plaid:check-liabilities`;
 * downloads are real jobs run by a real worker.
 */
class LiabilityFailurePathTest extends TestCase
{
    use FailsLiabilities;

    private const HOURS_24 = 86400;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLiabilityLink();
    }

    public static function storedKindCases(): array
    {
        return LiabilityCases::names(['unavailable', 'keys', 'temporary']);
    }

    public static function memoCases(): array
    {
        return LiabilityCases::names(['unavailable']);
    }

    public static function failedCases(): array
    {
        return LiabilityCases::names(['keys', 'temporary']);
    }

    public static function linkCases(): array
    {
        return LiabilityCases::names(['link']);
    }

    public static function planAndInstitutionCases(): array
    {
        return [
            'plan INVALID_PRODUCT'               => ['plan INVALID_PRODUCT'],
            'institution PRODUCTS_NOT_SUPPORTED' => ['institution PRODUCTS_NOT_SUPPORTED'],
        ];
    }

    /** One successful request at T0 through the real client, so detail is stored. */
    private function storeFirstDetail(): void
    {
        $this->standInSuccess();
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'premise: one request reached the stand-in');
        $this->assertSame('ok', $this->checkRow()->outcome, 'premise: the first answer was stored');
        $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'premise: three liabilities are stored');
    }

    /** @return array<string, mixed> the link's status fields as the owner lists them */
    private function listedLink(): array
    {
        return array_intersect_key(
            $this->listedItem($this->owner, $this->itemId),
            array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed', 'consented_products', 'consented_products_at'])
        );
    }

    /** @return list<array> the accounts of the link as the owner lists them, liability sections included */
    private function listedAccounts(): array
    {
        return $this->listedItem($this->owner, $this->itemId)['accounts'];
    }

    /** Insert a consent step of the link as the step's own writer leaves it. */
    private function seedStep(string $outcome, Carbon $confirmedAt): void
    {
        DB::table('plaid_consent_steps')->insert([
            'id'               => (string) Str::uuid(),
            'plaid_item_id'    => $this->itemId,
            'user_id'          => (string) $this->owner->id,
            'product'          => 'liabilities',
            'state'            => 'idle',
            'started_at'       => $confirmedAt->copy()->subMinute(),
            'confirm_attempts' => 1,
            'confirmed_at'     => $confirmedAt,
            'outcome'          => $outcome,
            'created_at'       => $confirmedAt,
            'updated_at'       => $confirmedAt,
        ]);
    }

    #[Test]
    public function the_stand_ins_plaid_shaped_answer_produces_detail_through_the_real_client(): void
    {
        $this->observe();
        $this->standInSuccess();

        $this->runLiabilityCheck();

        $requests = $this->standInLiabilityRequests();
        $this->assertCount(1, $requests, 'one request reached the stand-in');
        $this->assertSame('/liabilities/get', $requests[0]['path']);
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $requests[0]['body']['access_token'] ?? null, 'the real client sent the link\'s access token');
        $this->assertSame(200, $requests[0]['status']);

        $accounts = $this->listedAccounts();
        $kinds = [];
        foreach (['acc-card', 'acc-student', 'acc-mortgage', 'acc-checking'] as $plaidId) {
            $account = $this->accountOf($this->listedItem($this->owner, $this->itemId), $this->owner, $plaidId);
            $this->assertArrayHasKey('liability', $account);
            $kinds[$plaidId] = $account['liability']['kind'] ?? null;
        }
        $this->assertSame(['acc-card' => 'credit', 'acc-student' => 'student', 'acc-mortgage' => 'mortgage', 'acc-checking' => null], $kinds);
        $this->assertCount(4, $accounts);

        $view = $this->liabilityView();
        $this->assertSame(['current', null, null, self::zulu($this->t0), self::zulu($this->t0), null, false], array_values($view));
        $check = $this->checkRow();
        $this->assertSame(['idle', 'ok', null, null], [$check->state, $check->outcome, $check->message, $check->last_error_code]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a success keeps no memo');
        $this->assertNothingForbidden($this->liabilitySurfaces());
        $this->assertLiabilityColumnsWithinBounds();
    }

    /** G13 to G15, FR-018, FR-021: each answer, as the owner sees it, and what it leaves untouched. */
    #[DataProvider('storedKindCases')]
    #[Test]
    public function each_answer_gives_its_sentence_and_changes_only_the_check_row_and_the_memo(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        $this->observe();
        $this->storeFirstDetail();
        $t1 = $this->t0->copy()->addSeconds(self::HOURS_24);
        $this->travelTo($t1);
        $baselineCheck = (array) $this->checkRow();
        $liabilitiesBefore = $this->rows('plaid_liabilities');
        $accountsBefore = $this->listedAccounts();
        $statusBefore = $this->listedLink();
        $transactionsBefore = $this->transactionsBody();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $recordBefore = $this->recordOf($this->itemId);
        $requestsBefore = count($this->standInLiabilityRequests());
        $this->recorder->reset();

        $this->bindFailure($case);
        $this->runLiabilityCheck();

        // One request, or none at all for a refused port.
        $this->assertCount($requestsBefore + ($case['behaviour'] === null ? 0 : 1), $this->standInLiabilityRequests(), 'the real client sent one request to the stand-in');
        $this->assertStandInAnswerCarriedTheText($case);

        // The sentence the owner sees.
        $view = $this->liabilityView();
        $this->assertSame($case['state'], $view['state'], "state for {$name}");
        $this->assertSame($case['reason'], $view['reason'], "reason for {$name}");
        $this->assertSame($case['message'], $view['message'], "the sentence for {$name}");
        $this->assertLessThanOrEqual(255, mb_strlen((string) $view['message']));
        $this->assertSame(self::zulu($this->t0), $view['received_at'], 'received_at stays the last success time');
        $this->assertSame(self::zulu($this->t0), $view['checked_at'], 'checked_at stays the last success time');
        $nextCheck = in_array($case['memo'], ['plan', 'institution'], true) ? self::zulu($t1->copy()->addSeconds($case['hours'] * 3600 + 1)) : null;
        $this->assertSame($nextCheck, $view['next_check_at'], 'next_check_at is the memo\'s retry_at for a plan or institution answer, absent otherwise');
        $this->assertSame($case['offered'], $view['consent_offered'], "consent action offered for {$name}");

        // The stored outcome.
        $check = $this->checkRow();
        $this->assertSame(['idle', $case['outcome'], $case['message'], $case['code']], [$check->state, $check->outcome, $check->message, $check->last_error_code]);
        $this->assertSame($t1->getTimestamp(), Carbon::parse((string) $check->requested_at)->getTimestamp(), 'requested_at is the claim');
        $this->assertSame($baselineCheck['received_at'], $check->received_at, 'the check row keeps the last success time');

        // The memo: only "not available" makes one, from the claim plus one second.
        $memo = $this->memoRow();
        if ($case['memo'] === null) {
            $this->assertNull($memo, 'no other answer is remembered');
            $this->assertSame(0, DB::table('plaid_action_memos')->count());
        } else {
            $this->assertNotNull($memo, 'a not-available answer is remembered');
            $this->assertSame($case['memo'], $memo->kind);
            $this->assertSame($case['message'], $memo->message);
            $this->assertSame($case['code'], $memo->last_error_code);
            $this->assertSame($t1->getTimestamp() + $case['hours'] * 3600 + 1, Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'retry_at is requested_at + the period + 1 s');
        }

        // Detail, the link, the record and the other screens: unchanged.
        $this->assertSame($liabilitiesBefore, $this->rows('plaid_liabilities'), 'stored liabilities are byte-identical');
        $this->assertSame($accountsBefore, $this->listedAccounts(), 'every account\'s detail is still served as it was');
        $this->assertSame($statusBefore, $this->listedLink(), 'the link\'s status, message and record are as they were');
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link\'s sync state, row, cursor, accounts and transactions are byte-identical');
        $this->assertSame($recordBefore, $this->recordOf($this->itemId), 'the record of consented products is never written from a liability answer');
        $this->assertSame($transactionsBefore, $this->transactionsBody(), 'GET /transactions is byte-identical');
        $sync = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $sync->status, 'the link is never stopped by a liability answer');
        $this->assertNotSame('transactions_unavailable', $sync->attention_reason, 'ErrorCatalog\'s unavailable outcome is never reached');

        // Announced to open screens, never as a link change.
        $this->assertSame([['item_id' => $this->itemId]], $this->broadcastsOf(PlaidLiabilitiesChanged::class), 'one liability announcement');
        $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class), 'the link did not change');

        // Nothing of Plaid's text, a token or a key anywhere; every column within its bound.
        $this->assertNothingForbidden($this->liabilitySurfaces());
        $this->assertLiabilityColumnsWithinBounds();
        $this->assertNoFailedJobs();
    }

    /** SC-005, FR-021: the answer never breaks the link's ordinary download, and Refresh still works. */
    #[DataProvider('storedKindCases')]
    #[Test]
    public function refresh_still_works_right_after_and_the_download_succeeds(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        $this->storeFirstDetail();
        $this->travelTo($this->t0->copy()->addSeconds(self::HOURS_24));
        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertSame($this->t0->getTimestamp() + self::HOURS_24, Carbon::parse((string) $this->checkRow()->requested_at)->getTimestamp(), 'premise: the failing request was made');
        $transactionsBefore = $this->transactionsBody();

        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-after-refresh', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet(PlaidResponses::liabilityAccountList())['body']]);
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

    /** G13, FR-018, SC-004: the first request is the only one in the period, however many downloads change rows. */
    #[DataProvider('memoCases')]
    #[Test]
    public function a_not_available_answer_holds_the_link_off_for_its_period_and_a_later_success_clears_it(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        $period = $case['hours'] * 3600;
        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'premise: the first request reached the stand-in');
        $memo = $this->memoRow();
        $this->assertNotNull($memo, 'premise: remembered');
        $this->assertSame($case['memo'], $memo->kind);
        $this->assertSame($this->t0->getTimestamp() + $period + 1, Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'premise: the period + 1 s after the claim');
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'premise: nothing was ever stored');
        $this->assertNull($this->checkRow()->received_at, 'premise: never answered with detail, so the first-request rule alone would ask at every run');
        $secretBefore = DB::table('plaid_item_secrets')->where('plaid_item_id', $this->itemId)->first();

        // 23 hours of downloads that each change rows, and the command every quarter hour.
        for ($hour = 0; $hour < 23; $hour++) {
            $this->travelTo($this->t0->copy()->addHours($hour)->addMinutes(10));
            $this->downloadViaStandIn($this->itemId, [$this->changedRow($hour)], 'cursor-h'.$hour);
            $this->assertSame('active', PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole()->status);
            for ($step = 0; $step < 4; $step++) {
                $this->travelTo($this->t0->copy()->addHours($hour)->addMinutes(15 * ($step + 1)));
                $this->runLiabilityCheck();
            }
        }
        $this->assertGreaterThan(20, DB::table('plaid_transactions')->count(), 'premise: every hour\'s download changed rows');
        $this->assertCount(1, $this->standInLiabilityRequests(), 'no request reached the stand-in in 23 hours');

        // A longer period: once a day, still nothing.
        for ($day = 2; $day * 86400 < $period; $day++) {
            $this->travelTo($this->t0->copy()->addDays($day));
            $this->runLiabilityCheck();
        }
        $this->travelTo($this->t0->copy()->addSeconds($period));
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'still none at exactly the period: the memo lasts one second more');
        $this->assertSame($memo->retry_at, $this->memoRow()->retry_at, 'a refused claim does not move the memo');

        // One second later it asks again; a success deletes the memo.
        $this->standInSuccess();
        $this->travelTo($this->t0->copy()->addSeconds($period + 1));
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests(), 'asked again one second after the period');
        $this->assertNull($this->memoRow(), 'a success deletes the memo');
        $view = $this->liabilityView();
        $this->assertSame(['current', null, null, null], [$view['state'], $view['message'], $view['reason'], $view['next_check_at']]);
        $this->assertSame(3, DB::table('plaid_liabilities')->count());
        $this->assertNoFailedJobs();
        $this->assertEquals($secretBefore, DB::table('plaid_item_secrets')->where('plaid_item_id', $this->itemId)->first(), 'the secret was never touched');
    }

    /** FR-018, SC-004 (D13): the memo is measured from the claim's whole second plus one second, whatever the answer's own sub-second. */
    #[Test]
    public function the_memo_is_measured_from_the_claim_not_from_the_moment_the_answer_arrives(): void
    {
        $this->travelTo($this->t0->copy()->addMicroseconds(100000));
        $this->bindFailure(LiabilityCases::table()['plan INVALID_PRODUCT']);
        $this->runLiabilityCheck();

        $memo = $this->memoRow();
        $this->assertNotNull($memo, 'premise: remembered');
        $this->assertSame($this->t0->getTimestamp() + self::HOURS_24 + 1, Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'retry_at = the claim\'s second + 24 h + 1 s');
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $this->checkRow()->requested_at)->getTimestamp());
    }

    /** G30, D28, FR-018: a consent granted through the real endpoints lifts the "not consented" memo at once. */
    #[Test]
    public function a_refusal_for_missing_consent_offers_the_step_and_a_granted_step_lifts_the_memo(): void
    {
        $case = LiabilityCases::table()['consent ADDITIONAL_CONSENT_REQUIRED'];
        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'premise: the first request was made');
        $this->assertNotNull($this->memoRow(), 'premise: the refusal is remembered');
        $this->assertSame('consent', $this->memoRow()->kind, 'premise: the refusal is remembered as consent');
        $this->assertSame('liabilities,transactions', $this->recordOf($this->itemId)[0], 'premise: row 8a, the record still names liabilities (only a health check or a consent writes it)');
        $view = $this->liabilityView();
        $this->assertSame(['not_consented', null, LiabilityCases::CONSENT, true], [$view['state'], $view['reason'], $view['message'], $view['consent_offered']]);

        // The owner goes to Link an hour later; the stand-in now grants and answers with detail.
        $this->travel(61)->minutes();
        $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
        $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['liabilities', 'transactions']]);
        $this->server->scriptFor(self::LIABILITIES_PATH, ['mode' => 'liabilities']);
        $this->bindStandIn();

        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'liabilities']);
        $start->assertOk();
        $this->assertSame('link-sandbox-consent-1', $start->json('link_token'), 'the start is 200, not 409 already_consented');
        $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities']);
        $finish->assertOk();
        $this->assertSame('granted', $finish->json('consent.outcome'));
        $this->assertCount(1, $this->standInRequestsFor('/item/get'), 'one /item/get');
        $this->assertFalse($this->liabilityView()['consent_offered'], 'the action is no longer offered');

        // The next run asks once, not 24 hours later.
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests(), 'exactly one request at the next run');
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests(), 'and not another');
        $view = $this->liabilityView();
        $this->assertSame(['current', null, false], [$view['state'], $view['message'], $view['consent_offered']]);
        $this->assertNull($this->memoRow(), 'the success deleted the memo');
        $this->assertSame(3, DB::table('plaid_liabilities')->count());
    }

    /** G13, FR-018: a step that did not grant, and a grant older than the memo, lift nothing. */
    #[DataProvider('planAndInstitutionCases')]
    #[Test]
    public function a_step_that_did_not_grant_and_a_grant_older_than_the_memo_lift_nothing(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'premise: the first request was made');
        $this->assertNotNull($this->memoRow(), 'premise: remembered');
        $answered = Carbon::parse((string) $this->memoRow()->answered_at);
        $this->server->scriptFor(self::LIABILITIES_PATH, ['mode' => 'liabilities']);
        $this->bindStandIn();

        $this->travel(61)->minutes();
        $this->seedStep('not_granted', Carbon::now());
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'a step that did not grant lifts nothing');
        DB::table('plaid_consent_steps')->delete();
        $this->seedStep('granted', $answered->copy()->subHour());
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'a grant older than the memo lifts nothing');
        $this->assertNotNull($this->memoRow(), 'the memo is still held');
    }

    /**
     * G13, FR-018: a granted step completed after the memo lifts it, produced by
     * the real start and completion endpoints. The step is started while the
     * record lacks the product (the only time the offer rule allows it), then
     * the record gains it, the request is refused and remembered, and the
     * completion that finds the bank reporting the product grants.
     */
    #[DataProvider('planAndInstitutionCases')]
    #[Test]
    public function a_granted_step_completed_through_the_endpoints_after_the_memo_lifts_it(string $name): void
    {
        $case = LiabilityCases::table()[$name];

        // The step starts while the record does not name the product.
        $this->recordConsent([$this->itemId], 'transactions');
        $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-2')['body']]);
        $this->bindStandIn();
        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'liabilities']);
        $start->assertOk();
        $this->assertSame('link-sandbox-consent-2', $start->json('link_token'), 'premise: the step started');

        // The record gains the product and Plaid refuses the request: remembered.
        $this->recordConsent([$this->itemId]);
        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'premise: the first request was made');
        $this->assertNotNull($this->memoRow(), 'premise: remembered');

        // Nothing else lifts it: the memo holds an hour later.
        $this->travel(61)->minutes();
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'the live memo holds the link off');

        // The completion finds the bank reporting the product.
        $this->recordConsent([$this->itemId], 'transactions');
        $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['liabilities', 'transactions']]);
        $this->server->scriptFor(self::LIABILITIES_PATH, ['mode' => 'liabilities']);
        $this->bindStandIn();
        $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities']);
        $finish->assertOk();
        $this->assertSame('granted', $finish->json('consent.outcome'));
        $this->assertCount(1, $this->standInRequestsFor('/item/get'), 'one /item/get');

        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests(), 'a granted step completed in between lifts the memo: one request at the next run');
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests(), 'and not another');
        $this->assertNull($this->memoRow(), 'the success deleted it');
    }

    /** G14, FR-019: no detail to show is a success, not a failure. */
    #[Test]
    public function a_no_liability_accounts_answer_is_a_success_with_no_detail_and_the_routine_cadence(): void
    {
        $case = LiabilityCases::table()['no accounts NO_LIABILITY_ACCOUNTS'];
        $this->observe();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $this->bindFailure($case);

        $this->runLiabilityCheck();

        $this->assertCount(1, $this->standInLiabilityRequests(), 'the real client sent one request to the stand-in');
        $this->assertStandInAnswerCarriedTheText($case);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'no_accounts', null], [$check->state, $check->outcome, $check->message]);
        $this->assertSame($this->t0->getTimestamp(), Carbon::parse((string) $check->received_at)->getTimestamp(), 'the check counts as answered');
        $view = $this->liabilityView();
        $this->assertSame(['current', null, null], [$view['state'], $view['reason'], $view['message']], 'no failure sentence');
        $this->assertSame(self::zulu($this->t0), $view['checked_at']);
        $this->assertNull($view['received_at'], 'no detail was ever received');
        $this->assertNull($view['next_check_at']);
        $this->assertFalse($view['consent_offered']);
        foreach ($this->listedAccounts() as $account) {
            $this->assertArrayHasKey('liability', $account);
            $this->assertNull($account['liability'], 'no account shows a section');
        }
        $this->assertSame(0, DB::table('plaid_liabilities')->count());
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'nothing is remembered');
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link is untouched');
        $this->assertSame([['item_id' => $this->itemId]], $this->broadcastsOf(PlaidLiabilitiesChanged::class));
        $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class));
        $this->assertNothingForbidden($this->liabilitySurfaces());
        $this->assertLiabilityColumnsWithinBounds();

        // The next request is the routine one, a day later, and not before.
        for ($hour = 1; $hour <= 23; $hour++) {
            $this->travelTo($this->t0->copy()->addHours($hour));
            $this->runLiabilityCheck();
        }
        $this->travelTo($this->t0->copy()->addSeconds(self::HOURS_24 - 1));
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInLiabilityRequests(), 'nothing is asked before the routine day');
        $this->standInSuccess();
        $this->travelTo($this->t0->copy()->addSeconds(self::HOURS_24));
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests(), 'asked at the routine 24 hours');
        $this->assertSame(3, DB::table('plaid_liabilities')->count());
    }

    /** D15: a "no accounts" answer is a success, so it forgets a memo that a grant has lifted. */
    #[Test]
    public function a_no_liability_accounts_answer_forgets_the_memo(): void
    {
        $this->bindFailure(LiabilityCases::table()['plan INVALID_PRODUCT']);
        $this->runLiabilityCheck();
        $this->assertNotNull($this->memoRow(), 'premise: remembered');
        $this->travel(61)->minutes();
        $this->seedStep('granted', Carbon::now());
        $this->bindFailure(LiabilityCases::table()['no accounts NO_LIABILITY_ACCOUNTS']);

        $this->runLiabilityCheck();

        $this->assertCount(2, $this->standInLiabilityRequests(), 'premise: the lifted memo let the request through');
        $this->assertSame('no_accounts', $this->checkRow()->outcome);
        $this->assertNull($this->memoRow(), 'the memo is forgotten');
        $this->assertSame('current', $this->liabilityView()['state']);
    }

    /** G15, FR-021: a failure keeps stored detail and is not retried before the hour. */
    #[DataProvider('failedCases')]
    #[Test]
    public function a_failed_answer_keeps_the_detail_and_is_not_retried_before_the_hour(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        $this->storeFirstDetail();
        $t1 = $this->t0->copy()->addSeconds(self::HOURS_24);
        $this->travelTo($t1);
        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertSame($case['outcome'], $this->checkRow()->outcome, 'premise: the answer failed as the case says');
        $liabilitiesBefore = $this->rows('plaid_liabilities');
        $this->standInSuccess();
        $before = count($this->standInLiabilityRequests());

        for ($second = 300; $second <= 3600; $second += 300) {
            $this->travelTo($t1->copy()->addSeconds($second));
            $this->runLiabilityCheck();
        }
        $this->assertCount($before, $this->standInLiabilityRequests(), 'nothing is asked inside the hour, at +3600 s included');
        $this->assertSame($liabilitiesBefore, $this->rows('plaid_liabilities'), 'the stored detail is untouched meanwhile');

        $this->travelTo($t1->copy()->addSeconds(3601));
        $this->runLiabilityCheck();
        $this->assertCount($before + 1, $this->standInLiabilityRequests(), 'asked once right after the hour');
        $this->assertSame('ok', $this->checkRow()->outcome);
        $this->assertSame('current', $this->liabilityView()['state']);
        $this->assertSame(self::zulu($t1->copy()->addSeconds(3601)), $this->liabilityView()['received_at']);
    }

    /** G16, FR-022: an answer that describes the link changes it exactly as a download receiving it, and announces it. */
    #[DataProvider('linkCases')]
    #[Test]
    public function an_answer_that_describes_the_link_gives_the_state_a_download_gives_and_announces_it(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        // A second link whose download receives the same answer, made before the stand-in is bound.
        $second = $this->linkCardLink($this->owner, $this->plaid, 'second');
        $this->server->scriptFor('/transactions/sync', $case['behaviour']);
        $this->server->scriptFor('/accounts/get', $case['behaviour']);
        $this->bindStandIn();
        $this->requestSync($second);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertNotSame('active', PlaidItemSyncState::where('plaid_item_id', $second)->sole()->status, 'premise: the download of the second link met the answer');

        $this->observe();
        $this->storeFirstDetail();
        $t1 = Carbon::now()->addSeconds(self::HOURS_24);
        $this->travelTo($t1);
        $this->recorder->reset();
        $liabilitiesBefore = $this->rows('plaid_liabilities');

        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInLiabilityRequests());
        $this->assertStandInAnswerCarriedTheText($case);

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
        $view = fn (string $id) => array_intersect_key($this->listedItem($this->owner, $id), array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed']));
        $this->assertSame($view($second), $view($this->itemId), 'the owner sees the same status, reason and message');

        // The screen: paused; the check row carries the link's own sentence.
        $liability = $this->liabilityView();
        $this->assertSame([$case['state'], $case['message'], $case['offered']], [$liability['state'], $liability['message'], $liability['consent_offered']]);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'link_error', $case['code']], [$check->state, $check->outcome, $check->last_error_code]);
        $this->assertSame($problem($second)['last_error_message'], $check->message, 'the check row holds the link\'s own sentence');
        $this->assertNotSame('', (string) $check->message);
        $this->assertNull($this->memoRow(), 'no memo');
        $this->assertSame($liabilitiesBefore, $this->rows('plaid_liabilities'), 'stored detail is untouched');

        // One announcement of the link, and the liability announcement.
        $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'one PlaidItemStatusChanged for the link');
        $this->assertCount(1, $this->broadcastsOf(PlaidLiabilitiesChanged::class, $this->itemId));
        $this->assertNothingForbidden($this->liabilitySurfaces());
        $this->assertLiabilityColumnsWithinBounds();

        // The link is no longer asked, however long it waits (paused).
        $before = count($this->standInLiabilityRequests());
        $this->travelTo($t1->copy()->addDays(3));
        $this->runLiabilityCheck();
        $this->assertCount($before, $this->standInLiabilityRequests(), 'a link that cannot download is not asked');
    }
}
