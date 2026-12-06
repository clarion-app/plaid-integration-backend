<?php

namespace Tests\Feature\Investments;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\FailsInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\InvestmentCases;
use Tests\TestCase;

/**
 * After a success and after each failure kind of both requests and of both
 * consent calls, nothing a key, a token or Plaid's own text could be is
 * anywhere an owner, a peer, a log or the bridge could read it: not in
 * `GET /items`, `GET /investments*`, any broadcast payload, any bridge
 * payload (all streams, recorded), the log, the check row, memos, steps,
 * refusals or an investment row, and every stored text is a catalogue
 * sentence or a short code within its column (G7, G16, FR-026, FR-032,
 * SC-007). Plaid's failures come from the real Guzzle client against the
 * stand-in; every error answer echoes the request's secret and access token
 * and carries 300 characters of display_message.
 */
class InvestmentSecretsTest extends TestCase
{
    use FailsInvestments;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpInvestmentLink();
    }

    /** One case of each distinct classification, each on both parts. */
    public static function kindsAndParts(): array
    {
        $names = [
            'plan INVALID_PRODUCT', 'consent ADDITIONAL_CONSENT_REQUIRED', 'institution PRODUCTS_NOT_SUPPORTED', 'no accounts NO_INVESTMENT_ACCOUNTS',
            'link ITEM_LOGIN_REQUIRED', 'keys INVALID_API_KEYS', 'not ready PRODUCT_NOT_READY', 'INSTITUTION_NOT_RESPONDING',
            'API 500 INTERNAL_SERVER_ERROR', 'rate limited INVESTMENTS_LIMIT', 'HTML 502', 'a stalled connection', 'a refused port', 'a 200 answer of {}',
        ];
        $out = [];
        foreach ($names as $name) {
            foreach (['holdings', 'transactions'] as $part) {
                $out["{$name} ({$part})"] = [$name, $part];
            }
        }

        return $out;
    }

    /** Every sentence a check row or a memo may hold (the link's own sentence aside). */
    private function catalogue(): array
    {
        return array_merge(
            [InvestmentCases::PLAN, InvestmentCases::INSTITUTION, InvestmentCases::CONSENT, InvestmentCases::NOT_READY],
            array_values(InvestmentCases::KEYS), array_values(InvestmentCases::RATE), array_values(InvestmentCases::INSTITUTION_DOWN), array_values(InvestmentCases::UNREACHABLE), array_values(InvestmentCases::PLAIN),
        );
    }

    private function assertStoredTextIsOurs(): void
    {
        $catalogue = $this->catalogue();
        $sync = DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->first();
        foreach (DB::table('plaid_investment_checks')->get() as $check) {
            if ($check->message !== null) {
                $this->assertTrue(
                    in_array($check->message, $catalogue, true) || $check->message === $sync->last_error_message,
                    'the check row holds a catalogue sentence or the link\'s own, not '.$check->message
                );
            }
            if ($check->last_error_code !== null) {
                $this->assertMatchesRegularExpression('/^[A-Za-z_]{1,64}$/', $check->last_error_code, 'the stored code is a short token');
            }
        }
        foreach (DB::table('plaid_action_memos')->get() as $memo) {
            $this->assertContains($memo->message, $catalogue, 'a memo holds a catalogue sentence');
        }
    }

    #[Test]
    public function after_a_success_no_key_token_licensed_field_or_plaid_text_is_anywhere(): void
    {
        $this->observe();

        $this->firstSuccessfulCheck();

        $this->assertNotEmpty($this->investmentsScreenLink(), 'premise: the screen lists the link');
        $this->assertStringContainsString('SENTINEL-CUSIP', (string) json_encode($this->server->requests()), 'premise: the answers carried the licensed sentinel values');
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();
        $this->assertStoredTextIsOurs();
    }

    #[DataProvider('kindsAndParts')]
    #[Test]
    public function after_each_failure_kind_of_each_request_no_secret_or_plaid_text_is_anywhere(string $name, string $part): void
    {
        $case = InvestmentCases::table()[$name];
        $this->observe();
        $this->firstSuccessfulCheck();
        $this->travelTo($this->t0->copy()->addSeconds(self::DAY));
        $part === 'holdings' ? $this->bindHoldingsFailure($case) : $this->bindTransactionsFailure($case, 1, 30);

        $this->runInvestmentCheck();

        $path = $part === 'holdings' ? self::HOLDINGS_PATH : self::INVESTMENT_TRANSACTIONS_PATH;
        $this->assertStandInAnswerCarriedTheText($case, $path);
        $this->assertNotSame(self::T0, (string) $this->checkRow()->requested_at, 'premise: the failing request was claimed');
        $this->assertNothingForbidden($this->investmentSurfaces());
        $this->assertInvestmentColumnsWithinBounds();
        $this->assertStoredTextIsOurs();
    }

    public static function consentCalls(): array
    {
        return [
            'a plan refusal of the start'        => ['start', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT']],
            'an institution refusal of the start' => ['start', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED']],
            'a 500 on the start'                 => ['start', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'an html 502 on the start'           => ['start', ['mode' => 'html_502']],
            'a login error on the confirmation'  => ['confirm', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED']],
            'a 500 on the confirmation'          => ['confirm', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'an html 502 on the confirmation'    => ['confirm', ['mode' => 'html_502']],
        ];
    }

    #[DataProvider('consentCalls')]
    #[Test]
    public function after_each_failure_of_the_consent_start_and_confirmation_no_secret_or_plaid_text_is_anywhere(string $call, array $behaviour): void
    {
        $this->observe();
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'transactions']);
        $behaviour['display_message'] = InvestmentCases::display();
        $token = ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-secrets-1')['body']];
        $this->server->scriptFor('/link/token/create', $call === 'start' ? $behaviour : $token);
        $this->server->scriptFor('/item/get', $behaviour);
        $this->bindStandIn();

        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'investments']);
        $answers = [$start->getContent()];
        if ($call === 'confirm') {
            $start->assertOk();
            $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
            $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'investments']);
            $finish->assertOk();
            $this->assertSame('unconfirmed', $finish->json('consent.outcome'));
            $answers[] = $finish->getContent();
        } else {
            $this->assertContains($start->getStatusCode(), [409, 502], 'premise: the start failed');
        }

        $this->assertNotEmpty(array_filter($this->server->requests(), fn (array $r) => $r['path'] === ($call === 'start' ? '/link/token/create' : '/item/get')), 'premise: the failing request reached the stand-in');
        $this->assertNothingForbidden($this->investmentSurfaces(['the answers' => implode("\n", $answers)]));
        $this->assertInvestmentColumnsWithinBounds();
        $this->assertStoredTextIsOurs();
    }
}
