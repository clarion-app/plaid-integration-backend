<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Which links the liabilities command asks Plaid about, and what never does
 * (spec 144 G18, FR-011, FR-015, R3 eligibility rows 1 to 8, QS section 9).
 * Links come from POST /items and the queued download; the unavailable ones
 * are then put out of reach the way the product does it (removal, key
 * deletion, key change, a later download without the account), so the guard
 * is checked against real earlier state. The command is driven through
 * Artisan and Plaid calls are counted at the transport.
 */
class LiabilityEligibilityTest extends TestCase
{
    use ChecksLiabilities, GeneratesApiDescription;

    private const T0 = '2026-12-06 09:00:00';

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
            $ids[$key] = $this->linkCardLink($owner, $plaid, $key);
        }
        // The ones that are not.
        $ids['firstHistory'] = $this->linkCardLink($owner, $plaid, 'firstHistory', historyComplete: false);
        foreach (['attention', 'removing', 'disconnected', 'ended', 'noSecret', 'notConsented', 'extraToken'] as $key) {
            $ids[$key] = $this->linkCardLink($owner, $plaid, $key);
        }
        $ids['depositsOnly'] = $this->linkAccountsLink($owner, $plaid, 'depositsOnly', [['checking', 'depository', 'checking'], ['savings', 'depository', 'savings']]);
        $ids['closedCard'] = $this->linkAccountsLink($owner, $plaid, 'closedCard', [['card', 'credit', 'credit card'], ['checking', 'depository', 'checking']]);

        // Another owner's keys deleted, a third's changed after linking.
        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $ids['keysDeleted'] = $this->linkCardLink($deleter, $plaid, 'keysDeleted');
        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $ids['keysChanged'] = $this->linkCardLink($changer, $plaid, 'keysChanged');

        // The record every link above has once a health check has seen Plaid report the product.
        $this->recordConsent(array_values($ids));
        DB::table('plaid_items')->where('id', $ids['notConsented'])->update(['consented_products' => 'transactions']);
        DB::table('plaid_items')->where('id', $ids['extraToken'])->update(['consented_products' => 'liabilities_extra,transactions']);

        // A closed card: the next download no longer lists it.
        $this->syncAgain($ids['closedCard'], $plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-closed-2')], [
            PlaidResponses::account('acc-closedCard-checking', name: 'Fixture checking', mask: $this->maskFor('closedCard-checking')),
        ]);
        $this->assertNotNull(DB::table('plaid_accounts')->where('plaid_account_id', 'acc-closedCard-card')->value('closed_at'), 'premise: the card is closed');

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['doneHistory'])->update(['status' => 'syncing_history']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['attention'])->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        // Removal through the real endpoint: kept (`disconnected`), then pending (`removing`).
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['disconnected'].'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        DB::table('plaid_items')->where('id', $ids['ended'])->update(['disconnected_at' => Carbon::now()]);
        // A link this node made but holds no token for.
        DB::table('plaid_item_secrets')->where('plaid_item_id', $ids['noSecret'])->delete();

        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        // A peer's link: the bridged rows only (no sync state, no secret), with a card and the record.
        $peer = new PlaidItem();
        $peer->forceFill([
            'user_id' => $owner->id, 'plaid_item_id' => 'item-peer', 'institution_id' => 'ins_peer',
            'institution_name' => 'Peer Bank', 'key_fingerprint' => str_repeat('a', 64),
            'consented_products' => 'liabilities,transactions', 'consented_products_at' => Carbon::now(),
        ])->save();
        $ids['peer'] = (string) $peer->id;
        DB::table('plaid_accounts')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $owner->id, 'plaid_item_id' => $ids['peer'],
            'plaid_account_id' => 'acc-peer-card', 'name' => 'Peer card', 'mask' => '9999', 'type' => 'credit', 'subtype' => 'credit card',
            'currency_code' => 'USD', 'currency_is_official' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        // The removal that is accepted but whose job has not run (`removing`), requested last: linking
        // another link runs a real worker over the queue, which would run its job.
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['removing'].'?keep_data=true'))->assertStatus(202);

        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $ids['removing'])->sole()->status, 'premise');
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $ids['disconnected'])->sole()->status, 'premise');
        $this->assertNull(PlaidItemSyncState::where('plaid_item_id', $ids['peer'])->first(), 'premise: a peer has no sync state');
        $this->assertSame(
            'liabilities,transactions',
            DB::table('plaid_items')->where('id', $ids['active'])->value('consented_products'),
            'premise: the record names the product'
        );

        $this->answerCardOfEachLink($plaid);
        $this->runLiabilityCheck();

        $asked = $this->liabilityRequestTokens($plaid);
        sort($asked);
        $expected = array_map(fn (string $k) => $this->accessTokenFor($k), ['active', 'failed', 'doneHistory']);
        sort($expected);
        $this->assertSame($expected, $asked, 'active, failed and syncing-with-history-complete links are asked once each; nothing else is');
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    #[Test]
    public function an_active_link_under_the_computed_consent_expired_overlay_is_not_asked_and_shows_as_needing_attention(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkCardLink($owner, $plaid, 'expiring');

        // A health check reports the product and a consent expiry one hour ahead.
        $expiresAt = Carbon::now()->addHour();
        $this->scriptHealth($plaid, item: fn (array $body) => PlaidResponses::itemGet(
            consentExpiresAt: $expiresAt->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->runHealthCheck();
        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the record names the product');

        $this->answerCardOfEachLink($plaid);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: before the expiry the link is asked');

        // A day and an hour past the expiry, with the routine request owed: the link is shown as needing attention and asks nothing.
        $this->travelTo($expiresAt->copy()->addDay()->addHour());
        $item = $this->listedItem($owner, $itemId);
        $this->assertSame('needs_attention', $item['status'], 'the overlay as today');
        $this->assertSame('consent_expired', $item['attention_reason'], 'the overlay as today');

        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($plaid), 'row 6a: no request while the permission has run out, however long since the last');
    }

    #[Test]
    public function screens_refresh_and_the_assistant_never_cause_a_liability_request(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkCardLink($owner, $plaid, 'one');
        $this->recordConsent([$itemId]);
        $this->answerCardOfEachLink($plaid);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: the command asked once');
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing is queued');

        $this->travel(3)->hours();
        $this->listItems($owner);
        $this->actingAs($owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();

        $details = ApiManager::getOperationDetails('plaidIntegration.links.list');
        $this->assertNotEmpty((array) $details, 'the assistant has the operation');
        $verdict = ApiCallValidator::validate('plaidIntegration.links.list', strtoupper((string) $details['method']), (string) $details['path']);
        $this->assertSame('allow', $verdict['status'], 'the assistant may call the list');
        $this->actingAs($owner, 'api')->getJson('/api'.$details['path'])->assertOk();

        // Refresh and the download it queues.
        $card = [PlaidResponses::account('acc-one-card', name: 'Fixture card', mask: $this->maskFor('one-card'), type: 'credit', subtype: 'credit card')];
        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/refresh'))->assertStatus(202);
        $this->runQueuedSync($plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-one-2')], $card);
        $this->travel(2)->days();
        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/refresh'))->assertStatus(202);
        $this->runQueuedSync($plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-one-3')], $card);

        $this->assertCount(1, $this->liabilityRequests($plaid), 'reading, the assistant, Refresh and its downloads asked Plaid for no liability detail, though a day had passed');
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    #[Test]
    public function the_candidate_query_costs_one_statement_when_nothing_is_due(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->answerCardOfEachLink($plaid);

        $first = $this->linkCardLink($owner, $plaid, 'k1');
        $this->recordConsent([$first]);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: the one link was asked');
        $one = $this->sqlDuring(fn () => $this->runLiabilityCheck());
        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: nothing was due');

        $more = [];
        foreach (['k2', 'k3', 'k4', 'k5'] as $key) {
            $more[] = $this->linkCardLink($owner, $plaid, $key);
        }
        $this->recordConsent($more);
        $this->runLiabilityCheck();
        $this->assertCount(5, $this->liabilityRequests($plaid), 'premise: the four new links were asked, the first was not asked again');
        $five = $this->sqlDuring(fn () => $this->runLiabilityCheck());
        $this->assertCount(5, $this->liabilityRequests($plaid), 'premise: nothing was due');

        $this->assertSame(1, $this->readsFrom($one, 'plaid_liability_checks'), 'one statement reads the check rows with one link');
        $this->assertSame(1, $this->readsFrom($five, 'plaid_liability_checks'), 'and with five');
        $this->assertSame(count($one), count($five), 'the statement count does not grow with the number of links when nothing is due: '.json_encode($five));
    }

    #[Test]
    public function at_most_ten_links_are_asked_in_one_run_the_rest_on_the_next_and_never_asked_links_come_first(): void
    {
        $this->assertSame(10, config('plaid-integration.liabilities_calls_per_run'), 'premise: the default');
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->answerCardOfEachLink($plaid);

        $keys = [];
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $keys[] = $key = sprintf('b%02d', $i);
            $ids[] = $this->linkCardLink($owner, $plaid, $key);
            $this->travel(1)->minutes();
        }
        $this->recordConsent($ids);
        $tokens = array_map(fn (string $k) => $this->accessTokenFor($k), $keys);

        $this->runLiabilityCheck();
        $this->assertSame(array_slice($tokens, 0, 10), $this->liabilityRequestTokens($plaid), 'ten requests in one run, oldest link first');

        $this->runLiabilityCheck();
        $this->assertSame($tokens, $this->liabilityRequestTokens($plaid), 'the other two on the next run; the ten are not asked again');

        $this->runLiabilityCheck();
        $this->assertCount(12, $this->liabilityRequests($plaid), 'and then nothing is due');

        // A day on, the ten asked first are owed again; a link made since has never been asked and goes first.
        $this->travel(25)->hours();
        $late = $this->linkCardLink($owner, $plaid, 'late');
        $this->recordConsent([$late]);
        $before = count($this->liabilityRequests($plaid));
        $this->runLiabilityCheck();

        $newTokens = array_slice($this->liabilityRequestTokens($plaid), $before);
        $this->assertCount(10, $newTokens, 'still ten in a run');
        $this->assertSame($this->accessTokenFor('late'), $newTokens[0], 'a link never asked goes before links asked a day ago');
    }
}
