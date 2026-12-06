<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\Jobs\ReindexOperationsJob;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\DeclaresOperationIndexTable;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\Feature\Concerns\StoresLogoBytes;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * The offered reads and the refresh, driven over HTTP as the assistant would
 * call them (an authenticated user and the package's real routes), where the
 * existing HTTP tests leave a gap: an owner with no keys or links, a refused
 * refresh, and one filtered transactions call built from the indexed
 * parameters and checked by the real call validator.
 */
class AssistantReadScopeTest extends TestCase
{
    use DeclaresOperationIndexTable;
    use GeneratesApiDescription;
    use LinksInstitutions, SeedsLogoRows, StoresLogoBytes;
    use \Tests\Feature\Concerns\FetchesFromBank, \Tests\Feature\Concerns\ReadsRealtimeBalance;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->declareOperationIndexTable();
    }

    private function noSecretIn(string $text): void
    {
        foreach ([self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'cursor-item-fixture'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
    }

    #[Test]
    public function an_owner_with_no_keys_and_no_links_gets_empty_lists_and_404_for_a_link(): void
    {
        $owner = $this->makeUser();

        $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
        $this->actingAs($owner, 'api')->getJson($this->api('/items/00000000-0000-4000-8000-000000000000'))->assertStatus(404);
        $this->actingAs($owner, 'api')->postJson($this->api('/items/00000000-0000-4000-8000-000000000000/refresh'))->assertStatus(404);
    }

    #[Test]
    public function refresh_on_a_link_that_needs_attention_is_refused_plainly_with_no_secret(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($owner, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], [PlaidResponses::account('acc-1')]);
        PlaidItemSyncState::where('plaid_item_id', $itemId)->firstOrFail()
            ->forceFill(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED'])->save();

        $response = $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/refresh'))->assertStatus(409);

        $this->assertSame('not_syncable', $response->json('error'));
        $this->assertSame('needs_attention', $response->json('status'));
        $this->noSecretIn($response->getContent());
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing may be queued for a link that needs attention');
    }

    #[Test]
    public function one_filtered_transactions_call_built_from_the_indexed_parameters_returns_only_the_owners_matches(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();

        $this->linkAndSync($owner, $plaid, [
            PlaidResponses::transaction('own-in-range', 'acc-1', amount: 4.50, date: '2026-11-12', name: 'STARBUCKS #1', merchantName: 'Starbucks'),
            PlaidResponses::transaction('own-too-early', 'acc-1', amount: 4.50, date: '2026-10-12', name: 'STARBUCKS #1', merchantName: 'Starbucks'),
            PlaidResponses::transaction('own-other-merchant', 'acc-1', amount: 9.00, date: '2026-11-13', name: 'Corner Market', merchantName: null),
        ], [PlaidResponses::account('acc-1')]);
        $this->linkAndSync($other, $plaid, [
            PlaidResponses::transaction('foreign-in-range', 'acc-1', amount: 4.50, date: '2026-11-12', name: 'STARBUCKS #2', merchantName: 'Starbucks'),
        ], [PlaidResponses::account('acc-1')], plaidItemId: 'item-fixture-other');

        (new ReindexOperationsJob())->handle();

        $id = 'plaidIntegration.transactions.list';
        $row = DB::table('operation_search_index')->where('operation_id', $id)->first();
        $this->assertNotNull($row, "$id: is not in the search index");
        $indexed = array_keys((json_decode((string) $row->param_schema, true) ?: [])['query'] ?? []);
        foreach (['q', 'from', 'to'] as $name) {
            $this->assertContains($name, $indexed, "$id: the indexed parameters lack '$name'");
        }

        $query = [$indexed[array_search('q', $indexed, true)] => 'starbucks', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $details = ApiManager::getOperationDetails($id);
        $verdict = ApiCallValidator::validate($id, strtoupper($details['method']), $details['path']);
        $this->assertSame('allow', $verdict['status'], "$id: the call validator did not allow the call: ".json_encode($verdict));

        $response = $this->actingAs($owner, 'api')
            ->getJson('/api'.$details['path'].'?'.http_build_query($query))
            ->assertOk();

        $byUuid = PlaidTransaction::withTrashed()->pluck('plaid_transaction_id', 'id')->all();
        $returned = array_map(fn (array $row) => $byUuid[$row['id']] ?? 'unknown:'.$row['id'], $response->json('data'));
        $this->assertSame(['own-in-range'], $returned);
        $this->assertSame(1, $response->json('meta.total'));
    }

    #[Test]
    public function the_transactions_the_assistant_gets_carry_an_opaque_logo_id_or_null_and_no_address(): void
    {
        $owner = $this->makeUser();
        $address = 'https://logos.example.test/assistant-stored.png';
        $image = $this->imageRow(100);
        $this->storedRow($address, $image);
        $withLogo = $this->peerTransaction($owner->id, $address);
        $without = $this->peerTransaction($owner->id, 'https://logos.example.test/assistant-pending.png');
        $this->merchantRow('https://logos.example.test/assistant-pending.png');

        $id = 'plaidIntegration.transactions.list';
        $details = ApiManager::getOperationDetails($id);
        $verdict = ApiCallValidator::validate($id, strtoupper($details['method']), $details['path']);
        $this->assertSame('allow', $verdict['status'], "$id: the call validator did not allow the call: ".json_encode($verdict));

        $response = $this->actingAs($owner, 'api')->getJson('/api'.$details['path'])->assertOk();
        $rows = array_column($response->json('data'), null, 'id');

        $this->assertArrayHasKey('logo_id', $rows[$withLogo], 'the assistant sees the key');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', (string) $rows[$withLogo]['logo_id'], 'a UUID');
        $this->assertArrayHasKey('logo_id', $rows[$without]);
        $this->assertNull($rows[$without]['logo_id'], 'null while the logo is not stored');
        foreach (['logos.example.test', 'logo_url', 'https:\\/\\/logos'] as $address) {
            $this->assertStringNotContainsString($address, $response->getContent(), "no address reaches the assistant: {$address}");
        }
    }

    #[Test]
    public function refresh_queues_the_sync_job_for_that_link_and_makes_no_plaid_call(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($owner, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], [PlaidResponses::account('acc-1')]);

        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the first sync has run');
        $callsBefore = $plaid->paths();

        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/refresh'))
            ->assertStatus(202)->assertExactJson(['queued' => true]);

        $commands = $this->queuedCommands();
        $this->assertCount(1, $commands, 'refresh queues exactly one job');
        $this->assertInstanceOf(\ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob::class, $commands[0]);
        $this->assertSame($itemId, $commands[0]->itemId);
        $this->assertSame($callsBefore, $plaid->paths(), 'refresh itself calls Plaid for nothing, in particular no link token');
    }

    #[Test]
    public function links_list_and_links_show_return_the_owners_health_and_institution_and_none_of_another_owners(): void
    {
        $this->travelTo('2026-12-05 09:00:00');
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();
        $ownerItem = $this->linkAndSync($owner, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], [PlaidResponses::account('acc-1')]);
        $otherItem = $this->linkAndSync($other, $plaid, [PlaidResponses::transaction('tx-2', 'acc-1')], [PlaidResponses::account('acc-1')], plaidItemId: 'item-fixture-other');
        foreach ([[$owner, $ownerItem, 'Owner Bank'], [$other, $otherItem, 'Other Bank']] as [$user, $itemId, $name]) {
            $institutionId = 'ins_'.strtolower(substr($name, 0, 5));
            DB::table('plaid_items')->where('id', $itemId)->update(['institution_id' => $institutionId, 'consent_expires_at' => Carbon::now()->addDays(3), 'health_checked_at' => Carbon::now()->subHour()]);
            DB::table('plaid_institutions')->insert([
                'id' => DeterministicId::institution($user->id, $institutionId), 'user_id' => $user->id, 'institution_id' => $institutionId,
                'name' => $name, 'website' => 'https://'.strtolower(substr($name, 0, 5)).'.example', 'oauth' => false, 'health' => 'degraded',
                'health_checked_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
        }

        $list = $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $show = $this->actingAs($owner, 'api')->getJson($this->api('/items/'.$ownerItem))->assertOk()->json('data');

        $this->assertCount(1, $list, 'none of another owner\'s links');
        foreach ([$list[0], $show] as $item) {
            $this->assertSame($ownerItem, $item['id']);
            $this->assertSame('expiring_soon', $item['connection_health']['consent_state']);
            $this->assertSame('Owner Bank', $item['institution']['name']);
            $this->assertSame('degraded', $item['institution']['health']);
        }
        $this->assertStringNotContainsString('Other Bank', json_encode([$list, $show]));
        $this->assertStringNotContainsString('other.example', json_encode([$list, $show]));
        $this->actingAs($owner, 'api')->getJson($this->api('/items/'.$otherItem))->assertStatus(404);
        $this->noSecretIn(json_encode([$list, $show]));
    }

    #[Test]
    public function links_list_and_links_show_carry_the_fetch_and_the_reading_for_the_owner_only_and_no_plaid_text(): void
    {
        $this->setUpBalanceLink();
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $otherItem = $this->linkAndSync($other, $this->plaid, [PlaidResponses::transaction('tx-other', 'acc-1')], [PlaidResponses::account('acc-1')], plaidItemId: 'item-fixture-other');
        $this->travel(1)->minutes();

        // A fetch Plaid refuses with its own words, then a reading that succeeds.
        $words = 'Plaid internal detail 7731 about the institution';
        $this->plaid->route('/transactions/refresh', PlaidResponses::error('INVALID_REQUEST', 'INVALID_FIELD', $words, 400, $words));
        $this->postFetch()->assertStatus(200);
        $this->readBalance('acc-2', 400.5, 599.5);

        $list = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
        $show = $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk();

        foreach ([$list->json('data.0'), $show->json('data')] as $item) {
            $this->assertSame($this->itemId, $item['id']);
            $this->assertSame('ended', $item['bank_fetch']['state']);
            $this->assertSame('failed', $item['bank_fetch']['outcome']);
            $card = collect($item['accounts'])->firstWhere('id', $this->accountId('acc-2'));
            $this->assertSame('realtime', $card['balance_source']);
            $this->assertNotNull($card['balance_realtime_at']);
            $this->assertSame('ok', $card['realtime_balance']['outcome']);
            $this->assertSame('400.5000', $card['current_balance']);
        }
        foreach ([$list->getContent(), $show->getContent()] as $text) {
            $this->assertStringNotContainsString('7731', $text, 'no word of Plaid\'s reaches the assistant');
            $this->assertStringNotContainsString('req-error', $text);
            $this->assertStringNotContainsString('INVALID_FIELD', $text);
            $this->noSecretIn($text);
        }

        $others = $this->actingAs($other, 'api')->getJson($this->api('/items'))->assertOk();
        $this->assertCount(1, $others->json('data'));
        $this->assertSame($otherItem, $others->json('data.0.id'));
        $this->assertSame('idle', $others->json('data.0.bank_fetch.state'), 'the other owner sees no fetch');
        $this->assertNull($others->json('data.0.accounts.0.balance_realtime_at'));
        $this->assertSame('idle', $others->json('data.0.accounts.0.realtime_balance.state'));
        $this->assertStringNotContainsString($this->accountId('acc-2'), $others->getContent());
        $this->assertStringNotContainsString('400.5', $others->getContent());
        $this->actingAs($other, 'api')->getJson($this->api('/items/'.$this->itemId))->assertStatus(404);
    }
}
