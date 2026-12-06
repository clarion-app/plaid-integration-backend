<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\InvestmentCases;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * Every failure of the investments consent step as Plaid sends it, through
 * the real Guzzle client against the local stand-in: the start
 * (/link/token/create) and the confirmation (/item/get), each with a
 * 300-character display_message and an error_message that echoes the
 * request's secret. The link is always unchanged, nothing of Plaid's text is
 * in any answer, row, log line or announcement, and the confirmation is
 * bounded at four requests per started step.
 *
 * Already pinned in InvestmentConsentAvailabilityTest and not repeated: the
 * product's own hours, periods and sentences of a refused start, the fixed 502
 * for each failure kind, the grant and the not-granted answers.
 */
class InvestmentConsentFailurePathTest extends TestCase
{
    use ConsentsLiabilities;

    private const INVESTMENTS = 'investments';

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

    private function startFor(string $itemId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => self::INVESTMENTS]);
    }

    private function finishFor(string $itemId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')
            ->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => self::INVESTMENTS]);
    }

    private function stepFor(string $itemId, string $product = self::INVESTMENTS): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', $product)->first();

        return $row === null ? null : (array) $row;
    }

    /** A link with a brokerage and a checking account, in the state a link made before the feature is in. */
    private function brokerageLink(string $key = 'brk'): string
    {
        $this->useScript();
        $id = $this->linkAccountsLink($this->owner, $this->plaid, $key, [['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']]);
        $this->predateLiabilities($id);
        $this->predateInvestments($id, allowEmpty: true);
        $this->useStandIn();

        return $id;
    }

    /** A Plaid error body of the stand-in: the request's secrets echoed in error_message, 300 characters of display_message. */
    private function plaidError(string $type, string $code, int $status = 400): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => InvestmentCases::display()];
    }

    private function busyWait(): void
    {
        $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
    }

    /** Nothing of Plaid's own text, a key or a token in any answer, row, log line or announcement. */
    private function assertNothingLeaked(string $itemId, ...$responses): void
    {
        $texts = [
            'the step rows'   => json_encode(DB::table('plaid_consent_steps')->get()),
            'the log'         => implode("\n", $this->logged),
            'the memos'       => json_encode(DB::table('plaid_action_memos')->get()),
            'the refusals'    => json_encode(DB::table('plaid_product_refusals')->get()),
            'the sync states' => json_encode(DB::table('plaid_item_sync_states')->get()),
            'the items'       => json_encode(DB::table('plaid_items')->get()),
            'the checks'      => json_encode(DB::table('plaid_investment_checks')->get()),
            'GET /items'      => $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->getContent(),
        ];
        foreach ($responses as $i => $response) {
            $texts['response '.$i] = $response->getContent();
        }
        foreach ($texts as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, 'Plaid stand-in rejected', 'login details of this item', trim(InvestmentCases::DISPLAY), 'req-standin'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "{$where} carries {$needle}");
            }
        }
    }

    // ---- the start ------------------------------------------------------

    public static function startFailures(): array
    {
        return [
            'plan INVALID_PRODUCT'          => ['INVALID_INPUT', 'INVALID_PRODUCT', 400, 409, 'plan'],
            'plan PRODUCT_NOT_ENABLED'      => ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED', 400, 409, 'plan'],
            'institution NOT_SUPPORTED'     => ['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED', 400, 409, 'institution'],
            'an API 500'                    => ['API_ERROR', 'INTERNAL_SERVER_ERROR', 500, 502, null],
            'rejected keys'                 => ['INVALID_INPUT', 'INVALID_API_KEYS', 401, 502, null],
            'the institution down'          => ['INSTITUTION_ERROR', 'INSTITUTION_DOWN', 400, 502, null],
            'an unknown code'               => ['ITEM_ERROR', 'SOMETHING_NEW', 400, 502, null],
        ];
    }

    #[DataProvider('startFailures')]
    #[Test]
    public function a_failed_start_answers_its_fixed_sentence_changes_nothing_about_the_link_and_leaks_no_plaid_text(string $type, string $code, int $plaidStatus, int $status, ?string $reason): void
    {
        $id = $this->brokerageLink();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $recorder = $this->recordBroadcasts();
        $this->tokenAnswers($this->plaidError($type, $code, $plaidStatus));

        $response = $this->startFor($id);

        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'one request reached the stand-in');
        $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried the secret the test looks for');
        $response->assertStatus($status);
        if ($reason === null) {
            $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES[self::INVESTMENTS]]);
            $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'nothing is remembered');
            $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        } else {
            $this->assertSame('product_unavailable', $response->json('error'));
            $this->assertSame($reason, $response->json('reason'));
            $sentence = $reason === 'plan' ? OnDemandCatalog::PLAN_MESSAGES[self::INVESTMENTS] : OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[self::INVESTMENTS];
            $this->assertSame($sentence, $response->json('message'));
            $this->assertSame($reason === 'plan' ? [1, 0] : [0, 1], [DB::table('plaid_product_refusals')->count(), DB::table('plaid_action_memos')->count()], 'a plan answer is remembered for the keys, an institution answer for the link');
        }
        $step = $this->stepFor($id);
        $this->assertSame('idle', $step['state'], 'the step is released');
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is byte-identical: a start never changes it');
        $this->assertSame('transactions', $this->recordOf($id)[0], 'the record is unchanged');
        $this->assertNull($this->stepFor($id, 'liabilities'), 'the liabilities step is untouched');
        $this->assertSame([], $recorder->payloadsFor(PlaidItemStatusChanged::class), 'a failed start announces no link change');
        $this->assertSame($listed['status'], $this->listedItem($this->owner, $id)['status']);
        $this->assertNothingLeaked($id, $response);
    }

    public static function refusalsAfterTheLinkWentAway(): array
    {
        $cases = [];
        foreach (['plan' => ['INVALID_INPUT', 'INVALID_PRODUCT'], 'institution' => ['ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED']] as $reason => $answer) {
            foreach (['removing', 'gone'] as $how) {
                $cases["{$reason} refusal, link {$how}"] = [$answer[0], $answer[1], $how];
            }
        }

        return $cases;
    }

    /** A link that is removed, or whose sync state is gone, while Plaid is asked for the token is not written to. */
    #[DataProvider('refusalsAfterTheLinkWentAway')]
    #[Test]
    public function a_refusal_after_the_link_is_removing_or_its_sync_state_is_gone_writes_only_the_step_and_answers_link_unavailable(string $type, string $code, string $how): void
    {
        $id = $this->brokerageLink();
        $this->tokenAnswers($this->plaidError($type, $code));
        $changed = false;
        DB::listen(function ($query) use ($id, $how, &$changed) {
            // The start has committed once the owner's token is read; the link goes away before the answer comes back.
            if ($changed || !str_contains($query->sql, 'plaid_item_secrets')) {
                return;
            }
            $changed = true;
            $rows = DB::table('plaid_item_sync_states')->where('plaid_item_id', $id);
            $how === 'removing' ? $rows->update(['status' => 'removing']) : $rows->delete();
        });

        $response = $this->startFor($id);

        $this->assertTrue($changed, 'premise: the link changed while the token was requested');
        $response->assertStatus(409);
        $response->assertExactJson(['error' => 'link_unavailable']);
        $step = $this->stepFor($id);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']], 'the step is put back to idle');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        $this->assertNothingLeaked($id, $response);
    }

    // ---- the confirmation ---------------------------------------------------

    public static function confirmationFailures(): array
    {
        return [
            'ITEM_LOGIN_REQUIRED'  => ['plaid', 'ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 400],
            'INVALID_ACCESS_TOKEN' => ['plaid', 'INVALID_INPUT', 'INVALID_ACCESS_TOKEN', 400],
            'ITEM_NOT_FOUND'       => ['plaid', 'INVALID_INPUT', 'ITEM_NOT_FOUND', 400],
            'rejected keys'        => ['plaid', 'INVALID_INPUT', 'INVALID_API_KEYS', 401],
            'a 500'                => ['plaid', 'API_ERROR', 'INTERNAL_SERVER_ERROR', 500],
            'an html 502'          => ['html', '', '', 502],
            'a refused connection' => ['refused', '', '', 0],
        ];
    }

    /**
     * A failed confirmation is `unconfirmed` and changes nothing about the
     * link (an item error from this /item/get is not a download's link
     * error); four such answers in a row end the step, and the fifth
     * completion makes no request at all.
     */
    #[DataProvider('confirmationFailures')]
    #[Test]
    public function a_confirmation_that_fails_is_unconfirmed_changes_nothing_about_the_link_and_is_bounded_at_four_requests(string $kind, string $type, string $code, int $status): void
    {
        $id = $this->brokerageLink();
        $this->tokenAnswers($this->tokenOk());
        $this->startFor($id)->assertOk();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $recorder = $this->recordBroadcasts();
        if ($kind === 'refused') {
            PlaidStandInServer::bindRefused($this->app);
        } elseif ($kind === 'html') {
            $this->itemAnswers(['mode' => 'html_502']);
        } else {
            $this->itemAnswers($this->plaidError($type, $code, $status));
        }

        foreach ([1, 2, 3, 4] as $n) {
            $this->busyWait();
            $response = $this->finishFor($id);
            $response->assertOk();
            $this->assertSame(['investments', 'unconfirmed', ConsentCatalog::UNCONFIRMED], [$response->json('consent.product'), $response->json('consent.outcome'), $response->json('consent.message')], "completion {$n}");
            $this->assertSame($before, $this->linkSnapshot($id), "after failure {$n}: no link-state change at all, no repair state, health columns as they were");
            $this->assertSame($listed['status'], $this->listedItem($this->owner, $id)['status'], 'the link is not marked as needing attention');
            $this->assertNothingLeaked($id, $response);
            if ($kind !== 'refused') {
                $this->assertCount($n, $this->standInCalls(self::ITEM_PATH), 'one /item/get per completion');
            }
        }
        if ($kind !== 'refused') {
            $this->assertStringContainsString($kind === 'html' ? 'Bad Gateway' : self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried text that must not be shown');
        }
        $this->assertSame([], $recorder->payloadsFor(PlaidItemStatusChanged::class), 'a failed confirmation announces no link change');
        $step = $this->stepFor($id);
        $this->assertSame(['idle', 'unconfirmed', 4], [$step['state'], $step['outcome'], (int) $step['confirm_attempts']], 'four such answers in a row end the step');

        if ($kind !== 'refused') {
            $this->busyWait();
            $fifth = $this->finishFor($id);
            $fifth->assertOk();
            $this->assertSame('nothing_to_confirm', $fifth->json('consent.outcome'));
            $this->assertCount(4, $this->standInCalls(self::ITEM_PATH), 'the fifth completion makes no request');
        }
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertSame('transactions', $this->recordOf($id)[0], 'the record only changes through a confirmed report');
        $this->assertNull($this->stepFor($id, 'liabilities'), 'the liabilities step is untouched');
        $this->assertNothingLeaked($id);
    }

    /** A new start begins a new step: the four-request bound is per started step, and a later start works after failures. */
    #[Test]
    public function a_new_start_after_four_failures_gets_four_requests_of_its_own_and_can_still_grant(): void
    {
        $id = $this->brokerageLink();
        $this->tokenAnswers($this->tokenOk());
        $this->startFor($id)->assertOk();
        $this->itemAnswers($this->plaidFails());
        foreach ([1, 2, 3, 4] as $n) {
            $this->busyWait();
            $this->assertSame('unconfirmed', $this->finishFor($id)->json('consent.outcome'));
        }
        $this->assertCount(4, $this->standInCalls(self::ITEM_PATH));

        $this->busyWait();
        $this->tokenAnswers($this->tokenOk('link-sandbox-consent-2'));
        $this->itemAnswers($this->itemReports(['investments', 'transactions']));
        $this->assertSame('link-sandbox-consent-2', $this->startFor($id)->json('link_token'), 'a new start is allowed');
        $this->assertSame(0, (int) $this->stepFor($id)['confirm_attempts'], 'the count starts again');
        $this->busyWait();
        $finish = $this->finishFor($id);

        $this->assertSame('granted', $finish->json('consent.outcome'));
        $this->assertCount(5, $this->standInCalls(self::ITEM_PATH), 'one more request, not a refusal of the fifth');
        $this->assertSame('investments,transactions', $this->recordOf($id)[0]);
        $this->assertNothingLeaked($id, $finish);
    }
}
