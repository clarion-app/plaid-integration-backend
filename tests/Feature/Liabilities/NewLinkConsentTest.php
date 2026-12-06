<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What a new link's token asks Plaid for and what the link shows afterwards
 * (spec 144 G2, G3, G32, FR-010, SC-001, US2 scenarios 1 to 3, QS section 5).
 * The token comes from `POST /link-token` on the HTTP kernel. Plaid's answers
 * to the token request, including every refusal, come from the real Guzzle
 * client against the local stand-in; links are made through `POST /items`
 * and the queued download, with Plaid scripted at the HTTP transport.
 */
class NewLinkConsentTest extends TestCase
{
    use ChecksLiabilities;

    private const T0 = '2026-12-06 09:00:00';
    private const TOKEN_PATH = '/link/token/create';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;
    private string $fingerprint;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->fingerprint = (string) $this->sentinelCredentials($this->owner)->key_fingerprint;
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
        $this->useStandIn();

        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    // ---- helpers -----------------------------------------------------

    private function useStandIn(): void
    {
        $this->server->bind($this->app);
    }

    private function useScript(): void
    {
        $this->plaid->bind($this->app);
    }

    private function tokenAnswers(array ...$behaviours): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$behaviours);
    }

    private function okToken(string $token = 'link-sandbox-ok-1'): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    private function refusal(string $type, string $code, int $status = 400): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code];
    }

    private function planRefusal(): array
    {
        return $this->refusal('INVALID_INPUT', 'INVALID_PRODUCT');
    }

    private function click(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')->postJson($this->api('/link-token'), []);
    }

    /** @return list<array> every /link/token/create the stand-in has seen, in order */
    private function tokenCalls(): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::TOKEN_PATH));
    }

    private function askedForOptional(array $call): bool
    {
        return array_key_exists('optional_products', $call['body']);
    }

    private function assertAskedWithTheOptionalProduct(array $call, string $why = ''): void
    {
        $this->assertArrayHasKey('optional_products', $call['body'], $why.' the optional product is sent');
        $this->assertSame(['liabilities'], $call['body']['optional_products'], $why);
        $this->assertSame(['transactions'], $call['body']['products'], $why.' transactions stays the only required product');
        $this->assertArrayNotHasKey('required_if_supported_products', $call['body']);
        $this->assertArrayNotHasKey('additional_consented_products', $call['body']);
    }

    private function assertAskedWithTransactionsOnly(array $call, string $why = ''): void
    {
        $this->assertArrayNotHasKey('optional_products', $call['body'], $why);
        $this->assertSame(['transactions'], $call['body']['products'], $why);
        $this->assertArrayNotHasKey('required_if_supported_products', $call['body']);
        $this->assertArrayNotHasKey('additional_consented_products', $call['body']);
    }

    /** @return list<array<string, mixed>> */
    private function refusalRows(): array
    {
        return DB::table('plaid_product_refusals')->orderBy('created_at')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function retryAtOf(array $row): int
    {
        return Carbon::parse($row['retry_at'])->getTimestamp();
    }

    private function aDayAndASecondFromNow(): int
    {
        return Carbon::parse(self::T0)->addDay()->addSecond()->getTimestamp();
    }

    /** Nothing Plaid said and none of the keys reaches a refusal row, a response or a log line. */
    private function assertNothingLeaked(?TestResponse $response = null): void
    {
        $texts = [
            'a refusal row' => json_encode($this->refusalRows()),
            'the log' => implode("\n", $this->logged),
        ];
        if ($response !== null) {
            $texts['the response'] = $response->getContent();
        }
        foreach ($texts as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'Plaid stand-in rejected', 'login details of this item'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "{$where} carries {$needle}");
            }
        }
    }

    /** A link of the owner made the way a user makes one (POST /items, queued download). */
    private function newCardLink(string $key = 'k1', ?User $user = null): string
    {
        $this->useScript();

        return $this->linkCardLink($user ?? $this->owner, $this->plaid, $key);
    }

    private function viewOf(string $itemId): array
    {
        return $this->listedItem($this->owner, $itemId)['liabilities'];
    }

    /**
     * Let a health check run now with /item/get and /institutions/get_by_id
     * answered as given (the poll is moved into the past first when it is not
     * due).
     *
     * @param array<string, mixed> $itemAnswer arguments of PlaidResponses::itemGet()
     * @param list<string> $institutionProducts
     */
    private function healthCheckWith(array $itemAnswer, array $institutionProducts): void
    {
        $this->useScript();
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(...($itemAnswer + [
            'lastSuccess' => Carbon::now()->subHour()->toIso8601ZuluString(),
        ])));
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(products: $institutionProducts));

        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->runHealthCheck();
    }

    // ---- the token for a new link -------------------------------------

    #[Test]
    public function a_new_links_token_asks_for_liabilities_as_an_optional_product_only(): void
    {
        $this->tokenAnswers($this->okToken('link-sandbox-first'));

        $response = $this->click();

        $response->assertOk()->assertExactJson(['link_token' => 'link-sandbox-first', 'expiration' => '2026-12-04T14:00:00Z']);
        $calls = $this->tokenCalls();
        $this->assertCount(1, $calls);
        $this->assertAskedWithTheOptionalProduct($calls[0]);
        $this->assertSame([], $this->refusalRows(), 'asking leaves no refusal behind');
    }

    #[Test]
    public function an_update_mode_token_never_asks_for_the_optional_product_whatever_is_remembered(): void
    {
        $this->useScript();
        $itemId = $this->linkCardLink($this->owner, $this->plaid, 'k1');
        DB::table('plaid_product_refusals')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $this->owner->id, 'key_fingerprint' => $this->fingerprint,
            'product' => 'liabilities', 'retry_at' => Carbon::now()->addHours(5), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $this->useStandIn();
        $this->tokenAnswers($this->okToken('link-sandbox-update'));

        $this->actingAs($this->owner, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'accounts'])
            ->assertOk();

        $calls = $this->tokenCalls();
        $this->assertCount(1, $calls);
        $this->assertArrayNotHasKey('optional_products', $calls[0]['body']);
        $this->assertArrayHasKey('access_token', $calls[0]['body'], 'premise: it is an update-mode token');
    }

    #[Test]
    public function with_the_switch_off_the_token_asks_for_transactions_only_in_one_call_and_never_touches_the_refusals(): void
    {
        DB::table('plaid_product_refusals')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $this->owner->id, 'key_fingerprint' => $this->fingerprint,
            'product' => 'liabilities', 'retry_at' => Carbon::now()->addHours(5), 'last_error_code' => 'INVALID_PRODUCT',
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $before = $this->refusalRows();
        $this->tokenAnswers($this->okToken('link-sandbox-switch'));

        config(['plaid-integration.liabilities_on_new_links' => false]);
        try {
            $response = null;
            $statements = $this->sqlDuring(function () use (&$response) {
                $response = $this->click();
            });
        } finally {
            config(['plaid-integration.liabilities_on_new_links' => true]);
        }

        $response->assertOk()->assertJson(['link_token' => 'link-sandbox-switch']);
        $calls = $this->tokenCalls();
        $this->assertCount(1, $calls);
        $this->assertAskedWithTransactionsOnly($calls[0]);
        $touching = array_filter($statements, fn (string $sql) => str_contains($sql, 'plaid_product_refusals'));
        $this->assertSame([], array_values($touching), 'no statement reads or writes the refusals');
        $this->assertSame($before, $this->refusalRows());
    }

    #[Test]
    public function with_the_switch_off_a_plan_refusal_is_a_plain_failure_with_no_retry_and_nothing_remembered(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken());

        config(['plaid-integration.liabilities_on_new_links' => false]);
        try {
            $response = $this->click();
        } finally {
            config(['plaid-integration.liabilities_on_new_links' => true]);
        }

        $response->assertStatus(502)->assertJson(['error' => 'plaid_unavailable']);
        $this->assertCount(1, $this->tokenCalls(), 'today\'s single call');
        $this->assertSame([], $this->refusalRows());
    }

    #[Test]
    public function with_the_switch_off_the_link_made_from_the_token_is_offered_the_consent_action_after_its_history(): void
    {
        $this->tokenAnswers($this->okToken('link-sandbox-switch'));
        config(['plaid-integration.liabilities_on_new_links' => false]);
        try {
            $this->click()->assertOk();
        } finally {
            config(['plaid-integration.liabilities_on_new_links' => true]);
        }
        $this->assertCount(1, $this->tokenCalls(), 'premise: one call');
        $this->assertAskedWithTransactionsOnly($this->tokenCalls()[0], 'premise: the token carries no optional product');

        $itemId = $this->newCardLink();

        $view = $this->viewOf($itemId);
        $this->assertSame('not_consented', $view['state']);
        $this->assertTrue($view['consent_offered'], 'the consent step stays available');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'));
    }

    // ---- a link at an institution that lacks the product ---------------

    #[Test]
    public function an_institution_without_liabilities_links_and_is_asked_nothing_and_shows_its_sentence_once_the_institution_was_checked(): void
    {
        $itemId = $this->newCardLink();
        $this->answerCardOfEachLink($this->plaid);

        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the link records transactions only');
        $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', $this->owner->id)->count(), 'premise: its first history downloaded');
        $before = $this->viewOf($itemId);
        $this->assertSame('not_consented', $before['state'], 'before any institution check');
        $this->assertTrue($before['consent_offered']);
        $linkBefore = $this->linkSnapshot($itemId);
        $this->assertNotEmpty($linkBefore['transactions'], 'premise: the snapshot holds the downloaded transaction');
        $this->runLiabilityCheck();
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'no request without the product');
        $this->assertSame($linkBefore, $this->linkSnapshot($itemId), 'no transaction, cursor or account of the link moved');

        $this->healthCheckWith(['billedProducts' => ['transactions']], ['transactions']);

        $this->assertFalse((bool) DB::table('plaid_institutions')->where('user_id', $this->owner->id)->value('supports_liabilities'), 'premise: the institution check ran and says no');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'));
        $after = $this->viewOf($itemId);
        $this->assertSame('unavailable', $after['state']);
        $this->assertSame('institution', $after['reason']);
        $this->assertSame('This institution does not offer liability details.', $after['message']);
        $this->assertArrayHasKey('next_check_at', $after);
        $this->assertNull($after['next_check_at']);
        $this->assertFalse($after['consent_offered']);

        $this->travelTo(Carbon::now()->addHour());
        $this->runLiabilityCheck();
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'still no request');
    }

    #[Test]
    public function an_institution_that_offers_it_records_both_products_and_the_first_request_follows_the_history(): void
    {
        $itemId = $this->newCardLink();
        $this->answerCardOfEachLink($this->plaid);

        $this->healthCheckWith(['billedProducts' => ['transactions'], 'products' => ['transactions', 'liabilities']], ['transactions', 'liabilities']);

        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'));
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($this->plaid));
        $view = $this->viewOf($itemId);
        $this->assertSame('current', $view['state']);
        $this->assertFalse($view['consent_offered']);
    }

    // ---- a plan refusal --------------------------------------------------

    public static function planRefusals(): array
    {
        return [
            'INVALID_INPUT / INVALID_PRODUCT' => ['INVALID_INPUT', 'INVALID_PRODUCT'],
            'ITEM_ERROR / PRODUCT_NOT_ENABLED' => ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED'],
        ];
    }

    #[Test]
    #[DataProvider('planRefusals')]
    public function a_plan_refusal_is_retried_once_without_the_product_and_remembered_for_a_day_and_a_second(string $type, string $code): void
    {
        $this->tokenAnswers($this->refusal($type, $code), $this->okToken('link-sandbox-second'));

        $response = $this->click();

        $response->assertOk()->assertExactJson(['link_token' => 'link-sandbox-second', 'expiration' => '2026-12-04T14:00:00Z']);
        $calls = $this->tokenCalls();
        $this->assertCount(2, $calls, 'exactly two calls');
        $this->assertAskedWithTheOptionalProduct($calls[0], 'first call');
        $this->assertAskedWithTransactionsOnly($calls[1], 'second call');
        $rows = $this->refusalRows();
        $this->assertCount(1, $rows);
        $this->assertSame($this->owner->id, $rows[0]['user_id']);
        $this->assertSame($this->fingerprint, $rows[0]['key_fingerprint']);
        $this->assertSame('liabilities', $rows[0]['product']);
        $this->assertSame($this->aDayAndASecondFromNow(), $this->retryAtOf($rows[0]), 'now + 24 h + 1 s');
        $this->assertSame($code, $rows[0]['last_error_code']);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no link exists, so no memo');
        $this->assertNothingLeaked($response);
    }

    #[Test]
    public function while_the_refusal_is_remembered_the_next_click_makes_one_call_without_the_product_and_at_the_retry_time_asks_again(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $retryAt = Carbon::createFromTimestamp($this->aDayAndASecondFromNow());
        $this->assertCount(2, $this->tokenCalls(), 'premise');

        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->travelTo(Carbon::parse(self::T0)->addHours(23));
        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-third']);
        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls, 'one call');
        $this->assertAskedWithTransactionsOnly($calls[2], 'inside the day');

        $this->travelTo($retryAt->copy()->subSecond());
        $this->click()->assertOk();
        $this->assertCount(4, $this->tokenCalls());
        $this->assertAskedWithTransactionsOnly($this->tokenCalls()[3], 'one second before the retry time');

        $this->travelTo($retryAt);
        $this->click()->assertOk();
        $this->assertCount(5, $this->tokenCalls());
        $this->assertAskedWithTheOptionalProduct($this->tokenCalls()[4], 'at the retry time');
    }

    #[Test]
    public function saving_different_keys_makes_the_remembered_refusal_inapplicable(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();
        $this->assertCount(3, $this->tokenCalls(), 'premise: while remembered the click made one call');
        $this->assertAskedWithTransactionsOnly($this->tokenCalls()[2], 'premise');

        $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => 'ANOTHER-CLIENT-ID',
            'secret'       => 'ANOTHER-SECRET-VALUE',
            'redirect_uri' => null,
        ])->assertOk();
        $this->tokenAnswers($this->okToken('link-sandbox-fourth'));
        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-fourth']);

        $calls = $this->tokenCalls();
        $this->assertCount(4, $calls, 'one call');
        $this->assertAskedWithTheOptionalProduct($calls[3], 'with the new keys');
    }

    #[Test]
    public function one_owners_remembered_refusal_does_not_change_another_owners_token(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $this->tokenAnswers($this->okToken('link-sandbox-other'));

        $this->click($other)->assertOk();

        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls);
        $this->assertAskedWithTheOptionalProduct($calls[2], 'the other owner');
    }

    #[Test]
    public function products_not_supported_is_retried_once_without_the_product_and_nothing_is_remembered(): void
    {
        $this->tokenAnswers($this->refusal('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), $this->okToken('link-sandbox-second'));

        $response = $this->click();

        $response->assertOk()->assertJson(['link_token' => 'link-sandbox-second']);
        $calls = $this->tokenCalls();
        $this->assertCount(2, $calls);
        $this->assertAskedWithTheOptionalProduct($calls[0]);
        $this->assertAskedWithTransactionsOnly($calls[1]);
        $this->assertSame([], $this->refusalRows(), 'nothing remembered');
        $this->assertSame(0, DB::table('plaid_action_memos')->count());

        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();
        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls, 'the next click is one call');
        $this->assertAskedWithTheOptionalProduct($calls[2], 'the next click asks again');
        $this->assertNothingLeaked($response);
    }

    // ---- failures that are not a plan refusal ------------------------------

    public static function otherFailures(): array
    {
        return [
            'INVALID_FIELD' => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD']],
            'a 500' => [['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'an HTML 502' => [['mode' => 'html_502']],
        ];
    }

    #[Test]
    #[DataProvider('otherFailures')]
    public function any_other_failure_is_the_existing_502_after_one_call_and_nothing_remembered(array $failure): void
    {
        $this->tokenAnswers($failure, $this->okToken());

        $response = $this->click();

        $response->assertStatus(502)->assertJson(['error' => 'plaid_unavailable']);
        $this->assertCount(1, $this->tokenCalls(), 'no retry');
        $this->assertSame([], $this->refusalRows());
        $this->assertNothingLeaked($response);
    }

    #[Test]
    #[DataProvider('otherFailures')]
    public function a_plan_refusal_followed_by_a_failing_second_call_is_a_502_after_exactly_two_calls(array $failure): void
    {
        $this->tokenAnswers($this->planRefusal(), $failure, $this->okToken());

        $response = $this->click();

        $response->assertStatus(502)->assertJson(['error' => 'plaid_unavailable']);
        $this->assertCount(2, $this->tokenCalls(), 'never a third');
        $this->assertCount(1, $this->refusalRows(), 'the refusal was learned before the retry');
        $this->assertNothingLeaked($response);
    }

    // ---- the link made after a plan refusal ----------------------------------

    #[Test]
    public function a_link_made_after_a_plan_refusal_shows_the_plan_sentence_and_downloads_normally(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();

        $itemId = $this->newCardLink();

        $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', $this->owner->id)->count(), 'its downloads succeed');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'));
        $view = $this->viewOf($itemId);
        $this->assertSame('unavailable', $view['state']);
        $this->assertSame('plan', $view['reason']);
        $this->assertSame('Your Plaid account does not include liability details. Ask Plaid to enable it.', $view['message']);
        $this->assertSame('2026-12-07T09:00:01Z', $view['next_check_at']);
        $this->assertFalse($view['consent_offered']);
    }

    #[Test]
    public function a_second_link_whose_record_includes_the_product_is_not_affected_by_the_remembered_refusal(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $without = $this->newCardLink('k1');
        $with = $this->newCardLink('k2');
        $this->answerCardOfEachLink($this->plaid);

        // Plaid reports the product for the second link only.
        $grantedToken = $this->accessTokenFor('k2');
        $this->plaid->routeAlways('/item/get', function ($request) use ($grantedToken) {
            $granted = (json_decode((string) $request->getBody(), true)['access_token'] ?? '') === $grantedToken;

            return PlaidResponses::itemGet(
                lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
                consentedProducts: $granted ? ['liabilities', 'transactions'] : ['transactions'],
            );
        });
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(products: ['liabilities', 'transactions']));
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->runHealthCheck();

        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $with)->value('consented_products'), 'premise');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $without)->value('consented_products'), 'premise');
        $this->runLiabilityCheck();

        $this->assertSame([$this->accessTokenFor('k2')], $this->liabilityRequestTokens($this->plaid), 'the first request of the second link is made, the first link is not asked');
        $this->assertSame('current', $this->viewOf($with)['state']);
        $first = $this->viewOf($without);
        $this->assertSame('unavailable', $first['state']);
        $this->assertSame('plan', $first['reason']);
    }

    // ---- SC-001, through the real client ---------------------------------------

    #[Test]
    public function the_first_liability_request_reaches_plaid_within_ten_minutes_of_the_first_history(): void
    {
        $server = $this->server;
        $item = PlaidResponses::itemGet()['body']['item'];
        $this->assertSame(['transactions'], $item['billed_products'], 'premise: the fixture shape the stand-in mirrors');

        $server->scriptFor(self::TOKEN_PATH, $this->okToken('link-sandbox-journey'));
        $server->scriptFor('/item/public_token/exchange', ['mode' => 'ok_json', 'body' => PlaidResponses::publicTokenExchange(self::SENTINEL_ACCESS_TOKEN, 'item-standin-0001')['body']]);
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(
            added: [PlaidResponses::transaction('tx-journey-1', 'acc-card')],
            nextCursor: 'cursor-journey-1',
            updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
        )['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet([
            PlaidResponses::account('acc-card', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card', current: 1542.33, available: 3457.67, limit: '5000'),
        ], 'item-standin-0001')['body']]);
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'products' => ['transactions', 'liabilities'], 'billed_products' => ['transactions']]);
        $server->scriptFor('/institutions/get_by_id', ['mode' => 'ok_json', 'body' => PlaidResponses::institution(products: ['transactions', 'liabilities'])['body']]);
        $server->scriptFor('/liabilities/get', ['mode' => 'liabilities', 'only' => ['credit'], 'account_ids' => ['credit' => 'acc-card']]);

        $token = $this->click();
        $token->assertOk()->assertJson(['link_token' => 'link-sandbox-journey']);
        $this->assertAskedWithTheOptionalProduct($this->tokenCalls()[0], 'the token the user\'s Link opens with');

        $made = $this->actingAs($this->owner, 'api')->postJson($this->api('/items'), $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [
            ['id' => 'acc-card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card'],
        ]));
        $made->assertStatus(201);
        $itemId = (string) $made->json('data.id');
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $historyDoneAt = Carbon::now();
        $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', $this->owner->id)->count(), 'premise: the first history downloaded');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: only transactions until Plaid is asked');

        $asked = fn () => count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/liabilities/get'));
        $firstRequestAt = null;
        $recordAtFirstHealthRun = null;
        for ($minute = 0; $minute <= 15; $minute++) {
            if ($minute > 0) {
                $this->travel(1)->minutes();
            }
            if ($minute % 5 === 0) {
                $this->runHealthCheck();
                $recordAtFirstHealthRun ??= DB::table('plaid_items')->where('id', $itemId)->value('consented_products');
                $this->runLiabilityCheck();
            }
            if ($firstRequestAt === null && $asked() > 0) {
                $firstRequestAt = Carbon::now();
                break;
            }
        }

        $this->assertSame('liabilities,transactions', $recordAtFirstHealthRun, 'the record becomes both products at the first health run');
        $this->assertNotNull($firstRequestAt, 'a /liabilities/get reached the stand-in');
        $this->assertLessThanOrEqual(600, $firstRequestAt->getTimestamp() - $historyDoneAt->getTimestamp(), 'within 10 minutes of the first history');
        $this->assertSame(1, $asked(), 'exactly one request');

        $item = $this->listedItem($this->owner, $itemId);
        $this->assertSame('current', $item['liabilities']['state']);
        $card = $this->accountOf($item, $this->owner, 'acc-card');
        $this->assertNotNull($card['liability'], 'the card shows its detail');
        $this->assertSame('credit', $card['liability']['kind']);
    }
}
