<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * Every way the consent step can end, and that none of them touches the link.
 * The step runs on the HTTP kernel; Plaid's answers to its two calls, failures
 * included, come from the local stand-in through the real Guzzle client. The
 * one case that needs a call made from inside another (a second tab's
 * completion while the first is in flight) scripts the transport instead.
 */
class ConsentOutcomesTest extends TestCase
{
    use ConsentsLiabilities;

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

    private function busyWait(): void
    {
        $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
    }

    private function assertNothingLeaked(string $itemId, ...$responses): void
    {
        $texts = ['the step row' => json_encode($this->stepOf($itemId)), 'the log' => implode("\n", $this->logged), 'the memos' => json_encode(DB::table('plaid_action_memos')->get())];
        foreach ($responses as $i => $response) {
            $texts['response '.$i] = $response->getContent();
        }
        foreach ($texts as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, 'Plaid stand-in rejected', 'login details of this item'] as $needle) {
                $this->assertStringNotContainsString($needle, (string) $text, "{$where} carries {$needle}");
            }
        }
    }

    // ---- cancel, not granted, unconfirmed -------------------------------

    #[Test]
    public function a_start_with_no_post_link_call_changes_nothing_and_a_later_start_simply_overwrites_it(): void
    {
        $id = $this->preFeatureLink();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $record = $this->recordOf($id);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-first'), $this->tokenOk('link-sandbox-second'));

        $this->startConsent($id)->assertOk();
        $first = $this->stepOf($id);

        $this->assertSame('started', $first['state']);
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertSame($listed, $this->listedItem($this->owner, $id), 'status, message and detail are unchanged');
        $this->assertSame($record, $this->recordOf($id));
        $this->assertCount(0, $this->standInCalls(self::ITEM_PATH), 'nothing was confirmed: the owner closed Link');

        $this->travel(5)->minutes();
        $second = $this->startConsent($id);

        $second->assertOk();
        $this->assertSame('link-sandbox-second', $second->json('link_token'));
        $this->assertSame(1, DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->count(), 'one step row, overwritten');
        $step = $this->stepOf($id);
        $this->assertSame('started', $step['state']);
        $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse($step['started_at'])->toDateTimeString(), 'the later start counts');
        $this->assertSame(0, (int) $step['confirm_attempts']);
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertCount(2, $this->standInCalls(self::TOKEN_PATH));
    }

    #[Test]
    public function a_report_without_liabilities_is_not_granted_leaves_no_memo_and_keeps_the_action_offered(): void
    {
        $id = $this->preFeatureLink();
        $before = $this->linkSnapshot($id);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports(['transactions']));

        $response = $this->completeConsent($this->owner, $id);

        $this->assertConsentAnswer($response, 'not_granted', ConsentCatalog::NOT_GRANTED);
        $this->assertSame(['transactions'], $response->json('data.consented_products'));
        $this->assertSame('transactions', $this->recordOf($id)[0], 'the record still says transactions');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no memo of any kind');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no refusal either');
        $step = $this->stepOf($id);
        $this->assertSame(['idle', 'not_granted'], [$step['state'], $step['outcome']]);
        $this->assertNotNull($step['confirmed_at']);
        $this->assertCount(1, $this->standInCalls(self::ITEM_PATH));
        $this->assertSame($before, $this->linkSnapshot($id));

        $item = $this->listedItem($this->owner, $id);
        $this->assertTrue($item['liabilities']['consent_offered'], 'the owner may try again');
        $this->assertSame('not_consented', $item['liabilities']['state']);
        $this->startConsent($id)->assertOk();
    }

    #[Test]
    public function a_report_with_none_of_the_three_lists_keeps_the_record_and_moves_its_time_to_the_confirmations_ask(): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $report = PlaidResponses::itemGet(omit: ['item.billed_products']);
        foreach (['billed_products', 'consented_products', 'products'] as $list) {
            $this->assertArrayNotHasKey($list, $report['body']['item'], "premise: no {$list}");
        }
        $this->itemAnswers(['mode' => 'ok_json', 'body' => $report['body']]);
        $this->startConsent($id)->assertOk();
        $before = $this->recordOf($id);
        $this->assertSame('transactions', $before[0], 'premise: the record names transactions');
        $this->assertNull($before[1], 'premise: with no time');

        $this->travel(5)->seconds();
        $asked = Carbon::now();
        $response = $this->finishConsent($id);

        $this->assertConsentAnswer($response, 'not_granted', ConsentCatalog::NOT_GRANTED);
        $after = $this->recordOf($id);
        $this->assertSame('transactions', $after[0], 'the stored value is kept');
        $this->assertNotNull($after[1], 'and the time says when Plaid was last asked');
        $this->assertSame($asked->toDateTimeString(), Carbon::parse($after[1])->toDateTimeString());
    }

    #[Test]
    public function a_failed_confirmation_is_unconfirmed_touches_nothing_and_a_retry_after_the_wait_completes(): void
    {
        $id = $this->preFeatureLink();
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->plaidFails());

        $this->startConsent($id)->assertOk();
        $response = $this->finishConsent($id);

        $this->assertConsentAnswer($response, 'unconfirmed', ConsentCatalog::UNCONFIRMED);
        $step = $this->stepOf($id);
        $this->assertSame('started', $step['state'], 'the token is still good: the step goes back to started');
        $this->assertSame(1, (int) $step['confirm_attempts']);
        $this->assertSame('INTERNAL_SERVER_ERROR', $step['last_error_code']);
        $this->assertNull($this->recordOf($id)[1], 'the record was not written');
        $this->assertSame($before, $this->linkSnapshot($id), 'a failed confirmation never degrades the link');
        $this->assertSame($listed, $this->listedItem($this->owner, $id));
        $this->assertNothingLeaked($id, $response);

        $this->busyWait();
        $this->itemAnswers($this->itemReports());
        $retry = $this->finishConsent($id);

        $this->assertConsentAnswer($retry, 'granted', ConsentCatalog::GRANTED);
        $this->assertCount(2, $this->standInCalls(self::ITEM_PATH), 'one more /item/get, no more');
        $this->assertSame('liabilities,transactions', $this->recordOf($id)[0]);
        $this->assertSame($before, $this->linkSnapshot($id));
    }

    #[Test]
    public function the_fourth_failed_confirmation_ends_the_step_a_fifth_asks_nothing_and_a_new_start_allows_four_more(): void
    {
        $id = $this->preFeatureLink();
        $before = $this->linkSnapshot($id);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->plaidFails());
        $this->startConsent($id)->assertOk();

        foreach ([1, 2, 3, 4] as $n) {
            $this->busyWait();
            $this->assertConsentAnswer($this->finishConsent($id), 'unconfirmed', ConsentCatalog::UNCONFIRMED);
            $this->assertCount($n, $this->standInCalls(self::ITEM_PATH), "completion {$n} made one call");
            $this->assertSame($n, (int) $this->stepOf($id)['confirm_attempts']);
            $this->assertSame($n < 4 ? 'started' : 'idle', $this->stepOf($id)['state'], "after failure {$n}");
        }
        $this->assertSame('unconfirmed', $this->stepOf($id)['outcome']);

        $this->busyWait();
        $this->assertConsentOutcome($this->finishConsent($id), 'nothing_to_confirm');
        $this->assertCount(4, $this->standInCalls(self::ITEM_PATH), 'the fifth completion made no call');

        $this->startConsent($id)->assertOk();
        $this->assertSame(0, (int) $this->stepOf($id)['confirm_attempts'], 'a new start resets the count');
        $this->assertSame('started', $this->stepOf($id)['state']);
        foreach ([5, 6, 7, 8] as $n) {
            $this->busyWait();
            $this->assertConsentAnswer($this->finishConsent($id), 'unconfirmed', ConsentCatalog::UNCONFIRMED);
            $this->assertCount($n, $this->standInCalls(self::ITEM_PATH));
        }
        $this->assertSame('idle', $this->stepOf($id)['state']);
        $this->assertSame($before, $this->linkSnapshot($id));
    }

    // ---- the consent memo ------------------------------------------------

    #[Test]
    public function a_live_consent_memo_overrides_already_consented_and_a_granted_step_lifts_it(): void
    {
        $withMemo = $this->preFeatureLink('memo');
        $without = $this->preFeatureLink('plain');
        $this->recordConsent([$withMemo, $without]);
        $this->travel(1)->minutes();
        $this->rememberConsentMemo($withMemo);

        $this->assertTrue($this->listedItem($this->owner, $withMemo)['liabilities']['consent_offered'], 'offered although the record has the product');
        $this->assertFalse($this->listedItem($this->owner, $without)['liabilities']['consent_offered'], 'without the memo it is not');

        // Without the memo: refused, no call.
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());
        $this->startConsent($without)->assertStatus(409)->assertJsonPath('error', 'already_consented');
        $this->assertConsentOutcome($this->finishConsent($without), 'already_consented');
        $this->assertCount(0, $this->server->requests(), 'neither call reached Plaid');
        $this->assertNull($this->stepOf($without));

        // With it: the step runs.
        $this->startConsent($withMemo)->assertOk();
        $this->travel(2)->seconds();
        $answer = $this->finishConsent($withMemo);

        $this->assertConsentAnswer($answer, 'granted', ConsentCatalog::GRANTED);
        $this->assertCount(1, $this->standInCalls(self::ITEM_PATH), 'one /item/get, not already_consented');
        $this->assertFalse($this->listedItem($this->owner, $withMemo)['liabilities']['consent_offered'], 'the granted step lifted the memo');

        $this->useScript();
        $this->answerCardOfEachLink($this->plaid);
        $this->runLiabilityCheck();
        $asked = array_count_values($this->liabilityRequestTokens($this->plaid));
        $this->assertSame(1, $asked[$this->accessTokenFor('memo')] ?? 0, 'the next run asks once for the consented link');
        $this->assertSame(1, $asked[$this->accessTokenFor('plain')] ?? 0, 'and once for the other');
    }

    // ---- second tab ------------------------------------------------------

    #[Test]
    public function two_starts_and_two_completions_in_sequence_make_one_item_get_and_the_second_says_already_consented(): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());

        $this->startConsent($id)->assertOk();
        $this->startConsent($id)->assertOk();
        $this->assertSame(1, DB::table('plaid_consent_steps')->where('plaid_item_id', $id)->count());

        $this->assertConsentAnswer($this->finishConsent($id), 'granted', ConsentCatalog::GRANTED);
        $second = $this->finishConsent($id);

        $this->assertConsentOutcome($second, 'already_consented');
        $this->assertSame(['liabilities', 'transactions'], $second->json('data.consented_products'));
        $this->assertCount(1, $this->standInCalls(self::ITEM_PATH), 'one /item/get in all');
        $this->assertCount(2, $this->standInCalls(self::TOKEN_PATH));
    }

    #[Test]
    public function a_second_completion_made_from_inside_the_first_ones_item_get_says_confirming_and_calls_nothing(): void
    {
        $id = $this->preFeatureLink();
        $this->useScript();
        $this->plaid->routeAlways(self::TOKEN_PATH, fn () => PlaidResponses::linkTokenCreate());
        $inner = null;
        $itemCalls = 0;
        $this->plaid->routeAlways(self::ITEM_PATH, function () use ($id, &$inner, &$itemCalls) {
            $itemCalls++;
            if ($itemCalls === 1) {
                // The first completion's confirmation is in flight: the second tab's completion arrives now.
                $inner = $this->finishConsent($id);
            }

            return PlaidResponses::itemGet(consentedProducts: ['liabilities', 'transactions']);
        });

        $this->startConsent($id)->assertOk();
        $outer = $this->finishConsent($id);

        $this->assertNotNull($inner, 'premise: the second completion arrived during the first');
        $this->assertConsentOutcome($inner, 'confirming');
        $this->assertSame(1, $itemCalls, 'the second completion called nothing');
        $this->assertConsentAnswer($outer, 'granted', ConsentCatalog::GRANTED);
        $this->assertSame('liabilities,transactions', $this->recordOf($id)[0]);
    }

    #[Test]
    public function a_completion_without_a_started_step_or_with_one_past_its_window_calls_nothing(): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());

        $this->assertConsentOutcome($this->finishConsent($id), 'nothing_to_confirm');
        $this->assertCount(0, $this->standInCalls(self::ITEM_PATH), 'no step was ever started');

        $this->startConsent($id)->assertOk();
        $this->travel((int) config('plaid-integration.consent_step_window_minutes', 240) + 1)->minutes();
        $this->assertConsentOutcome($this->finishConsent($id), 'nothing_to_confirm');
        $this->assertCount(0, $this->standInCalls(self::ITEM_PATH), 'the token\'s life is over');
        $this->assertSame('liabilities', $this->stepOf($id)['product']);
        $this->assertSame('transactions', $this->recordOf($id)[0]);
    }

    // ---- the start fails ---------------------------------------------------

    public static function startFailures(): array
    {
        return [
            'a 500'                  => ['500'],
            'an html 502'            => ['html_502'],
            'a refused connection'   => ['refused'],
        ];
    }

    #[DataProvider('startFailures')]
    #[Test]
    public function a_failed_start_is_a_502_with_the_fixed_sentence_ends_the_step_idle_and_leaves_the_link_alone(string $failure): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->plaidFails());
        $this->startConsent($id)->assertOk();
        $this->busyWait();
        $this->finishConsent($id);
        $this->busyWait();
        $this->finishConsent($id);
        $this->assertSame(2, (int) $this->stepOf($id)['confirm_attempts'], 'premise: two failed confirmations');
        $before = $this->linkSnapshot($id);
        $listed = $this->listedItem($this->owner, $id);

        match ($failure) {
            '500'      => $this->tokenAnswers($this->plaidFails()),
            'html_502' => $this->tokenAnswers(['mode' => 'html_502']),
            'refused'  => PlaidStandInServer::bindRefused($this->app),
        };
        $response = $this->startConsent($id);

        $response->assertStatus(502);
        $response->assertExactJson(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED]);
        $step = $this->stepOf($id);
        $this->assertSame(['idle', 'start_failed'], [$step['state'], $step['outcome']]);
        $this->assertSame($before, $this->linkSnapshot($id));
        $this->assertSame($listed, $this->listedItem($this->owner, $id), 'status, message and the offer are unchanged');
        $this->assertSame(0, DB::table('plaid_action_memos')->count());
        $this->assertSame([], $this->queuedJobPayloads());
        $this->assertNothingLeaked($id, $response);

        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->startConsent($id)->assertOk();
        $step = $this->stepOf($id);
        $this->assertSame(['started', 0], [$step['state'], (int) $step['confirm_attempts']], 'the start after a failure begins again');
    }

    #[Test]
    public function the_record_changes_only_through_item_get_never_from_the_post_link_call_alone(): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->plaidFails());
        $this->startConsent($id)->assertOk();

        $answer = $this->finishConsent($id);

        $this->assertConsentAnswer($answer, 'unconfirmed', ConsentCatalog::UNCONFIRMED);
        $this->assertSame(['transactions', null], $this->recordOf($id));
        $this->assertSame(['transactions'], $answer->json('data.consented_products'));
        $this->assertTrue($answer->json('data.liabilities.consent_offered'), 'still offered');
    }
}
