<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Sync\ConsentedProducts;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use GuzzleHttp\Psr7\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * The consent step for investments, beside the one for liabilities: each
 * product reads its own facts (accounts, institution flag, memo, keys
 * refusal, hours, sentences) and neither is refused or answered with the
 * other's. Links are made through POST /items and their queued downloads;
 * Plaid's answers to the step's two calls, failures included, come from the
 * local stand-in through the real Guzzle client.
 */
class InvestmentConsentAvailabilityTest extends TestCase
{
    use ConsentsLiabilities;

    private const INVESTMENTS = 'investments';
    private const LIABILITIES = 'liabilities';

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConsent();
        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    // ---- helpers -------------------------------------------------------

    private function startFor(string $product, string $itemId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product]);
    }

    private function finishFor(string $product, string $itemId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')
            ->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => $product]);
    }

    private function stepFor(string $product, string $itemId): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', $product)->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * A link of $user's with $accounts ([suffix, type, subtype]), in the state
     * a link made before either product is in: consented to transactions only,
     * no institution flag, no row of either product.
     *
     * @param list<array{0: string, 1: string, 2: string}> $accounts
     */
    private function linkOf(User $user, string $key, array $accounts, bool $historyComplete = true): string
    {
        $this->useScript();
        $id = $this->linkAccountsLink($user, $this->plaid, $key, $accounts, $historyComplete);
        $this->predateLiabilities($id);
        $this->predateInvestments($id, allowEmpty: true);
        $this->useStandIn();

        return $id;
    }

    /** A link with a credit card, a brokerage account and a checking account: both products have accounts. */
    private function bothLink(string $key = 'both', ?User $user = null, bool $historyComplete = true): string
    {
        return $this->linkOf($user ?? $this->owner, $key, [
            ['card', 'credit', 'credit card'],
            ['brokerage', 'investment', 'brokerage'],
            ['checking', 'depository', 'checking'],
        ], $historyComplete);
    }

    private function okTokens(int $count = 6): void
    {
        $this->tokenAnswers(...array_fill(0, $count, $this->tokenOk()));
    }

    /** The owner's institution row holds exactly these flags. */
    private function setFlags(array $flags): void
    {
        if (!DB::table('plaid_institutions')->where('user_id', (string) $this->owner->id)->exists()) {
            // The institution row is made by a health check, as it is for a link in use.
            $this->useScript();
            $this->grantByHealthCheck($this->plaid, ['transactions'], ['transactions']);
            $this->useStandIn();
        }
        $rows = DB::table('plaid_institutions')->where('user_id', (string) $this->owner->id)->update($flags);
        $this->assertGreaterThan(0, $rows, 'premise: the owner has an institution row to set');
    }

    private function plaidError(string $type, string $code, int $status = 400): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => 'Plaid stand-in rejected the request: login details of this item'];
    }

    private function classified(string $type, string $code, string $action): array
    {
        $answer = PlaidResponses::error($type, $code, 'a display message');
        $error = PlaidError::fromResponse(new Response($answer['status'], ['Content-Type' => 'application/json'], json_encode($answer['body'])));

        return [OnDemandCatalog::classify($error, $action), $error->errorCode];
    }

    /** A live memo of the product's own action, written the way the product's own writers leave it. */
    private function memoFor(string $itemId, string $product, string $type, string $code, string $classifyAs, ?Carbon $retryAt = null): void
    {
        [$class, $errorCode] = $this->classified($type, $code, $classifyAs);
        $this->assertSame('unavailable', $class['kind'] ?? null, 'premise: Plaid\'s own refusal classifies as unavailable');
        ActionMemos::remember($itemId, (string) $this->owner->id, $product, $class, $errorCode, Carbon::now(), $retryAt);
    }

    private function assertNoStep(string $product, string $itemId, string $why): void
    {
        $this->assertNull($this->stepFor($product, $itemId), $why);
    }

    // ---- the accounts rule is the product's own ------------------------

    #[Test]
    public function each_product_needs_an_account_it_reports_on_and_a_start_adds_only_that_product(): void
    {
        $cardOnly = $this->linkOf($this->owner, 'cardonly', [['card', 'credit', 'credit card'], ['checking', 'depository', 'checking']]);
        $investmentOnly = $this->linkOf($this->owner, 'invonly', [['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']]);
        $this->okTokens(2);

        $refused = $this->startFor(self::INVESTMENTS, $cardOnly);
        $refused->assertStatus(409);
        $this->assertSame('no_accounts', $refused->json('error'), 'a card is no investment account');
        $this->assertNoStep(self::INVESTMENTS, $cardOnly, 'a refusal starts nothing');
        $this->assertCount(0, $this->standInCalls(self::TOKEN_PATH), 'and calls nothing');
        $this->startFor(self::LIABILITIES, $cardOnly)->assertOk();

        $refused = $this->startFor(self::LIABILITIES, $investmentOnly);
        $refused->assertStatus(409);
        $this->assertSame('no_accounts', $refused->json('error'), 'a brokerage account is no liability account');
        $this->assertNoStep(self::LIABILITIES, $investmentOnly, 'a refusal starts nothing');
        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'only the liabilities start called Plaid');
        $this->startFor(self::INVESTMENTS, $investmentOnly)->assertOk();

        $calls = $this->standInCalls(self::TOKEN_PATH);
        $this->assertCount(2, $calls);
        $this->assertSame(['liabilities'], $calls[0]['body']['additional_consented_products']);
        $this->assertSame(['investments'], $calls[1]['body']['additional_consented_products']);
        $this->assertArrayNotHasKey('products', $calls[1]['body'], 'an update asks for the added product only');
        $this->assertSame('started', $this->stepFor(self::INVESTMENTS, $investmentOnly)['state']);
        $this->assertNoStep(self::LIABILITIES, $investmentOnly, 'the other product\'s step is not touched');
    }

    // ---- the institution's flag is the product's own -------------------

    #[Test]
    public function an_institution_that_lacks_one_product_refuses_only_that_product(): void
    {
        $id = $this->bothLink();
        $this->okTokens();

        $this->setFlags(['supports_investments' => false, 'supports_liabilities' => null]);
        $refused = $this->startFor(self::INVESTMENTS, $id);
        $refused->assertStatus(409);
        $refused->assertExactJson([
            'error'    => 'product_unavailable',
            'message'  => OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['investments'],
            'reason'   => 'institution',
            'retry_at' => null,
        ]);
        $this->assertNoStep(self::INVESTMENTS, $id, 'a refusal starts nothing');
        $this->assertCount(0, $this->standInCalls(self::TOKEN_PATH), 'and calls nothing');
        $this->startFor(self::LIABILITIES, $id)->assertOk();

        $this->setFlags(['supports_investments' => null, 'supports_liabilities' => false]);
        $refused = $this->startFor(self::LIABILITIES, $id);
        $refused->assertStatus(409);
        $this->assertSame('institution', $refused->json('reason'));
        $this->assertSame(OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['liabilities'], $refused->json('message'));
        $this->startFor(self::INVESTMENTS, $id)->assertOk();

        $this->setFlags(['supports_investments' => true, 'supports_liabilities' => true]);
        $this->startFor(self::INVESTMENTS, $id)->assertOk();
        $this->startFor(self::LIABILITIES, $id)->assertOk();
    }

    // ---- memos are the product's own -----------------------------------

    public static function memoReasons(): array
    {
        return [
            'a plan memo'        => ['INVALID_INPUT', 'INVALID_PRODUCT', 'plan', false],
            'an institution memo' => ['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED', 'institution', true],
        ];
    }

    #[DataProvider('memoReasons')]
    #[Test]
    public function a_live_memo_of_one_product_refuses_only_that_product(string $type, string $code, string $reason, bool $weekLong): void
    {
        $id = $this->bothLink();
        $this->okTokens();
        $retryAt = Carbon::now()->addDays($weekLong ? 7 : 1)->addSecond();

        $this->memoFor($id, self::INVESTMENTS, $type, $code, OnDemandCatalog::ACTION_INVESTMENTS, $retryAt);
        $refused = $this->startFor(self::INVESTMENTS, $id);
        $refused->assertStatus(409);
        $refused->assertExactJson([
            'error'    => 'product_unavailable',
            'message'  => $reason === 'plan' ? OnDemandCatalog::PLAN_MESSAGES['investments'] : OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['investments'],
            'reason'   => $reason,
            'retry_at' => $retryAt->toIso8601ZuluString(),
        ]);
        $this->startFor(self::LIABILITIES, $id)->assertOk();

        ActionMemos::forget($id, OnDemandCatalog::ACTION_INVESTMENTS);
        $this->memoFor($id, self::LIABILITIES, $type, $code, OnDemandCatalog::ACTION_LIABILITIES, $retryAt);
        $refused = $this->startFor(self::LIABILITIES, $id);
        $refused->assertStatus(409);
        $this->assertSame($reason, $refused->json('reason'));
        $this->assertSame($retryAt->toIso8601ZuluString(), $refused->json('retry_at'));
        $this->startFor(self::INVESTMENTS, $id)->assertOk();
    }

    #[Test]
    public function a_live_consent_memo_of_one_product_lets_that_product_be_asked_again_and_not_the_other(): void
    {
        $id = $this->bothLink();
        $this->recordConsent([$id], 'investments,liabilities,transactions');
        $this->okTokens();
        $this->assertSame('already_consented', $this->startFor(self::INVESTMENTS, $id)->json('error'), 'premise');
        $this->assertSame('already_consented', $this->startFor(self::LIABILITIES, $id)->json('error'), 'premise');

        [$class, $errorCode] = $this->classified('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED', OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS);
        $this->assertSame(OnDemandCatalog::REASON_CONSENT, $class['reason'] ?? null, 'premise: Plaid\'s refusal of a read classifies as consent');
        ActionMemos::remember($id, (string) $this->owner->id, OnDemandCatalog::ACTION_INVESTMENTS, $class, $errorCode, Carbon::now());

        $this->startFor(self::INVESTMENTS, $id)->assertOk();
        $this->assertSame('already_consented', $this->startFor(self::LIABILITIES, $id)->json('error'), 'the liabilities rows are not overridden by it');
    }

    #[Test]
    public function a_consent_memo_of_liabilities_does_not_override_investments_already_consented(): void
    {
        $id = $this->bothLink();
        $this->recordConsent([$id], 'investments,liabilities,transactions');
        $this->okTokens();
        $this->rememberConsentMemo($id);

        $this->startFor(self::LIABILITIES, $id)->assertOk();
        $this->assertSame('already_consented', $this->startFor(self::INVESTMENTS, $id)->json('error'));
    }

    // ---- keys refusals are the product's own ---------------------------

    #[Test]
    public function a_refusal_of_the_owners_keys_for_one_product_refuses_only_that_product_and_only_while_the_record_lacks_it(): void
    {
        $first = $this->bothLink('first');
        $second = $this->bothLink('second');
        $consented = $this->bothLink('consented');
        $this->recordConsent([$consented], 'investments,transactions');
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'), $this->tokenOk(), $this->tokenOk());

        $this->startFor(self::INVESTMENTS, $first)->assertStatus(409)->assertJsonPath('reason', 'plan');
        $refusals = DB::table('plaid_product_refusals')->get();
        $this->assertCount(1, $refusals, 'the keys are remembered as lacking investments');
        $this->assertSame('investments', $refusals[0]->product);

        $refused = $this->startFor(self::INVESTMENTS, $second);
        $refused->assertStatus(409);
        $this->assertSame('product_unavailable', $refused->json('error'));
        $this->assertSame('plan', $refused->json('reason'));
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['investments'], $refused->json('message'));
        $this->assertSame(Carbon::parse((string) $refusals[0]->retry_at)->toIso8601ZuluString(), $refused->json('retry_at'));
        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'the refusal itself called nothing');

        $this->startFor(self::LIABILITIES, $second)->assertOk();
        $this->assertSame('already_consented', $this->startFor(self::INVESTMENTS, $consented)->json('error'), 'a link whose record has it is not refused for the keys');
    }

    #[Test]
    public function a_refusal_of_the_owners_keys_for_liabilities_does_not_refuse_investments(): void
    {
        $first = $this->bothLink('first');
        $second = $this->bothLink('second');
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'), $this->tokenOk());

        $this->startFor(self::LIABILITIES, $first)->assertStatus(409)->assertJsonPath('reason', 'plan');
        $this->assertSame(['liabilities'], DB::table('plaid_product_refusals')->pluck('product')->all());

        $this->startFor(self::INVESTMENTS, $second)->assertOk();
        $this->assertSame('liabilities', $this->standInCalls(self::TOKEN_PATH)[0]['body']['additional_consented_products'][0]);
        $this->assertSame(['investments'], $this->standInCalls(self::TOKEN_PATH)[1]['body']['additional_consented_products']);
    }

    // ---- rows that do not depend on the product ------------------------

    /** @return array<string, array{0: User, 1: string, 2: string}> label => [owner, id, error] */
    private function productNeutralScene(): array
    {
        $scene = [];

        $scene['waiting'] = [$this->owner, $this->bothLink('history', historyComplete: false), 'waiting'];

        $login = $this->bothLink('login');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $login)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $scene['needs_repair'] = [$this->owner, $login, 'needs_repair'];

        $id = $this->bothLink('nosecret');
        DB::table('plaid_item_secrets')->where('plaid_item_id', $id)->delete();
        $scene['other_node'] = [$this->owner, $id, 'other_node'];

        $id = $this->bothLink('ended');
        DB::table('plaid_items')->where('id', $id)->update(['disconnected_at' => Carbon::now()]);
        $scene['link_unavailable'] = [$this->owner, $id, 'link_unavailable'];

        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $id = $this->bothLink('keysgone', $deleter);
        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $scene['keys_changed'] = [$deleter, $id, 'keys_changed'];

        return $scene;
    }

    #[Test]
    public function the_rows_that_do_not_depend_on_the_product_answer_alike_for_both_and_call_nothing(): void
    {
        $scene = $this->productNeutralScene();
        $this->okTokens();
        $this->itemAnswers($this->itemReports(['investments', 'liabilities', 'transactions']));

        foreach ($scene as $label => [$user, $id, $error]) {
            foreach ([self::LIABILITIES, self::INVESTMENTS] as $product) {
                $start = $this->startFor($product, $id, $user);
                $start->assertStatus(409);
                $this->assertSame($error, $start->json('error'), "{$label}: the start's refusal for {$product}");
                $finish = $this->finishFor($product, $id, $user);
                $finish->assertStatus(409);
                $this->assertSame($error, $finish->json('error'), "{$label}: the completion's refusal for {$product}");
                $this->assertNoStep($product, $id, "{$label}: no {$product} step was started");
            }
        }
        $this->assertCount(0, $this->standInCalls(self::TOKEN_PATH), 'no token was asked');
        $this->assertCount(0, $this->standInCalls(self::ITEM_PATH), 'no confirmation was asked');
    }

    #[Test]
    public function a_link_needing_repair_is_told_to_repair_first_in_the_products_own_sentence(): void
    {
        $login = $this->bothLink('login');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $login)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        foreach ([self::LIABILITIES, self::INVESTMENTS] as $product) {
            $this->assertArrayHasKey($product, ConsentCatalog::NEEDS_REPAIR_MESSAGES, 'premise: the catalogue has the product');
            foreach ([$this->startFor($product, $login), $this->finishFor($product, $login)] as $response) {
                $response->assertStatus(409);
                $this->assertSame('needs_repair', $response->json('error'));
                $this->assertSame(ConsentCatalog::NEEDS_REPAIR_MESSAGES[$product], $response->json('message'), "the {$product} sentence");
            }
        }
        $this->assertNotSame(ConsentCatalog::NEEDS_REPAIR_MESSAGES['liabilities'], ConsentCatalog::NEEDS_REPAIR_MESSAGES['investments'], 'premise: the two sentences differ');
    }

    // ---- what a refused start remembers, with the product's own settings ----

    #[Test]
    public function a_start_refused_for_the_plan_is_a_409_with_the_investments_sentence_and_remembers_the_keys_for_the_investments_hours(): void
    {
        config(['plaid-integration.investments_plan_unavailable_hours' => 30]);
        $this->assertSame(24, config('plaid-integration.liabilities_plan_unavailable_hours'), 'premise: the liabilities setting differs');
        $id = $this->bothLink();
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'));
        $startedAt = Carbon::now();

        $response = $this->startFor(self::INVESTMENTS, $id);

        $response->assertStatus(409);
        $response->assertExactJson([
            'error'    => 'product_unavailable',
            'reason'   => 'plan',
            'message'  => OnDemandCatalog::PLAN_MESSAGES['investments'],
            'retry_at' => $startedAt->copy()->addHours(30)->addSecond()->toIso8601ZuluString(),
        ]);
        $refusals = DB::table('plaid_product_refusals')->get();
        $this->assertCount(1, $refusals);
        $this->assertSame(['investments', 'INVALID_PRODUCT'], [$refusals[0]->product, $refusals[0]->last_error_code]);
        $this->assertSame($startedAt->getTimestamp() + 30 * 3600 + 1, Carbon::parse((string) $refusals[0]->retry_at)->getTimestamp(), 'the product\'s own hours, plus one second');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a plan refusal belongs to the keys, not to the link');
        $this->assertSame(['idle', 'product_unavailable'], [$this->stepFor(self::INVESTMENTS, $id)['state'], $this->stepFor(self::INVESTMENTS, $id)['outcome']]);
        $this->assertNoStep(self::LIABILITIES, $id, 'the liabilities step is not touched');
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is untouched');
        $this->assertSame('transactions', $this->recordOf($id)[0]);
    }

    #[Test]
    public function the_liabilities_hours_still_apply_to_a_liabilities_refusal_when_investments_has_its_own(): void
    {
        config(['plaid-integration.investments_plan_unavailable_hours' => 30]);
        $id = $this->bothLink();
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'));
        $startedAt = Carbon::now();

        $response = $this->startFor(self::LIABILITIES, $id);

        $response->assertStatus(409);
        $this->assertSame($startedAt->copy()->addHours(24)->addSecond()->toIso8601ZuluString(), $response->json('retry_at'));
        $this->assertSame(['liabilities'], DB::table('plaid_product_refusals')->pluck('product')->all());
    }

    #[Test]
    public function a_start_refused_for_the_institution_is_a_409_remembers_the_link_for_the_investments_days_and_no_keys_refusal(): void
    {
        config(['plaid-integration.investments_institution_unavailable_days' => 9]);
        $this->assertSame(7, config('plaid-integration.liabilities_institution_unavailable_days'), 'premise: the liabilities setting differs');
        $id = $this->bothLink();
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));
        $retryAt = Carbon::now()->addHours(216)->addSecond();

        $response = $this->startFor(self::INVESTMENTS, $id);

        $response->assertStatus(409);
        $response->assertExactJson([
            'error'    => 'product_unavailable',
            'reason'   => 'institution',
            'message'  => OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['investments'],
            'retry_at' => $retryAt->toIso8601ZuluString(),
        ]);
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'never a keys refusal for an institution answer');
        $memos = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->get();
        $this->assertCount(1, $memos, 'one memo');
        $this->assertSame('investments', $memos[0]->action);
        $this->assertSame(['institution', OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['investments'], 'PRODUCTS_NOT_SUPPORTED'], [$memos[0]->kind, $memos[0]->message, $memos[0]->last_error_code]);
        $this->assertSame($retryAt->getTimestamp(), Carbon::parse((string) $memos[0]->retry_at)->getTimestamp(), 'start + 216 h + 1 s');
        $this->assertSame(['idle', 'product_unavailable'], [$this->stepFor(self::INVESTMENTS, $id)['state'], $this->stepFor(self::INVESTMENTS, $id)['outcome']]);
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is untouched');
    }

    #[Test]
    public function the_liabilities_days_still_apply_to_a_liabilities_institution_refusal_when_investments_has_its_own(): void
    {
        config(['plaid-integration.investments_institution_unavailable_days' => 9]);
        $id = $this->bothLink();
        $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));
        $retryAt = Carbon::now()->addHours(168)->addSecond();

        $response = $this->startFor(self::LIABILITIES, $id);

        $response->assertStatus(409);
        $this->assertSame($retryAt->toIso8601ZuluString(), $response->json('retry_at'));
        $this->assertSame('liabilities', DB::table('plaid_action_memos')->where('plaid_item_id', $id)->value('action'));
    }

    public static function otherStartFailures(): array
    {
        return [
            'a 500'                => ['500'],
            'an html 502'          => ['html_502'],
            'a refused connection' => ['refused'],
        ];
    }

    #[DataProvider('otherStartFailures')]
    #[Test]
    public function any_other_start_failure_is_a_502_with_the_investments_sentence_and_remembers_nothing(string $failure): void
    {
        $id = $this->bothLink();
        match ($failure) {
            '500'      => $this->tokenAnswers(['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']),
            'html_502' => $this->tokenAnswers(['mode' => 'html_502']),
            'refused'  => PlaidStandInServer::bindRefused($this->app),
        };

        $response = $this->startFor(self::INVESTMENTS, $id);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES['investments']]);
        $this->assertNotSame(ConsentCatalog::START_FAILED, $response->json('message'), 'not the liabilities sentence');
        $this->assertSame(['idle', 'start_failed'], [$this->stepFor(self::INVESTMENTS, $id)['state'], $this->stepFor(self::INVESTMENTS, $id)['outcome']]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count());
        $this->assertSame(0, DB::table('plaid_product_refusals')->count());
    }

    // ---- the product action's failure kinds, through the real client (T034a) ----

    public static function failureKinds(): array
    {
        return [
            'an API 500'            => ['plaid_error', ['status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'rate limited'          => ['rate_limited', []],
            'rejected keys'         => ['plaid_error', ['status' => 401, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_API_KEYS']],
            'the institution down'  => ['plaid_error', ['status' => 400, 'error_type' => 'INSTITUTION_ERROR', 'error_code' => 'INSTITUTION_DOWN']],
            'a refused connection'  => ['refused', []],
        ];
    }

    private function bindFailureKind(string $mode, array $options): void
    {
        if ($mode === 'refused') {
            PlaidStandInServer::bindRefused($this->app);

            return;
        }
        $this->tokenAnswers(['mode' => $mode] + $options);
    }

    #[DataProvider('failureKinds')]
    #[Test]
    public function every_failure_kind_of_the_investments_start_is_the_fixed_502_and_never_an_error_in_the_log(string $mode, array $options): void
    {
        $id = $this->bothLink();
        $before = $this->linkSnapshot($id);
        $this->bindFailureKind($mode, $options);

        $response = $this->startFor(self::INVESTMENTS, $id);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES['investments']]);
        $step = $this->stepFor(self::INVESTMENTS, $id);
        $this->assertNotNull($step, 'the step row exists');
        $this->assertNotSame('started', $step['state'], 'the step is released, never left started');
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        $this->assertNoStep(self::LIABILITIES, $id, 'the liabilities step is untouched');
        $this->assertSame($before, $this->linkSnapshot($id));
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString('Undefined array key', $line, 'no sentence table lacked the product');
            $this->assertStringNotContainsString('ErrorException', $line);
        }
        $this->assertStringNotContainsString('Plaid stand-in rejected', $response->getContent());
    }

    #[DataProvider('failureKinds')]
    #[Test]
    public function every_failure_kind_of_the_liabilities_start_is_the_fixed_502_as_before(string $mode, array $options): void
    {
        $id = $this->bothLink();
        $this->bindFailureKind($mode, $options);

        $response = $this->startFor(self::LIABILITIES, $id);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED]);
        $this->assertSame(['idle', 'start_failed'], [$this->stepFor(self::LIABILITIES, $id)['state'], $this->stepFor(self::LIABILITIES, $id)['outcome']]);
        $this->assertNoStep(self::INVESTMENTS, $id, 'the investments step is untouched');
        $this->assertSame(0, DB::table('plaid_action_memos')->count());
        $this->assertSame(0, DB::table('plaid_product_refusals')->count());
    }

    // ---- the completion's sentences are the product's own ---------------

    #[Test]
    public function a_confirmed_grant_answers_with_the_investments_sentence_and_records_only_investments(): void
    {
        $id = $this->bothLink();
        $this->okTokens(1);
        $this->itemAnswers($this->itemReports(['investments', 'transactions']));

        $this->startFor(self::INVESTMENTS, $id)->assertOk();
        $response = $this->finishFor(self::INVESTMENTS, $id);

        $response->assertOk();
        $this->assertSame(['product', 'outcome', 'message'], array_keys($response->json('consent')));
        $this->assertSame('investments', $response->json('consent.product'));
        $this->assertSame('granted', $response->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::GRANTED_MESSAGES['investments'], $response->json('consent.message'));
        $this->assertNotSame(ConsentCatalog::GRANTED, $response->json('consent.message'), 'not the liabilities sentence');
        $this->assertSame('investments,transactions', $this->recordOf($id)[0]);
        $this->assertNoStep(self::LIABILITIES, $id, 'the liabilities step is untouched');
    }

    #[Test]
    public function a_report_without_investments_is_not_granted_in_the_investments_sentence_and_a_failed_confirmation_is_unconfirmed(): void
    {
        $id = $this->bothLink();
        $this->okTokens(1);
        $this->itemAnswers($this->itemReports(['liabilities', 'transactions']), $this->plaidFails());

        $this->startFor(self::INVESTMENTS, $id)->assertOk();
        $response = $this->finishFor(self::INVESTMENTS, $id);

        $response->assertOk();
        $this->assertSame('not_granted', $response->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::NOT_GRANTED_MESSAGES['investments'], $response->json('consent.message'));
        $this->assertSame('liabilities,transactions', $this->recordOf($id)[0], 'the record is what Plaid reported, and a report of another product does not hold investments');
        $this->assertFalse(ConsentedProducts::contains($this->recordOf($id)[0], 'investments'));

        $this->startFor(self::INVESTMENTS, $id)->assertOk();
        $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
        $failed = $this->finishFor(self::INVESTMENTS, $id);

        $failed->assertOk();
        $this->assertSame('unconfirmed', $failed->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::UNCONFIRMED, $failed->json('consent.message'), 'the unconfirmed sentence is the same for every product');
        $this->assertSame('investments', $failed->json('consent.product'));
    }

    #[Test]
    public function the_liabilities_completion_keeps_its_own_sentences(): void
    {
        $id = $this->bothLink();
        $this->okTokens(1);
        $this->itemAnswers($this->itemReports(['liabilities', 'transactions']));

        $this->startFor(self::LIABILITIES, $id)->assertOk();
        $response = $this->finishFor(self::LIABILITIES, $id);

        $this->assertSame('liabilities', $response->json('consent.product'));
        $this->assertSame('granted', $response->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::GRANTED, $response->json('consent.message'));
    }

    // ---- ownership and validation --------------------------------------

    public static function products(): array
    {
        return ['liabilities' => [self::LIABILITIES], 'investments' => [self::INVESTMENTS]];
    }

    #[DataProvider('products')]
    #[Test]
    public function another_users_link_is_a_404_for_both_modes_and_nothing_is_called(string $product): void
    {
        $id = $this->bothLink();
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $this->okTokens();
        $before = $this->linkSnapshot($id);

        $start = $this->startFor($product, $id, $other);
        $finish = $this->finishFor($product, $id, $other);

        $start->assertStatus(404);
        $finish->assertStatus(404);
        $this->assertCount(0, $this->server->requests(), 'Plaid was not called');
        $this->assertNoStep($product, $id, 'no step was started');
        $this->assertSame($before, $this->linkSnapshot($id));
    }

    #[Test]
    public function a_product_that_is_not_consentable_is_still_a_422_on_both_endpoints(): void
    {
        $id = $this->bothLink();
        $this->okTokens(1);

        foreach (['transactions', 'statements', 'INVESTMENTS', 'investment'] as $product) {
            $start = $this->startFor($product, $id);
            $finish = $this->finishFor($product, $id);

            $start->assertStatus(422);
            $finish->assertStatus(422);
            $this->assertArrayHasKey('product', $start->json('errors'));
            $this->assertArrayHasKey('product', $finish->json('errors'));
        }
        $this->assertCount(0, $this->server->requests());
        $this->assertSame(0, DB::table('plaid_consent_steps')->count());
    }
}
