<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T066 — key changes are an overlay, never a write (FR-031; research R1, R5;
 * data-model.md §Link state machine; finding M3).
 *
 * A journey from real earlier state: two links made and downloaded through
 * the real endpoints and the queued job, link 2 broken by a real
 * ITEM_LOGIN_REQUIRED from the php -S stand-in, then PUT/DELETE /credentials
 * through the real endpoint. Rotating only the secret keeps both links
 * working; a different client id makes both *reported* keys_changed without
 * writing any link row; restoring it brings back each link's earlier state.
 */
class KeysChangedJourneyTest extends TestCase
{
    use LinksInstitutions;

    private const ROTATED_SECRET = 'SENTINEL-PLAID-SECRET-137-ROTATED';
    private const OTHER_CLIENT_ID = 'SENTINEL-CLIENT-ID-137-OTHER';

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $item1;
    private string $item2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();

        $this->item1 = $this->linkAndSync($this->user, $this->plaid,
            [PlaidResponses::transaction('tx-1', 'acc-1')],
            [PlaidResponses::account('acc-1')],
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [['id' => 'acc-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-fixture-0001'),
            'item-fixture-0001',
        );
        $this->item2 = $this->linkAndSync($this->user, $this->plaid,
            [PlaidResponses::transaction('tx-2', 'acc-2')],
            [PlaidResponses::account('acc-2', 'Second Checking', '2222')],
            $this->linkRequestBody('ins_fixture_2', 'Second Wombat Credit Union', [['id' => 'acc-2', 'mask' => '2222', 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-fixture-0002'),
            'item-fixture-0002',
        );
    }

    private function state(string $itemId): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $itemId)->sole();
    }

    /** @return array<string, array> GET /items keyed by item id */
    private function items(): array
    {
        $data = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');

        return collect($data)->keyBy('id')->all();
    }

    /** Every column of every link row (sync state and item). */
    private function linkRows(): array
    {
        return [
            'plaid_item_sync_states' => DB::table('plaid_item_sync_states')->orderBy('plaid_item_id')->get()->map(fn ($r) => (array) $r)->all(),
            'plaid_items'            => DB::table('plaid_items')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function putKeys(string $clientId = '', string $secret = ''): void
    {
        $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => $clientId,
            'secret'       => $secret,
            'redirect_uri' => null,
        ])->assertOk();
    }

    /** Link 2's next download meets ITEM_LOGIN_REQUIRED from the stand-in, through the real client. */
    private function breakLink2(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED']);
        $server->bind($this->app);

        $this->requestSync($this->item2);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertCount(1, $server->requests(), 'premise: the real client reached the stand-in');

        $this->plaid->bind($this->app);
    }

    private function assertReported(string $itemId, string $status, ?string $reason, string $why): void
    {
        $item = $this->items()[$itemId];
        $this->assertSame($status, $item['status'], $why);
        $this->assertSame($reason, $item['attention_reason'], $why);
        if ($status === 'needs_attention') {
            $this->assertIsString($item['message'], "{$why}: a needs_attention link explains itself");
            $this->assertNotSame('', trim($item['message']));
        }
    }

    #[Test]
    public function the_keys_journey_rotate_secret_switch_client_id_restore_and_delete(): void
    {
        // 1. Rotate only the secret: the fingerprint is unchanged.
        $this->putKeys(secret: self::ROTATED_SECRET);
        $this->assertReported($this->item1, 'active', null, 'a secret-only rotation keeps link 1 working');
        $this->assertReported($this->item2, 'active', null, 'a secret-only rotation keeps link 2 working');

        $this->syncAgain($this->item1, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-item-1-2')], [PlaidResponses::account('acc-1')]);
        $bodies = $this->plaid->bodiesFor('/transactions/sync');
        $this->assertSame(self::ROTATED_SECRET, end($bodies)['secret'], 'the next download sends the new secret');
        $this->assertSame('cursor-item-1-2', $this->state($this->item1)->cursor);

        // 2. Before the switch, link 2 needs the user to sign in again.
        $this->breakLink2();
        $this->assertSame('needs_attention', $this->state($this->item2)->status, 'premise: ITEM_LOGIN_REQUIRED');
        $this->assertSame('ITEM_LOGIN_REQUIRED', $this->state($this->item2)->attention_reason);
        $this->assertReported($this->item2, 'needs_attention', 'ITEM_LOGIN_REQUIRED', 'premise');

        // 3. A different client id: both links are reported keys_changed, and
        //    no link row is written.
        $this->travel(5)->minutes();
        $rows = $this->linkRows();
        $broadcasts = $this->recordBroadcasts();

        $this->putKeys(clientId: self::OTHER_CLIENT_ID);

        $this->assertSame($rows, $this->linkRows(), 'no link row is written on a key change (updated_at unchanged)');
        $this->assertReported($this->item1, 'needs_attention', 'keys_changed', 'link 1 under different keys');
        $this->assertReported($this->item2, 'needs_attention', 'keys_changed', 'link 2 under different keys');

        $sent = collect($broadcasts->payloadsFor(PlaidItemStatusChanged::class));
        foreach ([$this->item1, $this->item2] as $id) {
            $last = $sent->where('id', $id)->last();
            $this->assertNotNull($last, 'open screens hear about each affected link');
            $this->assertSame('needs_attention', $last['status']);
            $this->assertSame('keys_changed', $last['attention_reason']);
        }

        // Nothing downloads under the overlay: the sweep, refresh, repair.
        $this->travel((int) config('plaid-integration.sync_interval_hours') * 60 + 5)->minutes();
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->assertSame(0, DB::table('jobs')->count(), 'the sweep skips both links');

        foreach ([$this->item1, $this->item2] as $id) {
            $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(409);
        }
        $this->assertSame(0, DB::table('jobs')->count());

        $plaidCalls = $this->plaid->requestCount();
        foreach ([$this->item1, $this->item2] as $id) {
            $response = $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $id]);
            $response->assertStatus(409)->assertJson(['error' => 'keys_changed']);
            $message = $response->json('message');
            $this->assertIsString($message, 'the 409 tells the user what to do');
            $this->assertMatchesRegularExpression('/restore|original|earlier|previous/i', $message, 'restore the original keys …');
            $this->assertMatchesRegularExpression('/remove/i', $message, '… or remove the link');
            $this->assertStringNotContainsString(self::OTHER_CLIENT_ID, $response->getContent());
            $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $response->getContent());
        }
        $this->assertSame($plaidCalls, $this->plaid->requestCount(), 'no update-mode token is requested with keys that cannot use the link');

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->item2.'/repaired'), ['mode' => 'repair'])
            ->assertStatus(409);
        $this->assertSame(0, DB::table('jobs')->count(), 'repaired requests nothing under the overlay');
        $this->assertSame($rows, $this->linkRows(), 'and writes nothing');

        // 4. Restore the original client id: each link's earlier state returns (M3).
        $broadcasts->reset();
        $this->putKeys(clientId: self::SENTINEL_CLIENT_ID);

        $this->assertSame($rows, $this->linkRows(), 'restoring the keys writes no link row either');
        $this->assertReported($this->item1, 'active', null, 'link 1 is active again');
        $this->assertReported($this->item2, 'needs_attention', 'ITEM_LOGIN_REQUIRED',
            'link 2 is back to ITEM_LOGIN_REQUIRED, not active (finding M3)');

        $sent = collect($broadcasts->payloadsFor(PlaidItemStatusChanged::class));
        $this->assertSame('active', $sent->where('id', $this->item1)->last()['status'] ?? null, 'the restore is broadcast for link 1');
        $this->assertSame('ITEM_LOGIN_REQUIRED', $sent->where('id', $this->item2)->last()['attention_reason'] ?? null, 'and for link 2');

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->item1.'/refresh'))
            ->assertStatus(202)->assertExactJson(['queued' => true]);

        // 5. Delete the keys: both links are reported keys_changed.
        DB::table('jobs')->delete();
        $rows = $this->linkRows();
        $this->actingAs($this->user, 'api')->deleteJson($this->api('/credentials'))->assertNoContent();

        $this->assertSame($rows, $this->linkRows(), 'deleting the keys writes no link row');
        $this->assertReported($this->item1, 'needs_attention', 'keys_changed', 'link 1 without keys');
        $this->assertReported($this->item2, 'needs_attention', 'keys_changed', 'link 2 without keys');
    }

    #[Test]
    public function a_different_environment_with_the_same_client_id_is_also_keys_changed(): void
    {
        $rows = $this->linkRows();
        $this->travel(1)->minutes();

        $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'production',
            'client_id'    => '',
            'secret'       => '',
            'redirect_uri' => null,
        ])->assertOk();

        $this->assertSame($rows, $this->linkRows());
        $this->assertReported($this->item1, 'needs_attention', 'keys_changed', 'the fingerprint covers the environment (R1)');
    }
}
