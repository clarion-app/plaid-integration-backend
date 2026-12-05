<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T065 — repair journey from real earlier state (FR-020, FR-021, SC-006;
 * contracts/api.md §POST /link-token, §POST /items/{id}/repaired). Every step
 * goes through the real endpoints and the queued SyncPlaidItemJob on a real
 * worker; only Plaid's HTTP answers are scripted.
 *
 * link → two downloads → ITEM_LOGIN_REQUIRED → update-mode link token →
 * /repaired → the next download continues from the stored cursor.
 */
class RepairJourneyTest extends TestCase
{
    use LinksInstitutions;

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();

        // Link, then the first download (the whole history).
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1', amount: 12.5, date: '2026-11-20'),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: -40.0, date: '2026-11-25', name: 'Fixture Refund'),
        ], $this->accounts());

        // A second download: one new and one modified transaction.
        $this->syncAgain($this->itemId, $this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-3', 'acc-1', amount: 7.25, date: '2026-12-02')],
                modified: [PlaidResponses::transaction('tx-1', 'acc-1', amount: 13.75, date: '2026-11-20')],
                nextCursor: 'cursor-2',
            ),
        ], $this->accounts());
        $this->assertSame('cursor-2', $this->state()->cursor, 'premise: the second download stored its cursor');
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1')];
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
    }

    /** The institution signs the user out: the third download gets ITEM_LOGIN_REQUIRED. */
    private function breakTheLogin(): void
    {
        $this->requestSync($this->itemId);
        $this->plaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /** @return array<string, string> plaid_transaction_id => amount, live rows only */
    private function liveRows(): array
    {
        return PlaidTransaction::orderBy('plaid_transaction_id')->get()
            ->mapWithKeys(fn (PlaidTransaction $t) => [$t->plaid_transaction_id => $t->amount])
            ->all();
    }

    #[Test]
    public function a_repaired_link_continues_from_its_stored_cursor_without_a_gap_or_a_duplicate(): void
    {
        $this->breakTheLogin();

        $state = $this->state();
        $this->assertSame('needs_attention', $state->status, 'ITEM_LOGIN_REQUIRED needs the user (FR-020)');
        $this->assertSame('ITEM_LOGIN_REQUIRED', $state->attention_reason);
        $this->assertSame('cursor-2', $state->cursor, 'the failed download kept the cursor');
        $before = $this->liveRows();

        // Update-mode link token: the link's access token, no products.
        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate('link-sandbox-fixture-repair'));
        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId])
            ->assertOk()
            ->assertExactJson(['link_token' => 'link-sandbox-fixture-repair', 'expiration' => '2026-12-04T14:00:00Z']);
        $tokenRequest = $this->plaid->bodiesFor('/link/token/create');
        $this->assertCount(1, $tokenRequest);
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $tokenRequest[0]['access_token'] ?? null, 'update mode carries the access token');
        $this->assertArrayNotHasKey('products', $tokenRequest[0], 'update mode sends no products');
        $this->assertArrayNotHasKey('update', $tokenRequest[0], 'repair is not account selection');

        // Link succeeds in the browser; the client reports it.
        $this->travel(1)->minutes();
        $response = $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair']);
        $response->assertOk();
        $this->assertSame($this->itemId, $response->json('data.id'), '200 with the Item resource');
        $this->assertSame('active', $response->json('data.status'));
        $this->assertNull($response->json('data.attention_reason'));
        $this->assertNull($response->json('data.message'));
        $this->assertTrue($response->json('data.syncing'), 'a download was requested through SyncDispatcher');

        $state = $this->state();
        $this->assertSame('active', $state->status);
        $this->assertNull($state->attention_reason, 'the attention fields are cleared');
        $this->assertNull($state->last_error_code);
        $this->assertNull($state->last_error_message);
        $this->assertSame(Carbon::now()->toDateTimeString(), $state->sync_requested_at?->toDateTimeString(), 'SyncDispatcher stamped the request');
        $this->assertSame(1, DB::table('jobs')->count(), 'exactly one download is queued');
        $this->assertSame($before, $this->liveRows(), 'repair keeps every stored transaction (FR-021)');

        // The next download: the institution's changes since cursor-2.
        $sentBefore = count($this->plaid->bodiesFor('/transactions/sync'));
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-4', 'acc-1', amount: 3.1, date: '2026-12-03')],
                hasMore: true,
                nextCursor: 'cursor-3a',
            ),
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-5', 'acc-1', amount: 99.0, date: '2026-12-04')],
                modified: [PlaidResponses::transaction('tx-3', 'acc-1', amount: 8.25, date: '2026-12-02')],
                removed: ['tx-2'],
                nextCursor: 'cursor-3',
            ),
        ], $this->accounts());

        $sent = array_slice($this->plaid->bodiesFor('/transactions/sync'), $sentBefore);
        $this->assertSame(['cursor-2', 'cursor-3a'], array_map(fn (array $b) => $b['cursor'] ?? null, $sent),
            'the download after repair starts from the stored cursor, not from the beginning');

        // The scripted institution's final state.
        $this->assertSame([
            'tx-1' => '13.7500',
            'tx-3' => '8.2500',
            'tx-4' => '3.1000',
            'tx-5' => '99.0000',
        ], $this->liveRows(), 'no gap and no duplicate');
        $this->assertSame(4, PlaidTransaction::count());
        $this->assertSame(1, PlaidTransaction::onlyTrashed()->count(), 'tx-2 was removed by the institution');

        $state = $this->state();
        $this->assertSame('active', $state->status);
        $this->assertSame('cursor-3', $state->cursor);
        $item = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['attention_reason']);
        $this->assertFalse($item['syncing']);
    }

    #[Test]
    public function repairing_a_link_that_needs_attention_also_stamps_repaired_at_and_schedules_one_recheck(): void
    {
        $this->breakTheLogin();
        $this->assertNull(DB::table('plaid_items')->where('id', $this->itemId)->value('repaired_at'), 'premise');
        $this->assertNull(DB::table('plaid_item_health_polls')->where('plaid_item_id', $this->itemId)->value('recheck_due_at'), 'premise');

        $this->travel(1)->minutes();
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair'])->assertOk();

        $this->assertSame('active', $this->state()->status);
        $this->assertNull($this->state()->attention_reason);
        $this->assertNull($this->state()->last_error_code);
        $this->assertSame(0, (int) $this->state()->retry_count);
        $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse(DB::table('plaid_items')->where('id', $this->itemId)->value('repaired_at'))->toDateTimeString());
        $poll = DB::table('plaid_item_health_polls')->where('plaid_item_id', $this->itemId)->first();
        $this->assertNotNull($poll, 'a poll row exists');
        $this->assertSame(Carbon::now()->addMinutes(2)->toDateTimeString(), Carbon::parse($poll->recheck_due_at)->toDateTimeString());
    }

    /** @return array<string, array{0: string}> */
    public static function renewableStatuses(): array
    {
        return ['active' => ['active'], 'failed' => ['failed'], 'syncing_history' => ['syncing_history']];
    }

    #[DataProvider('renewableStatuses')]
    #[Test]
    public function a_renewal_repair_of_an_expiring_link_keeps_its_status_error_and_retry_fields_and_schedules_the_recheck(string $status): void
    {
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consent_expires_at' => Carbon::now()->addDays(3)]);
        $fields = $status === 'failed'
            ? ['last_error_code' => 'network', 'last_error_message' => 'Clarion could not reach Plaid. It will try again shortly.', 'retry_count' => 2, 'next_retry_at' => Carbon::now()->addMinutes(30)]
            : [];
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['status' => $status] + $fields);
        $before = $this->state()->getAttributes();
        $this->travel(1)->minutes();

        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate('link-sandbox-fixture-renew'));
        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'repair'])->assertOk();
        $response = $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair']);
        $response->assertOk();

        $state = $this->state();
        $this->assertSame($status, $state->status, 'a renewal never changes the stored status');
        $this->assertSame($before['last_error_code'], $state->last_error_code);
        $this->assertSame($before['last_error_message'], $state->last_error_message);
        $this->assertSame($before['retry_count'], $state->getAttributes()['retry_count']);
        $this->assertSame($before['attention_reason'], $state->attention_reason);
        $this->assertSame(1, DB::table('jobs')->count(), 'a download is requested');
        $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse(DB::table('plaid_items')->where('id', $this->itemId)->value('repaired_at'))->toDateTimeString());
        $this->assertSame(
            Carbon::now()->addMinutes(2)->toDateTimeString(),
            Carbon::parse(DB::table('plaid_item_health_polls')->where('plaid_item_id', $this->itemId)->value('recheck_due_at'))->toDateTimeString()
        );
        $this->assertSame('awaiting_check', $response->json('data.connection_health.consent_state'));
    }

    #[Test]
    public function a_refused_repair_stamps_nothing_and_schedules_nothing(): void
    {
        $this->travel(1)->minutes();
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair'])->assertStatus(409);

        $this->assertNull(DB::table('plaid_items')->where('id', $this->itemId)->value('repaired_at'));
        $this->assertNull(DB::table('plaid_item_health_polls')->where('plaid_item_id', $this->itemId)->value('recheck_due_at'));
    }

    #[Test]
    public function repaired_without_a_mode_is_a_repair(): void
    {
        $this->breakTheLogin();
        $this->assertSame('needs_attention', $this->state()->status, 'premise');

        $this->travel(1)->minutes();
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'))->assertOk();

        $this->assertSame('active', $this->state()->status);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    #[Test]
    public function repaired_on_a_link_that_does_not_need_attention_is_409_and_requests_nothing(): void
    {
        $this->assertSame('active', $this->state()->status, 'premise');
        $before = $this->state()->getAttributes();
        $this->travel(1)->minutes();

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair'])
            ->assertStatus(409);

        $this->assertSame($before, $this->state()->getAttributes(), 'nothing is written');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued');
    }

    #[Test]
    public function a_repair_link_token_needs_a_link_that_needs_attention(): void
    {
        $this->assertSame('active', $this->state()->status, 'premise');
        $before = $this->plaid->requestCount();

        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'repair'])
            ->assertStatus(409);

        $this->assertSame($before, $this->plaid->requestCount(), 'no update-mode token is requested from Plaid');
    }

    #[Test]
    public function another_users_link_is_404_for_repair(): void
    {
        $this->breakTheLogin();
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $before = $this->state()->getAttributes();

        $this->actingAs($other, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'repair'])
            ->assertStatus(404);
        $this->actingAs($other, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId])
            ->assertStatus(404);

        $this->assertSame($before, $this->state()->getAttributes(), 'nothing of A\'s link changes');
        $this->assertSame(0, DB::table('jobs')->count());
    }
}
