<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Sync\InvestmentStatus;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\ProductRefusals;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * An existing link gains investment details in one consent step and nothing
 * else about it moves. Links are made the way a user makes them (POST /items
 * and its queued first download). The step runs on the HTTP kernel (POST
 * /link-token, then POST /items/{id}/repaired); Plaid's answers to its two
 * calls come from the local stand-in through the real Guzzle client, and
 * the check that follows is the real `plaid:check-investments` against the
 * scripted transport.
 */
class InvestmentConsentJourneyTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
    }

    // ---- bindings and scripted answers ------------------------------------

    private function useStandIn(): void
    {
        $this->server->bind($this->app);
    }

    private function useScript(): void
    {
        $this->plaid->bind($this->app);
    }

    private function tokenOk(string $token = 'link-sandbox-consent-1'): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    private function itemReports(array $products): array
    {
        return ['mode' => 'item_get', 'consented_products' => $products];
    }

    private function plaidFails(): array
    {
        return ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR'];
    }

    /** @return list<array> every request the stand-in saw for $path, in order */
    private function standInCalls(string $path): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === $path));
    }

    /** A link with a brokerage and a card, made the way a user makes one; it predates both products. */
    private function preFeatureLink(string $key = 'main'): string
    {
        $this->useScript();
        $id = $this->linkInvestmentsLink($this->owner, $this->plaid, $key, [['brokerage', 'investment', 'brokerage'], ['card', 'credit', 'credit card']]);
        $this->predateInvestments($id, allowEmpty: true); // a link made before the feature holds no investment state yet
        $this->predateLiabilities($id);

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
    }

    /** Liabilities granted the spec 144 way: the step, then the check that follows. */
    private function grantLiabilities(string $id): void
    {
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-liabilities'));
        $this->server->scriptFor('/item/get', $this->itemReports(['liabilities', 'transactions']));
        $response = $this->completeConsent($this->owner, $id, 'liabilities');
        $this->assertSame('granted', $response->json('consent.outcome'), 'premise: liabilities granted');
        $this->answerChecks();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('plaid:check-liabilities'));
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $id)['liabilities']['state'], 'premise: the liability detail is shown');
    }

    private function liabilitiesStep(string $id): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', 'liabilities')->first();

        return $row === null ? null : (array) $row;
    }

    private function investmentsStep(string $id): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', 'investments')->first();

        return $row === null ? null : (array) $row;
    }

    private function recordOf(string $id): array
    {
        $row = DB::table('plaid_items')->where('id', $id)->first(['consented_products', 'consented_products_at']);

        return [$row->consented_products, $row->consented_products_at];
    }

    /** Everything that must not move, with the liabilities step row and the listed item beside it. */
    private function everything(string $id): array
    {
        return [
            'link'       => $this->linkSnapshot($id),
            'liab_step'  => $this->liabilitiesStep($id),
            'liab_check' => DB::table('plaid_liability_checks')->where('plaid_item_id', $id)->get()->map(fn ($r) => (array) $r)->all(),
            'status'     => Arr::only($this->investmentLinkOf($this->owner, $id), ['status', 'message', 'liabilities', 'connection_health', 'accounts']),
        ];
    }

    private function hoursLater(int $hours): void
    {
        $this->travelTo(Carbon::now()->addHours($hours));
    }

    private function holdingsAsked(): int
    {
        return count($this->investmentRequests($this->plaid, self::HOLDINGS_PATH));
    }

    private function pagesAsked(): int
    {
        return count($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH));
    }

    // ---- the journey -------------------------------------------------------

    #[Test]
    public function a_link_with_liabilities_is_offered_investments_and_its_liability_block_is_what_it_was(): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $liabilities = $this->investmentLinkOf($this->owner, $id)['liabilities'];

        $item = $this->investmentLinkOf($this->owner, $id);

        $this->assertSame('not_consented', $item['investments']['state']);
        $this->assertTrue($item['investments']['consent_offered'], 'the action is offered');
        $this->assertSame(InvestmentStatus::NOT_CONSENTED_MESSAGE, $item['investments']['message']);
        $this->assertSame($liabilities, $item['liabilities']);
        $this->assertSame(['liabilities', 'transactions'], $item['consented_products']);
        $this->assertFalse($item['liabilities']['consent_offered'], 'liabilities is no longer offered');
    }

    #[Test]
    public function starting_asks_plaid_for_additional_consent_for_investments_only_and_records_a_started_step(): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $before = $this->everything($id);
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-investments-start'));
        $calls = count($this->server->requests());

        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments']);

        $response->assertOk();
        $this->assertSame('link-sandbox-investments-start', $response->json('link_token'));
        $sent = array_slice($this->standInCalls('/link/token/create'), -1)[0]['body'];
        $this->assertSame($this->accessTokenFor('main'), $sent['access_token']);
        $this->assertArrayHasKey('additional_consented_products', $sent);
        $this->assertSame(['investments'], $sent['additional_consented_products']);
        $this->assertArrayNotHasKey('products', $sent);
        $this->assertArrayNotHasKey('optional_products', $sent);
        $this->assertCount($calls + 1, $this->server->requests(), 'nothing else was asked of Plaid');

        $step = $this->investmentsStep($id);
        $this->assertNotNull($step, 'the step row exists');
        $this->assertSame('started', $step['state']);
        $this->assertNull($step['confirmed_at']);
        $this->assertSame($before, $this->everything($id), 'starting changes nothing of the link');
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');
    }

    #[Test]
    public function completing_records_the_product_changes_nothing_else_and_the_next_run_reads_it_once(): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $before = $this->everything($id);
        $scripted = $this->plaid->requestCount();
        $this->useStandIn();
        $standIn = count($this->server->requests());
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-investments-1'));
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'liabilities', 'transactions']));

        $response = $this->completeConsent($this->owner, $id, 'investments');

        $response->assertOk();
        $this->assertSame(['product' => 'investments', 'outcome' => 'granted', 'message' => ConsentCatalog::GRANTED_MESSAGES['investments']], $response->json('consent'));
        $this->assertSame(['investments', 'liabilities', 'transactions'], $response->json('data.consented_products'));
        $this->assertSame($id, $response->json('data.id'));
        $this->assertSame('investments,liabilities,transactions', $this->recordOf($id)[0], 'the record holds both products and transactions');
        $tokens = array_slice($this->standInCalls('/link/token/create'), -1)[0]['body'];
        $this->assertSame(['investments'], $tokens['additional_consented_products']);
        $this->assertArrayNotHasKey('products', $tokens);
        $this->assertArrayNotHasKey('optional_products', $tokens);
        $this->assertCount(2, array_slice($this->server->requests(), $standIn), 'the token and the confirmation, nothing else');
        $this->assertCount(1, array_slice($this->standInCalls('/item/get'), -1), 'one /item/get');
        $this->assertSame($scripted, $this->plaid->requestCount(), 'no download was asked of Plaid');
        $this->assertSame([], $this->queuedJobPayloads(), 'the completion queued no job');
        $step = $this->investmentsStep($id);
        $this->assertSame(['idle', 'granted'], [$step['state'], $step['outcome']]);
        $this->assertSame($before, $this->everything($id), 'transactions, cursor, sync state, accounts, liability rows, the liabilities step and every health column are as they were');

        $this->answerChecks();
        $this->assertSame([], $this->investmentRequests($this->plaid), 'premise: nothing investment was asked yet');
        $this->runInvestmentCheck();

        $this->assertSame(1, $this->holdingsAsked(), 'holdings are asked within the run');
        $this->assertSame(1, $this->pagesAsked(), 'and the transaction page, the window being empty');
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $id)['investments']['state']);

        $this->travel(5)->minutes();
        $this->runInvestmentCheck();
        $this->assertSame([1, 1], [$this->holdingsAsked(), $this->pagesAsked()], 'a second run inside the hour asks nothing');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    public static function stepsThatGrantNothing(): array
    {
        return [
            'abandoned: the step was started and never finished' => ['abandoned'],
            'not granted: Plaid did not report the product'      => ['not_granted'],
            'the institution refuses the start'                  => ['institution'],
        ];
    }

    #[DataProvider('stepsThatGrantNothing')]
    #[Test]
    public function a_step_that_grants_nothing_changes_neither_the_link_nor_its_data(string $case): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $before = $this->everything($id);
        $record = $this->recordOf($id);
        $this->useStandIn();

        if ($case === 'institution') {
            $this->server->scriptFor('/link/token/create', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED']);
            $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments']);
            $response->assertStatus(409);
            $this->assertSame('product_unavailable', $response->json('error'));
            $this->assertSame(OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['investments'], $response->json('message'));
        } elseif ($case === 'abandoned') {
            $this->server->scriptFor('/link/token/create', $this->tokenOk());
            $confirmations = count($this->standInCalls('/item/get'));
            $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments'])->assertOk();
            $this->assertCount($confirmations, $this->standInCalls('/item/get'), 'nobody asked Plaid to confirm');
        } else {
            $this->server->scriptFor('/link/token/create', $this->tokenOk());
            $this->server->scriptFor('/item/get', $this->itemReports(['liabilities', 'transactions']));
            $response = $this->completeConsent($this->owner, $id, 'investments');
            $response->assertOk();
            $this->assertSame(['product' => 'investments', 'outcome' => 'not_granted', 'message' => ConsentCatalog::NOT_GRANTED_MESSAGES['investments']], $response->json('consent'));
        }

        $this->assertSame($record, $this->recordOf($id), 'the record is as it was');
        $this->assertSame($before, $this->everything($id), 'status, message, data and the liability side are as they were');
        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['message']);
        $this->assertSame($case !== 'institution', $item['investments']['consent_offered'], $case === 'institution' ? 'the institution\'s refusal withholds the action' : 'the action is still offered');
        $this->assertSame([], $this->queuedJobPayloads());
        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->assertSame([], $this->investmentRequests($this->plaid), 'and no investment request is made');
    }

    #[Test]
    public function two_completions_record_the_product_once_and_give_one_check(): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-tab-1'), $this->tokenOk('link-sandbox-tab-2'));
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'liabilities', 'transactions']));
        $confirmations = count($this->standInCalls('/item/get'));
        $startedBy = fn () => $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments'])->assertOk();
        $finish = fn (): TestResponse => $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'consent', 'product' => 'investments']);
        $startedBy();
        $startedBy();

        $first = $finish();
        $second = $finish();

        $this->assertSame('granted', $first->json('consent.outcome'));
        $this->assertSame('already_consented', $second->json('consent.outcome'));
        $this->assertSame('investments,liabilities,transactions', $this->recordOf($id)[0], 'the product is recorded once');
        $this->assertCount($confirmations + 1, $this->standInCalls('/item/get'), 'one confirmation for both completions');

        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->runInvestmentCheck();
        $this->assertSame([1, 1], [$this->holdingsAsked(), $this->pagesAsked()], 'rule b gives one check');
    }

    #[Test]
    public function a_link_offering_both_actions_gains_them_one_at_a_time_and_neither_undoes_the_other(): void
    {
        $id = $this->preFeatureLink();
        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertTrue($item['liabilities']['consent_offered'], 'premise: liabilities offered');
        $this->assertTrue($item['investments']['consent_offered'], 'premise: investments offered');
        $this->assertNull($this->liabilitiesStep($id), 'premise: no liabilities step yet');
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-both-1'), $this->tokenOk('link-sandbox-both-2'));
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'transactions']), $this->itemReports(['investments', 'liabilities', 'transactions']));

        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'investments')->json('consent.outcome'));

        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertTrue($item['liabilities']['consent_offered'], 'Add liability details is still offered');
        $this->assertFalse($item['investments']['consent_offered']);
        $this->assertNull($this->liabilitiesStep($id), 'the liabilities step row is untouched');
        $investmentsStep = $this->investmentsStep($id);

        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'liabilities')->json('consent.outcome'));

        $this->assertSame('investments,liabilities,transactions', $this->recordOf($id)[0], 'liabilities was added without undoing investments');
        $this->assertSame($investmentsStep, $this->investmentsStep($id), 'the investments step row is untouched by the liabilities step');
        $this->assertSame('granted', $this->liabilitiesStep($id)['outcome']);
        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsAsked(), 'both products are read');
    }

    #[Test]
    public function a_start_failure_is_a_502_with_the_fixed_investments_sentence_and_nothing_else_changes(): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $before = $this->everything($id);
        $record = $this->recordOf($id);
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->plaidFails());

        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments']);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES['investments']]);
        $step = $this->investmentsStep($id);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']]);
        $this->assertSame($record, $this->recordOf($id));
        $this->assertSame($before, $this->everything($id));
        $this->assertTrue($this->investmentLinkOf($this->owner, $id)['investments']['consent_offered'], 'the action is still offered');
        $this->assertSame(0, DB::table('plaid_action_memos')->where('action', 'investments')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
    }

    #[Test]
    public function an_inferred_refusal_does_not_hide_the_action_and_the_step_still_completes(): void
    {
        $id = $this->preFeatureLink();
        $credential = PlaidCredential::where('user_id', (string) $this->owner->id)->first();
        $this->assertNotNull($credential, 'premise: the owner has keys');
        ProductRefusals::remember((string) $this->owner->id, (string) LinkAvailability::fingerprintOf($credential), 'investments', null, Carbon::now(), inferred: true);
        $this->assertSame(['investments:inferred'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'premise: only the inferred refusal is stored');
        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertTrue($item['investments']['consent_offered'], 'the action is offered');
        $this->assertSame('not_consented', $item['investments']['state']);
        $this->assertSame(InvestmentStatus::NOT_CONSENTED_MESSAGE, $item['investments']['message']);
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk());
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'transactions']));

        $response = $this->completeConsent($this->owner, $id, 'investments');

        $this->assertSame('granted', $response->json('consent.outcome'));
        $this->assertSame('investments,transactions', $this->recordOf($id)[0]);
    }

    // ---- rule b ------------------------------------------------------------

    /** A link read once (the check at T0), then losing the product from its record as a health check leaves it 13 hours later. */
    private function checkedLinkThatLostTheProduct(): string
    {
        $id = $this->preFeatureLink();
        $this->useScript();
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->assertSame([1, 1], [$this->holdingsAsked(), $this->pagesAsked()], 'premise: the first check read both');
        $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $id)->first();
        $this->assertNotNull($check, 'premise: the check row exists');
        $this->assertSame('ok', $check->outcome, 'premise: the read was complete');

        $this->hoursLater(13);
        $this->grantInvestmentsByHealthCheck($this->plaid, ['transactions'], ['investments', 'transactions']);
        $this->assertSame('transactions', $this->recordOf($id)[0], 'premise: the record lost the product');
        $this->assertSame('not_consented', $this->investmentLinkOf($this->owner, $id)['investments']['state']);

        return $id;
    }

    #[Test]
    public function a_consent_granted_after_the_last_claim_is_owed_a_check_even_though_the_last_one_was_complete(): void
    {
        $id = $this->checkedLinkThatLostTheProduct();
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk());
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'transactions']));
        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'investments')->json('consent.outcome'));
        $completedAt = DB::table('plaid_investment_checks')->where('plaid_item_id', $id)->value('completed_at');
        $this->assertTrue(Carbon::parse($completedAt)->gt(Carbon::now()->subHours(24)), 'premise: the routine period is not due');
        $this->answerChecks();

        $this->runInvestmentCheck();

        $this->assertSame([2, 2], [$this->holdingsAsked(), $this->pagesAsked()], 'rule b: holdings and the transaction page are asked again');
        $this->runInvestmentCheck();
        $this->assertSame([2, 2], [$this->holdingsAsked(), $this->pagesAsked()], 'a second run asks nothing');
    }

    public static function consentSeconds(): array
    {
        return [
            'in the second of the last claim: not owed by rule b (strict later second)' => [0, false],
            'one second after the last claim: owed'                                      => [1, true],
        ];
    }

    #[DataProvider('consentSeconds')]
    #[Test]
    public function rule_b_compares_whole_seconds_strictly(int $secondsAfterClaim, bool $owed): void
    {
        $id = $this->preFeatureLink();
        $this->useScript();
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->answerChecks();
        $this->runInvestmentCheck();
        $claimedAt = Carbon::now();
        $this->assertSame([1, 1], [$this->holdingsAsked(), $this->pagesAsked()], 'premise: the first check read both');
        $this->assertSame($claimedAt->toDateTimeString(), Carbon::parse(DB::table('plaid_investment_checks')->where('plaid_item_id', $id)->value('requested_at'))->toDateTimeString());
        DB::table('plaid_items')->where('id', $id)->update(['consented_products' => 'transactions']); // what a health check leaves once Plaid drops the product
        $this->travelTo($claimedAt->copy()->addSeconds($secondsAfterClaim));
        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk());
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'transactions']));
        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'investments')->json('consent.outcome'));
        $this->assertSame($claimedAt->copy()->addSeconds($secondsAfterClaim)->toDateTimeString(), Carbon::parse($this->investmentsStep($id)['confirmed_at'])->toDateTimeString());
        $this->answerChecks();

        $this->travelTo($claimedAt->copy()->addSeconds(3601 + $secondsAfterClaim));
        $this->runInvestmentCheck();

        $this->assertSame($owed ? [2, 2] : [1, 1], [$this->holdingsAsked(), $this->pagesAsked()]);
    }
}
