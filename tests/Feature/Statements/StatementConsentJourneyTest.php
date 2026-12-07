<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * An existing link gains statements in one consent step and nothing else
 * about it moves. The link is made the way a user makes it (POST /items and
 * its queued first download), then gains liabilities and investments through
 * their own steps and checks. The statements step runs on the HTTP kernel
 * (POST /link-token, then POST /items/{id}/repaired); Plaid's answers to its
 * two calls come from the local stand-in through the real Guzzle client, and
 * the checks that follow are the real commands against the scripted
 * transport (or, for a refused list, the stand-in).
 *
 * The shape of the step itself (the update-mode body, the sentences, the
 * record after one completion, a report without statements, the refusals of
 * the start) is pinned by StatementConsentAvailabilityTest and not repeated.
 */
class StatementConsentJourneyTest extends TestCase
{
    use ConsentsLiabilities, ChecksStatements, ChecksInvestments {
        ChecksStatements::linkSnapshot insteadof ConsentsLiabilities, ChecksInvestments;
        ChecksStatements::advanceClockWhenAnswered insteadof ChecksInvestments;
        ConsentsLiabilities::linkKeyOfToken insteadof ChecksInvestments;
    }

    private const LIST_BODY_ACCOUNT = 'acc-main-checking';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConsent();
    }

    // ---- links and answers ----------------------------------------------

    /** A link with a checking account, a brokerage and a card, in the state a link made before the three products is in. */
    private function preFeatureLink(string $key = 'main'): string
    {
        $this->useScript();
        $id = $this->linkAccountsLink($this->owner, $this->plaid, $key, [
            ['checking', 'depository', 'checking'],
            ['brokerage', 'investment', 'brokerage'],
            ['card', 'credit', 'credit card'],
        ]);
        $this->predateLiabilities($id);
        $this->predateInvestments($id, allowEmpty: true);
        $this->predateStatements($id, allowEmpty: true);

        return $id;
    }

    private function answerChecks(): void
    {
        $this->useScript();
        $this->answerBrokerageOfEachLink($this->plaid);
        $this->answerInvestmentEntries($this->plaid, fn () => []);
        $this->plaid->routeAlways('/liabilities/get', fn ($request) => PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-'.$this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? '')).'-card')],
        ));
        $this->answerStatementsList($this->plaid, PlaidResponses::statementsList([
            PlaidResponses::statementAccount(self::LIST_BODY_ACCOUNT, [
                PlaidResponses::statement('stmt-main-2026-03', 3, 2026, '2026-04-01'),
                PlaidResponses::statement('stmt-main-2026-02', 2, 2026, '2026-03-01'),
            ], ['account_mask' => $this->maskFor('main-checking')]),
        ]));
    }

    /** One product granted the spec 144 and 145 way: the step, then the check that follows. */
    private function grant(string $id, string $product, array $reported): void
    {
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-'.$product));
        $this->itemAnswers($this->itemReports($reported));
        $response = $this->completeConsent($this->owner, $id, $product);
        $this->assertSame('granted', $response->json('consent.outcome'), "premise: {$product} granted");
        $this->answerChecks();
        $this->assertSame(0, Artisan::call($product === 'liabilities' ? 'plaid:check-liabilities' : 'plaid:check-investments'));
    }

    /** A link made before the feature that already holds liabilities and investments, both read once. */
    private function linkWithTwoProducts(string $key = 'main'): string
    {
        $id = $this->preFeatureLink($key);
        $this->grant($id, 'liabilities', ['liabilities', 'transactions']);
        $this->grant($id, 'investments', ['investments', 'liabilities', 'transactions']);
        $this->assertSame('investments,liabilities,transactions', $this->recordOf($id)[0], 'premise: two products granted');

        return $id;
    }

    private function statementsStep(string $id): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', 'statements')->first();

        return $row === null ? null : (array) $row;
    }

    private function checkRow(string $table, string $id): array
    {
        return DB::table($table)->where('plaid_item_id', $id)->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Everything that must not move when statements are added, with the two other products' rows and screens beside it. */
    private function everything(string $id): array
    {
        $item = $this->statementLinkOf($this->owner, $id);

        return [
            'link'        => $this->linkSnapshot($id),
            'steps'       => DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', '!=', 'statements')->orderBy('product')->get()->map(fn ($r) => (array) $r)->all(),
            'liab_check'  => $this->checkRow('plaid_liability_checks', $id),
            'inv_check'   => $this->checkRow('plaid_investment_checks', $id),
            'status'      => Arr::only($item, ['status', 'message', 'liabilities', 'investments', 'connection_health', 'accounts']),
        ];
    }

    private function listsAsked(): int
    {
        return count($this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH));
    }

    private function holdingsAsked(): int
    {
        return count($this->investmentRequests($this->plaid, self::HOLDINGS_PATH));
    }

    private function liabilitiesAsked(): int
    {
        return count($this->plaid->bodiesFor('/liabilities/get'));
    }

    /** Statements granted by a completed step, reported with the others. */
    private function completeStatements(string $id, array $reported = ['investments', 'liabilities', 'statements', 'transactions']): TestResponse
    {
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-statements'));
        $this->itemAnswers($this->itemReports($reported));

        return $this->completeConsent($this->owner, $id, 'statements');
    }

    // ---- the journey ---------------------------------------------------

    #[Test]
    public function a_link_with_two_products_is_offered_statements_and_its_other_blocks_are_what_they_were(): void
    {
        $id = $this->linkWithTwoProducts();

        $item = $this->statementLinkOf($this->owner, $id);

        $this->assertSame(StatementStatus::STATE_NOT_CONSENTED, $item['statements']['state']);
        $this->assertTrue($item['statements']['consent_offered'], 'the action is offered');
        $this->assertSame(StatementStatus::NOT_CONSENTED_MESSAGE, $item['statements']['message']);
        $this->assertSame(['investments', 'liabilities', 'transactions'], $item['consented_products']);
        $this->assertFalse($item['liabilities']['consent_offered'], 'liabilities is no longer offered');
        $this->assertFalse($item['investments']['consent_offered'], 'investments is no longer offered');
    }

    #[Test]
    public function completing_records_three_products_changes_nothing_else_and_the_next_run_lists_the_statements_once(): void
    {
        $id = $this->linkWithTwoProducts();
        $before = $this->everything($id);
        $scripted = $this->plaid->requestCount();

        $response = $this->completeStatements($id);

        $response->assertOk();
        $this->assertSame(['product' => 'statements', 'outcome' => 'granted', 'message' => ConsentCatalog::GRANTED_MESSAGES['statements']], $response->json('consent'));
        $this->assertSame(['investments', 'liabilities', 'statements', 'transactions'], $response->json('data.consented_products'));
        $this->assertSame('investments,liabilities,statements,transactions', $this->recordOf($id)[0], 'the record holds all three products and transactions');
        $this->assertSame($scripted, $this->plaid->requestCount(), 'no download was asked of Plaid');
        $this->assertSame([], $this->queuedJobPayloads(), 'the completion queued no job');
        $this->assertSame([], $this->statementRequests($this->server), 'and no statements call was made');
        $this->assertSame($before, $this->everything($id), 'transactions, cursor, accounts, liability rows, investment rows, sync state, health columns and the other steps are as they were');
        $this->assertSame(['idle', 'granted'], [$this->statementsStep($id)['state'], $this->statementsStep($id)['outcome']]);

        $this->answerChecks();
        $this->assertSame(0, $this->listsAsked(), 'premise: nothing was listed yet');
        $this->runStatementCheck();

        $this->assertSame(1, $this->listsAsked(), 'the next run lists');
        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $id)->count(), 'both statements are recorded');
        $this->assertSame([], $this->statementRequests($this->plaid, self::STATEMENTS_REFRESH_PATH), 'and nothing is refreshed on a first check');

        $this->travel(5)->minutes();
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'a second run inside the hour asks nothing');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function the_liability_and_investment_checks_keep_their_own_cadence_after_statements_are_added(): void
    {
        $id = $this->linkWithTwoProducts();
        $this->answerChecks();
        $liabilityAsks = $this->liabilitiesAsked();
        $holdingAsks = $this->holdingsAsked();
        $liabilityCheck = $this->checkRow('plaid_liability_checks', $id);
        $investmentCheck = $this->checkRow('plaid_investment_checks', $id);
        $this->assertNotEmpty($liabilityCheck, 'premise: the liability check ran');
        $this->assertNotEmpty($investmentCheck, 'premise: the investment check ran');

        $this->completeStatements($id)->assertOk();
        $this->answerChecks();
        $this->travel(2)->minutes();
        $this->assertSame(0, Artisan::call('plaid:check-liabilities'));
        $this->runInvestmentCheck();
        $this->runStatementCheck();

        $this->assertSame([$liabilityAsks, $holdingAsks], [$this->liabilitiesAsked(), $this->holdingsAsked()], 'the step owes neither of them a read');
        $this->assertSame($liabilityCheck, $this->checkRow('plaid_liability_checks', $id), 'the liability check row is as it was');
        $this->assertSame($investmentCheck, $this->checkRow('plaid_investment_checks', $id), 'the investment check row is as it was');
        $this->assertSame(1, $this->listsAsked(), 'statements were listed');

        $this->travel(25)->hours();
        $this->assertSame(0, Artisan::call('plaid:check-liabilities'));
        $this->runInvestmentCheck();
        $this->runStatementCheck();
        $this->assertSame([$liabilityAsks + 1, $holdingAsks + 1], [$this->liabilitiesAsked(), $this->holdingsAsked()], 'each is read once in its daily period');
        $this->assertSame(2, $this->listsAsked(), 'and statements once in theirs');
    }

    public static function stepsThatGrantNothing(): array
    {
        return [
            'cancelled or abandoned: the step was started and never finished' => ['abandoned'],
            'not granted: Plaid did not report the product'                   => ['not_granted'],
            'the institution refuses the start'                               => ['institution'],
            'the start fails'                                                 => ['start_fails'],
        ];
    }

    #[DataProvider('stepsThatGrantNothing')]
    #[Test]
    public function a_step_that_grants_nothing_changes_neither_the_link_nor_its_data_and_the_action_is_offered_again(string $case): void
    {
        $id = $this->linkWithTwoProducts();
        $before = $this->everything($id);
        $record = $this->recordOf($id);
        $this->useStandIn();

        if ($case === 'institution') {
            $this->tokenAnswers(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED']);
            $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'statements']);
            $response->assertStatus(409);
            $this->assertSame(OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['statements'], $response->json('message'));
        } elseif ($case === 'start_fails') {
            $this->tokenAnswers($this->plaidFails());
            $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'statements'])->assertStatus(502);
        } elseif ($case === 'abandoned') {
            $this->tokenAnswers($this->tokenOk());
            $confirmations = count($this->standInCalls(self::ITEM_PATH));
            $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'statements'])->assertOk();
            $this->assertCount($confirmations, $this->standInCalls(self::ITEM_PATH), 'nobody asked Plaid to confirm');
        } else {
            $response = $this->completeStatements($id, ['investments', 'liabilities', 'transactions']);
            $response->assertOk();
            $this->assertSame('not_granted', $response->json('consent.outcome'));
        }

        $this->assertSame($record, $this->recordOf($id), 'the record is as it was');
        $this->assertSame($before, $this->everything($id), 'status, message, data and the other two products are as they were');
        $item = $this->statementLinkOf($this->owner, $id);
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['message']);
        $this->assertSame($case !== 'institution', $item['statements']['consent_offered'], $case === 'institution' ? "the institution's refusal withholds the action" : 'the action is offered again');
        $this->assertSame([], $this->queuedJobPayloads());
        $this->answerChecks();
        $this->runStatementCheck();
        $this->assertSame(0, $this->listsAsked(), 'and no list is asked for');
    }

    #[Test]
    public function two_completions_record_the_product_once_and_give_one_list(): void
    {
        $id = $this->linkWithTwoProducts();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-tab-1'), $this->tokenOk('link-sandbox-tab-2'));
        $this->itemAnswers($this->itemReports(['investments', 'liabilities', 'statements', 'transactions']));
        $confirmations = count($this->standInCalls(self::ITEM_PATH));
        $startedBy = fn () => $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'statements'])->assertOk();
        $finish = fn (): TestResponse => $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'consent', 'product' => 'statements']);
        $startedBy();
        $startedBy();

        $first = $finish();
        $second = $finish();

        $this->assertSame('granted', $first->json('consent.outcome'));
        $this->assertSame('already_consented', $second->json('consent.outcome'));
        $this->assertSame('investments,liabilities,statements,transactions', $this->recordOf($id)[0], 'the product is recorded once');
        $this->assertCount($confirmations + 1, $this->standInCalls(self::ITEM_PATH), 'one confirmation for both completions');

        $this->answerChecks();
        $this->runStatementCheck();
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'rule b gives one list');
    }

    #[Test]
    public function a_link_offering_all_three_actions_gains_them_one_at_a_time_and_none_undoes_another(): void
    {
        $id = $this->preFeatureLink();
        $item = $this->statementLinkOf($this->owner, $id);
        foreach (['liabilities', 'investments', 'statements'] as $product) {
            $this->assertTrue($item[$product]['consent_offered'], "premise: {$product} offered");
        }
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-a'), $this->tokenOk('link-sandbox-b'), $this->tokenOk('link-sandbox-c'));
        $this->itemAnswers(
            $this->itemReports(['statements', 'transactions']),
            $this->itemReports(['investments', 'statements', 'transactions']),
            $this->itemReports(['investments', 'liabilities', 'statements', 'transactions']),
        );

        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'statements')->json('consent.outcome'));
        $item = $this->statementLinkOf($this->owner, $id);
        $this->assertTrue($item['liabilities']['consent_offered'], 'Add liability details is still offered');
        $this->assertTrue($item['investments']['consent_offered'], 'Add investment details is still offered');
        $this->assertFalse($item['statements']['consent_offered']);
        $statementsStep = $this->statementsStep($id);

        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'investments')->json('consent.outcome'));
        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'liabilities')->json('consent.outcome'));

        $this->assertSame('investments,liabilities,statements,transactions', $this->recordOf($id)[0], 'each was added without undoing the others');
        $this->assertSame($statementsStep, $this->statementsStep($id), 'the statements step row is untouched by the later steps');
        $this->answerChecks();
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'statements are read');
    }

    // ---- rule b: a consent confirmed after the last request ------------------

    /** A link whose statements check ran and completed, whose record then lost the product (what a health check leaves once Plaid drops it). */
    private function checkedLinkThatLostStatements(): string
    {
        $id = $this->preFeatureLink();
        $this->useScript();
        $this->recordStatementConsent([$id]);
        $this->answerChecks();
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'premise: the first check listed');
        $this->assertNotNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->value('completed_at'), 'premise: it completed');
        DB::table('plaid_items')->where('id', $id)->update(['consented_products' => 'transactions']);

        return $id;
    }

    #[Test]
    public function a_consent_granted_after_the_last_request_is_owed_a_list_even_though_the_last_one_was_complete(): void
    {
        $id = $this->checkedLinkThatLostStatements();
        $this->travel(10)->minutes();

        $this->assertSame('granted', $this->completeStatements($id, ['statements', 'transactions'])->json('consent.outcome'));
        $completedAt = DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->value('completed_at');
        $this->assertTrue(Carbon::parse($completedAt)->gt(Carbon::now()->subHours(24)), 'premise: the routine period is not due');
        $this->answerChecks();
        $this->travel(51)->minutes();

        $this->runStatementCheck();

        $this->assertSame(2, $this->listsAsked(), 'rule b: statements are listed again within the hour that follows the interval');
        $this->runStatementCheck();
        $this->assertSame(2, $this->listsAsked(), 'a second run asks nothing');
    }

    public static function consentSeconds(): array
    {
        return [
            'in the second of the last request: not owed by rule b (strict later second)' => [0, false],
            'one second after the last request: owed'                                      => [1, true],
        ];
    }

    #[DataProvider('consentSeconds')]
    #[Test]
    public function rule_b_compares_whole_seconds_strictly(int $secondsAfterRequest, bool $owed): void
    {
        $id = $this->checkedLinkThatLostStatements();
        $requestedAt = Carbon::parse(DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->value('requested_at'));
        $this->assertSame(Carbon::now()->toDateTimeString(), $requestedAt->toDateTimeString(), 'premise: the clock stood at the request');
        $this->travelTo($requestedAt->copy()->addSeconds($secondsAfterRequest));

        $this->assertSame('granted', $this->completeStatements($id, ['statements', 'transactions'])->json('consent.outcome'));
        $this->assertSame($requestedAt->copy()->addSeconds($secondsAfterRequest)->toDateTimeString(), Carbon::parse($this->statementsStep($id)['confirmed_at'])->toDateTimeString());
        $this->answerChecks();

        $this->travelTo($requestedAt->copy()->addSeconds(3601 + $secondsAfterRequest));
        $this->runStatementCheck();

        $this->assertSame($owed ? 2 : 1, $this->listsAsked());
    }

    // ---- the memo ------------------------------------------------------

    #[Test]
    public function a_statements_memo_older_than_the_granted_step_is_lifted_and_the_next_run_lists_and_forgets_it(): void
    {
        $id = $this->linkWithTwoProducts();
        $answer = PlaidResponses::error('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED', 'a display message');
        $error = \ClarionApp\PlaidIntegration\Plaid\PlaidError::fromResponse(new Response($answer['status'], ['Content-Type' => 'application/json'], json_encode($answer['body'])));
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_STATEMENTS_LIST);
        $this->assertSame(OnDemandCatalog::REASON_CONSENT, $class['reason'] ?? null, 'premise: the refusal classifies as consent');
        ActionMemos::remember($id, (string) $this->owner->id, OnDemandCatalog::ACTION_STATEMENTS, $class, $error->errorCode, Carbon::now(), Carbon::now()->addHours(24));
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'premise: the memo is held');
        $this->assertNotNull(DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->value('retry_at'), 'premise: it would hold the check for a day');
        $this->travel(10)->minutes();

        $this->assertSame('granted', $this->completeStatements($id)->json('consent.outcome'));
        $this->answerChecks();
        $this->runStatementCheck();

        $this->assertSame(1, $this->listsAsked(), 'rule b bypasses the memo: the list is made');
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'and the success forgets the memo');
    }

    // ---- A1: a consent within an hour of a refused list -------------------------

    #[Test]
    public function a_consent_completed_ten_minutes_after_a_refused_list_waits_for_the_strict_interval_and_then_lists_once(): void
    {
        $id = $this->linkWithTwoProducts();
        $this->recordStatementConsent([$id], 'investments,liabilities,statements,transactions');
        $this->useStandIn();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_REQUEST', 'error_code' => 'ADDITIONAL_CONSENT_REQUIRED']);
        $this->runStatementCheck();
        $requestedAt = Carbon::parse(DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->value('requested_at'));
        $this->assertCount(1, $this->statementRequests($this->server, self::STATEMENTS_LIST_PATH), 'premise: the list was asked and refused');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'premise: the refusal left a consent memo');

        $this->travel(10)->minutes();
        $this->assertSame('granted', $this->completeStatements($id)->json('consent.outcome'));
        $confirmedAt = Carbon::parse($this->statementsStep($id)['confirmed_at']);
        $this->assertSame(600, $confirmedAt->getTimestamp() - $requestedAt->getTimestamp(), 'premise: confirmed ten minutes after the refused list');
        $this->answerChecks();

        foreach ([1, 20, 49 * 60, 50 * 60 - 1] as $secondsAfterConfirmation) {
            $this->travelTo($confirmedAt->copy()->addSeconds($secondsAfterConfirmation));
            $this->runStatementCheck();
            $this->assertSame(0, $this->listsAsked(), "no list {$secondsAfterConfirmation} s after the confirmation");
        }
        $this->travelTo($requestedAt->copy()->addSeconds(3600));
        $this->runStatementCheck();
        $this->assertSame(0, $this->listsAsked(), 'none at exactly the interval: it is strict');

        $this->travelTo($requestedAt->copy()->addSeconds(3601));
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'exactly one at the first run after the interval');
        $this->assertLessThan(3600, Carbon::now()->getTimestamp() - $confirmedAt->getTimestamp(), 'within an hour of the completion');
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'and one only');
        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $id)->count());
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'the memo is forgotten by the list');
    }
}
