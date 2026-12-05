<?php

namespace Tests\Feature\Health;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Which links the health command asks Plaid about. Links come from
 * POST /items and the queued download; the unavailable ones are then put
 * out of reach the way the product does it (removal, key deletion, key
 * change), so the guard is checked against real earlier state.
 */
class PollEligibilityTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    #[Test]
    public function only_links_that_can_still_be_checked_are_called_and_the_rest_cost_no_call_no_row_and_no_error(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);

        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $ids = [];
        foreach (['active', 'failed', 'attention', 'removing', 'disconnected', 'deleted', 'ended', 'tokenless'] as $key) {
            $ids[$key] = $this->linkPollable($owner, $plaid, $key);
        }

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['attention'])->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        // Removal through the real endpoint: pending (`removing`), kept (`disconnected`) and deleted.
        $plaid->route('/item/remove', PlaidResponses::itemRemove(), PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['removing'].'?keep_data=true'))->assertStatus(202);
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['disconnected'].'?keep_data=true'))->assertStatus(202);
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['deleted'].'?keep_data=false'))->assertStatus(202);
        // Work the two removals that should finish; leave `removing` pending.
        $this->finishQueuedRemovalsExcept($ids['removing']);

        // A link whose first download has not run yet: POST /items, nothing worked.
        $syncing = $this->postItem($owner, $plaid, $this->linkRequestBody('ins_syncing', 'Fixture Bank syncing', [
            ['id' => 'acc-syncing', 'mask' => '7777', 'type' => 'depository', 'subtype' => 'checking'],
        ], 'public-sandbox-syncing'), 'item-syncing', $this->accessTokenFor('syncing'));
        $syncing->assertStatus(201);
        $this->healthInstitutions[$this->accessTokenFor('syncing')] = 'ins_syncing';
        $ids['syncing'] = (string) $syncing->json('data.id');

        DB::table('plaid_items')->where('id', $ids['ended'])->update(['disconnected_at' => Carbon::now()]);
        $secret = PlaidItemSecret::where('plaid_item_id', $ids['tokenless'])->sole();
        $secret->forceFill(['access_token' => ''])->save();

        // Another owner: keys deleted. A third: keys changed after linking.
        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $ids['keys_deleted'] = $this->linkPollable($deleter, $plaid, 'keys_deleted');
        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $ids['keys_changed'] = $this->linkPollable($changer, $plaid, 'keys_changed');
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        // A peer-shaped link: the bridged rows only, no secret and no sync state.
        $peer = new PlaidItem();
        $peer->forceFill([
            'user_id' => $owner->id, 'plaid_item_id' => 'item-peer', 'institution_id' => 'ins_peer',
            'institution_name' => 'Peer Bank', 'key_fingerprint' => str_repeat('a', 64),
        ])->save();
        $ids['peer'] = (string) $peer->id;

        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $ids['removing'])->sole()->status, 'premise');
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $ids['disconnected'])->sole()->status, 'premise');
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($ids['deleted'])->trashed(), 'premise: soft-deleted');
        $this->assertNull(PlaidItem::withTrashed()->findOrFail($ids['active'])->health_checked_at, 'premise: never checked');

        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->level.' '.$event->message;
        });

        $this->assertSame(0, $this->runHealthCheck());

        $itemTokens = array_map(fn (array $b) => $b['access_token'], $plaid->bodiesFor('/item/get'));
        sort($itemTokens);
        $expected = array_map(fn (string $k) => $this->accessTokenFor($k), ['active', 'failed', 'syncing', 'attention']);
        sort($expected);
        $this->assertSame($expected, $itemTokens, 'each active, failed, syncing_history and needs_attention link is called once; nothing else is');

        $institutionIds = array_map(fn (array $b) => $b['institution_id'], $plaid->bodiesFor('/institutions/get_by_id'));
        sort($institutionIds);
        $this->assertSame(['ins_active', 'ins_attention', 'ins_failed', 'ins_syncing'], $institutionIds, 'institutions only for the four polled links');

        $polled = PlaidItemHealthPoll::pluck('plaid_item_id')->all();
        sort($polled);
        $four = [$ids['active'], $ids['failed'], $ids['syncing'], $ids['attention']];
        sort($four);
        $this->assertSame($four, $polled, 'poll rows exist only for the polled links');

        $errors = array_filter($logged, fn (string $line) => preg_match('/^(error|critical|alert|emergency)\b/', $line) === 1);
        $this->assertSame([], array_values($errors), 'nothing was logged as an error');
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    /** Work every queued removal job whose link is not $keepPending's. */
    private function finishQueuedRemovalsExcept(string $keepPending): void
    {
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $payload = json_decode((string) $job->payload, true);
            $command = unserialize($payload['data']['command']);
            if (($command->itemId ?? null) === $keepPending) {
                DB::table('jobs')->where('id', $job->id)->delete();

                continue;
            }
            $this->workQueueOnce();
        }
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_pending_removal_is_not_checked_even_while_its_revoke_is_still_to_be_retried(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $id = $this->linkPollable($owner, $plaid, 'leaving');
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$id.'?keep_data=true'))->assertStatus(202);

        $this->runHealthCheck();

        $this->assertSame([], $plaid->bodiesFor('/item/get'));
        $this->assertSame([], $plaid->bodiesFor('/institutions/get_by_id'));
    }

    #[Test]
    public function rejected_keys_are_called_once_per_twelve_hours_and_add_no_owner_visible_error(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);

        // A link that was checked while the keys still worked ...
        $this->scriptHealth($plaid);
        $checked = $this->linkPollable($owner, $plaid, 'checked');
        $this->runHealthCheck();
        $this->assertNotNull($this->itemRow($checked)->health_checked_at, 'premise: the first check stored its answer');
        $beforeChecked = $this->rowOf('plaid_items', 'id', $checked);
        $institutionsBefore = DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertNotSame([], $institutionsBefore, 'premise: its institution was stored');

        // ... and one that was never checked.
        $fresh = $this->linkPollable($owner, $plaid, 'fresh');
        $beforeFresh = $this->rowOf('plaid_items', 'id', $fresh);

        $this->healthCallLog = [];
        $rejected = fn () => PlaidResponses::error('INVALID_INPUT', 'INVALID_API_KEYS', null, 401, 'bad keys '.self::SENTINEL_SECRET);
        $this->scriptHealth($plaid, $rejected, $rejected);
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();

        $this->runHealthEveryFiveMinutes(48 * 60);

        foreach (['checked', 'fresh'] as $key) {
            $times = $this->callTimes('/item/get', $key);
            for ($i = 1; $i < count($times); $i++) {
                $this->assertGreaterThanOrEqual(12 * 3600, $times[$i - 1]->diffInSeconds($times[$i]), "{$key}: at most one call per 12 h");
            }
        }
        $this->assertSame(3, $this->itemCallCount('checked'), 'checked at +12 h, +24 h and +36 h');
        $this->assertSame(4, $this->itemCallCount('fresh'), 'due at once, then +12 h, +24 h and +36 h');
        foreach (['ins_checked' => 1, 'ins_fresh' => 2] as $institution => $calls) {
            $this->assertSame($calls, $this->institutionCallCount($institution), "{$institution} is called once per 24 h");
        }

        $afterChecked = $this->rowOf('plaid_items', 'id', $checked);
        $afterFresh = $this->rowOf('plaid_items', 'id', $fresh);
        $this->assertSame($beforeChecked, $afterChecked, 'a checked link keeps every stored value, health_problem included');
        $this->assertSame($beforeFresh, $afterFresh, 'a fresh link stays null in every health column');
        $this->assertNull($afterFresh['health_problem']);
        $this->assertNull($afterFresh['health_checked_at']);
        $this->assertSame($institutionsBefore, DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'institution rows are unchanged');

        $this->assertSame([], $broadcasts->broadcasts, 'nothing is broadcast');
        $this->assertSame([], $bridge->streams(), 'nothing is published');

        foreach ([$checked, $fresh] as $id) {
            $poll = $this->pollRow($id);
            $this->assertSame('INVALID_API_KEYS', $poll->last_error_code);
            $this->assertGreaterThan(0, $poll->consecutive_failures);
        }
        $this->assertStringNotContainsString(self::SENTINEL_SECRET, json_encode(DB::table('plaid_item_health_polls')->get()));
    }
}
