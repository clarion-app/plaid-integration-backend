<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Which links the recurring command asks Plaid about, and what never does
 * (spec 143 G6, FR-014, QS §7; plan Performance Goals). Links come from
 * POST /items and the queued download; the unavailable ones are then put out
 * of reach the way the product does it (removal, key deletion, key change),
 * so the guard is checked against real earlier state. The command is driven
 * through Artisan and Plaid calls are counted at the transport.
 */
class RecurringEligibilityTest extends TestCase
{
    use ChecksRecurring, GeneratesApiDescription, SeedsLogoRows;

    private const T0 = '2026-12-05 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
    }

    #[Test]
    public function only_links_that_can_still_be_asked_are_asked_and_the_rest_cost_no_request(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);

        $ids = [];
        // The three that are asked.
        foreach (['active', 'failed', 'doneHistory'] as $key) {
            $ids[$key] = $this->linkForRecurring($owner, $plaid, $key);
        }
        // The ones that are not.
        $ids['firstHistory'] = $this->linkForRecurring($owner, $plaid, 'firstHistory', historyComplete: false);
        foreach (['attention', 'removing', 'disconnected', 'ended', 'noSecret'] as $key) {
            $ids[$key] = $this->linkForRecurring($owner, $plaid, $key);
        }

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['doneHistory'])->update(['status' => 'syncing_history']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['attention'])->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        // Removal through the real endpoint: kept (`disconnected`), then pending (`removing`).
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['disconnected'].'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        DB::table('plaid_items')->where('id', $ids['ended'])->update(['disconnected_at' => Carbon::now()]);
        // A link this node made but holds no token for (R4 row 5).
        DB::table('plaid_item_secrets')->where('plaid_item_id', $ids['noSecret'])->delete();

        // Another owner's keys deleted, a third's changed after linking.
        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $ids['keysDeleted'] = $this->linkForRecurring($deleter, $plaid, 'keysDeleted');
        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $ids['keysChanged'] = $this->linkForRecurring($changer, $plaid, 'keysChanged');
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        // A peer's link: the bridged rows only (no sync state, no secret).
        $peer = new PlaidItem();
        $peer->forceFill([
            'user_id' => $owner->id, 'plaid_item_id' => 'item-peer', 'institution_id' => 'ins_peer',
            'institution_name' => 'Peer Bank', 'key_fingerprint' => str_repeat('a', 64),
        ])->save();
        $ids['peer'] = (string) $peer->id;
        $this->peerTransaction((string) $owner->id, null);

        // The removal that is accepted but whose job has not run (`removing`). It
        // is requested last: linking another link runs a real worker over the
        // queue, which would run its job.
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['removing'].'?keep_data=true'))->assertStatus(202);

        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $ids['removing'])->sole()->status, 'premise');
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $ids['disconnected'])->sole()->status, 'premise');
        $this->assertNull(PlaidItemSyncState::where('plaid_item_id', $ids['peer'])->first(), 'premise: a peer has no sync state');

        $this->answerStreams($plaid);
        $this->runRecurringCheck();

        $asked = $this->streamRequestTokens($plaid);
        sort($asked);
        $expected = array_map(fn (string $k) => $this->accessTokenFor($k), ['active', 'failed', 'doneHistory']);
        sort($expected);
        $this->assertSame($expected, $asked, 'active, failed and syncing-with-history-complete links are asked once each; nothing else is');
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    #[Test]
    public function screens_and_the_assistant_never_cause_a_plaid_call(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->linkForRecurring($owner, $plaid, 'one');
        $this->answerStreams($plaid, [], [PlaidResponses::stream(['stream_id' => 'ELIG-STREAM-1', 'account_id' => 'acc-one'])]);
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($plaid), 'premise: the command asked once');
        $this->assertSame([], DB::table('jobs')->pluck('id')->all(), 'premise: nothing is queued');

        $before = $plaid->requestCount();
        $this->travel(3)->hours();

        $list = $this->recurringList($owner)->assertOk()->json();
        $this->assertNotSame([], $list['data'], 'premise: a stream is stored and listed');
        $this->recurringDetail($owner, $list['data'][0]['id'])->assertOk();

        $details = ApiManager::getOperationDetails('plaidIntegration.recurring.list');
        $this->assertNotEmpty((array) $details, 'the assistant has the operation');
        $verdict = ApiCallValidator::validate('plaidIntegration.recurring.list', strtoupper((string) $details['method']), (string) $details['path']);
        $this->assertSame('allow', $verdict['status'], 'the assistant may call the list');
        $this->actingAs($owner, 'api')->getJson('/api'.$details['path'])->assertOk()->assertJsonPath('data.0.description', 'ACME PAYROLL');

        $this->assertSame($before, $plaid->requestCount(), 'reading the list, the detail and the assistant\'s list made no Plaid call of any kind');
        $this->assertSame(0, DB::table('jobs')->count(), 'and queued nothing');
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    #[Test]
    public function the_candidate_query_costs_one_statement_when_nothing_is_due(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->answerStreams($plaid);

        $this->linkForRecurring($owner, $plaid, 'k1');
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($plaid), 'premise: the one link was asked');
        $one = $this->statementsDuring(fn () => $this->runRecurringCheck());
        $this->assertCount(1, $this->streamRequests($plaid), 'premise: nothing was due');

        foreach (['k2', 'k3', 'k4', 'k5'] as $key) {
            $this->linkForRecurring($owner, $plaid, $key);
        }
        $this->runRecurringCheck();
        $this->assertCount(5, $this->streamRequests($plaid), 'premise: the four new links were asked, the first was not asked again');
        $five = $this->statementsDuring(fn () => $this->runRecurringCheck());
        $this->assertCount(5, $this->streamRequests($plaid), 'premise: nothing was due');

        $this->assertSame(1, $this->readsOf($one, 'plaid_recurring_checks'), 'one statement reads the check rows with one link');
        $this->assertSame(1, $this->readsOf($five, 'plaid_recurring_checks'), 'and with five');
        $this->assertSame(count($one), count($five), 'the statement count does not grow with the number of links when nothing is due: '.json_encode($five));
    }

    #[Test]
    public function at_most_ten_links_are_asked_in_one_run_the_rest_on_the_next_and_the_oldest_first(): void
    {
        $this->assertSame(10, config('plaid-integration.recurring_calls_per_run'), 'premise: the default');
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->answerStreams($plaid);

        $keys = [];
        for ($i = 1; $i <= 12; $i++) {
            $keys[] = $key = sprintf('b%02d', $i);
            $this->linkForRecurring($owner, $plaid, $key);
            $this->travel(1)->minutes();
        }
        $tokens = array_map(fn (string $k) => $this->accessTokenFor($k), $keys);

        $this->runRecurringCheck();
        $this->assertSame(array_slice($tokens, 0, 10), $this->streamRequestTokens($plaid), 'ten requests in one run, oldest link first');

        $this->runRecurringCheck();
        $this->assertSame($tokens, $this->streamRequestTokens($plaid), 'the other two on the next run, never asked first; the ten are not asked again');

        $this->runRecurringCheck();
        $this->assertCount(12, $this->streamRequests($plaid), 'and then nothing is due');
    }
}
