<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LiabilityCases;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * What the owner is told, and what stays untouched, when Plaid cannot or will
 * not add liability details: a new link's token, the consent step's start and
 * its confirmation, and a request refused after a consent was granted (G3, G6,
 * FR-014, FR-023, FR-032, US2 scenarios 2 and 3, US5 scenario 6, the edge
 * cases "institution has since stopped offering it" and "consent granted but
 * not enabled", quickstart section 8). Every Plaid answer, failures included,
 * comes from the local stand-in through the package's real Guzzle client.
 */
class ConsentFailurePathTest extends TestCase
{
    use ConsentsLiabilities;

    private const PLAN = LiabilityCases::PLAN;
    private const INSTITUTION = LiabilityCases::INSTITUTION;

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

    /** A Plaid error body of the stand-in: the request's secrets echoed in error_message, 300 characters of display_message. */
    private function plaidError(string $type, string $code, int $status = 400): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => LiabilityCases::display()];
    }

    private function busyWait(): void
    {
        $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
    }

    /** Nothing of Plaid's own text, a key or a token in any answer, row, log line or announcement. */
    private function assertNothingLeaked(string $itemId, ...$responses): void
    {
        $texts = [
            'the step row'    => json_encode($this->stepOf($itemId)),
            'the log'         => implode("\n", $this->logged),
            'the memos'       => json_encode(DB::table('plaid_action_memos')->get()),
            'the refusals'    => json_encode(DB::table('plaid_product_refusals')->get()),
            'the sync states' => json_encode(DB::table('plaid_item_sync_states')->get()),
            'the items'       => json_encode(DB::table('plaid_items')->get()),
            'GET /items'      => $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->getContent(),
        ];
        foreach ($responses as $i => $response) {
            $texts['response '.$i] = $response->getContent();
        }
        foreach ($texts as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, 'Plaid stand-in rejected', 'login details of this item', trim(LiabilityCases::DISPLAY)] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "{$where} carries {$needle}");
            }
        }
    }

    /** A link from before the feature, made against the scripted transport, with the stand-in bound again afterwards. */
    private function standInLink(): string
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();

        return $id;
    }

    /** The link as the owner lists it: its status, its message and whether the action is offered. */
    private function liabilitiesOf(string $itemId): array
    {
        return $this->listedItem($this->owner, $itemId)['liabilities'];
    }

    // ---- a new link's token (G3) -------------------------------------------

    #[Test]
    public function a_new_links_token_refused_for_the_optional_product_is_asked_again_without_it_and_the_refusal_is_remembered(): void
    {
        $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_PRODUCT'), $this->tokenOk('link-sandbox-second'));

        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), []);

        $response->assertOk();
        $this->assertSame('link-sandbox-second', $response->json('link_token'));
        $calls = $this->standInCalls(self::TOKEN_PATH);
        $this->assertCount(2, $calls, 'two calls, no more');
        $this->assertArrayHasKey('optional_products', $calls[0]['body'], 'the first call asked for the optional product');
        $this->assertArrayNotHasKey('optional_products', $calls[1]['body'], 'the second asked for transactions only');
        $rows = DB::table('plaid_product_refusals')->get();
        $this->assertCount(1, $rows, 'the keys refusal is recorded');
        $this->assertSame('liabilities', $rows[0]->product);
        $this->assertNothingLeakedForNewLink($response);
    }

    private function assertNothingLeakedForNewLink($response): void
    {
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'Plaid stand-in rejected', trim(LiabilityCases::DISPLAY)] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $response->getContent());
            $this->assertStringNotContainsString($needle, implode("\n", $this->logged));
            $this->assertStringNotContainsString($needle, (string) json_encode(DB::table('plaid_product_refusals')->get()));
        }
    }

    // ---- the consent start: plan and institution refusals -------

    public static function planRefusals(): array
    {
        return [
            'INVALID_INPUT / INVALID_PRODUCT'  => ['INVALID_INPUT', 'INVALID_PRODUCT'],
            'ITEM_ERROR / PRODUCT_NOT_ENABLED' => ['ITEM_ERROR', 'PRODUCT_NOT_ENABLED'],
        ];
    }

    #[DataProvider('planRefusals')]
    #[Test]
    public function a_start_refused_for_the_plan_is_a_409_with_the_sentence_remembers_the_keys_and_stops_offering_the_action(string $type, string $code): void
    {
        $id = $this->standInLink();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $this->assertTrue($listed['liabilities']['consent_offered'], 'premise: the action was offered');
        $this->tokenAnswers($this->plaidError($type, $code));
        $startedAt = Carbon::now();

        $response = $this->startConsent($id);

        $response->assertStatus(409);
        $response->assertExactJson([
            'error'    => 'product_unavailable',
            'reason'   => 'plan',
            'message'  => self::PLAN,
            'retry_at' => $startedAt->copy()->addHours(24)->addSecond()->toIso8601ZuluString(),
        ]);
        $this->assertCount(1, $this->standInCalls(self::TOKEN_PATH), 'one call to Plaid');
        $refusals = DB::table('plaid_product_refusals')->get();
        $this->assertCount(1, $refusals, 'the owner\'s keys are remembered as lacking the product');
        $this->assertSame(['liabilities', $code], [$refusals[0]->product, $refusals[0]->last_error_code]);
        $this->assertSame($startedAt->getTimestamp() + 86400 + 1, Carbon::parse((string) $refusals[0]->retry_at)->getTimestamp());
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a plan refusal belongs to the keys, not to the link');
        $step = $this->stepOf($id);
        $this->assertSame(['idle', 'product_unavailable'], [$step['state'], $step['outcome']]);
        $view = $this->liabilitiesOf($id);
        $this->assertSame(['unavailable', 'plan', self::PLAN, false], [$view['state'], $view['reason'], $view['message'], $view['consent_offered']], 'the action is no longer offered');
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is untouched');
        $this->assertSame($listed['status'], $this->listedItem($this->owner, $id)['status']);
        $this->assertSame('transactions', $this->recordOf($id)[0], 'the record is untouched');
        $this->assertSame([], $this->queuedJobPayloads());
        $this->assertNothingLeaked($id, $response);
    }

    public static function institutionFlags(): array
    {
        return ['the flag is not known' => [null], 'the flag says it is offered' => [true]];
    }

    #[DataProvider('institutionFlags')]
    #[Test]
    public function a_start_refused_for_the_institution_is_a_409_remembers_the_link_for_a_week_and_no_keys_refusal(?bool $flag): void
    {
        $id = $this->standInLink();
        DB::table('plaid_institutions')->where('user_id', (string) $this->owner->id)->update(['supports_liabilities' => $flag]);
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));
        $startedAt = Carbon::now();
        $retryAt = $startedAt->copy()->addHours(168)->addSecond();

        $response = $this->startConsent($id);

        $response->assertStatus(409);
        $response->assertExactJson([
            'error'    => 'product_unavailable',
            'reason'   => 'institution',
            'message'  => self::INSTITUTION,
            'retry_at' => $retryAt->toIso8601ZuluString(),
        ]);
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'never a keys refusal for an institution answer');
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'liabilities')->first();
        $this->assertNotNull($memo, 'the link remembers that its institution does not offer it');
        $this->assertSame(['institution', self::INSTITUTION, 'PRODUCTS_NOT_SUPPORTED'], [$memo->kind, $memo->message, $memo->last_error_code]);
        $this->assertSame($retryAt->getTimestamp(), Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'start + 168 h + 1 s');
        $step = $this->stepOf($id);
        $this->assertSame(['idle', 'product_unavailable'], [$step['state'], $step['outcome']]);
        $view = $this->liabilitiesOf($id);
        $this->assertSame(['unavailable', 'institution', self::INSTITUTION, $retryAt->toIso8601ZuluString(), false], [$view['state'], $view['reason'], $view['message'], $view['next_check_at'], $view['consent_offered']]);
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is untouched');
        $this->assertSame('transactions', $this->recordOf($id)[0]);
        $this->assertNothingLeaked($id, $response);
    }

    #[Test]
    public function while_the_institution_memo_is_live_a_health_check_reporting_the_product_does_not_offer_the_action_again(): void
    {
        $id = $this->standInLink();
        $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));
        $this->startConsent($id)->assertStatus(409);
        $retryAt = Carbon::parse((string) DB::table('plaid_action_memos')->where('plaid_item_id', $id)->value('retry_at'));

        // A later institution check says the institution offers it.
        $this->server->scriptFor('/item/get', $this->itemReports(['transactions']));
        $this->server->scriptFor('/institutions/get_by_id', ['mode' => 'ok_json', 'body' => PlaidResponses::institution(products: ['liabilities', 'transactions'])['body']]);
        $this->useStandIn();
        $this->travel(2)->days();
        $this->runHealthCheck();
        $this->assertSame(true, (bool) DB::table('plaid_institutions')->where('user_id', (string) $this->owner->id)->value('supports_liabilities'), 'premise: the institution check ran and reports the product');
        $view = $this->liabilitiesOf($id);
        $this->assertSame(['unavailable', 'institution', false], [$view['state'], $view['reason'], $view['consent_offered']], 'the memo still holds');
        $this->startConsent($id)->assertStatus(409);

        $this->travelTo($retryAt->copy());
        $view = $this->liabilitiesOf($id);
        $this->assertSame(['not_consented', true], [$view['state'], $view['consent_offered']], 'at retry_at the action is offered again');
    }

    public static function otherStartFailures(): array
    {
        return [
            'a 500'                        => ['500'],
            'an html 502'                  => ['html_502'],
            'a refused connection'         => ['refused'],
            'a link error'                 => ['link'],
            'rejected keys'                => ['keys'],
        ];
    }

    #[DataProvider('otherStartFailures')]
    #[Test]
    public function any_other_start_failure_is_a_502_with_the_fixed_sentence_and_remembers_nothing(string $failure): void
    {
        $id = $this->standInLink();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        match ($failure) {
            '500'      => $this->tokenAnswers($this->plaidFails()),
            'html_502' => $this->tokenAnswers(['mode' => 'html_502']),
            'refused'  => PlaidStandInServer::bindRefused($this->app),
            'link'     => $this->tokenAnswers($this->plaidError('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED')),
            'keys'     => $this->tokenAnswers($this->plaidError('INVALID_INPUT', 'INVALID_API_KEYS', 401)),
        };

        $response = $this->startConsent($id);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED]);
        $step = $this->stepOf($id);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        $this->assertSame($before, $this->linkSnapshot($id), 'the link is byte-identical: a start never changes it');
        $this->assertSame($listed, $this->listedItem($this->owner, $id), 'what the owner sees is unchanged, the action still offered');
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

    /** T094, F19: a link that is removed, or whose sync state is gone, while Plaid is asked for the token is not written to. */
    #[DataProvider('refusalsAfterTheLinkWentAway')]
    #[Test]
    public function a_refusal_after_the_link_is_removing_or_its_sync_state_is_gone_writes_only_the_step_and_answers_link_unavailable(string $type, string $code, string $how): void
    {
        $id = $this->standInLink();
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

        $response = $this->startConsent($id);

        $this->assertTrue($changed, 'premise: the link changed while the token was requested');
        $response->assertStatus(409);
        $response->assertExactJson(['error' => 'link_unavailable']);
        $step = $this->stepOf($id);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']], 'the step is put back to idle');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        $this->assertNothingLeaked($id, $response);
    }

    // ---- the confirmation (US5.6) ------------------------------------------

    public static function confirmationFailures(): array
    {
        return [
            'ITEM_LOGIN_REQUIRED'   => ['plaid', 'ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 400],
            'INVALID_ACCESS_TOKEN'  => ['plaid', 'INVALID_INPUT', 'INVALID_ACCESS_TOKEN', 400],
            'a 500'                 => ['plaid', 'API_ERROR', 'INTERNAL_SERVER_ERROR', 500],
            'a refused connection'  => ['refused', '', '', 0],
        ];
    }

    #[DataProvider('confirmationFailures')]
    #[Test]
    public function a_confirmation_that_fails_is_unconfirmed_changes_nothing_about_the_link_and_is_bounded(string $kind, string $type, string $code, int $status): void
    {
        $id = $this->standInLink();
        $this->tokenAnswers($this->tokenOk());
        $this->startConsent($id)->assertOk();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $recorder = $this->recordBroadcasts();
        if ($kind === 'refused') {
            PlaidStandInServer::bindRefused($this->app);
        } else {
            $this->itemAnswers($this->plaidError($type, $code, $status));
        }

        $calls = 0;
        foreach ([1, 2, 3, 4] as $n) {
            $this->busyWait();
            $response = $this->finishConsent($id);
            $this->assertConsentAnswer($response, 'unconfirmed', ConsentCatalog::UNCONFIRMED);
            $this->assertSame($before, $this->linkSnapshot($id), "after failure {$n}: no link-state change at all, no repair state, health columns as they were");
            $this->assertSame($listed['status'], $this->listedItem($this->owner, $id)['status'], 'the link is not marked as needing attention');
            $this->assertNothingLeaked($id, $response);
            if ($kind !== 'refused') {
                $this->assertCount(++$calls, $this->standInCalls(self::ITEM_PATH), "one call per completion");
            }
        }
        $this->assertSame([], $recorder->payloadsFor(PlaidItemStatusChanged::class), 'a failed confirmation announces no link change');
        $this->assertSame(['idle', 'unconfirmed', 4], [$this->stepOf($id)['state'], $this->stepOf($id)['outcome'], (int) $this->stepOf($id)['confirm_attempts']], 'four such answers in a row end the step');

        if ($kind !== 'refused') {
            $this->busyWait();
            $this->assertConsentOutcome($this->finishConsent($id), 'nothing_to_confirm');
            $this->assertCount(4, $this->standInCalls(self::ITEM_PATH), 'the fifth completion makes no call');
        }
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertSame('transactions', $this->recordOf($id)[0], 'the record only changes through a confirmed report');
    }

    #[Test]
    public function a_closed_flow_writes_no_memo_keeps_the_action_offered_and_a_later_start_works(): void
    {
        $id = $this->standInLink();
        $before = $this->linkSnapshot($id);
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports(['transactions']));
        $this->startConsent($id)->assertOk();

        $response = $this->finishConsent($id);

        $this->assertConsentAnswer($response, 'not_granted', ConsentCatalog::NOT_GRANTED);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no keys refusal');
        $view = $this->liabilitiesOf($id);
        $this->assertSame(['not_consented', true], [$view['state'], $view['consent_offered']], 'the action stays offered');
        $this->startConsent($id)->assertOk();
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertNothingLeaked($id, $response);
    }

    // ---- consent granted, product not enabled ------------------------------

    #[Test]
    public function a_consent_granted_followed_by_a_request_the_plan_refuses_keeps_the_record_shows_the_plan_sentence_and_waits_a_day(): void
    {
        $id = $this->standInLink();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());
        $this->startConsent($id)->assertOk();
        $this->assertConsentAnswer($this->finishConsent($id), 'granted', ConsentCatalog::GRANTED);
        $this->assertSame('liabilities,transactions', $this->recordOf($id)[0], 'premise: the record names liabilities');
        $record = $this->recordOf($id);
        $this->server->scriptFor('/liabilities/get', $this->plaidError('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'));
        $this->useStandIn();
        $this->travel(2)->minutes();
        $askedAt = Carbon::now();

        $this->runLiabilityCheck();

        $this->assertCount(1, $this->standInCalls('/liabilities/get'), 'the request was made once');
        $this->assertSame($record, $this->recordOf($id), 'the record keeps liabilities: it is written only by a health check or a consent');
        $view = $this->liabilitiesOf($id);
        $this->assertSame(['unavailable', 'plan', self::PLAN], [$view['state'], $view['reason'], $view['message']]);
        $this->assertSame($askedAt->copy()->addHours(24)->addSecond()->toIso8601ZuluString(), $view['next_check_at']);
        $this->assertFalse($view['consent_offered']);

        $this->travelTo($askedAt->copy()->addHours(24));
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->standInCalls('/liabilities/get'), 'nothing before the 24 hours and the extra second');
        $this->travelTo($askedAt->copy()->addHours(24)->addSecond());
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->standInCalls('/liabilities/get'), 'asked again after it');
        $this->assertNothingLeaked($id);
    }
}
