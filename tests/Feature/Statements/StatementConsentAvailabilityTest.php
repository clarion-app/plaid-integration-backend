<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use ClarionApp\PlaidIntegration\Sync\ConsentedProducts;
use ClarionApp\PlaidIntegration\Sync\ProductRefusals;
use GuzzleHttp\Psr7\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * The consent step for statements, beside the ones for liabilities and
 * investments: each product reads its own facts (accounts, institution flag,
 * memo, keys refusal, hours, sentences) and none is refused or answered with
 * another's. The update-mode token asks for statements the way Plaid wants
 * it (as a product with a date range, never as an additional consented
 * product). Links are made through POST /items and their queued downloads;
 * Plaid's answers to the step's two calls, failures included, come from the
 * local stand-in through the real Guzzle client.
 */
class StatementConsentAvailabilityTest extends TestCase
{
    use ConsentsLiabilities, ChecksStatements {
        ChecksStatements::linkSnapshot insteadof ConsentsLiabilities;
    }

    private const STATEMENTS = 'statements';
    private const LIABILITIES = 'liabilities';
    private const INVESTMENTS = 'investments';

    /** Three hundred characters of text no answer of ours may repeat. */
    private const DISPLAY = 'The login details of this item have changed. The login details of this item have changed. The login details of this item have changed. The login details of this item have changed. The login details of this item have changed. The login details of this item have changed. The login details of this item have changed. ';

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
     * a link made before the products are in: consented to transactions only,
     * no institution flag, no row of any of the three products.
     *
     * @param list<array{0: string, 1: string, 2: string}> $accounts
     */
    private function linkOf(User $user, string $key, array $accounts, bool $historyComplete = true): string
    {
        $this->useScript();
        $id = $this->linkAccountsLink($user, $this->plaid, $key, $accounts, $historyComplete);
        $this->predateLiabilities($id);
        $this->predateInvestments($id, allowEmpty: true);
        $this->predateStatements($id, allowEmpty: true);
        $this->useStandIn();

        return $id;
    }

    /** A link with a credit card, a brokerage account and a checking account: all three products have accounts. */
    private function allLink(string $key = 'all', ?User $user = null, bool $historyComplete = true): string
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
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => self::DISPLAY];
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

    private function fingerprint(): string
    {
        $value = DB::table('plaid_credentials')->where('user_id', (string) $this->owner->id)->value('key_fingerprint');
        $this->assertIsString($value, 'premise: the owner has keys with a fingerprint');

        return $value;
    }

    /** The body of the nth /link/token/create the stand-in saw. */
    private function tokenBody(int $n = 0): array
    {
        $calls = $this->standInCalls(self::TOKEN_PATH);
        $this->assertArrayHasKey($n, $calls, "premise: the stand-in saw token request {$n}");

        return $calls[$n]['body'];
    }

    /** Nothing of Plaid's own text, a key or a token in any answer, row, log line or announcement. */
    private function assertNothingLeaked(...$responses): void
    {
        $texts = [
            'the step rows'   => json_encode(DB::table('plaid_consent_steps')->get()),
            'the log'         => implode("\n", $this->logged),
            'the memos'       => json_encode(DB::table('plaid_action_memos')->get()),
            'the refusals'    => json_encode(DB::table('plaid_product_refusals')->get()),
            'the sync states' => json_encode(DB::table('plaid_item_sync_states')->get()),
            'the items'       => json_encode(DB::table('plaid_items')->get()),
            'the checks'      => json_encode(DB::table('plaid_statement_checks')->get()),
        ];
        foreach ($responses as $i => $response) {
            $texts['response '.$i] = $response->getContent();
        }
        foreach ($texts as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, 'Plaid stand-in rejected', 'login details of this item', trim(self::DISPLAY), 'req-standin'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "{$where} carries {$needle}");
            }
        }
    }

    // ---- the accounts rule is the product's own ------------------------

    #[Test]
    public function statements_needs_an_open_depository_account_and_a_start_adds_only_that_product(): void
    {
        $brokerageOnly = $this->linkOf($this->owner, 'brk', [['brokerage', 'investment', 'brokerage']]);
        $checkingOnly = $this->linkOf($this->owner, 'chk', [['checking', 'depository', 'checking']]);
        $cardOnly = $this->linkOf($this->owner, 'card', [['card', 'credit', 'credit card']]);
        $closedOnly = $this->linkOf($this->owner, 'closed', [['checking', 'depository', 'checking']]);
        $closed = DB::table('plaid_accounts')->where('plaid_item_id', $closedOnly)->update(['closed_at' => Carbon::now()->subDay()]);
        $this->assertSame(1, $closed, 'premise: the only checking account is closed');
        $this->okTokens();

        $refused = $this->startFor(self::STATEMENTS, $brokerageOnly);
        $refused->assertStatus(409);
        $this->assertSame('no_accounts', $refused->json('error'), 'a brokerage account is no statement account');
        $this->assertNoStep(self::STATEMENTS, $brokerageOnly, 'a refusal starts nothing');
        $this->assertCount(0, $this->standInCalls(self::TOKEN_PATH), 'and calls nothing');
        $this->startFor(self::INVESTMENTS, $brokerageOnly)->assertOk();
        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'only the investments start called Plaid');

        $refused = $this->startFor(self::STATEMENTS, $cardOnly);
        $refused->assertStatus(409);
        $this->assertSame('no_accounts', $refused->json('error'), 'a credit card is no statement account (depository only)');
        $this->assertNoStep(self::STATEMENTS, $cardOnly, 'a refusal starts nothing');
        $this->startFor(self::LIABILITIES, $cardOnly)->assertOk();
        $this->assertCount(2, $this->standInCalls(self::TOKEN_PATH));

        $refused = $this->startFor(self::STATEMENTS, $closedOnly);
        $refused->assertStatus(409);
        $this->assertSame('no_accounts', $refused->json('error'), 'a closed account is not offered');
        $this->assertNoStep(self::STATEMENTS, $closedOnly, 'a refusal starts nothing');
        $this->assertCount(2, $this->standInCalls(self::TOKEN_PATH), 'and calls nothing');

        foreach ([self::LIABILITIES, self::INVESTMENTS] as $other) {
            $refused = $this->startFor($other, $checkingOnly);
            $refused->assertStatus(409);
            $this->assertSame('no_accounts', $refused->json('error'), "a checking account is no {$other} account");
        }
        $this->assertCount(2, $this->standInCalls(self::TOKEN_PATH), 'neither refusal called Plaid');
        $this->startFor(self::STATEMENTS, $checkingOnly)->assertOk();

        $this->assertCount(3, $this->standInCalls(self::TOKEN_PATH));
        $this->assertSame('started', $this->stepFor(self::STATEMENTS, $checkingOnly)['state']);
        $this->assertNoStep(self::LIABILITIES, $checkingOnly, 'the other products\' steps are not touched');
        $this->assertNoStep(self::INVESTMENTS, $checkingOnly, 'the other products\' steps are not touched');
    }

    // ---- the update-mode body -------------------------------------------

    #[Test]
    public function a_statements_start_asks_for_the_product_with_a_range_ending_yesterday_and_never_for_an_additional_consented_product(): void
    {
        $id = $this->allLink();
        $this->okTokens(1);

        $this->startFor(self::STATEMENTS, $id)->assertOk();

        $body = $this->tokenBody();
        $this->assertSame($this->accessTokenFor('all'), $body['access_token'], 'the link\'s own access token');
        $this->assertSame(['statements'], $body['products']);
        $this->assertSame(['start_date' => '2024-12-05', 'end_date' => '2026-12-05'], $body['statements'], 'yesterday (UTC) and 730 days before it');
        $this->assertArrayNotHasKey('additional_consented_products', $body, 'Plaid refuses statements there');
        $this->assertArrayNotHasKey('optional_products', $body);
        $this->assertSame(['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'access_token', 'products', 'statements'], array_keys($body), 'exactly the update-mode keys and the two statements ones');
        $this->assertCount(1, $this->server->requests(), 'nothing else was asked of Plaid');
        $this->assertSame('started', $this->stepFor(self::STATEMENTS, $id)['state']);
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');
    }

    #[Test]
    public function the_range_is_the_history_setting_in_months_and_the_dates_are_utc(): void
    {
        $id = $this->allLink();
        $this->okTokens(2);

        config(['plaid-integration.statements_history_months' => 3]);
        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $this->assertSame(['start_date' => '2026-09-05', 'end_date' => '2026-12-05'], $this->tokenBody(0)['statements'], 'end date minus three months');

        // Just after midnight UTC, the clock of a user west of Greenwich still shows the evening before.
        config(['plaid-integration.statements_history_months' => 24]);
        $this->travelTo(Carbon::parse('2026-12-07 00:00:30', 'UTC'));
        DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->delete();
        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $this->assertSame(['start_date' => '2024-12-06', 'end_date' => '2026-12-06'], $this->tokenBody(1)['statements']);
    }

    #[Test]
    public function the_liabilities_and_investments_update_bodies_are_what_they_were(): void
    {
        $id = $this->allLink();
        $this->okTokens(3);

        $this->startFor(self::LIABILITIES, $id)->assertOk();
        $this->startFor(self::INVESTMENTS, $id)->assertOk();
        $this->startFor(self::STATEMENTS, $id)->assertOk();

        foreach ([0 => 'liabilities', 1 => 'investments'] as $n => $product) {
            $body = $this->tokenBody($n);
            $this->assertSame(['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'access_token', 'additional_consented_products'], array_keys($body), "{$product}: no product, no date range");
            $this->assertSame([$product], $body['additional_consented_products']);
            $this->assertSame($this->accessTokenFor('all'), $body['access_token']);
        }
        $this->assertArrayHasKey('statements', $this->tokenBody(2), 'premise: the third call was the statements start');
    }

    // ---- the institution's flag is the product's own -------------------

    #[Test]
    public function an_institution_that_lacks_statements_refuses_only_statements_and_one_that_lacks_investments_does_not_refuse_it(): void
    {
        $id = $this->allLink();
        $this->okTokens();

        $this->setFlags(['supports_statements' => false, 'supports_investments' => null, 'supports_liabilities' => null]);
        $refused = $this->startFor(self::STATEMENTS, $id);
        $refused->assertStatus(409);
        $refused->assertExactJson([
            'error'    => 'product_unavailable',
            'message'  => OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['statements'],
            'reason'   => 'institution',
            'retry_at' => null,
        ]);
        $this->assertNoStep(self::STATEMENTS, $id, 'a refusal starts nothing');
        $this->assertCount(0, $this->standInCalls(self::TOKEN_PATH), 'and calls nothing');
        $this->startFor(self::LIABILITIES, $id)->assertOk();
        $this->startFor(self::INVESTMENTS, $id)->assertOk();

        $this->setFlags(['supports_statements' => true, 'supports_investments' => false, 'supports_liabilities' => false]);
        $this->startFor(self::STATEMENTS, $id)->assertOk();
        foreach ([self::LIABILITIES, self::INVESTMENTS] as $other) {
            DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', $other)->delete();
            $refused = $this->startFor($other, $id);
            $refused->assertStatus(409);
            $this->assertSame('institution', $refused->json('reason'), "{$other} is refused by its own flag");
        }

        $this->setFlags(['supports_statements' => null]);
        DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->where('product', self::STATEMENTS)->delete();
        $this->startFor(self::STATEMENTS, $id)->assertOk();
    }

    // ---- memos are the product's own -----------------------------------

    public static function memoReasons(): array
    {
        return [
            'a plan memo'         => ['INVALID_INPUT', 'INVALID_PRODUCT', 'plan', false],
            'an institution memo' => ['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED', 'institution', true],
        ];
    }

    #[DataProvider('memoReasons')]
    #[Test]
    public function a_live_memo_of_statements_refuses_only_statements_and_a_memo_of_another_product_does_not_refuse_it(string $type, string $code, string $reason, bool $weekLong): void
    {
        $id = $this->allLink();
        $this->okTokens();
        $retryAt = Carbon::now()->addDays($weekLong ? 7 : 1)->addSecond();

        $this->memoFor($id, self::STATEMENTS, $type, $code, OnDemandCatalog::ACTION_STATEMENTS, $retryAt);
        $refused = $this->startFor(self::STATEMENTS, $id);
        $refused->assertStatus(409);
        $refused->assertExactJson([
            'error'    => 'product_unavailable',
            'message'  => $reason === 'plan' ? OnDemandCatalog::PLAN_MESSAGES['statements'] : OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['statements'],
            'reason'   => $reason,
            'retry_at' => $retryAt->toIso8601ZuluString(),
        ]);
        $this->startFor(self::LIABILITIES, $id)->assertOk();
        $this->startFor(self::INVESTMENTS, $id)->assertOk();

        ActionMemos::forget($id, OnDemandCatalog::ACTION_STATEMENTS);
        $this->memoFor($id, self::LIABILITIES, $type, $code, OnDemandCatalog::ACTION_LIABILITIES, $retryAt);
        $this->memoFor($id, self::INVESTMENTS, $type, $code, OnDemandCatalog::ACTION_INVESTMENTS, $retryAt);
        $this->startFor(self::STATEMENTS, $id)->assertOk();
    }

    #[Test]
    public function a_live_consent_memo_of_statements_lets_statements_be_asked_again_and_not_the_others(): void
    {
        $id = $this->allLink();
        $this->recordConsent([$id], 'investments,liabilities,statements,transactions');
        $this->okTokens();
        foreach ([self::STATEMENTS, self::LIABILITIES, self::INVESTMENTS] as $product) {
            $this->assertSame('already_consented', $this->startFor($product, $id)->json('error'), "premise: {$product}");
        }

        [$class, $errorCode] = $this->classified('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED', OnDemandCatalog::ACTION_STATEMENTS_LIST);
        $this->assertSame(OnDemandCatalog::REASON_CONSENT, $class['reason'] ?? null, 'premise: Plaid\'s refusal of a list classifies as consent');
        ActionMemos::remember($id, (string) $this->owner->id, OnDemandCatalog::ACTION_STATEMENTS, $class, $errorCode, Carbon::now());

        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $this->assertSame('already_consented', $this->startFor(self::LIABILITIES, $id)->json('error'), 'the liabilities rows are not overridden by it');
        $this->assertSame('already_consented', $this->startFor(self::INVESTMENTS, $id)->json('error'), 'nor the investments rows');
    }

    #[Test]
    public function a_consent_memo_of_another_product_does_not_override_statements_already_consented(): void
    {
        $id = $this->allLink();
        $this->recordConsent([$id], 'investments,liabilities,statements,transactions');
        $this->okTokens();
        $this->rememberConsentMemo($id);

        $this->startFor(self::LIABILITIES, $id)->assertOk();
        $this->assertSame('already_consented', $this->startFor(self::STATEMENTS, $id)->json('error'));
    }

    // ---- keys refusals are the product's own ---------------------------

    #[Test]
    public function a_refusal_of_the_owners_keys_for_statements_refuses_only_statements_and_only_while_the_record_lacks_it(): void
    {
        $first = $this->allLink('first');
        $second = $this->allLink('second');
        $consented = $this->allLink('consented');
        $this->recordConsent([$consented], 'statements,transactions');
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'), $this->tokenOk(), $this->tokenOk());

        $this->startFor(self::STATEMENTS, $first)->assertStatus(409)->assertJsonPath('reason', 'plan');
        $refusals = DB::table('plaid_product_refusals')->get();
        $this->assertCount(1, $refusals, 'the keys are remembered as lacking statements');
        $this->assertSame('statements', $refusals[0]->product);

        $refused = $this->startFor(self::STATEMENTS, $second);
        $refused->assertStatus(409);
        $this->assertSame('product_unavailable', $refused->json('error'));
        $this->assertSame('plan', $refused->json('reason'));
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['statements'], $refused->json('message'));
        $this->assertSame(Carbon::parse((string) $refusals[0]->retry_at)->toIso8601ZuluString(), $refused->json('retry_at'));
        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'the refusal itself called nothing');

        $this->startFor(self::LIABILITIES, $second)->assertOk();
        $this->startFor(self::INVESTMENTS, $second)->assertOk();
        $this->assertSame('already_consented', $this->startFor(self::STATEMENTS, $consented)->json('error'), 'a link whose record has it is not refused for the keys');
    }

    #[Test]
    public function a_refusal_of_the_owners_keys_for_liabilities_or_investments_does_not_refuse_statements(): void
    {
        $first = $this->allLink('first');
        $second = $this->allLink('second');
        $third = $this->allLink('third');
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'), $this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'), $this->tokenOk());

        $this->startFor(self::LIABILITIES, $first)->assertStatus(409)->assertJsonPath('reason', 'plan');
        $this->startFor(self::INVESTMENTS, $second)->assertStatus(409)->assertJsonPath('reason', 'plan');
        $this->assertEqualsCanonicalizing(['liabilities', 'investments'], DB::table('plaid_product_refusals')->pluck('product')->all());

        $this->startFor(self::STATEMENTS, $third)->assertOk();
        $this->assertSame(['statements'], $this->tokenBody(2)['products']);
    }

    #[Test]
    public function an_inferred_refusal_of_statements_does_not_refuse_the_consent_step(): void
    {
        $id = $this->allLink();
        ProductRefusals::remember((string) $this->owner->id, $this->fingerprint(), self::STATEMENTS, 'INVALID_FIELD', Carbon::now(), inferred: true);
        $this->assertSame(['statements:inferred'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'premise: only an inferred row');
        $this->okTokens(1);

        $this->startFor(self::STATEMENTS, $id)->assertOk();

        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'it asked Plaid');
        $this->assertSame(['statements:inferred'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'and the row is unchanged');
    }

    #[Test]
    public function after_an_inferred_refusal_of_statements_the_items_list_still_offers_statements(): void
    {
        $id = $this->allLink();
        ProductRefusals::remember((string) $this->owner->id, $this->fingerprint(), self::STATEMENTS, 'INVALID_FIELD', Carbon::now(), inferred: true);
        $this->assertSame(['statements:inferred'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'premise: only an inferred row');

        $items = $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');

        $item = collect($items)->firstWhere('id', $id);
        $this->assertNotNull($item, 'premise: the link is listed');
        $this->assertArrayHasKey('statements', $item, 'the item carries its statements block');
        $this->assertSame('not_consented', $item['statements']['state']);
        $this->assertTrue($item['statements']['consent_offered'], 'an inferred refusal does not take the offer away');
        $this->assertSame(['statements:inferred'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'and the row is unchanged');
    }

    // ---- rows that do not depend on the product ------------------------

    /** @return array<string, array{0: User, 1: string, 2: string}> label => [owner, id, error] */
    private function productNeutralScene(): array
    {
        $scene = [];

        $scene['waiting'] = [$this->owner, $this->allLink('history', historyComplete: false), 'waiting'];

        $login = $this->allLink('login');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $login)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $scene['needs_repair'] = [$this->owner, $login, 'needs_repair'];

        $id = $this->allLink('nosecret');
        DB::table('plaid_item_secrets')->where('plaid_item_id', $id)->delete();
        $scene['other_node'] = [$this->owner, $id, 'other_node'];

        $id = $this->allLink('ended');
        DB::table('plaid_items')->where('id', $id)->update(['disconnected_at' => Carbon::now()]);
        $scene['link_unavailable'] = [$this->owner, $id, 'link_unavailable'];

        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $id = $this->allLink('keysgone', $deleter);
        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $scene['keys_changed'] = [$deleter, $id, 'keys_changed'];

        return $scene;
    }

    #[Test]
    public function the_rows_that_do_not_depend_on_the_product_answer_alike_for_all_three_and_call_nothing(): void
    {
        $scene = $this->productNeutralScene();
        $this->okTokens();
        $this->itemAnswers($this->itemReports(['investments', 'liabilities', 'statements', 'transactions']));

        foreach ($scene as $label => [$user, $id, $error]) {
            foreach ([self::LIABILITIES, self::INVESTMENTS, self::STATEMENTS] as $product) {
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
        $login = $this->allLink('login');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $login)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        foreach ([self::LIABILITIES, self::INVESTMENTS, self::STATEMENTS] as $product) {
            $this->assertArrayHasKey($product, ConsentCatalog::NEEDS_REPAIR_MESSAGES, 'premise: the catalogue has the product');
            foreach ([$this->startFor($product, $login), $this->finishFor($product, $login)] as $response) {
                $response->assertStatus(409);
                $this->assertSame('needs_repair', $response->json('error'));
                $this->assertSame(ConsentCatalog::NEEDS_REPAIR_MESSAGES[$product], $response->json('message'), "the {$product} sentence");
            }
        }
        $this->assertCount(3, array_unique(ConsentCatalog::NEEDS_REPAIR_MESSAGES), 'premise: the three sentences differ');
    }

    // ---- what a refused start remembers, with the product's own settings ----

    #[Test]
    public function a_start_refused_for_the_plan_is_a_409_with_the_statements_sentence_and_remembers_the_keys_for_the_statements_hours(): void
    {
        config(['plaid-integration.statements_plan_unavailable_hours' => 30]);
        $this->assertSame(24, config('plaid-integration.liabilities_plan_unavailable_hours'), 'premise: the liabilities setting differs');
        $this->assertSame(24, config('plaid-integration.investments_plan_unavailable_hours'), 'premise: the investments setting differs');
        $id = $this->allLink();
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'));
        $startedAt = Carbon::now();

        $response = $this->startFor(self::STATEMENTS, $id);

        $response->assertStatus(409);
        $response->assertExactJson([
            'error'    => 'product_unavailable',
            'reason'   => 'plan',
            'message'  => OnDemandCatalog::PLAN_MESSAGES['statements'],
            'retry_at' => $startedAt->copy()->addHours(30)->addSecond()->toIso8601ZuluString(),
        ]);
        $refusals = DB::table('plaid_product_refusals')->get();
        $this->assertCount(1, $refusals);
        $this->assertSame(['statements', 'INVALID_PRODUCT'], [$refusals[0]->product, $refusals[0]->last_error_code]);
        $this->assertSame($startedAt->getTimestamp() + 30 * 3600 + 1, Carbon::parse((string) $refusals[0]->retry_at)->getTimestamp(), 'the product\'s own hours, plus one second');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a plan refusal belongs to the keys, not to the link');
        $this->assertSame(['idle', 'product_unavailable'], [$this->stepFor(self::STATEMENTS, $id)['state'], $this->stepFor(self::STATEMENTS, $id)['outcome']]);
        $this->assertNoStep(self::LIABILITIES, $id, 'the liabilities step is not touched');
        $this->assertNoStep(self::INVESTMENTS, $id, 'the investments step is not touched');
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is untouched');
        $this->assertSame('transactions', $this->recordOf($id)[0]);
    }

    #[Test]
    public function the_other_products_hours_still_apply_to_their_own_refusals_when_statements_has_its_own(): void
    {
        config(['plaid-integration.statements_plan_unavailable_hours' => 30]);
        $statements = $this->allLink('stm');
        $liabilities = $this->allLink('lia');
        $investments = $this->allLink('inv');
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'));
        $startedAt = Carbon::now();

        $this->assertSame(
            $startedAt->copy()->addHours(30)->addSecond()->toIso8601ZuluString(),
            $this->startFor(self::STATEMENTS, $statements)->assertStatus(409)->json('retry_at'),
            'premise: statements has its own hours'
        );
        foreach ([[self::LIABILITIES, $liabilities], [self::INVESTMENTS, $investments]] as [$product, $id]) {
            $response = $this->startFor($product, $id);
            $response->assertStatus(409);
            $this->assertSame($startedAt->copy()->addHours(24)->addSecond()->toIso8601ZuluString(), $response->json('retry_at'), "{$product} keeps its 24 hours");
        }
        $this->assertEqualsCanonicalizing(['statements', 'liabilities', 'investments'], DB::table('plaid_product_refusals')->pluck('product')->all());
    }

    #[Test]
    public function a_start_refused_for_the_institution_is_a_409_remembers_the_link_for_the_statements_days_and_no_keys_refusal(): void
    {
        config(['plaid-integration.statements_institution_unavailable_days' => 9]);
        $this->assertSame(7, config('plaid-integration.liabilities_institution_unavailable_days'), 'premise: the liabilities setting differs');
        $id = $this->allLink();
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));
        $retryAt = Carbon::now()->addHours(216)->addSecond();

        $response = $this->startFor(self::STATEMENTS, $id);

        $response->assertStatus(409);
        $response->assertExactJson([
            'error'    => 'product_unavailable',
            'reason'   => 'institution',
            'message'  => OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['statements'],
            'retry_at' => $retryAt->toIso8601ZuluString(),
        ]);
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'never a keys refusal for an institution answer');
        $memos = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->get();
        $this->assertCount(1, $memos, 'one memo');
        $this->assertSame('statements', $memos[0]->action);
        $this->assertSame(['institution', OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['statements'], 'PRODUCTS_NOT_SUPPORTED'], [$memos[0]->kind, $memos[0]->message, $memos[0]->last_error_code]);
        $this->assertSame($retryAt->getTimestamp(), Carbon::parse((string) $memos[0]->retry_at)->getTimestamp(), 'start + 216 h + 1 s');
        $this->assertSame(['idle', 'product_unavailable'], [$this->stepFor(self::STATEMENTS, $id)['state'], $this->stepFor(self::STATEMENTS, $id)['outcome']]);
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is untouched');
    }

    #[Test]
    public function the_other_products_days_still_apply_to_their_own_institution_refusals_when_statements_has_its_own(): void
    {
        config(['plaid-integration.statements_institution_unavailable_days' => 9]);
        $statements = $this->allLink('stm');
        $liabilities = $this->allLink('lia');
        $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));

        $this->startFor(self::STATEMENTS, $statements)->assertStatus(409);
        $this->assertSame(
            Carbon::now()->addHours(216)->addSecond()->getTimestamp(),
            Carbon::parse((string) DB::table('plaid_action_memos')->where('plaid_item_id', $statements)->value('retry_at'))->getTimestamp(),
            'premise: statements has its own days'
        );

        $response = $this->startFor(self::LIABILITIES, $liabilities);

        $response->assertStatus(409);
        $this->assertSame(Carbon::now()->addHours(168)->addSecond()->toIso8601ZuluString(), $response->json('retry_at'));
        $this->assertSame('liabilities', DB::table('plaid_action_memos')->where('plaid_item_id', $liabilities)->value('action'));
    }

    // ---- the product action's failure kinds, through the real client ----

    public static function failureKinds(): array
    {
        return [
            'an API 500'           => ['plaid_error', ['status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'rate limited'         => ['rate_limited', []],
            'rejected keys'        => ['plaid_error', ['status' => 401, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_API_KEYS']],
            'the institution down' => ['plaid_error', ['status' => 400, 'error_type' => 'INSTITUTION_ERROR', 'error_code' => 'INSTITUTION_DOWN']],
            'a refused connection' => ['refused', []],
        ];
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function failureKindsOfEveryProduct(): array
    {
        $cases = [];
        foreach ([self::LIABILITIES, self::INVESTMENTS] as $product) {
            foreach (self::failureKinds() as $label => $case) {
                $cases["{$product}: {$label}"] = [$product, ...$case];
            }
        }

        return $cases;
    }

    private function bindFailureKind(string $mode, array $options): void
    {
        if ($mode === 'refused') {
            PlaidStandInServer::bindRefused($this->app);

            return;
        }
        $this->tokenAnswers(['mode' => $mode, 'display_message' => self::DISPLAY] + $options);
    }

    #[DataProvider('failureKinds')]
    #[Test]
    public function every_failure_kind_of_the_statements_start_is_the_fixed_502_and_never_an_error_in_the_log(string $mode, array $options): void
    {
        $id = $this->allLink();
        $before = $this->linkSnapshot($id);
        $recorder = $this->recordBroadcasts();
        $this->bindFailureKind($mode, $options);

        $response = $this->startFor(self::STATEMENTS, $id);

        if ($mode !== 'refused') {
            $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'premise: the real client asked the stand-in');
            $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried the secret the test looks for');
        }
        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES['statements']]);
        $this->assertNotSame(ConsentCatalog::START_FAILED, $response->json('message'), 'not the liabilities sentence');
        $step = $this->stepFor(self::STATEMENTS, $id);
        $this->assertNotNull($step, 'the step row exists');
        $this->assertNotSame('started', $step['state'], 'the step is released, never left started');
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        $this->assertNoStep(self::LIABILITIES, $id, 'the liabilities step is untouched');
        $this->assertNoStep(self::INVESTMENTS, $id, 'the investments step is untouched');
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertSame([], $recorder->payloadsFor(PlaidItemStatusChanged::class), 'a failed start announces no link change');
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString('Undefined array key', $line, 'no sentence table lacked the product');
            $this->assertStringNotContainsString('ErrorException', $line);
        }
        $this->assertNothingLeaked($response);
    }

    #[DataProvider('failureKindsOfEveryProduct')]
    #[Test]
    public function every_failure_kind_of_the_liabilities_and_investments_starts_is_the_fixed_502_as_before(string $product, string $mode, array $options): void
    {
        $id = $this->allLink();
        $this->bindFailureKind($mode, $options);

        $response = $this->startFor($product, $id);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => $product === self::LIABILITIES ? ConsentCatalog::START_FAILED : ConsentCatalog::START_FAILED_MESSAGES[$product]]);
        $this->assertSame(['idle', 'start_failed'], [$this->stepFor($product, $id)['state'], $this->stepFor($product, $id)['outcome']]);
        $this->assertNoStep(self::STATEMENTS, $id, 'the statements step is untouched');
        $this->assertSame(0, DB::table('plaid_action_memos')->count());
        $this->assertSame(0, DB::table('plaid_product_refusals')->count());
        $this->assertNothingLeaked($response);
    }

    public static function refusedDateObjects(): array
    {
        return [
            'INVALID_FIELD'             => ['INVALID_FIELD'],
            'another INVALID_REQUEST'   => ['MISSING_FIELDS'],
        ];
    }

    #[DataProvider('refusedDateObjects')]
    #[Test]
    public function a_start_refused_for_its_date_object_is_the_fixed_502_remembers_nothing_and_leaves_the_step_offered_again(string $code): void
    {
        $id = $this->allLink();
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->plaidError('INVALID_REQUEST', $code), $this->tokenOk());

        $response = $this->startFor(self::STATEMENTS, $id);

        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'one request reached the stand-in');
        $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried the secret the test looks for');
        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES['statements']]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal, explicit or inferred');
        $step = $this->stepFor(self::STATEMENTS, $id);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']], 'the step is released');
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertNothingLeaked($response);
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString('ErrorException', $line);
        }

        // Still offered: the same start is allowed again and asks Plaid.
        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $this->assertCount(2, $this->standInCalls(self::TOKEN_PATH));
    }

    // ---- the completion's sentences are the product's own ---------------

    public static function grantedReports(): array
    {
        return [
            'in consented_products' => [['mode' => 'item_get', 'consented_products' => ['liabilities', 'statements', 'transactions']]],
            'in products'           => [['mode' => 'item_get', 'products' => ['liabilities', 'statements', 'transactions']]],
        ];
    }

    #[DataProvider('grantedReports')]
    #[Test]
    public function a_confirmed_grant_answers_with_the_statements_sentence_records_statements_and_asks_for_no_statements_work(array $report): void
    {
        $id = $this->allLink();
        $this->recordConsent([$id], 'liabilities,transactions');
        $this->okTokens(1);
        $this->itemAnswers($report);

        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $before = $this->linkSnapshot($id);
        $response = $this->finishFor(self::STATEMENTS, $id);

        $response->assertOk();
        $this->assertSame(['product', 'outcome', 'message'], array_keys($response->json('consent')));
        $this->assertSame('statements', $response->json('consent.product'));
        $this->assertSame('granted', $response->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::GRANTED_MESSAGES['statements'], $response->json('consent.message'));
        $this->assertNotSame(ConsentCatalog::GRANTED, $response->json('consent.message'), 'not the liabilities sentence');
        $this->assertSame('liabilities,statements,transactions', $this->recordOf($id)[0], 'statements is added and the other products are as they were');
        $this->assertTrue(ConsentedProducts::contains($this->recordOf($id)[0], 'statements'));
        $this->assertNoStep(self::LIABILITIES, $id, 'the liabilities step is untouched');
        $this->assertNoStep(self::INVESTMENTS, $id, 'the investments step is untouched');
        $this->assertSame($before, $this->linkSnapshot($id), 'nothing of the link moved');
        $this->assertSame([], $this->queuedJobPayloads(), 'no job was queued');
        $this->assertCount(0, $this->statementRequests($this->server), 'no statements endpoint was called');
        $this->assertEqualsCanonicalizing([self::TOKEN_PATH, self::ITEM_PATH], array_values(array_unique(array_column($this->server->requests(), 'path'))), 'Plaid was asked for a token and one confirmation, nothing else');
        $this->assertCount(1, $this->standInCalls(self::ITEM_PATH));
    }

    #[Test]
    public function a_report_without_statements_is_not_granted_in_the_statements_sentence_and_a_failed_confirmation_is_unconfirmed(): void
    {
        $id = $this->allLink();
        $this->okTokens(2);
        $this->itemAnswers($this->itemReports(['liabilities', 'investments', 'transactions']), $this->plaidFails());

        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $response = $this->finishFor(self::STATEMENTS, $id);

        $response->assertOk();
        $this->assertSame('not_granted', $response->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::NOT_GRANTED_MESSAGES['statements'], $response->json('consent.message'));
        $this->assertSame('investments,liabilities,transactions', $this->recordOf($id)[0], 'the record is what Plaid reported, and a report of other products does not hold statements');
        $this->assertFalse(ConsentedProducts::contains($this->recordOf($id)[0], 'statements'));

        $this->startFor(self::STATEMENTS, $id)->assertOk();
        $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
        $failed = $this->finishFor(self::STATEMENTS, $id);

        $failed->assertOk();
        $this->assertSame('unconfirmed', $failed->json('consent.outcome'));
        $this->assertSame(ConsentCatalog::UNCONFIRMED, $failed->json('consent.message'), 'the unconfirmed sentence is the same for every product');
        $this->assertSame('statements', $failed->json('consent.product'));
    }

    // ---- ownership -----------------------------------------------------

    #[Test]
    public function another_users_link_is_a_404_for_both_modes_and_nothing_is_called(): void
    {
        $id = $this->allLink();
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $this->okTokens();
        $before = $this->linkSnapshot($id);

        $start = $this->startFor(self::STATEMENTS, $id, $other);
        $finish = $this->finishFor(self::STATEMENTS, $id, $other);

        $start->assertStatus(404);
        $finish->assertStatus(404);
        $this->assertCount(0, $this->server->requests(), 'Plaid was not called');
        $this->assertNoStep(self::STATEMENTS, $id, 'no step was started');
        $this->assertSame($before, $this->linkSnapshot($id));
    }
}
