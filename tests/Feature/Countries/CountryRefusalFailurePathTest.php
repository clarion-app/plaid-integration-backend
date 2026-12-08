<?php

namespace Tests\Feature\Countries;

use ClarionApp\PlaidIntegration\Controllers\LinkTokenController;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AsksInEveryMode;
use Tests\Support\RecordingBroadcaster;
use Tests\TestCase;

/**
 * What the user is told, and what stays unwritten, when Plaid refuses a token
 * because of the countries. Every refusal is Plaid's own answer from the local
 * stand-in through the real Guzzle client: its text names the field (or not),
 * echoes the request's secrets and carries a 300-character display message,
 * and none of it may reach a response, a row, a log line or a broadcast.
 */
class CountryRefusalFailurePathTest extends TestCase
{
    use AsksInEveryMode;

    private const PRODUCTS = ['liabilities', 'investments', 'statements'];

    /** Plaid's documented INVALID_PRODUCT sample, https://plaid.com/docs/errors/invalid-input/ read 2026-12-07 (display_message is null there). */
    private const DOCUMENTED_INVALID_PRODUCT = 'client is not authorized to access the following products: ["identity_verification"]';

    /** @var list<string> */
    private array $logged = [];

    private RecordingBroadcaster $broadcasts;

    protected function setUp(): void
    {
        parent::setUp();

        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
        $this->broadcasts = $this->recordBroadcasts();
    }

    // ---- Plaid's answers -----------------------------------------------------

    private function display(): string
    {
        return substr(str_repeat('MARKER-PLAID-DISPLAY this is shown to the end user of the bank. ', 6), 0, 300);
    }

    /** A refusal whose text names country_codes, echoes the secrets, and carries a 300-character display message. */
    private function naming(string $type, string $code, int $status = 400): array
    {
        return [
            'mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code,
            'error_message' => 'MARKER-PLAID-TEXT country_codes is not enabled for this client; secret '.self::SENTINEL_SECRET.' access_token '.self::SENTINEL_ACCESS_TOKEN.' client_id '.self::SENTINEL_CLIENT_ID,
            'display_message' => $this->display(),
        ];
    }

    /** The same, naming no field at all. */
    private function silent(string $type, string $code, int $status = 400, ?string $message = null): array
    {
        return [
            'mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code,
            'error_message' => ($message ?? 'MARKER-PLAID-TEXT the client is not authorized to access the requested products').'; secret '.self::SENTINEL_SECRET.' access_token '.self::SENTINEL_ACCESS_TOKEN.' client_id '.self::SENTINEL_CLIENT_ID,
            'display_message' => $this->display(),
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function shapes(): array
    {
        return [
            'INVALID_REQUEST / INVALID_FIELD' => ['INVALID_REQUEST', 'INVALID_FIELD'],
            'INVALID_INPUT / INVALID_PRODUCT' => ['INVALID_INPUT', 'INVALID_PRODUCT'],
        ];
    }

    // ---- what must not leak --------------------------------------------------

    /** @return string every package table that could hold what a request carried, as text (the keys' own tables excluded) */
    private function everyRow(): string
    {
        $names = array_map(fn ($t) => $t->name, DB::select("select name from sqlite_master where type = 'table' and name like 'plaid\\_%' escape '\\'"));
        $this->assertNotSame([], $names, 'premise: the package tables exist');
        $dump = [];
        foreach ($names as $name) {
            if (!in_array($name, ['plaid_item_secrets', 'plaid_credentials'], true)) {
                $dump[$name] = DB::table($name)->get()->all();
            }
        }

        return json_encode($dump);
    }

    private function assertNothingOfPlaidSurfaces(TestResponse $response): void
    {
        $surfaces = $response->getContent().$this->everyRow().implode("\n", $this->logged).json_encode($this->broadcasts->broadcasts);
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'req-standin-', 'MARKER-PLAID', 'Plaid stand-in rejected', 'not authorized to access'] as $needle) {
            $this->assertStringNotContainsString($needle, $surfaces, $needle);
        }
        $message = $response->json('message');
        if ($message !== null) {
            $this->assertLessThanOrEqual(255, strlen((string) $message), 'the sentence fits');
        }
    }

    private function assertCountryNotEnabled(TestResponse $response): void
    {
        $response->assertStatus(409);
        $response->assertExactJson(['error' => 'country_not_enabled', 'message' => ErrorCatalog::COUNTRY_NOT_ENABLED_MESSAGE]);
    }

    private function assertUnavailable(TestResponse $response): void
    {
        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => LinkTokenController::UNAVAILABLE_MESSAGE]);
    }

    private function assertNothingRemembered(): void
    {
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no product refusal, explicit or inferred');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no action memo');
    }

    /** @return array<string, string> the link's rows as stored */
    private function snapshot(string $itemId): array
    {
        $rows = [];
        foreach (['plaid_items' => 'id', 'plaid_item_sync_states' => 'plaid_item_id', 'plaid_item_secrets' => 'plaid_item_id'] as $table => $key) {
            $found = DB::table($table)->where($key, $itemId)->get();
            $this->assertCount(1, $found, "premise: {$table} has the link's row");
            $rows[$table] = json_encode($found->first());
        }

        return $rows;
    }

    private function stepOf(string $itemId, string $product): array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', $product)->first();
        $this->assertNotNull($row, "premise: the {$product} step row exists");

        return (array) $row;
    }

    /** @return array<string, mixed> one link of GET /items */
    private function listedItem(\ClarionApp\Backend\Models\User $user, string $itemId): array
    {
        $items = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        foreach ($items as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        $this->fail("premise: item {$itemId} is listed");
    }

    /** Every optional product off for new links: the token asks for transactions only. */
    private function switchesOff(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => false,
            'plaid-integration.investments_on_new_links' => false,
            'plaid-integration.statements_on_new_links'  => false,
        ]);
    }

    private function threeProductsOn(): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
    }

    // ---- G9, G10: the sentence for a country refusal -------------------------

    #[DataProvider('shapes')]
    #[Test]
    public function a_refused_transactions_only_new_link_under_other_countries_gets_the_country_sentence(string $type, string $code): void
    {
        $this->switchesOff();
        [$owner] = $this->askerFor('new', null, 'US,GB');
        $this->tokenAnswers($this->naming($type, $code));

        $response = $this->postToken($owner);

        $this->assertCountryNotEnabled($response);
        $bodies = $this->tokenBodies();
        $this->assertCount(1, $bodies, 'one call');
        $this->assertSame(['US', 'GB'], $bodies[0]['country_codes'] ?? null);
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function updateModesWithShapes(): array
    {
        $cases = [];
        foreach (['repair', 'accounts'] as $mode) {
            foreach (self::shapes() as $label => [$type, $code]) {
                $cases["{$mode}, {$label}"] = [$mode, $type, $code];
            }
        }

        return $cases;
    }

    #[DataProvider('updateModesWithShapes')]
    #[Test]
    public function a_refused_repair_or_accounts_token_of_a_link_made_under_gb_gets_the_country_sentence_and_changes_nothing(string $mode, string $type, string $code): void
    {
        [$owner, $body, $itemId] = $this->askerFor($mode, null, 'GB');
        config(['plaid-integration.country_codes' => 'US']);
        $before = $this->snapshot($itemId);
        $this->tokenAnswers($this->naming($type, $code));

        $response = $this->postToken($owner, $body);

        $this->assertCountryNotEnabled($response);
        $bodies = $this->tokenBodies();
        $this->assertCount(1, $bodies);
        $this->assertSame(['GB'], $bodies[0]['country_codes'] ?? null, "the link's own countries");
        $this->assertSame($before, $this->snapshot($itemId), 'the link row, its sync state and its secret are unchanged');
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function productsWithShapes(): array
    {
        $cases = [];
        foreach (self::PRODUCTS as $product) {
            foreach (self::shapes() as $label => [$type, $code]) {
                $cases["{$product}, {$label}"] = [$product, $type, $code];
            }
        }

        return $cases;
    }

    #[DataProvider('productsWithShapes')]
    #[Test]
    public function a_refused_consent_start_of_a_link_made_under_gb_gets_the_country_sentence_and_remembers_nothing(string $product, string $type, string $code): void
    {
        [$owner, $body, $itemId] = $this->askerFor('consent', $product, 'GB');
        config(['plaid-integration.country_codes' => 'US']);
        $listed = $this->listedItem($owner, $itemId);
        $this->assertTrue($listed[$product]['consent_offered'], 'premise: the action is offered');
        $linkBefore = json_encode(DB::table('plaid_items')->where('id', $itemId)->first());
        $this->tokenAnswers($this->naming($type, $code));

        $response = $this->postToken($owner, $body);

        $this->assertCountryNotEnabled($response);
        $this->assertCount(1, $this->tokenBodies());
        $step = $this->stepOf($itemId, $product);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']], 'the step is left as markStartFailed leaves it');
        $this->assertNothingRemembered();
        $this->assertSame($linkBefore, json_encode(DB::table('plaid_items')->where('id', $itemId)->first()), 'the link is untouched');
        $after = $this->listedItem($owner, $itemId);
        $this->assertTrue($after[$product]['consent_offered'], 'the action is still offered');
        $this->assertSame($listed[$product]['state'], $after[$product]['state'], 'the product is not shown as unavailable');
        $this->assertNothingOfPlaidSurfaces($response);
    }

    // ---- G10: the ladder -----------------------------------------------------

    #[DataProvider('shapes')]
    #[Test]
    public function in_the_ladder_a_first_call_refused_for_the_countries_falls_back_to_transactions_only_and_remembers_nothing(string $type, string $code): void
    {
        $this->threeProductsOn();
        [$owner] = $this->askerFor('new', null, 'US,GB');
        $this->tokenAnswers($this->naming($type, $code), $this->okToken('link-sandbox-fallback'), $this->naming($type, $code), $this->okToken('link-sandbox-second'));

        $first = $this->postToken($owner);

        $first->assertOk()->assertJsonPath('link_token', 'link-sandbox-fallback');
        $bodies = $this->tokenBodies();
        $this->assertCount(2, $bodies, 'the refused call and one transactions-only call');
        $this->assertSame(self::PRODUCTS, $bodies[0]['optional_products'] ?? null, 'premise: the first call asked for all three');
        $this->assertArrayNotHasKey('optional_products', $bodies[1], 'the second call asks for transactions only');
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($first);

        // Nothing was remembered, so the next click makes the same first call.
        $second = $this->postToken($owner);

        $second->assertOk()->assertJsonPath('link_token', 'link-sandbox-second');
        $bodies = $this->tokenBodies();
        $this->assertCount(4, $bodies);
        $this->assertSame($bodies[0], $bodies[2], 'the same first call as before');
        $this->assertNothingRemembered();
    }

    #[DataProvider('shapes')]
    #[Test]
    public function in_the_ladder_a_transactions_only_call_refused_for_the_countries_ends_with_the_country_sentence_within_six_calls(string $type, string $code): void
    {
        $this->threeProductsOn();
        [$owner] = $this->askerFor('new', null, 'US,GB');
        $this->tokenAnswers($this->naming($type, $code), $this->naming($type, $code));

        $response = $this->postToken($owner);

        $this->assertCountryNotEnabled($response);
        $this->assertCount(2, $this->tokenBodies());
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[Test]
    public function a_country_refusal_at_a_later_ladder_step_ends_the_step_and_remembers_nothing(): void
    {
        $this->threeProductsOn();
        [$owner] = $this->askerFor('new', null, 'US,GB');
        // All three refused for the plan; the head is refused for the countries; transactions only is accepted.
        $this->tokenAnswers($this->silent('INVALID_INPUT', 'INVALID_PRODUCT'), $this->naming('INVALID_INPUT', 'INVALID_PRODUCT'), $this->okToken('link-sandbox-later'));

        $response = $this->postToken($owner);

        $response->assertOk()->assertJsonPath('link_token', 'link-sandbox-later');
        $bodies = $this->tokenBodies();
        $this->assertCount(3, $bodies, 'the set, the head, then transactions only');
        $this->assertLessThanOrEqual(6, count($bodies));
        $this->assertArrayNotHasKey('optional_products', $bodies[2]);
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    // ---- G12: a refusal that names nothing ------------------------------------

    #[Test]
    public function under_the_default_setting_a_refusal_naming_nothing_is_todays_502_and_todays_plan_rule(): void
    {
        $this->switchesOff();
        [$owner] = $this->askerFor('new', null, 'US');
        $this->tokenAnswers($this->silent('INVALID_REQUEST', 'INVALID_FIELD'));
        $this->assertUnavailable($this->postToken($owner));

        config(['plaid-integration.liabilities_on_new_links' => true]);
        $this->tokenAnswers($this->silent('INVALID_INPUT', 'INVALID_PRODUCT'), $this->okToken('link-sandbox-today'));

        $response = $this->postToken($owner);

        $response->assertOk();
        $this->assertSame(['liabilities'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'the ladder remembers the plan refusal as on main');
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[Test]
    public function a_repair_of_a_gb_link_refused_naming_nothing_is_todays_502(): void
    {
        [$owner, $body] = $this->askerFor('repair', null, 'GB');
        $this->tokenAnswers($this->silent('INVALID_REQUEST', 'INVALID_FIELD'));

        $response = $this->postToken($owner, $body);

        $this->assertUnavailable($response);
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    // ---- H3: the default installation is exactly today's ------------------------

    /** @return array<string, array{0: string}> */
    public static function messagesOfADefaultRefusal(): array
    {
        return [
            'the documented sample'  => [self::DOCUMENTED_INVALID_PRODUCT],
            'a message with country' => ['the country of this client is not enabled for the product'],
            'a message naming the field' => ['country_codes: a product is not enabled in every listed country'],
        ];
    }

    #[DataProvider('messagesOfADefaultRefusal')]
    #[Test]
    public function a_default_installations_refusals_are_todays_whatever_the_text_says(string $message): void
    {
        config(['plaid-integration.liabilities_on_new_links' => true]);
        [$owner] = $this->askerFor('new', null, 'US');
        $refusal = $this->silent('INVALID_INPUT', 'INVALID_PRODUCT', 400, $message);
        $this->tokenAnswers($refusal, $this->okToken('link-sandbox-default'));

        $response = $this->postToken($owner, [], ['Accept-Language' => 'en']);

        $response->assertOk()->assertJsonPath('link_token', 'link-sandbox-default');
        $bodies = $this->tokenBodies();
        $this->assertCount(2, $bodies, 'the liabilities call, then transactions only');
        $this->assertSame(['liabilities'], $bodies[0]['optional_products'] ?? null);
        $this->assertArrayNotHasKey('optional_products', $bodies[1]);
        $row = DB::table('plaid_product_refusals')->first();
        $this->assertNotNull($row, 'the liabilities refusal row is written as today');
        $this->assertSame(['liabilities', 'INVALID_PRODUCT'], [$row->product, $row->last_error_code]);

        // The refusal is remembered, so the next click asks for transactions only: refused, today's 502.
        $this->tokenAnswers($refusal);
        $refused = $this->postToken($owner, [], ['Accept-Language' => 'en']);
        $this->assertUnavailable($refused);
        $this->assertNotSame(ErrorCatalog::COUNTRY_NOT_ENABLED_MESSAGE, $refused->json('message'));
        $this->assertNotSame(ErrorCatalog::COUNTRY_OR_PRODUCT_MESSAGE, $refused->json('message'));
        $this->assertNothingOfPlaidSurfaces($refused);
    }

    #[DataProvider('messagesOfADefaultRefusal')]
    #[Test]
    public function a_default_installations_consent_refusal_is_todays_product_unavailable_409(string $message): void
    {
        [$owner, $body, $itemId] = $this->askerFor('consent', 'liabilities', 'US');
        $this->tokenAnswers($this->silent('INVALID_INPUT', 'INVALID_PRODUCT', 400, $message));

        $response = $this->postToken($owner, $body);

        $response->assertStatus(409);
        $response->assertJsonPath('error', 'product_unavailable');
        $response->assertJsonPath('reason', 'plan');
        $response->assertJsonPath('message', OnDemandCatalog::PLAN_MESSAGES['liabilities']);
        $this->assertSame(['liabilities'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'the keys are remembered as lacking it, as today');
        $step = $this->stepOf($itemId, 'liabilities');
        $this->assertSame(['idle', 'product_unavailable'], [$step['state'], $step['outcome']]);
        $this->assertNothingOfPlaidSurfaces($response);
    }

    // ---- H4: a refusal naming no field never poisons a later click ------------

    #[Test]
    public function under_other_countries_a_refusal_naming_no_field_leaves_no_memo_and_the_next_click_asks_as_a_fresh_installation(): void
    {
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'h4', 'US');
        $this->threeProductsOn();
        config(['plaid-integration.country_codes' => 'US,GB']);
        $before = $this->listedItem($owner, $itemId);
        foreach (self::PRODUCTS as $product) {
            $this->assertTrue($before[$product]['consent_offered'], "premise: {$product} is offered");
        }
        // Every call is refused for something that names no field, until transactions only is reached.
        $this->tokenAnswers(...array_fill(0, 5, $this->silent('INVALID_INPUT', 'INVALID_PRODUCT')));

        $response = $this->postToken($owner);

        $response->assertOk();
        $this->assertLessThanOrEqual(6, count($this->tokenBodies()));
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);

        config(['plaid-integration.country_codes' => 'US']);
        $seen = count($this->tokenBodies());
        $this->tokenAnswers($this->okToken('link-sandbox-after'));
        $this->postToken($owner)->assertOk();
        $next = array_slice($this->tokenBodies(), $seen);
        $this->assertCount(1, $next);
        $this->assertSame(self::PRODUCTS, $next[0]['optional_products'] ?? null, 'all three products are asked for again');
        $this->assertSame(['US'], $next[0]['country_codes'] ?? null);
        $after = $this->listedItem($owner, $itemId);
        foreach (self::PRODUCTS as $product) {
            $this->assertTrue($after[$product]['consent_offered'], "{$product} is still offered");
        }
    }

    #[DataProvider('products')]
    #[Test]
    public function a_consent_start_of_a_gb_link_refused_naming_no_field_is_the_start_failed_sentence_with_no_memo(string $product): void
    {
        [$owner, $body, $itemId] = $this->askerFor('consent', $product, 'GB');
        config(['plaid-integration.country_codes' => 'US']);
        $this->tokenAnswers($this->silent('INVALID_INPUT', 'INVALID_PRODUCT'));

        $response = $this->postToken($owner, $body);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES[$product]]);
        $step = $this->stepOf($itemId, $product);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']]);
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    /** @return array<string, array{0: string}> */
    public static function products(): array
    {
        return array_combine(self::PRODUCTS, array_map(fn ($p) => [$p], self::PRODUCTS));
    }

    // ---- H2: a refused optional product never blocks linking, and is not remembered ----

    /** @return array<string, array{0: string, 1: list<array{0: string, 1: string}>}> */
    public static function refusedProducts(): array
    {
        return [
            'invalid product'        => ['liabilities', [['INVALID_INPUT', 'INVALID_PRODUCT']]],
            'products not supported' => ['liabilities', [['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED']]],
            'a refused date object'  => ['statements', [['INVALID_REQUEST', 'INVALID_FIELD']]],
        ];
    }

    /** @param list<array{0: string, 1: string}> $refusals */
    #[DataProvider('refusedProducts')]
    #[Test]
    public function under_other_countries_a_refused_optional_product_still_links_and_is_asked_for_again(string $product, array $refusals): void
    {
        config(["plaid-integration.{$product}_on_new_links" => true]);
        config(['plaid-integration.liabilities_on_new_links' => $product === 'liabilities']);
        $owner = $this->ownerWithKeys();
        config(['plaid-integration.country_codes' => 'US,GB']);
        $answers = array_map(fn (array $r) => $this->silent($r[0], $r[1]), $refusals);
        $this->tokenAnswers(...$answers, ...[$this->okToken('link-sandbox-h2')]);

        $this->postToken($owner)->assertOk()->assertJsonPath('link_token', 'link-sandbox-h2');
        $this->assertNothingRemembered();

        $itemId = $this->linkUnder($owner, 'h2', 'US,GB');
        $this->assertGreaterThan(0, DB::table('plaid_transactions')->where('user_id', (string) $owner->id)->count(), 'the link downloads transactions');
        $this->assertNothingRemembered();

        $seen = count($this->tokenBodies());
        $this->tokenAnswers($this->okToken('link-sandbox-h2-next'));
        $this->postToken($owner)->assertOk();
        $next = array_slice($this->tokenBodies(), $seen);
        $this->assertCount(1, $next, 'the next click\'s first call is accepted');
        $this->assertSame([$product], $next[0]['optional_products'] ?? null, 'the product is asked for again');
    }

    // ---- D28: the text-free fallback -------------------------------------------

    /** @return array<string, array{0: string, 1: string}> */
    public static function unnamedRefusals(): array
    {
        return [
            'INVALID_REQUEST / INVALID_FIELD'  => ['INVALID_REQUEST', 'INVALID_FIELD'],
            'INVALID_INPUT / INVALID_PRODUCT'  => ['INVALID_INPUT', 'INVALID_PRODUCT'],
            'INVALID_REQUEST / another code'   => ['INVALID_REQUEST', 'MISSING_FIELDS'],
        ];
    }

    #[DataProvider('unnamedRefusals')]
    #[Test]
    public function under_other_countries_a_refused_transactions_only_token_naming_nothing_gets_the_combined_sentence(string $type, string $code): void
    {
        $this->switchesOff();
        [$owner] = $this->askerFor('new', null, 'US,GB');
        $this->tokenAnswers($this->silent($type, $code));

        $response = $this->postToken($owner);

        $response->assertStatus(409);
        $response->assertExactJson(['error' => 'country_or_product_unavailable', 'message' => ErrorCatalog::COUNTRY_OR_PRODUCT_MESSAGE]);
        $this->assertCount(1, $this->tokenBodies());
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }

    /** @return array<string, array{0: string, 1: string, 2: int}> */
    public static function otherRefusals(): array
    {
        return [
            'an item error'      => ['ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 400],
            'a rate limit'       => ['RATE_LIMIT_EXCEEDED', 'RATE_LIMIT_EXCEEDED', 429],
        ];
    }

    #[DataProvider('otherRefusals')]
    #[Test]
    public function other_refusals_of_a_transactions_only_token_stay_todays_502(string $type, string $code, int $status): void
    {
        $this->switchesOff();
        [$owner] = $this->askerFor('new', null, 'US,GB');
        $this->tokenAnswers($this->silent($type, $code, $status));

        $response = $this->postToken($owner);

        $this->assertUnavailable($response);
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[DataProvider('unnamedRefusals')]
    #[Test]
    public function the_same_unnamed_refusals_under_the_default_setting_are_todays_502(string $type, string $code): void
    {
        $this->switchesOff();
        [$owner] = $this->askerFor('new', null, 'US');
        $this->tokenAnswers($this->silent($type, $code));

        $response = $this->postToken($owner);

        $this->assertUnavailable($response);
        $this->assertNothingOfPlaidSurfaces($response);
    }

    #[DataProvider('updateModesWithShapes')]
    #[Test]
    public function an_update_mode_token_of_a_gb_link_refused_naming_nothing_is_todays_502(string $mode, string $type, string $code): void
    {
        [$owner, $body] = $this->askerFor($mode, null, 'GB');
        $this->tokenAnswers($this->silent($type, $code));

        $response = $this->postToken($owner, $body);

        $this->assertUnavailable($response);
        $this->assertNothingOfPlaidSurfaces($response);
    }

    /** @return array<string, array{0: string, 1: string}> refusals the ladder neither classifies nor drops (rule 6: thrown) */
    public static function unclassifiedRefusals(): array
    {
        return [
            'INVALID_REQUEST / INVALID_FIELD' => ['INVALID_REQUEST', 'INVALID_FIELD'],
            'INVALID_REQUEST / another code'  => ['INVALID_REQUEST', 'MISSING_FIELDS'],
        ];
    }

    /**
     * The combined sentence answers the refusal that ends the click, also when
     * that is a call with an optional product the ladder throws (no statements
     * in the set, so not `dropped`): no transactions-only call follows, as
     * under the default setting, and nothing is remembered.
     */
    #[DataProvider('unclassifiedRefusals')]
    #[Test]
    public function under_other_countries_an_unnamed_refusal_that_ends_the_ladder_at_a_product_set_gets_the_combined_sentence(string $type, string $code): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => false,
            'plaid-integration.statements_on_new_links'  => false,
        ]);
        [$owner] = $this->askerFor('new', null, 'US,GB');
        $this->tokenAnswers($this->silent($type, $code));

        $response = $this->postToken($owner);

        $response->assertStatus(409);
        $response->assertExactJson(['error' => 'country_or_product_unavailable', 'message' => ErrorCatalog::COUNTRY_OR_PRODUCT_MESSAGE]);
        $bodies = $this->tokenBodies();
        $this->assertCount(1, $bodies, 'the refused call only');
        $this->assertSame(['liabilities'], $bodies[0]['optional_products'] ?? null, 'premise: the refused call asked for the product');
        $this->assertNothingRemembered();
        $this->assertNothingOfPlaidSurfaces($response);
    }
}
