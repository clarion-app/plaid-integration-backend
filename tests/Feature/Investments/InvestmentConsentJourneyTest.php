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

    // ---- earlier state: liabilities, a failed download, first history, attention, expiry ----

    /** @return list<array> the accounts of a link made by preFeatureLink($key), as /accounts/get lists them */
    private function accountsOf(string $key): array
    {
        return [
            PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null),
            PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: $this->maskFor($key.'-card'), type: 'credit', subtype: 'credit card'),
        ];
    }

    private function liabilityRequestCount(): int
    {
        return count($this->plaid->bodiesFor('/liabilities/get'));
    }

    private function loginRequired(): array
    {
        return ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED'];
    }

    /** @return array<string, mixed> */
    private function retryOf(string $id): array
    {
        return Arr::only((array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->first(), ['status', 'retry_count', 'next_retry_at', 'last_attempt_at', 'last_error_code', 'last_error_message', 'attention_reason', 'cursor']);
    }

    private function liabilityRows(string $id): array
    {
        return DB::table('plaid_liabilities')->where('plaid_item_id', $id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    #[Test]
    public function a_link_with_liabilities_consented_and_checked_gains_investments_and_its_liability_rows_step_and_daily_cadence_do_not_move(): void
    {
        $id = $this->preFeatureLink();
        $this->grantLiabilities($id);
        $rows = $this->liabilityRows($id);
        $this->assertNotEmpty($rows, 'premise: liability rows are stored');
        $step = $this->liabilitiesStep($id);
        $this->assertNotNull($step, 'premise: the liabilities step row exists');
        $check = (array) DB::table('plaid_liability_checks')->where('plaid_item_id', $id)->first();
        $this->assertNotEmpty($check, 'premise: the liability check row exists');
        $asked = $this->liabilityRequestCount();
        $this->assertSame(1, $asked, 'premise: one liability request so far');
        $claimedAt = Carbon::now();

        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-both-then-1'));
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'liabilities', 'transactions']));
        $this->assertSame('granted', $this->completeConsent($this->owner, $id, 'investments')->json('consent.outcome'));
        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsAsked(), 'premise: the investments check ran');

        $this->assertSame($rows, $this->liabilityRows($id), 'the liability rows are what they were');
        $this->assertSame($step, $this->liabilitiesStep($id), 'and the liabilities step row');
        $this->assertSame($check, (array) DB::table('plaid_liability_checks')->where('plaid_item_id', $id)->first(), 'and the liability check row');

        for ($hour = 1; $hour <= 26; $hour++) {
            $this->travelTo($claimedAt->copy()->addHours($hour));
            $this->runLiabilityCheck();
            $this->runInvestmentCheck();
        }
        $this->assertSame($asked + 1, $this->liabilityRequestCount(), 'the liability check asked once more, a day after its last request');
        $this->assertSame($claimedAt->copy()->addHours(24)->toDateTimeString(), Carbon::parse((string) DB::table('plaid_liability_checks')->where('plaid_item_id', $id)->value('requested_at'))->toDateTimeString(), 'exactly at its own 24-hour mark');
        $this->assertSame(2, $this->holdingsAsked(), 'and the investments check its own, a day after its first');
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $id)['liabilities']['state']);
    }

    #[Test]
    public function a_failed_link_with_a_retry_pending_from_a_real_download_failure_completes_the_consent_with_its_retry_timing_unchanged(): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->server->scriptFor('/transactions/sync', $this->plaidFails());
        $this->requestSync($id);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $state = DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->first();
        $this->assertSame('failed', $state->status, 'premise: the download failed');
        $this->assertNotNull($state->next_retry_at, 'premise: a retry is pending');
        $retry = $this->retryOf($id);
        $before = $this->linkSnapshot($id);
        $this->assertTrue($this->investmentLinkOf($this->owner, $id)['investments']['consent_offered'], 'premise: a failed link is still offered the action');

        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-failed-1'));
        $this->server->scriptFor('/item/get', $this->itemReports(['investments', 'transactions']));
        $this->travel(30)->seconds();
        $response = $this->completeConsent($this->owner, $id, 'investments');

        $this->assertSame('granted', $response->json('consent.outcome'));
        $this->assertSame($retry, $this->retryOf($id), 'the retry time, count and error are as they were');
        $this->assertSame($before, $this->linkSnapshot($id), 'and so is everything else of the link');
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');
        $this->assertSame('investments,transactions', $this->recordOf($id)[0]);

        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->assertSame([1, 1], [$this->holdingsAsked(), $this->pagesAsked()], 'a failed link is asked, as before');
        $this->assertSame($retry, $this->retryOf($id), 'and the check did not touch the retry either');
        $this->travelTo(Carbon::parse((string) $state->next_retry_at));
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('plaid:sync-items'));
        $this->assertSame(1, DB::table('jobs')->count(), 'the sweep queues the retry at the time the failure set');
    }

    #[Test]
    public function a_link_in_its_first_history_shows_the_waiting_sentence_offers_nothing_asks_nothing_and_offers_the_action_when_the_history_is_complete(): void
    {
        $this->useScript();
        $id = $this->linkInvestmentsLink($this->owner, $this->plaid, 'main', [['brokerage', 'investment', 'brokerage'], ['card', 'credit', 'credit card']], historyComplete: false);
        $this->predateInvestments($id, allowEmpty: true);
        $this->assertSame('syncing_history', DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status'), 'premise: the history is still downloading');
        $this->answerChecks();

        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertSame('waiting', $item['investments']['state']);
        $this->assertSame(InvestmentStatus::WAITING_HISTORY_MESSAGE, $item['investments']['message']);
        $this->assertSame("Investment details will appear after this link's transactions have downloaded", rtrim($item['investments']['message'], '.'));
        $this->assertFalse($item['investments']['consent_offered'], 'no action');
        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments']);
        $response->assertStatus(409);
        $this->assertSame('waiting', $response->json('error'));
        $this->assertNull($this->investmentsStep($id), 'no step was started');

        $this->recordInvestmentConsent([$id]);
        for ($hour = 0; $hour < 3; $hour++) {
            $this->runInvestmentCheck();
            $this->travel(1)->hours();
        }
        $this->assertSame([], $this->investmentRequests($this->plaid), 'no request while the history downloads, even with the product recorded');
        $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'and no check row');
        $this->recordInvestmentConsent([$id], 'transactions');

        $this->syncAgain($id, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountsOf('main'));
        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertSame(['not_consented', true], [$item['investments']['state'], $item['investments']['consent_offered']], 'the action is offered now');
        $this->assertSame([], $this->investmentRequests($this->plaid), 'completing the history asked nothing');
    }

    /** Settle a consented link's history: a first check, then a full read seven days on. Returns the date that read went through. */
    private function settledConsentedLink(): string
    {
        $id = $this->preFeatureLink();
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->answerChecks();
        $this->runInvestmentCheck();
        $this->travel(7)->days();
        $this->runInvestmentCheck();
        $row = DB::table('plaid_investment_checks')->where('plaid_item_id', $id)->first();
        $this->assertNotNull($row->history_settled_at, 'premise: the history settled');
        $this->assertSame([2, 2], [$this->holdingsAsked(), $this->pagesAsked()], 'premise: two checks so far');

        return $id.'|'.substr((string) $row->complete_through, 0, 10);
    }

    #[Test]
    public function a_link_that_needs_attention_is_paused_with_no_action_or_request_and_after_repair_the_checks_resume_within_their_limits_and_the_next_window_covers_the_gap(): void
    {
        [$id, $through] = explode('|', $this->settledConsentedLink());
        $this->travel(1)->days();

        $this->useStandIn();
        $this->server->scriptFor('/transactions/sync', $this->loginRequired());
        $this->requestSync($id);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertSame(['needs_attention', 'ITEM_LOGIN_REQUIRED'], [$item['status'], $item['attention_reason']], 'premise: a real login failure');
        $this->assertSame(['paused', false], [$item['investments']['state'], $item['investments']['consent_offered']]);
        $this->assertSame(InvestmentStatus::PAUSED_LINK_MESSAGE, $item['investments']['message']);
        $stepBefore = $this->investmentsStep($id);
        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments']);
        $response->assertStatus(409);
        $this->assertSame('needs_repair', $response->json('error'));
        $this->assertSame($stepBefore, $this->investmentsStep($id), 'no step was taken');

        $this->useScript();
        $asked = $this->holdingsAsked();
        for ($hour = 0; $hour < 24; $hour++) {
            $this->travel(1)->hours();
            $this->runInvestmentCheck();
        }
        $this->assertSame($asked, $this->holdingsAsked(), 'no request while the link needs attention, a day past the last one');

        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-repair-1'));
        $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair'])->assertOk();
        $this->travel(1)->minutes();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
        $this->useScript();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-9', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountsOf('main'));
        $this->assertSame('active', $this->investmentLinkOf($this->owner, $id)['status']);

        $start = Carbon::now();
        for ($minute = 0; $minute < 26 * 60; $minute += 5) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->runInvestmentCheck();
        }
        $times = $this->investmentRequestTimes($this->plaid, self::HOLDINGS_PATH);
        $this->assertSame([$start->getTimestamp(), $start->getTimestamp() + 86400], array_slice($times, 2), 'one request at the next run and one a day later');
        $pages = $this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH);
        $resumed = $pages[2];
        $this->assertLessThanOrEqual($through, $resumed['start_date'], 'the first window after repair starts no later than the day the last read went through');
        $this->assertSame($start->copy()->setTimezone('UTC')->toDateString(), $resumed['end_date'], 'and ends today');
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $id)['investments']['state']);
    }

    #[Test]
    public function a_link_whose_bank_permission_expires_is_paused_with_its_data_still_shown_and_resumes_after_repair_and_a_new_expiry_within_the_limits(): void
    {
        $id = $this->preFeatureLink();
        $this->useScript();
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addHour()->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subMinutes(10)->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['investments', 'transactions'],
        ));
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(products: ['investments', 'transactions']));
        $this->answerChecks();
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame('investments,transactions', $this->recordOf($id)[0], 'premise: the health check recorded the product');
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsAsked(), 'premise: asked and stored while the permission lasts');
        $through = Carbon::now()->setTimezone('UTC')->toDateString();
        $stored = $this->investmentAccountIn($this->listInvestments($this->owner), $this->owner, 'acc-main-brokerage');

        $this->travel(2)->hours();
        $item = $this->investmentLinkOf($this->owner, $id);
        $this->assertSame(['needs_attention', 'consent_expired'], [$item['status'], $item['attention_reason']], 'the computed overlay of spec 140');
        $this->assertSame(['paused', false], [$item['investments']['state'], $item['investments']['consent_offered']]);
        $this->assertSame(InvestmentStatus::PAUSED_LINK_MESSAGE, $item['investments']['message']);
        $this->assertSame($stored, $this->investmentAccountIn($this->listInvestments($this->owner), $this->owner, 'acc-main-brokerage'), 'the stored holdings are still served');
        $expiredAt = Carbon::now();
        for ($hour = 1; $hour <= 30; $hour++) {
            $this->travelTo($expiredAt->copy()->addHours($hour));
            $this->runInvestmentCheck();
        }
        $this->assertSame(1, $this->holdingsAsked(), 'no request for a day and more after the expiry');

        $this->useStandIn();
        $this->server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-repair-2'));
        $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair'])->assertOk();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
        $this->useScript();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-main-8', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountsOf('main'));
        $this->assertNotSame('paused', $this->investmentLinkOf($this->owner, $id)['investments']['state'], 'the link is no longer paused');

        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            consentExpiresAt: Carbon::now()->addDays(90)->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subMinutes(10)->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['investments', 'transactions'],
        ));
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame('ok', $this->investmentLinkOf($this->owner, $id)['connection_health']['consent_state']);

        $this->assertSame(0, $this->runInvestmentCheck());
        $this->assertSame(2, $this->holdingsAsked(), 'one request at the next due run');
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->holdingsAsked(), 'and not a second inside the hour');
        $resumed = $this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH)[1];
        $this->assertLessThanOrEqual($through, $resumed['start_date'], 'the window starts no later than the day the last read went through');
        $this->assertSame(Carbon::now()->setTimezone('UTC')->toDateString(), $resumed['end_date']);
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $id)['investments']['state']);
    }
}
