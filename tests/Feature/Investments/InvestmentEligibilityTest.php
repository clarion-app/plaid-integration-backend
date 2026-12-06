<?php

namespace Tests\Feature\Investments;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Which links the investments command asks Plaid about, and what never does
 * (eligibility rows 1 to 8). Links come
 * from POST /items and the queued download; the unavailable ones are then put
 * out of reach the way the product does it (removal, key deletion, key
 * change, a later download without the account), so the guard is checked
 * against real earlier state. The command is driven through Artisan and Plaid
 * calls are counted at the transport; a refused consent start and a granted
 * completion come from the local stand-in through the real client.
 */
class InvestmentEligibilityTest extends TestCase
{
    use ChecksInvestments;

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
            $ids[$key] = $this->linkInvestmentsLink($owner, $plaid, $key);
        }
        // The ones that are not.
        $ids['firstHistory'] = $this->linkInvestmentsLink($owner, $plaid, 'firstHistory', historyComplete: false);
        foreach (['attention', 'removing', 'disconnected', 'ended', 'gone', 'noSecret', 'notConsented', 'extraToken'] as $key) {
            $ids[$key] = $this->linkInvestmentsLink($owner, $plaid, $key);
        }
        $ids['depositsOnly'] = $this->linkInvestmentsLink($owner, $plaid, 'depositsOnly', [['checking', 'depository', 'checking'], ['savings', 'depository', 'savings']]);
        $ids['closedAccount'] = $this->linkInvestmentsLink($owner, $plaid, 'closedAccount', [['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']]);

        // Another owner's keys deleted, a third's changed after linking.
        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $ids['keysDeleted'] = $this->linkInvestmentsLink($deleter, $plaid, 'keysDeleted');
        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $ids['keysChanged'] = $this->linkInvestmentsLink($changer, $plaid, 'keysChanged');

        $this->recordInvestmentConsent(array_values($ids));
        DB::table('plaid_items')->where('id', $ids['notConsented'])->update(['consented_products' => 'transactions']);
        DB::table('plaid_items')->where('id', $ids['extraToken'])->update(['consented_products' => 'investments_extra,transactions']);

        // A closed account: the next download no longer lists it.
        $this->syncAgain($ids['closedAccount'], $plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-closed-2')], [
            PlaidResponses::account('acc-closedAccount-checking', name: 'Fixture checking', mask: $this->maskFor('closedAccount-checking')),
        ]);
        $this->assertNotNull(DB::table('plaid_accounts')->where('plaid_account_id', 'acc-closedAccount-brokerage')->value('closed_at'), 'premise: the brokerage account is closed');

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['doneHistory'])->update(['status' => 'syncing_history']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['attention'])->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        // Removal through the real endpoint: kept (`disconnected`), and removed with its data.
        $plaid->route('/item/remove', PlaidResponses::itemRemove(), PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['disconnected'].'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['gone'].'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertNull(PlaidItem::where('id', $ids['gone'])->first(), 'premise: the link removed with its data is gone');

        DB::table('plaid_items')->where('id', $ids['ended'])->update(['disconnected_at' => Carbon::now()]);
        // A link this node made but holds no token for.
        DB::table('plaid_item_secrets')->where('plaid_item_id', $ids['noSecret'])->delete();

        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        // A peer's link: the bridged rows only (no sync state, no secret), with an investment account and the record.
        $peer = new PlaidItem();
        $peer->forceFill([
            'user_id' => $owner->id, 'plaid_item_id' => 'item-peer', 'institution_id' => 'ins_peer',
            'institution_name' => 'Peer Bank', 'key_fingerprint' => str_repeat('a', 64),
            'consented_products' => 'investments,transactions', 'consented_products_at' => Carbon::now(),
        ])->save();
        $ids['peer'] = (string) $peer->id;
        DB::table('plaid_accounts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $owner->id, 'plaid_item_id' => $ids['peer'],
            'plaid_account_id' => 'acc-peer-brokerage', 'name' => 'Peer brokerage', 'mask' => '9999', 'type' => 'investment', 'subtype' => 'brokerage',
            'currency_code' => 'USD', 'currency_is_official' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        // The removal accepted but not yet run (`removing`), requested last: a worker would run its job.
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['removing'].'?keep_data=true'))->assertStatus(202);

        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $ids['removing'])->sole()->status, 'premise');
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $ids['disconnected'])->sole()->status, 'premise');
        $this->assertNull(PlaidItemSyncState::where('plaid_item_id', $ids['peer'])->first(), 'premise: a peer has no sync state');
        $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $ids['active'])->value('consented_products'), 'premise: the record names the product');

        $this->answerBrokerageOfEachLink($plaid);
        $this->answerInvestmentEntries($plaid, fn () => []);
        $this->runInvestmentCheck();

        $asked = $this->investmentRequestTokens($plaid);
        sort($asked);
        $expected = array_map(fn (string $k) => $this->accessTokenFor($k), ['active', 'failed', 'doneHistory']);
        sort($expected);
        $this->assertSame($expected, $asked, 'active, failed and syncing-with-history-complete links are asked once each; nothing else is');
        $pages = $this->investmentRequestTokens($plaid, self::INVESTMENT_TRANSACTIONS_PATH);
        sort($pages);
        $this->assertSame($expected, $pages, 'and each of them is asked for one page of transactions; no other link is');

        $this->runInvestmentCheck();
        $this->assertCount(3, $this->investmentRequests($plaid, self::HOLDINGS_PATH), 'a second run asks nothing more: the candidate query and the claim agree');
        $this->assertCount(3, $this->investmentRequests($plaid, self::INVESTMENT_TRANSACTIONS_PATH), 'neither for transactions');
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    #[Test]
    public function an_active_link_under_the_computed_consent_expired_overlay_is_not_asked_and_shows_as_needing_attention(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkInvestmentsLink($owner, $plaid, 'expiring');

        $expiresAt = Carbon::now()->addHour();
        $this->scriptHealth($plaid, item: fn (array $body) => PlaidResponses::itemGet(
            consentExpiresAt: $expiresAt->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['investments', 'transactions'],
        ));
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->runHealthCheck();
        $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the record names the product');

        $this->answerBrokerageOfEachLink($plaid);
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->investmentRequests($plaid, self::HOLDINGS_PATH), 'premise: before the expiry the link is asked');

        // A day and an hour past the expiry, with the routine request owed: shown as needing attention, and nothing is asked.
        $this->travelTo($expiresAt->copy()->addDay()->addHour());
        $item = $this->investmentLinkOf($owner, $itemId);
        $this->assertSame('needs_attention', $item['status'], 'the overlay as today');
        $this->assertSame('consent_expired', $item['attention_reason'], 'the overlay as today');
        $this->assertSame('paused', $item['investments']['state'], 'and the investments block says paused');

        $this->runInvestmentCheck();
        $this->assertCount(1, $this->investmentRequests($plaid, self::HOLDINGS_PATH), 'row 6a: no request while the permission has run out, however long since the last');
    }

    #[Test]
    public function a_live_institution_memo_from_a_refused_consent_start_holds_the_link_off_even_though_the_record_names_the_product(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkInvestmentsLink($owner, $plaid, 'memo');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: a link made before the product');

        $server = $this->startPlaidStandIn();
        $server->scriptFor('/link/token/create', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED', 'display_message' => 'not supported']);
        $server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
        $server->bind($this->app);

        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'investments'])
            ->assertStatus(409)->assertJsonPath('error', 'product_unavailable')->assertJsonPath('reason', 'institution');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $itemId)->where('action', 'investments')->count(), 'premise: the refusal was remembered');

        $this->recordInvestmentConsent([$itemId]);
        $this->runInvestmentCheck();
        $this->assertSame([], $this->investmentRequests($server), 'the live memo holds the link off: not one request');

        $this->travel(6)->days();
        $this->runInvestmentCheck();
        $this->assertSame([], $this->investmentRequests($server), 'still held six days on');
        $this->travel(2)->days();
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->investmentRequests($server, self::HOLDINGS_PATH), 'asked once the seven days and a second have passed');
    }

    #[Test]
    public function a_granted_investments_consent_completed_after_the_memo_lifts_it_at_once(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkInvestmentsLink($owner, $plaid, 'lift');

        $server = $this->startPlaidStandIn();
        $server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-lift-1')['body']]);
        $server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED', 'display_message' => 'not supported']);
        $server->bind($this->app);

        // The step starts while the record lacks the product (the only time the offer rule allows it).
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'investments'])->assertOk();

        // The record gains it, Plaid refuses the request, and the refusal is remembered.
        $this->recordInvestmentConsent([$itemId]);
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->investmentRequests($server, self::HOLDINGS_PATH), 'premise: the first request was made');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $itemId)->where('action', 'investments')->count(), 'premise: remembered');

        $this->travel(61)->minutes();
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->investmentRequests($server, self::HOLDINGS_PATH), 'the live memo holds the link off');

        // The completion finds the bank reporting the product.
        $this->recordInvestmentConsent([$itemId], 'transactions');
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['investments', 'transactions']]);
        $server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
        $server->bind($this->app);
        $this->travel(2)->seconds();
        $finish = $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => 'investments']);
        $finish->assertOk();
        $this->assertSame('granted', $finish->json('consent.outcome'));

        $this->runInvestmentCheck();
        $this->assertCount(2, $this->investmentRequests($server, self::HOLDINGS_PATH), 'a granted step completed after the memo lifts it: one request at the next run');
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->investmentRequests($server, self::HOLDINGS_PATH), 'and not another inside the hour');
    }
}
