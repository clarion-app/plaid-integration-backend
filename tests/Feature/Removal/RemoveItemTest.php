<?php

namespace Tests\Feature\Removal;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T073 — removing a link (data-model.md §Removal semantics, research R5;
 * FR-024 to FR-026, FR-032; contracts/api.md §DELETE /items/{id}).
 *
 * State is built the way a user builds it: POST /items and a first download
 * on a real queue worker. DELETE goes through the real route, and the
 * removal itself is the queued RemovePlaidItemJob, run by a real worker
 * (tasks.md "Drive the job"). A pending removal is re-queued only by the
 * real `plaid:sync-items` sweep.
 *
 * Also holds the T049 case deferred from Phase 4 (the sweep re-queues a
 * `removing` link's revoke once its next_retry_at is due, and not before)
 * and the Phase 6 carry-over: a link Plaid already disconnected
 * (INVALID_ACCESS_TOKEN / ITEM_NOT_FOUND during a download) has dropped its
 * access token and can still be removed.
 */
class RemoveItemTest extends TestCase
{
    use LinksInstitutions;

    private const T0 = '2026-12-04 10:00:00';

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private RecordingMultiChain $bridge;
    private RecordingBroadcaster $broadcasts;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->bridge = $this->enableRecordingBridge();
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync(
            $this->user,
            $this->plaid,
            [
                PlaidResponses::transaction('tx-1', 'acc-1'),
                PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund'),
                PlaidResponses::transaction('tx-3', 'acc-2', amount: 7.5, name: 'Fixture Bakery'),
            ],
            [
                PlaidResponses::account('acc-1'),
                PlaidResponses::account('acc-2', name: 'Fixture Savings', mask: '1111', subtype: 'savings'),
            ],
            $this->linkRequestBody(accounts: [
                ['id' => 'acc-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking'],
                ['id' => 'acc-2', 'mask' => '1111', 'type' => 'depository', 'subtype' => 'savings'],
            ]),
        );
        $this->assertSame('active', $this->state()->status, 'premise: the link is active');
        $this->assertSame(1, $this->secretCount(), 'premise: the access token is stored');
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing queued');

        $this->broadcasts = $this->recordBroadcasts();
        $this->travel(1)->minutes();
    }

    // ---------------------------------------------------------------- helpers

    private function remove(?string $keepData, ?User $as = null): TestResponse
    {
        $query = $keepData === null ? '' : '?keep_data='.$keepData;

        return $this->actingAs($as ?? $this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.$query));
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
    }

    private function item(): PlaidItem
    {
        return PlaidItem::withTrashed()->findOrFail($this->itemId);
    }

    /** Secret rows for the link, soft-deleted ones included (the secret must be force-deleted). */
    private function secretCount(): int
    {
        return PlaidItemSecret::withTrashed()->where('plaid_item_id', $this->itemId)->count();
    }

    private function items(): array
    {
        return $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
    }

    private function transactions(): array
    {
        return $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
    }

    /**
     * A routed transport with nothing scripted: any Plaid call is recorded
     * in its history and refused (ScriptedPlaidTransport::route()).
     */
    private function noPlaidExpected(): ScriptedPlaidTransport
    {
        $plaid = $this->scriptPlaidRoutes();
        $plaid->route('/item/remove');

        return $plaid;
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
    }

    /** A real worker runs the one queued job; no job may fail. */
    private function runQueuedRemoval(): void
    {
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /** @return list<string> the item ids of the queued RemovePlaidItemJob commands; no sync may be queued */
    private function queuedRemovals(): array
    {
        $ids = [];
        foreach ($this->queuedCommands() as $command) {
            $this->assertNotInstanceOf(SyncPlaidItemJob::class, $command, 'nothing queues a download for a link being removed');
            $this->assertInstanceOf(RemovePlaidItemJob::class, $command);
            $ids[] = $command->itemId;
        }

        return $ids;
    }

    private function assertLastBroadcastShows(string $status): void
    {
        $payloads = $this->broadcasts->payloadsFor(PlaidItemStatusChanged::class);
        $this->assertNotEmpty($payloads, 'the status change is broadcast');
        $this->assertSame($status, end($payloads)['status'], 'the last broadcast carries the new status');
    }

    /** No download and no removal is ever queued again for the link, and Plaid is not called. */
    private function assertNothingMoreHappens(ScriptedPlaidTransport $plaid): void
    {
        $before = $plaid->requestCount();
        foreach ([2, 90, 25 * 60] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->sweep();
            $this->assertSame(0, DB::table('jobs')->count(), "the sweep queues nothing {$minutes} minutes later");
        }
        $this->assertSame($before, $plaid->requestCount(), 'no Plaid call after the removal finished');
    }

    /** The delete payloads bridged for $stream, by row id. */
    private function deletedIdsPublished(string $stream): array
    {
        $ids = [];
        foreach ($this->bridge->payloadsFor($stream) as $entry) {
            $data = $entry['tableData'] ?? [];
            if (($data['deleted_at'] ?? null) !== null) {
                $ids[] = $data['id'];
            }
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    private function accountIds(): array
    {
        $ids = PlaidAccount::withTrashed()->where('plaid_item_id', $this->itemId)->pluck('id')->all();
        sort($ids);

        return $ids;
    }

    /** @return list<string> */
    private function transactionIds(): array
    {
        $ids = PlaidTransaction::withTrashed()->whereIn('plaid_account_id', $this->accountIds())->pluck('id')->all();
        sort($ids);

        return $ids;
    }

    private function assertKeptAndMarkedDisconnected(): void
    {
        $this->assertSame('disconnected', $this->state()->status);
        $item = $this->item();
        $this->assertFalse($item->trashed(), 'keep: the link stays');
        $this->assertNotNull($item->disconnected_at, 'keep: disconnected_at is set (FR-026)');

        $items = $this->items();
        $this->assertCount(1, $items, 'the kept link is still listed');
        $this->assertSame('disconnected', $items[0]['status']);
        $this->assertCount(2, $items[0]['accounts'], 'its accounts stay listed');
        foreach ($items[0]['accounts'] as $account) {
            $this->assertTrue($account['disconnected'], "account {$account['name']} is marked disconnected (FR-026)");
        }

        $rows = $this->transactions();
        $this->assertCount(3, $rows, 'kept transactions are still returned');
        foreach ($rows as $row) {
            $this->assertTrue($row['account_disconnected'], "transaction {$row['name']} is marked disconnected (FR-026)");
        }
    }

    private function assertEverythingSoftDeleted(): void
    {
        $this->assertTrue($this->item()->trashed(), 'delete: the link is soft-deleted');
        $this->assertCount(2, $this->accountIds(), 'premise: two accounts were stored');
        $this->assertSame(0, PlaidAccount::where('plaid_item_id', $this->itemId)->count(), 'delete: every account is soft-deleted');
        $this->assertCount(3, $this->transactionIds(), 'premise: three transactions were stored');
        $this->assertSame(0, PlaidTransaction::whereIn('plaid_account_id', $this->accountIds())->count(), 'delete: every transaction is soft-deleted');

        $this->assertSame([], $this->items(), 'GET /items no longer lists it');
        $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertNotFound();
        $page = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertSame([], $page->json('data'), 'GET /transactions returns none of its rows');
        $this->assertSame(0, $page->json('meta.total'));
    }

    // ------------------------------------------------------------------ tests

    #[Test]
    public function keep_data_is_required_and_must_be_true_or_false(): void
    {
        $before = $this->plaid->requestCount();

        foreach ([null, 'maybe', ''] as $value) {
            $this->remove($value)->assertStatus(422)->assertJsonValidationErrors('keep_data');
        }

        $state = $this->state();
        $this->assertSame('active', $state->status, 'a refused removal changes nothing');
        $this->assertNull($state->removal_requested_at);
        $this->assertNull($state->removal_keep_data);
        $this->assertSame(1, $this->secretCount());
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is queued');
        $this->assertSame($before, $this->plaid->requestCount(), 'Plaid is not called');
    }

    #[Test]
    public function removing_and_keeping_the_data_revokes_drops_the_token_and_marks_everything_disconnected(): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->bridge->reset();
        $before = count($this->plaid->paths());

        $response = $this->remove('true');

        $response->assertStatus(202);
        $this->assertSame('removing', $response->json('data.status'), '202 with status removing (contracts/api.md)');
        $this->assertSame($before, count($this->plaid->paths()), 'the revoke is queued, not done inside the request');
        $state = $this->state();
        $this->assertSame('removing', $state->status);
        $this->assertSame(Carbon::now()->toDateTimeString(), $state->removal_requested_at?->toDateTimeString());
        $this->assertTrue($state->removal_keep_data);
        $this->assertSame([$this->itemId], $this->queuedRemovals(), 'one RemovePlaidItemJob is queued');
        $payload = (string) json_encode($this->queuedJobPayloads());
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, $payload, 'the queued job carries no token');
        $this->assertStringNotContainsString('access_token', $payload);
        $this->assertLastBroadcastShows('removing');
        $this->assertSame('removing', $this->items()[0]['status'], 'GET /items shows removing while the job is queued');

        $this->runQueuedRemoval();

        $this->assertSame(['/item/remove'], array_slice($this->plaid->paths(), $before), 'the job revokes the link at Plaid, once');
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $this->plaid->bodiesFor('/item/remove')[0]['access_token'] ?? null);
        $this->assertSame(0, $this->secretCount(), 'the access token is force-deleted (FR-025)');
        $this->assertFalse($this->state()->revoke_unconfirmed, 'Plaid confirmed the revoke');
        $this->assertSame(Carbon::now()->toDateTimeString(), $this->item()->disconnected_at?->toDateTimeString());
        $this->assertKeptAndMarkedDisconnected();
        $this->assertFalse($this->items()[0]['revoke_unconfirmed']);
        $this->assertLastBroadcastShows('disconnected');

        $published = array_filter(
            array_column($this->bridge->payloadsFor('plaid_items'), 'tableData'),
            fn (array $data) => ($data['id'] ?? null) === $this->itemId && ($data['disconnected_at'] ?? null) !== null
        );
        $this->assertNotEmpty($published, 'disconnected_at is published to the bridge (FR-032)');
        $this->assertSame([], $this->deletedIdsPublished('plaid_accounts'), 'keep: no account deletion is bridged');
        $this->assertSame([], $this->deletedIdsPublished('plaid_transactions'), 'keep: no transaction deletion is bridged');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, $this->bridge->allPayloadText());

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(409);
        $this->assertNothingMoreHappens($this->plaid);
    }

    #[Test]
    public function removing_and_deleting_the_data_soft_deletes_the_link_accounts_and_transactions_and_bridges_the_deletes(): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->bridge->reset();
        $accountIds = $this->accountIds();
        $transactionIds = $this->transactionIds();

        $response = $this->remove('false');
        $response->assertStatus(202);
        $this->assertSame('removing', $response->json('data.status'));
        $this->assertFalse($this->state()->removal_keep_data);
        $this->runQueuedRemoval();

        $this->assertSame(1, count($this->plaid->bodiesFor('/item/remove')), 'the link is revoked at Plaid');
        $this->assertSame(0, $this->secretCount(), 'the access token is force-deleted (FR-025)');
        $this->assertFalse($this->state()->revoke_unconfirmed);
        $this->assertEverythingSoftDeleted();

        $this->assertSame([$this->itemId], $this->deletedIdsPublished('plaid_items'), 'the link deletion is bridged (FR-032)');
        $this->assertSame($accountIds, $this->deletedIdsPublished('plaid_accounts'), 'every account deletion is bridged');
        $this->assertSame($transactionIds, $this->deletedIdsPublished('plaid_transactions'), 'every transaction deletion is bridged');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, $this->bridge->allPayloadText());

        $this->assertNothingMoreHappens($this->plaid);
    }

    /**
     * Also the T049 case deferred from Phase 4: the sweep re-queues a
     * `removing` link's RemovePlaidItemJob once its next_retry_at is due,
     * and not before.
     */
    #[Test]
    public function an_unreachable_plaid_leaves_the_link_removing_and_the_sweep_retries_the_revoke_when_due(): void
    {
        PlaidStandInServer::bindRefused($this->app); // the real client meets a real refused connection

        $this->remove('true')->assertStatus(202);
        $this->runQueuedRemoval();

        $state = $this->state();
        $this->assertSame('removing', $state->status, 'a transient failure leaves the link removing');
        $this->assertSame(1, $this->secretCount(), 'the token is kept for the retry');
        $this->assertNotNull($state->next_retry_at, 'the retry is scheduled for the sweep');
        $this->assertTrue($state->next_retry_at->greaterThan(Carbon::now()), 'the retry is in the future');
        $this->assertSame(0, DB::table('jobs')->count(), 'the job never queues itself');
        $this->assertSame('removing', $this->items()[0]['status']);
        $this->assertCount(3, $this->transactions(), 'stored transactions stay listed meanwhile');
        $stored = (string) json_encode(DB::table('plaid_item_sync_states')->get());
        foreach (['127.0.0.1', 'cURL', 'curl', self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stored, "the sync state carries no {$forbidden}");
        }

        $retryAt = $state->next_retry_at->copy();

        $this->travelTo($retryAt->copy()->subSecond());
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'not before next_retry_at');

        $this->travelTo($retryAt);
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedRemovals(), 'the sweep re-queues the removal, and queues no download');
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedRemovals(), 'a second sweep before it runs queues no second removal');

        $plaid = $this->scriptPlaidRoutes();
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->runQueuedRemoval();

        $this->assertSame(['/item/remove'], $plaid->paths(), 'the re-queued job retries the revoke');
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $plaid->bodiesFor('/item/remove')[0]['access_token'] ?? null);
        $this->assertSame(0, $this->secretCount());
        $this->assertFalse($this->state()->revoke_unconfirmed, 'Plaid confirmed the revoke on the retry');
        $this->assertKeptAndMarkedDisconnected();
        $this->assertNothingMoreHappens($plaid);
    }

    public static function keepChoices(): array
    {
        return ['keep' => ['true'], 'delete' => ['false']];
    }

    #[DataProvider('keepChoices')]
    #[Test]
    public function a_revoke_still_failing_after_revoke_give_up_hours_drops_the_token_and_finishes_unconfirmed(string $keepData): void
    {
        PlaidStandInServer::bindRefused($this->app);
        $giveUpHours = (int) config('plaid-integration.revoke_give_up_hours');

        $this->remove($keepData)->assertStatus(202);
        $this->runQueuedRemoval();
        $requestedAt = $this->state()->removal_requested_at->copy();
        $this->assertSame('removing', $this->state()->status, 'premise: the first revoke failed');

        // An hour before giving up: still retried, still removing.
        $this->travelTo($requestedAt->copy()->addHours($giveUpHours - 1));
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedRemovals(), 'premise: the retry is due');
        $this->runQueuedRemoval();
        $this->assertSame('removing', $this->state()->status, 'not before revoke_give_up_hours');
        $this->assertSame(1, $this->secretCount(), 'the token is kept until the give-up time');
        $this->assertFalse($this->state()->revoke_unconfirmed);

        // Past the give-up time, Plaid still unreachable.
        $giveUpAt = $requestedAt->copy()->addHours($giveUpHours);
        $retryAt = $this->state()->next_retry_at;
        $this->assertNotNull($retryAt, 'premise: another retry is scheduled');
        $this->travelTo(($retryAt->greaterThan($giveUpAt) ? $retryAt->copy() : $giveUpAt)->addMinute());
        $this->sweep();
        $this->assertSame([$this->itemId], $this->queuedRemovals());
        $this->runQueuedRemoval();

        $this->assertSame(0, $this->secretCount(), 'the access token never outlives the removal by more than revoke_give_up_hours (FR-025)');
        $this->assertTrue($this->state()->revoke_unconfirmed, 'the revoke is recorded as unconfirmed (finding H2)');

        if ($keepData === 'true') {
            $this->assertKeptAndMarkedDisconnected();
            $this->assertTrue($this->items()[0]['revoke_unconfirmed'], 'GET /items tells the user to remove the Item in Plaid');
        } else {
            $this->assertEverythingSoftDeleted();
        }
        $this->assertSame(0, DB::table('jobs')->count());
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'a finished removal is not retried');
    }

    public static function unusableKeys(): array
    {
        return ['no keys' => ['none'], 'mismatched keys' => ['mismatched']];
    }

    #[DataProvider('unusableKeys')]
    #[Test]
    public function without_matching_keys_the_token_is_dropped_at_once_without_calling_plaid(string $keys): void
    {
        if ($keys === 'none') {
            $this->actingAs($this->user, 'api')->deleteJson($this->api('/credentials'))->assertStatus(204);
        } else {
            $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
                'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
            ])->assertOk();
        }
        $plaid = $this->noPlaidExpected();

        $this->remove('true')->assertStatus(202);
        $this->runQueuedRemoval();

        $this->assertSame(0, $plaid->requestCount(), 'no Plaid call at all (R5): /item/remove needs the keys that made the link');
        $this->assertSame(0, $this->secretCount(), 'the access token is force-deleted at once');
        $state = $this->state();
        $this->assertTrue($state->revoke_unconfirmed, 'the revoke is recorded as unconfirmed');
        $this->assertSame('disconnected', $state->status, 'the removal finishes');
        $this->assertNotNull($this->item()->disconnected_at);
        $this->assertTrue($this->items()[0]['revoke_unconfirmed'], 'GET /items tells the user to remove the Item in Plaid');
        $this->assertCount(3, $this->transactions(), 'kept transactions stay listed');
        $this->assertNothingMoreHappens($plaid);
    }

    public static function alreadyRevoked(): array
    {
        return [
            'INVALID_ACCESS_TOKEN' => ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN'],
            'ITEM_NOT_FOUND'       => ['ITEM_ERROR', 'ITEM_NOT_FOUND'],
        ];
    }

    #[DataProvider('alreadyRevoked')]
    #[Test]
    public function plaid_reporting_the_token_invalid_or_the_item_gone_counts_as_revoked(string $type, string $code): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::error($type, $code));

        $this->remove('true')->assertStatus(202);
        $this->runQueuedRemoval();

        $this->assertSame(1, count($this->plaid->bodiesFor('/item/remove')), 'the revoke was tried once');
        $this->assertSame(0, $this->secretCount(), "{$code} counts as revoked: the token is force-deleted");
        $state = $this->state();
        $this->assertFalse($state->revoke_unconfirmed, "{$code} is Plaid confirming the token no longer works");
        $this->assertSame('disconnected', $state->status);
        $this->assertNull($state->next_retry_at, 'nothing is retried');
        $this->assertKeptAndMarkedDisconnected();
        $this->assertNothingMoreHappens($this->plaid);
    }

    #[Test]
    public function another_users_link_is_404_and_untouched(): void
    {
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $before = $this->plaid->requestCount();

        $this->remove('true', $other)->assertNotFound();
        $this->remove('false', $other)->assertNotFound();

        $state = $this->state();
        $this->assertSame('active', $state->status);
        $this->assertNull($state->removal_requested_at);
        $this->assertSame(1, $this->secretCount());
        $this->assertFalse($this->item()->trashed());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame($before, $this->plaid->requestCount());
    }

    /**
     * Phase 6 carry-over (decision recorded in tasks.md, Phase 7 Tests): a
     * download that meets INVALID_ACCESS_TOKEN / ITEM_NOT_FOUND leaves the
     * link `disconnected` AND force-deletes its access token, because
     * data-model.md deletes the secret "once /item/remove succeeds or Plaid
     * reports the token invalid". disconnected_at stays null: it marks a link
     * the user removed with its data kept (data-model.md). The link can still
     * be removed: with no token left there is nothing to revoke, Plaid has
     * already said the token is dead, so no Plaid call is made and the revoke
     * is not "unconfirmed".
     */
    public static function plaidDisconnected(): array
    {
        return [
            'INVALID_ACCESS_TOKEN, then remove keeping data' => ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN', 'true'],
            'ITEM_NOT_FOUND, then remove deleting data'      => ['ITEM_ERROR', 'ITEM_NOT_FOUND', 'false'],
        ];
    }

    #[DataProvider('plaidDisconnected')]
    #[Test]
    public function a_link_plaid_already_disconnected_drops_its_token_and_can_still_be_removed(string $type, string $code, string $keepData): void
    {
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::error($type, $code)]);

        $this->assertSame('disconnected', $this->state()->status, "premise: {$code} disconnects the link (Phase 6)");
        $this->assertSame(0, $this->secretCount(), "{$code} during a download: the dead access token is force-deleted (data-model.md PlaidItemSecret)");
        $this->assertNull($this->item()->disconnected_at, 'disconnected_at marks a removal by the user, not a Plaid disconnect');
        $this->assertCount(3, $this->transactions(), 'stored transactions stay listed (FR-018)');

        $plaid = $this->noPlaidExpected();
        $this->travel(1)->minutes();
        $response = $this->remove($keepData);
        $response->assertStatus(202);
        $this->assertSame('removing', $response->json('data.status'), 'a disconnected link can be removed (any → removing)');
        $this->runQueuedRemoval();

        $this->assertSame(0, $plaid->requestCount(), 'no token left: nothing to revoke at Plaid');
        $this->assertFalse($this->state()->revoke_unconfirmed, 'Plaid already reported the token invalid, which counts as revoked');
        if ($keepData === 'true') {
            $this->assertKeptAndMarkedDisconnected();
        } else {
            $this->assertEverythingSoftDeleted();
        }
        $this->assertNothingMoreHappens($plaid);
    }

    /**
     * T080 decision (open item 2): a link Plaid disconnected will never be
     * updated again (its token is gone), so its accounts and their
     * transactions are marked disconnected like kept data, not only the link
     * card (FR-026, spec Key Entities: an account "may be marked closed or
     * disconnected"). disconnected_at itself still marks only a removal.
     */
    #[Test]
    #[DataProvider('plaidDisconnectCodes')]
    public function a_link_plaid_disconnected_marks_its_accounts_and_transactions_disconnected(string $type, string $code): void
    {
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::error($type, $code)]);
        $this->assertSame('disconnected', $this->state()->status, "premise: {$code} disconnects the link");
        $this->assertNull($this->item()->disconnected_at, 'premise: not a removal');

        [$item] = $this->items();
        $this->assertSame('disconnected', $item['status']);
        $this->assertNotEmpty($item['accounts']);
        foreach ($item['accounts'] as $account) {
            $this->assertTrue($account['disconnected'], $account['name'].': an account of a link that no longer updates is marked disconnected');
        }

        $rows = $this->transactions();
        $this->assertCount(3, $rows, 'stored transactions stay listed (FR-018)');
        foreach ($rows as $row) {
            $this->assertTrue($row['account_disconnected'], $row['id'].': each row of a link that no longer updates is marked disconnected');
        }
    }

    /**
     * T081 regression (reconciliation defect D6): the catalogue sentence for
     * a Plaid disconnect was stored and never shown (the resource showed a
     * message only for failed and needs_attention), so the user saw
     * "disconnected" with no reason and no next step (FR-022). After the user
     * removes the link, no such message remains.
     */
    #[Test]
    #[DataProvider('plaidDisconnectCodes')]
    public function a_link_plaid_disconnected_tells_the_user_why_and_what_to_do(string $type, string $code): void
    {
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::error($type, $code)]);

        [$item] = $this->items();
        $this->assertSame('disconnected', $item['status']);
        $this->assertIsString($item['message'], "{$code}: a plain reason is shown (FR-022)");
        $this->assertMatchesRegularExpression('/remove/i', $item['message'], 'it says what to do');
        $this->assertStringNotContainsString($code, $item['message'], 'no raw code');

        $this->noPlaidExpected();
        $this->travel(1)->minutes();
        $this->remove('true')->assertStatus(202);
        $this->runQueuedRemoval();
        [$kept] = $this->items();
        $this->assertNull($kept['message'], 'a link the user removed shows no error message');
    }

    public static function plaidDisconnectCodes(): array
    {
        return [
            'INVALID_ACCESS_TOKEN' => ['INVALID_INPUT', 'INVALID_ACCESS_TOKEN'],
            'ITEM_NOT_FOUND'       => ['INVALID_INPUT', 'ITEM_NOT_FOUND'],
        ];
    }

    /** Spec: kept data is retained until the user deletes it. */
    #[Test]
    public function kept_data_can_be_deleted_later_by_removing_again(): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->remove('true')->assertStatus(202);
        $this->runQueuedRemoval();
        $this->assertKeptAndMarkedDisconnected();

        $plaid = $this->noPlaidExpected();
        $this->bridge->reset();
        $this->travel(1)->minutes();
        $response = $this->remove('false');
        $response->assertStatus(202);
        $this->assertSame('removing', $response->json('data.status'));
        $this->runQueuedRemoval();

        $this->assertSame(0, $plaid->requestCount(), 'already revoked: no second Plaid call');
        $this->assertFalse($this->state()->revoke_unconfirmed);
        $this->assertEverythingSoftDeleted();
        $this->assertSame($this->transactionIds(), $this->deletedIdsPublished('plaid_transactions'), 'the later deletes are bridged too');
    }
}
