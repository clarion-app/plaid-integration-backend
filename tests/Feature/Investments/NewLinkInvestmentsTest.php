<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Sync\InvestmentStatus;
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
 * What a new link's token asks Plaid for when investments is one of two
 * optional products, how a refusal for the plan is narrowed down, and what
 * the link shows afterwards. The token comes from `POST /link-token` on the
 * HTTP kernel with no link named. Every answer to the token request,
 * refusals included, comes from the local stand-in through the real Guzzle
 * client; links are made through `POST /items` and their queued download,
 * with the other Plaid calls scripted at the HTTP transport.
 *
 * The suite baseline has `investments_on_new_links` off, so each test turns
 * the switches it needs on itself.
 */
class NewLinkInvestmentsTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';
    private const TOKEN_PATH = '/link/token/create';
    private const BOTH = ['liabilities', 'investments'];

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;
    private string $fingerprint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->fingerprint = (string) $this->sentinelCredentials($this->owner)->key_fingerprint;
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
        $this->useStandIn();
        // Told apart from liabilities' 24 hours.
        config(['plaid-integration.investments_plan_unavailable_hours' => 30]);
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

    private function switches(bool $liabilities, bool $investments): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => $liabilities,
            'plaid-integration.investments_on_new_links' => $investments,
        ]);
    }

    /** The answers to the next token requests, followed by spare accepted ones so an extra call is counted, not starved. */
    private function tokenAnswers(array ...$behaviours): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$behaviours, ...[$this->okToken('link-sandbox-spare-1'), $this->okToken('link-sandbox-spare-2')]);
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

    private function notSupported(): array
    {
        return $this->refusal('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED');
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

    /** @param list<string> $optional the optional products the call carried, in order; [] for none */
    private function assertAsked(array $call, array $optional, string $why = ''): void
    {
        if ($optional === []) {
            $this->assertArrayNotHasKey('optional_products', $call['body'], $why);
        } else {
            $this->assertArrayHasKey('optional_products', $call['body'], $why.' optional products are sent');
            $this->assertSame($optional, $call['body']['optional_products'], $why);
        }
        $this->assertSame(['transactions'], $call['body']['products'], $why.' transactions stays the only required product');
        $this->assertArrayNotHasKey('required_if_supported_products', $call['body'], $why);
        $this->assertArrayNotHasKey('additional_consented_products', $call['body'], $why);
    }

    /** @return list<array<string, mixed>> */
    private function refusalRows(): array
    {
        return DB::table('plaid_product_refusals')->orderBy('product')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<string, array<string, mixed>> the owner's refusal rows by product token */
    private function refusalsByProduct(): array
    {
        $byProduct = [];
        foreach ($this->refusalRows() as $row) {
            $byProduct[$row['product']] = $row;
        }

        return $byProduct;
    }

    private function retryAtOf(array $row): int
    {
        return Carbon::parse($row['retry_at'])->getTimestamp();
    }

    private function afterHours(int $hours): int
    {
        return Carbon::parse(self::T0)->addHours($hours)->addSecond()->getTimestamp();
    }

    private function investmentsOf(string $itemId, ?User $as = null): array
    {
        $items = $this->actingAs($as ?? $this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        foreach ($items as $item) {
            if ($item['id'] === $itemId) {
                $this->assertArrayHasKey('investments', $item, 'the link carries an investments block');

                return $item['investments'];
            }
        }
        $this->fail("item {$itemId} is not listed");
    }

    private function liabilitiesOf(string $itemId): array
    {
        foreach ($this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data') as $item) {
            if ($item['id'] === $itemId) {
                return $item['liabilities'];
            }
        }
        $this->fail("item {$itemId} is not listed");
    }

    /** A link of the owner made the way a user makes one (POST /items, queued download), with a brokerage account. */
    private function newBrokerageLink(string $key = 'k1'): string
    {
        $this->useScript();

        return $this->linkInvestmentsLink($this->owner, $this->plaid, $key);
    }

    private function holdingsRequestCount(): int
    {
        return count($this->plaid->bodiesFor(self::HOLDINGS_PATH));
    }

    // ---- what the token asks for ----------------------------------------

    public static function switchSettings(): array
    {
        return [
            'both on'              => [true, true, ['liabilities', 'investments']],
            'investments off'      => [true, false, ['liabilities']],
            'liabilities off'      => [false, true, ['investments']],
            'both off'             => [false, false, []],
        ];
    }

    #[Test]
    #[DataProvider('switchSettings')]
    public function the_token_asks_for_each_enabled_product_as_an_optional_one_in_a_single_call(bool $liabilities, bool $investments, array $expected): void
    {
        $this->switches($liabilities, $investments);
        $this->tokenAnswers($this->okToken('link-sandbox-first'));

        $response = $this->click();

        $response->assertOk()->assertExactJson(['link_token' => 'link-sandbox-first', 'expiration' => '2026-12-04T14:00:00Z']);
        $calls = $this->tokenCalls();
        $this->assertCount(1, $calls, 'one call when Plaid accepts');
        $this->assertAsked($calls[0], $expected);
        $this->assertSame([], $this->refusalRows(), 'asking leaves no refusal behind');
    }

    #[Test]
    public function with_both_switches_off_no_statement_reads_or_writes_the_refusals(): void
    {
        $this->switches(false, false);
        $this->tokenAnswers($this->okToken('link-sandbox-off'));
        DB::table('plaid_product_refusals')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $this->owner->id, 'key_fingerprint' => $this->fingerprint,
            'product' => 'investments', 'retry_at' => Carbon::now()->addHours(5), 'last_error_code' => 'INVALID_PRODUCT',
            'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        $before = $this->refusalRows();

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $this->click()->assertOk();

        $this->assertCount(1, $this->tokenCalls());
        $this->assertAsked($this->tokenCalls()[0], []);
        $this->assertSame([], array_values(array_filter($statements, fn (string $sql) => str_contains($sql, 'plaid_product_refusals'))));
        $this->assertSame($before, $this->refusalRows());
    }

    // ---- the ladder --------------------------------------------------------

    #[Test]
    public function both_refused_then_liabilities_alone_accepted_remembers_an_inferred_refusal_for_investments_and_issues_the_token(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));

        $response = $this->click();

        $response->assertOk()->assertExactJson(['link_token' => 'link-sandbox-second', 'expiration' => '2026-12-04T14:00:00Z']);
        $calls = $this->tokenCalls();
        $this->assertCount(2, $calls, 'both, then the first alone');
        $this->assertAsked($calls[0], self::BOTH, 'first call');
        $this->assertAsked($calls[1], ['liabilities'], 'second call');
        $rows = $this->refusalsByProduct();
        $this->assertSame(['investments:inferred'], array_keys($rows), 'one inferred row, no explicit investments row, none for liabilities');
        $this->assertSame($this->owner->id, $rows['investments:inferred']['user_id']);
        $this->assertSame($this->fingerprint, $rows['investments:inferred']['key_fingerprint']);
        $this->assertSame($this->afterHours(30), $this->retryAtOf($rows['investments:inferred']), 'now + investments_plan_unavailable_hours + 1 s');
        $this->assertSame('INVALID_PRODUCT', $rows['investments:inferred']['last_error_code']);
    }

    #[Test]
    public function the_next_click_skips_an_inferred_investments_refusal_in_one_call_and_asks_again_at_its_retry_time(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $retryAt = Carbon::createFromTimestamp($this->afterHours(30));
        $this->assertCount(2, $this->tokenCalls(), 'premise');
        $this->assertSame(['investments:inferred'], array_keys($this->refusalsByProduct()), 'premise: the inferred refusal is remembered');

        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->travelTo(Carbon::parse(self::T0)->addHours(29));
        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-third']);
        $this->assertCount(3, $this->tokenCalls(), 'one call');
        $this->assertAsked($this->tokenCalls()[2], ['liabilities'], 'inside the period');

        $this->travelTo($retryAt->copy()->subSecond());
        $this->click()->assertOk();
        $this->assertCount(4, $this->tokenCalls());
        $this->assertAsked($this->tokenCalls()[3], ['liabilities'], 'one second before the retry time');

        $this->travelTo($retryAt);
        $this->click()->assertOk();
        $this->assertCount(5, $this->tokenCalls());
        $this->assertAsked($this->tokenCalls()[4], self::BOTH, 'at the retry time');
    }

    #[Test]
    public function liabilities_alone_refused_too_remembers_liabilities_and_then_investments_alone_is_accepted(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->planRefusal(), $this->okToken('link-sandbox-third'));

        $response = $this->click();

        $response->assertOk()->assertJson(['link_token' => 'link-sandbox-third']);
        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls);
        $this->assertAsked($calls[0], self::BOTH, 'first call');
        $this->assertAsked($calls[1], ['liabilities'], 'second call');
        $this->assertAsked($calls[2], ['investments'], 'third call');
        $rows = $this->refusalsByProduct();
        $this->assertSame(['liabilities'], array_keys($rows), 'liabilities is explicit, investments was accepted alone');
        $this->assertSame($this->afterHours(24), $this->retryAtOf($rows['liabilities']), 'liabilities keeps its own 24 hours');

        $this->tokenAnswers($this->okToken('link-sandbox-fourth'));
        $this->click()->assertOk();
        $this->assertCount(4, $this->tokenCalls(), 'the next click is one call');
        $this->assertAsked($this->tokenCalls()[3], ['investments'], 'the remembered refusal is skipped');
    }

    #[Test]
    public function all_three_refused_remembers_both_products_and_then_one_call_asks_for_transactions_only(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->okToken('link-sandbox-fourth'));

        $response = $this->click();

        $response->assertOk()->assertJson(['link_token' => 'link-sandbox-fourth']);
        $calls = $this->tokenCalls();
        $this->assertCount(4, $calls, 'at most four calls on the first refused click');
        $this->assertAsked($calls[0], self::BOTH, 'first call');
        $this->assertAsked($calls[1], ['liabilities'], 'second call');
        $this->assertAsked($calls[2], ['investments'], 'third call');
        $this->assertAsked($calls[3], [], 'last call');
        $rows = $this->refusalsByProduct();
        $this->assertSame(['investments', 'liabilities'], array_keys($rows), 'both remembered, as explicit refusals');
        $this->assertSame($this->afterHours(24), $this->retryAtOf($rows['liabilities']));
        $this->assertSame($this->afterHours(30), $this->retryAtOf($rows['investments']));

        $this->tokenAnswers($this->okToken('link-sandbox-fifth'));
        $this->click()->assertOk();
        $this->assertCount(5, $this->tokenCalls(), 'the next click is one call');
        $this->assertAsked($this->tokenCalls()[4], [], 'both skipped');
    }

    public static function productsNotSupportedAtStep(): array
    {
        return [
            'at the first step'  => [1],
            'at the second step' => [2],
            'at the third step'  => [3],
        ];
    }

    #[Test]
    #[DataProvider('productsNotSupportedAtStep')]
    public function products_not_supported_at_any_step_gives_one_transactions_only_call_and_remembers_nothing_for_that_step(int $step): void
    {
        $this->switches(true, true);
        $answers = array_fill(0, $step - 1, $this->planRefusal());
        $answers[] = $this->notSupported();
        $answers[] = $this->okToken('link-sandbox-last');
        $this->tokenAnswers(...$answers);

        $response = $this->click();

        $response->assertOk()->assertJson(['link_token' => 'link-sandbox-last']);
        $calls = $this->tokenCalls();
        $this->assertCount($step + 1, $calls, 'the step\'s call, then exactly one more');
        $this->assertAsked($calls[0], self::BOTH, 'first call');
        $this->assertAsked($calls[$step], [], 'the last call');
        // Only a product refused alone for the plan at an earlier step is remembered; an institution fact never is.
        $expected = $step === 3 ? ['liabilities'] : [];
        $this->assertSame($expected, array_keys($this->refusalsByProduct()));
    }

    public static function failuresAtStep(): array
    {
        $failures = [
            'a 500'            => [['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'a rate limit'     => [['mode' => 'rate_limited']],
            'bad keys'         => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_API_KEYS']],
            'institution down' => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'INSTITUTION_DOWN']],
            'an HTML 502'      => [['mode' => 'html_502']],
        ];
        $cases = [];
        foreach ($failures as $label => [$failure]) {
            foreach ([1, 2, 3] as $step) {
                $cases["{$label} at step {$step}"] = [$failure, $step];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('failuresAtStep')]
    public function any_other_failure_at_any_step_is_the_existing_502_with_no_further_call(array $failure, int $step): void
    {
        $this->switches(true, true);
        $answers = array_fill(0, $step - 1, $this->planRefusal());
        $answers[] = $failure;
        $this->tokenAnswers(...$answers);

        $response = $this->click();

        $response->assertStatus(502)->assertExactJson([
            'error'   => 'plaid_unavailable',
            'message' => 'Plaid could not be reached. Please try again in a few minutes.',
        ]);
        $calls = $this->tokenCalls();
        $this->assertCount($step, $calls, 'no call after the failing one');
        $this->assertAsked($calls[0], self::BOTH, 'first call');
        // A refusal learned for a product refused alone stays; nothing is inferred from a failed ladder.
        $this->assertSame($step === 3 ? ['liabilities'] : [], array_keys($this->refusalsByProduct()));
    }

    // ---- one product enabled: spec 144's single retry -----------------------

    #[Test]
    public function with_only_investments_enabled_a_plan_refusal_is_retried_once_without_it_and_remembered_for_its_own_hours(): void
    {
        $this->switches(false, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));

        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-second']);

        $calls = $this->tokenCalls();
        $this->assertCount(2, $calls, 'exactly two calls');
        $this->assertAsked($calls[0], ['investments'], 'first call');
        $this->assertAsked($calls[1], [], 'second call');
        $rows = $this->refusalsByProduct();
        $this->assertSame(['investments'], array_keys($rows), 'an explicit refusal, never an inferred one');
        $this->assertSame($this->afterHours(30), $this->retryAtOf($rows['investments']));
        $this->assertSame('INVALID_PRODUCT', $rows['investments']['last_error_code']);

        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();
        $this->assertCount(3, $this->tokenCalls(), 'the next click is one call');
        $this->assertAsked($this->tokenCalls()[2], []);
    }

    #[Test]
    public function with_only_investments_enabled_products_not_supported_is_retried_once_and_nothing_is_remembered(): void
    {
        $this->switches(false, true);
        $this->tokenAnswers($this->notSupported(), $this->okToken('link-sandbox-second'));

        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-second']);

        $calls = $this->tokenCalls();
        $this->assertCount(2, $calls);
        $this->assertAsked($calls[0], ['investments']);
        $this->assertAsked($calls[1], []);
        $this->assertSame([], $this->refusalRows());
    }

    #[Test]
    public function with_only_liabilities_enabled_the_behaviour_is_spec_144s_one_retry(): void
    {
        $this->switches(true, false);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));

        $this->click()->assertOk();

        $calls = $this->tokenCalls();
        $this->assertCount(2, $calls);
        $this->assertAsked($calls[0], ['liabilities']);
        $this->assertAsked($calls[1], []);
        $this->assertSame(['liabilities'], array_keys($this->refusalsByProduct()));
    }

    #[Test]
    public function an_investments_refusal_remembered_alone_leaves_liabilities_asked_when_that_switch_is_on_again(): void
    {
        $this->switches(false, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->assertSame(['investments'], array_keys($this->refusalsByProduct()), 'premise');

        $this->switches(true, true);
        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();

        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls, 'one call');
        $this->assertAsked($calls[2], ['liabilities'], 'the refused product is left out, the other still asked');
    }

    #[Test]
    public function saving_different_keys_makes_an_inferred_refusal_inapplicable(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->assertSame(['investments:inferred'], array_keys($this->refusalsByProduct()), 'premise');

        $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => 'ANOTHER-CLIENT-ID',
            'secret'       => 'ANOTHER-SECRET-VALUE',
            'redirect_uri' => null,
        ])->assertOk();
        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();

        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls, 'one call');
        $this->assertAsked($calls[2], self::BOTH, 'with the new keys');
    }

    // ---- the link made afterwards ------------------------------------------

    #[Test]
    public function a_new_link_the_token_asked_investments_for_is_recorded_by_the_health_check_and_asked_within_one_check_run(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->okToken('link-sandbox-journey'));
        $this->click()->assertOk();
        $this->assertAsked($this->tokenCalls()[0], self::BOTH, 'the token the user\'s Link opens with');

        $itemId = $this->newBrokerageLink();
        $this->answerHoldings($this->plaid, $this->brokerageHoldingsFor('k1'));
        $this->answerInvestmentEntries($this->plaid, fn () => []);
        $this->runInvestmentCheck();
        $this->assertSame(0, $this->holdingsRequestCount(), 'nothing is asked before the record names investments');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise');

        $this->grantInvestmentsByHealthCheck($this->plaid);

        $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'));
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->holdingsRequestCount(), 'one holdings request in the first run after the record');
        $this->assertSame(InvestmentStatus::STATE_CURRENT, $this->investmentsOf($itemId)['state']);
    }

    #[Test]
    public function a_link_at_an_institution_that_lacks_investments_shows_the_institution_sentence_once_the_institution_was_checked(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->okToken('link-sandbox-journey'));
        $this->click()->assertOk();
        $this->assertAsked($this->tokenCalls()[0], self::BOTH, 'premise: the token asked');
        $itemId = $this->newBrokerageLink();
        $this->answerHoldings($this->plaid, $this->brokerageHoldingsFor('k1'));
        $this->answerInvestmentEntries($this->plaid, fn () => []);

        $before = $this->investmentsOf($itemId);
        $this->assertSame(InvestmentStatus::STATE_NOT_CONSENTED, $before['state'], 'before any institution check');
        $this->assertTrue($before['consent_offered']);

        $this->grantInvestmentsByHealthCheck($this->plaid, ['transactions'], ['transactions']);

        $this->assertFalse((bool) DB::table('plaid_institutions')->where('user_id', $this->owner->id)->value('supports_investments'), 'premise: the institution check ran and says no');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'));
        $after = $this->investmentsOf($itemId);
        $this->assertSame(InvestmentStatus::STATE_UNAVAILABLE, $after['state']);
        $this->assertSame('institution', $after['reason']);
        $this->assertSame(OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['investments'], $after['message']);
        $this->assertFalse($after['consent_offered']);

        $this->travelTo(Carbon::now()->addHours(2));
        $this->runInvestmentCheck();
        $this->assertSame(0, $this->holdingsRequestCount(), 'no request without the product');
    }

    #[Test]
    public function a_link_made_after_investments_was_refused_alone_shows_the_plan_sentence_and_is_not_offered_the_action(): void
    {
        $this->switches(false, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->assertSame(['investments'], array_keys($this->refusalsByProduct()), 'premise: an explicit refusal');

        $itemId = $this->newBrokerageLink();

        $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', $this->owner->id)->count(), 'its downloads succeed');
        $view = $this->investmentsOf($itemId);
        $this->assertSame(InvestmentStatus::STATE_UNAVAILABLE, $view['state']);
        $this->assertSame('plan', $view['reason']);
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['investments'], $view['message']);
        $this->assertFalse($view['consent_offered']);
    }

    #[Test]
    public function liabilities_is_still_recorded_where_the_plan_allows_it_beside_an_investments_refusal(): void
    {
        $this->switches(false, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->assertSame(['investments'], array_keys($this->refusalsByProduct()), 'premise: investments refused for the keys');

        $this->switches(true, true);
        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();
        $this->assertCount(3, $this->tokenCalls());
        $this->assertAsked($this->tokenCalls()[2], ['liabilities'], 'the plan allows liabilities, so it is asked alone in one call');

        $card = $this->newCardAndBrokerageLink();
        $this->grantInvestmentsByHealthCheck($this->plaid, ['liabilities', 'transactions'], ['liabilities', 'transactions', 'investments']);

        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $card)->value('consented_products'));
        $this->assertNotSame('unavailable', $this->liabilitiesOf($card)['state'], 'liabilities is not withheld by the investments refusal');
        $view = $this->investmentsOf($card);
        $this->assertSame(InvestmentStatus::STATE_UNAVAILABLE, $view['state']);
        $this->assertSame('plan', $view['reason']);
        $this->assertFalse($view['consent_offered']);
    }

    private function newCardAndBrokerageLink(): string
    {
        $this->useScript();

        return $this->linkInvestmentsLink($this->owner, $this->plaid, 'k1', [['brokerage', 'investment', 'brokerage'], ['card', 'credit', 'credit card']]);
    }

    #[Test]
    public function after_the_inferred_branch_a_link_shows_no_plan_sentence_and_keeps_offering_the_action(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->assertSame(['investments:inferred'], array_keys($this->refusalsByProduct()), 'premise: only the inferred refusal');

        $itemId = $this->newBrokerageLink();

        $view = $this->investmentsOf($itemId);
        $this->assertSame(InvestmentStatus::STATE_NOT_CONSENTED, $view['state']);
        $this->assertSame(InvestmentStatus::NOT_CONSENTED_MESSAGE, $view['message'], 'no plan sentence');
        $this->assertNotSame('plan', $view['reason'] ?? null);
        $this->assertTrue($view['consent_offered']);
    }

    #[Test]
    public function a_consent_start_refused_for_the_plan_records_an_explicit_refusal_and_the_block_then_shows_it(): void
    {
        $this->switches(true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $first = $this->newBrokerageLink('k1');
        $second = $this->newBrokerageLink('k2');
        $this->assertSame(['investments:inferred'], array_keys($this->refusalsByProduct()), 'premise');
        $this->assertTrue($this->investmentsOf($second)['consent_offered'], 'premise: the other link is offered the action while only the inferred refusal is live');

        $this->useStandIn();
        $this->tokenAnswers($this->planRefusal());
        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $first, 'mode' => 'consent', 'product' => 'investments']);

        $response->assertStatus(409);
        $this->assertSame('product_unavailable', $response->json('error'));
        $this->assertSame('plan', $response->json('reason'));
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['investments'], $response->json('message'));
        $rows = $this->refusalsByProduct();
        $this->assertSame(['investments', 'investments:inferred'], array_keys($rows), 'the start\'s own refusal is explicit, beside the inferred one');
        $view = $this->investmentsOf($first);
        $this->assertSame(InvestmentStatus::STATE_UNAVAILABLE, $view['state']);
        $this->assertSame('plan', $view['reason']);
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['investments'], $view['message']);
        $this->assertFalse($view['consent_offered']);
        $this->assertSame(InvestmentStatus::STATE_UNAVAILABLE, $this->investmentsOf($second)['state'], 'the explicit refusal is the owner\'s keys');
    }
}
