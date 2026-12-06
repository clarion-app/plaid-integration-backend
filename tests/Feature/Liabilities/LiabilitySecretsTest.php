<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidLiabilitiesChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LiabilityCases;
use Tests\TestCase;

/**
 * After a success and after each failure kind of the liability request and
 * both consent calls, no sentinel secret, access token or client id, none of
 * the stand-in's echoed `error_message`, none of its 300-character
 * `display_message` and none of the fields the feature never keeps (account
 * and reference numbers, guarantor, servicer and property addresses) is in
 * GET /items, GET /items/{id}, the assistant's links.list and links.show
 * answers, any broadcast payload, any bridge payload, any stored row or the
 * log (G17, FR-023, FR-029, SC-006).
 *
 * The stand-in echoes the request's own secret and access token inside its
 * error text, so anything that kept Plaid's text would leak them.
 */
class LiabilitySecretsTest extends TestCase
{
    use FailsLiabilities;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLiabilityLink();
    }

    public static function everyCase(): array
    {
        return LiabilityCases::names();
    }

    private function everySurface(): array
    {
        $surfaces = $this->liabilitySurfaces();
        $this->assertNothingForbidden($surfaces);

        return $surfaces;
    }

    #[Test]
    public function no_secret_and_no_unkept_field_reaches_any_surface_after_a_success(): void
    {
        $this->observe();
        $this->standInSuccess();

        $this->runLiabilityCheck();

        $body = (string) $this->server->lastResponseBody();
        foreach (self::SENSITIVE_VALUES as $needle) {
            $this->assertStringContainsString($needle, $body, "premise: Plaid's own answer carried {$needle}");
        }
        $surfaces = $this->everySurface();
        $this->assertNotSame('[]', $surfaces['table plaid_liabilities'], 'premise: detail is stored');
        $this->assertStringContainsString('Fixture Direct Loan', $surfaces['GET /items'], 'premise: the owner is served the loan');
        $this->assertStringContainsString('Fixture Direct Loan', $surfaces['assistant links.show'], 'premise: the assistant reads the loan');
        $this->assertNotSame([], $this->broadcastsOf(PlaidLiabilitiesChanged::class), 'premise: an announcement was sent');
        $this->assertStringContainsString('plaid_liabilities', $surfaces['bridge'], 'premise: the detail was bridged to peers');
        $this->assertStringContainsString('Fixture Direct Loan', $surfaces['bridge'], 'premise: and carries its stored values');
        $this->assertLiabilityColumnsWithinBounds();
    }

    #[DataProvider('everyCase')]
    #[Test]
    public function no_secret_reaches_any_surface_after_each_failure_kind(string $name): void
    {
        $case = LiabilityCases::table()[$name];
        $this->observe();
        $this->standInSuccess();
        $this->runLiabilityCheck();
        $this->everySurface();
        $this->travelTo(Carbon::now()->addDay());

        $this->bindFailure($case);
        $this->runLiabilityCheck();
        $this->assertStandInAnswerCarriedTheText($case);

        $surfaces = $this->everySurface();
        $this->assertSame($case['outcome'], $this->checkRow()->outcome, 'premise: the answer was recorded');
        $this->assertNotSame('', $surfaces['bridge'], 'premise: something was bridged');
        $this->assertNotSame([], $this->broadcastsOf(PlaidLiabilitiesChanged::class), 'premise: the answer was announced');
        if ($case['kind'] === 'link') {
            $this->assertNotSame([], $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'premise: the link change was announced');
        }
        if ($case['memo'] !== null) {
            $this->assertNotSame('[]', $surfaces['table plaid_action_memos'], 'premise: the memo is a row to search');
        }
        $this->assertLiabilityColumnsWithinBounds();
    }

    public static function consentCallFailures(): array
    {
        return [
            'the start refused for the plan'        => ['start', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT']],
            'the start refused for the institution' => ['start', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED']],
            'the start met an html 502'             => ['start', ['mode' => 'html_502']],
            'the confirmation met a login error'    => ['confirm', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED']],
            'the confirmation met a 500'            => ['confirm', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
        ];
    }

    #[DataProvider('consentCallFailures')]
    #[Test]
    public function no_secret_reaches_any_surface_after_a_consent_call_fails(string $call, array $behaviour): void
    {
        $this->predateLiabilities($this->itemId);
        $this->observe();
        $behaviour['display_message'] = LiabilityCases::display();
        $post = fn (string $path, array $body) => $this->actingAs($this->owner, 'api')->postJson($this->api($path), $body + ['product' => 'liabilities']);

        if ($call === 'start') {
            $this->server->scriptFor('/link/token/create', $behaviour);
            $this->bindStandIn();
            $response = $post('/link-token', ['item_id' => $this->itemId, 'mode' => 'consent']);
            $this->assertContains($response->getStatusCode(), [409, 502], 'premise: the start was refused');
        } else {
            $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
            $this->server->scriptFor('/item/get', $behaviour);
            $this->bindStandIn();
            $post('/link-token', ['item_id' => $this->itemId, 'mode' => 'consent'])->assertOk();
            $response = $post('/items/'.$this->itemId.'/repaired', ['mode' => 'consent']);
            $response->assertOk();
            $this->assertSame('unconfirmed', $response->json('consent.outcome'), 'premise: the confirmation failed');
        }

        $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s answer carried the secret the test looks for');
        $surfaces = $this->liabilitySurfaces(['the consent answer' => (string) $response->getContent()]);
        $this->assertNothingForbidden($surfaces);
        $this->assertNotSame('[]', $surfaces['table plaid_consent_steps'], 'premise: the step is a row to search');
        $this->assertLiabilityColumnsWithinBounds();
    }

    #[Test]
    public function an_exception_after_the_claim_logs_only_the_item_id_and_its_class_never_the_claim_the_token_or_the_secret(): void
    {
        $this->observe();
        // A failure that is not Plaid's: the transport throws, with the secrets in its own message.
        $this->plaid->route(self::LIABILITIES_PATH, new \RuntimeException('boom '.self::SENTINEL_ACCESS_TOKEN.' '.self::SENTINEL_SECRET.' '.self::SENTINEL_CLIENT_ID));

        $this->runLiabilityCheck();

        $check = $this->checkRow();
        $this->assertSame(['idle', 'failed'], [$check->state, $check->outcome], 'premise: the claim was made and the failure recorded');
        $this->assertCount(1, $this->plaid->bodiesFor(self::LIABILITIES_PATH), 'premise: the request was made');
        $mine = array_values(array_filter($this->logged, fn (string $line) => str_contains($line, $this->itemId)));
        $this->assertNotSame([], $mine, 'the failure is logged with the item id');
        foreach ($mine as $line) {
            $this->assertMatchesRegularExpression('/liability check of item '.preg_quote($this->itemId, '/').' failed: \w+/', $line);
        }
        $this->assertNothingForbidden($this->liabilitySurfaces());
        $this->assertStringNotContainsString('LiabilityClaim', implode("\n", $this->logged), 'the claim is never logged');
        $this->assertStringNotContainsString('boom', implode("\n", $this->logged), 'nor the exception\'s message');
        $this->assertStringNotContainsString('boom', (string) json_encode(DB::table('plaid_liability_checks')->get()));
    }

    #[Test]
    public function the_announcements_carry_only_the_link_id(): void
    {
        $this->observe();
        $this->standInSuccess();
        $this->runLiabilityCheck();
        $this->travelTo(Carbon::now()->addDay());
        $this->bindFailure(LiabilityCases::table()['plan INVALID_PRODUCT']);
        $this->runLiabilityCheck();

        $payloads = $this->broadcastsOf(PlaidLiabilitiesChanged::class);
        $this->assertCount(2, $payloads, 'premise: one announcement per recorded answer');
        foreach ($payloads as $payload) {
            $this->assertSame(['item_id' => $this->itemId], $payload);
        }
    }
}
