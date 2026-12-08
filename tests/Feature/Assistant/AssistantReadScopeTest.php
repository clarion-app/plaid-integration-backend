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
    use \Tests\Feature\Concerns\ChecksRecurring;
    use \Tests\Feature\Concerns\ChecksLiabilities, \Tests\Feature\Concerns\ChecksInvestments {
        \Tests\Feature\Concerns\ChecksLiabilities::linkSnapshot insteadof \Tests\Feature\Concerns\ChecksInvestments;
        \Tests\Feature\Concerns\ChecksLiabilities::linkKeyOfToken insteadof \Tests\Feature\Concerns\ChecksInvestments;
    }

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

    /**
     * Two links of the owner and one of another user, each with streams Plaid
     * answered through the real `plaid:check-recurring` (spec 143 T080).
     *
     * @return array{owner: \ClarionApp\Backend\Models\User, other: \ClarionApp\Backend\Models\User, items: array<string, string>, plaid: \Tests\Support\ScriptedPlaidTransport}
     */
    private function ownerWithStreams(): array
    {
        $this->travelTo('2026-12-05 09:00:00');
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();
        $items = [
            'own'  => $this->linkForRecurring($owner, $plaid, 'own'),
            'own2' => $this->linkForRecurring($owner, $plaid, 'own2'),
            'oth'  => $this->linkForRecurring($other, $plaid, 'oth'),
        ];

        $answers = [
            $this->accessTokenFor('own') => [
                [PlaidResponses::stream(['stream_id' => 'AR-SALARY', 'account_id' => 'acc-own', 'description' => 'OWN PAYROLL'])],
                [
                    PlaidResponses::stream([
                        'stream_id' => 'AR-BILL', 'account_id' => 'acc-own', 'description' => 'OWN EURO BILL', 'merchant_name' => 'Euro Bill',
                        'average_amount' => ['amount' => 12.34, 'iso_currency_code' => 'EUR'],
                        'last_amount' => ['amount' => 13.5, 'iso_currency_code' => 'EUR'],
                    ]),
                    PlaidResponses::stream(['stream_id' => 'AR-OLD', 'account_id' => 'acc-own', 'description' => 'OWN OLD GYM', 'is_active' => false]),
                ],
            ],
            $this->accessTokenFor('own2') => [[], [PlaidResponses::stream(['stream_id' => 'AR-SECOND', 'account_id' => 'acc-own2', 'description' => 'OWN SECOND LINK BILL'])]],
            $this->accessTokenFor('oth') => [[], [PlaidResponses::stream(['stream_id' => 'AR-FOREIGN', 'account_id' => 'acc-oth', 'description' => 'FOREIGN RENT', 'merchant_name' => 'Foreign Landlord'])]],
        ];
        $this->answerStreamsWith($plaid, function (array $body) use ($answers) {
            [$inflow, $outflow] = $answers[(string) ($body['access_token'] ?? '')];

            return PlaidResponses::recurringGet($inflow, $outflow);
        });

        $this->runRecurringCheck();
        $this->assertCount(3, $this->streamRequests($plaid), 'premise: each link was asked once');
        $this->assertSame(5, DB::table('plaid_recurring_streams')->count(), 'premise: the streams are stored');

        return compact('owner', 'other', 'items', 'plaid');
    }

    /** The indexed query parameter names and the call the assistant would build for one offered operation. */
    private function offeredCall(string $id): array
    {
        $row = DB::table('operation_search_index')->where('operation_id', $id)->first();
        $this->assertNotNull($row, "$id: is not in the search index");
        $details = ApiManager::getOperationDetails($id);
        $verdict = ApiCallValidator::validate($id, strtoupper($details['method']), $details['path']);
        $this->assertSame('allow', $verdict['status'], "$id: the call validator did not allow the call: ".json_encode($verdict));

        return [
            'method' => strtoupper($details['method']),
            'path'   => '/api'.$details['path'],
            'params' => array_keys((json_decode((string) $row->param_schema, true) ?: [])['query'] ?? []),
        ];
    }

    #[Test]
    public function the_assistants_recurring_list_call_built_from_the_index_returns_the_owners_streams_with_values_and_currencies_and_nothing_else(): void
    {
        ['owner' => $owner, 'items' => $items, 'plaid' => $plaid] = $this->ownerWithStreams();
        (new ReindexOperationsJob())->handle();

        $call = $this->offeredCall('plaidIntegration.recurring.list');
        $this->assertSame('GET', $call['method']);
        foreach (['item_id', 'account_id', 'include_ended'] as $name) {
            $this->assertContains($name, $call['params'], "the indexed parameters name '$name'");
        }

        $response = $this->actingAs($owner, 'api')->getJson($call['path'])->assertOk();

        $byId = array_column($response->json('data'), null, 'id');
        $expected = array_map(fn (string $plaidId) => $this->streamUuid($owner, $plaidId), ['AR-SALARY', 'AR-BILL', 'AR-OLD', 'AR-SECOND']);
        $this->assertEqualsCanonicalizing($expected, array_keys($byId), 'exactly the owner\'s four streams');
        $bill = $byId[$this->streamUuid($owner, 'AR-BILL')];
        $this->assertSame(['12.3400', 'EUR', '13.5000', 'EUR'], [$bill['average_amount'], $bill['average_currency'], $bill['last_amount'], $bill['last_currency']]);
        $this->assertSame('Euro Bill', $bill['merchant_name']);
        $this->assertSame('USD', $byId[$this->streamUuid($owner, 'AR-SALARY')]['average_currency']);
        $this->assertNotNull($byId[$this->streamUuid($owner, 'AR-OLD')]['ended_at'], 'the ended stream is marked ended');
        $this->assertEqualsCanonicalizing([$items['own'], $items['own2']], array_column($response->json('links'), 'item_id'), 'the owner\'s links only');

        $text = $response->getContent();
        $forbidden = ['FOREIGN RENT', 'Foreign Landlord', 'AR-FOREIGN', $this->streamUuid($owner, 'AR-FOREIGN'), $items['oth'], 'transaction_ids', 'plaid_stream_id', 'AR-SALARY', 'access_token', 'cursor', 'client_id'];
        foreach ($forbidden as $word) {
            $this->assertStringNotContainsString($word, $text, "the assistant never sees: {$word}");
        }
        $this->noSecretIn($text);
        $this->assertSame(3, count($this->streamRequests($plaid)), 'reading asked Plaid for nothing');
    }

    #[Test]
    public function a_recurring_list_call_narrowed_by_the_indexed_item_id_and_include_ended_parameters_returns_only_the_matches(): void
    {
        ['owner' => $owner, 'other' => $other, 'items' => $items] = $this->ownerWithStreams();
        (new ReindexOperationsJob())->handle();
        $call = $this->offeredCall('plaidIntegration.recurring.list');
        foreach (['item_id', 'include_ended'] as $name) {
            $this->assertContains($name, $call['params']);
        }
        $ids = fn (\Illuminate\Testing\TestResponse $r) => array_column($r->json('data'), 'id');

        $live = $this->actingAs($owner, 'api')->getJson($call['path'].'?'.http_build_query(['include_ended' => 'false']))->assertOk();
        $this->assertCount(3, $live->json('data'), 'the ended stream is hidden');
        $this->assertNotContains($this->streamUuid($owner, 'AR-OLD'), $ids($live));

        $one = $this->actingAs($owner, 'api')->getJson($call['path'].'?'.http_build_query(['item_id' => $items['own2']]))->assertOk();
        $this->assertSame([$this->streamUuid($owner, 'AR-SECOND')], $ids($one));
        $this->assertSame([$items['own2']], array_column($one->json('links'), 'item_id'));

        $both = $this->actingAs($owner, 'api')->getJson($call['path'].'?'.http_build_query(['item_id' => $items['own'], 'include_ended' => 'false']))->assertOk();
        $this->assertEqualsCanonicalizing([$this->streamUuid($owner, 'AR-SALARY'), $this->streamUuid($owner, 'AR-BILL')], $ids($both));

        // Another user's link id narrows to nothing.
        $foreign = $this->actingAs($owner, 'api')->getJson($call['path'].'?'.http_build_query(['item_id' => $items['oth']]))->assertOk();
        $this->assertSame([[], []], [$foreign->json('data'), $foreign->json('links')]);

        // And the other user, through the same call, sees their own and none of the owner's.
        $theirs = $this->actingAs($other, 'api')->getJson($call['path'])->assertOk();
        $this->assertSame([$this->streamUuid($other, 'AR-FOREIGN')], $ids($theirs));
        $this->assertStringNotContainsString('OWN PAYROLL', $theirs->getContent());
        $this->assertStringNotContainsString('OWN EURO BILL', $theirs->getContent());
    }

    #[Test]
    public function the_assistant_cannot_reach_the_recurring_detail_and_nothing_it_is_offered_writes_streams_or_asks_plaid(): void
    {
        ['owner' => $owner, 'items' => $items, 'plaid' => $plaid] = $this->ownerWithStreams();
        (new ReindexOperationsJob())->handle();
        $streamId = $this->streamUuid($owner, 'AR-SALARY');

        $this->assertNull(DB::table('operation_search_index')->where('operation_id', 'plaidIntegration.recurring.show')->first(), 'the detail is not searchable');
        $verdict = ApiCallValidator::validate('plaidIntegration.recurring.show', 'GET', '/clarion-app/plaid-integration/recurring/'.$streamId);
        $this->assertSame('reject', $verdict['status'], 'the validator refuses the detail by id: '.json_encode($verdict));
        $byPath = ApiCallValidator::validate('plaidIntegration.recurring.list', 'GET', '/clarion-app/plaid-integration/recurring/'.$streamId);
        $this->assertSame('reject', $byPath['status'], 'and by path, whatever id it is presented under');

        $offered = DB::table('operation_search_index')->where('operation_id', 'like', 'plaidIntegration.%')->orderBy('operation_id')->get();
        $this->assertSame(
            ['plaidIntegration.links.list', 'plaidIntegration.links.refresh', 'plaidIntegration.links.show', 'plaidIntegration.recurring.list', 'plaidIntegration.transactions.list'],
            $offered->pluck('operation_id')->all(),
            'exactly the five offered operations'
        );

        $streamsBefore = DB::table('plaid_recurring_streams')->get()->all();
        $checksBefore = DB::table('plaid_recurring_checks')->get()->all();
        $pathsBefore = $plaid->paths();
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $path = str_replace('{id}', $items['own'], '/api'.$details['path']);
            $this->actingAs($owner, 'api')->json(strtoupper($details['method']), $path);
        }

        $this->assertEquals($streamsBefore, DB::table('plaid_recurring_streams')->get()->all(), 'no offered operation wrote a stream');
        $this->assertEquals($checksBefore, DB::table('plaid_recurring_checks')->get()->all(), 'or a check row');
        $this->assertSame($pathsBefore, $plaid->paths(), 'and none of them asked Plaid for anything');
    }

    // ---- liability detail (spec 144 G25, FR-026, SC-008) --------------------

    /**
     * An owner with a card and a student loan, another user with a card, both
     * consented and asked through the real `plaid:check-liabilities`, and the
     * five offered operations indexed.
     *
     * @return array{owner: \ClarionApp\Backend\Models\User, other: \ClarionApp\Backend\Models\User, ownerItem: string, otherItem: string, plaid: \Tests\Support\ScriptedPlaidTransport}
     */
    private function ownerWithLiabilities(): array
    {
        $this->travelTo('2026-12-06 09:00:00');
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();
        $ownerItem = $this->linkAccountsLink($owner, $plaid, 'own', [['card', 'credit', 'credit card'], ['student', 'loan', 'student']]);
        $otherItem = $this->linkCardLink($other, $plaid, 'oth');
        $this->recordConsent([$ownerItem, $otherItem]);
        $this->answerLiabilitiesWith($plaid, function (array $body) {
            return $this->linkKeyOfToken((string) ($body['access_token'] ?? '')) === 'own'
                ? PlaidResponses::liabilitiesGet(
                    credit: [PlaidResponses::creditLiability('acc-own-card', ['last_statement_balance' => 712.33])],
                    student: [PlaidResponses::studentLiability('acc-own-student', ['loan_name' => 'Owner Direct Loan'])],
                )
                : PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-oth-card', ['last_statement_balance' => 4242.42])]);
        });
        $this->runLiabilityCheck();
        $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'premise: the detail of both users was stored');
        (new ReindexOperationsJob())->handle();

        return compact('owner', 'other', 'ownerItem', 'otherItem', 'plaid');
    }

    #[Test]
    public function links_list_and_links_show_called_as_the_assistant_would_return_the_owners_liability_detail_the_record_and_the_status_and_none_of_another_users(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'otherItem' => $otherItem] = $this->ownerWithLiabilities();
        $list = $this->offeredCall('plaidIntegration.links.list');
        $show = $this->offeredCall('plaidIntegration.links.show');

        $listed = $this->actingAs($owner, 'api')->json($list['method'], $list['path'])->assertOk();
        $shown = $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $ownerItem, $show['path']))->assertOk();

        $this->assertSame([$ownerItem], array_column($listed->json('data'), 'id'), 'only the owner\'s link');
        foreach ([$listed->json('data.0'), $shown->json('data')] as $item) {
            $this->assertSame($ownerItem, $item['id']);
            $this->assertSame(['liabilities', 'transactions'], $item['consented_products'], 'the record');
            $this->assertSame('current', $item['liabilities']['state'], 'the status');
            $this->assertNotNull($item['liabilities']['received_at']);
            $byId = array_column($item['accounts'], null, 'id');
            $card = $byId[DeterministicId::account((string) $owner->id, 'acc-own-card')];
            $this->assertSame('712.3300', $card['liability']['last_statement_balance'], 'the value');
            $this->assertSame('USD', $card['currency_code'], 'in its currency');
            $this->assertSame('Owner Direct Loan', $byId[DeterministicId::account((string) $owner->id, 'acc-own-student')]['liability']['loan_name']);
        }
        $text = $listed->getContent().$shown->getContent();
        foreach (['4242.42', 'acc-oth-card', $otherItem, '9921', 'req-', self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, 'SENTINEL-STUDENT-ACCOUNT-NUMBER'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "the assistant is never given {$forbidden}");
        }
        $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $otherItem, $show['path']))->assertStatus(404);
    }

    #[Test]
    public function a_failed_liability_check_reaches_the_assistant_as_the_fixed_sentence_and_none_of_plaids_words(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'plaid' => $plaid] = $this->ownerWithLiabilities();
        $words = 'Plaid internal detail 9921 about the institution';
        $plaid->routeAlways(self::LIABILITIES_PATH, fn () => PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', $words, 500, $words));
        $this->travel(25)->hours();
        $this->runLiabilityCheck();
        $show = $this->offeredCall('plaidIntegration.links.show');

        $shown = $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $ownerItem, $show['path']))->assertOk();

        $this->assertSame('failed', $shown->json('data.liabilities.state'), 'premise: the check failed');
        $this->assertNotNull($shown->json('data.liabilities.message'));
        foreach (['9921', 'INTERNAL_SERVER_ERROR', 'req-error', self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $shown->getContent());
        }
    }

    #[Test]
    public function the_offered_list_is_exactly_five_and_no_offered_operation_reaches_the_liability_request_or_the_consent_step(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'plaid' => $plaid] = $this->ownerWithLiabilities();
        $this->predateLiabilities($ownerItem);

        $offered = DB::table('operation_search_index')->where('operation_id', 'like', 'plaidIntegration.%')->orderBy('operation_id')->get();
        $this->assertSame(
            ['plaidIntegration.links.list', 'plaidIntegration.links.refresh', 'plaidIntegration.links.show', 'plaidIntegration.recurring.list', 'plaidIntegration.transactions.list'],
            $offered->pluck('operation_id')->all(),
            'exactly the five offered operations'
        );
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $this->assertStringNotContainsString('link-token', (string) $details['path'], "{$row->operation_id}: is not the consent start");
            $this->assertStringNotContainsString('repaired', (string) $details['path'], "{$row->operation_id}: is not the consent completion");
            $this->assertStringNotContainsString('liabilit', strtolower((string) $details['path']), "{$row->operation_id}: names no liability route");
        }

        $before = $plaid->requestCount();
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $path = str_replace('{id}', $ownerItem, '/api'.$details['path']);
            // Even a body naming the consent step changes nothing: no offered route reads it.
            $this->actingAs($owner, 'api')->json(strtoupper($details['method']), $path, ['mode' => 'consent', 'product' => 'liabilities']);
        }

        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no consent step was started');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $ownerItem)->value('consented_products'), 'and no record changed');
        $this->assertSame([], array_values(array_filter(array_slice($plaid->paths(), $before), fn (string $p) => str_contains($p, 'liabilit') || str_contains($p, 'link/token') || str_contains($p, '/item/get'))), 'nothing asked Plaid for liabilities, a token or consent');
        $this->assertSame(0, DB::table('plaid_liability_checks')->where('plaid_item_id', $ownerItem)->where('state', '<>', 'idle')->count());
    }

    // ---- investments (spec 145 G27, G31, FR-029, SC-010) ------------------------

    /**
     * An owner and another user, each with a brokerage link that consented to
     * investments and was read by the real `plaid:check-investments` (holdings
     * and one investment transaction each), the owner also with one bank
     * transaction, and the offered operations indexed.
     *
     * @return array{owner: \ClarionApp\Backend\Models\User, other: \ClarionApp\Backend\Models\User, ownerItem: string, otherItem: string, plaid: \Tests\Support\ScriptedPlaidTransport}
     */
    private function ownerWithInvestments(): array
    {
        $this->travelTo('2026-12-06 09:00:00');
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();
        $ownerItem = $this->linkInvestmentsLink($owner, $plaid, 'own');
        $otherItem = $this->linkInvestmentsLink($other, $plaid, 'oth');
        $this->recordInvestmentConsent([$ownerItem, $otherItem]);
        $plaid->routeAlways(self::HOLDINGS_PATH, function ($request) {
            $this->investmentRequestLog[] = ['path' => self::HOLDINGS_PATH, 'at' => Carbon::now()->getTimestamp()];
            $key = $this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $account = 'acc-'.$key.'-brokerage';
            $quantity = $key === 'own' ? 1111.0 : 2222.0;

            return PlaidResponses::investmentHoldings(
                [PlaidResponses::account($account, name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentHolding($account, 'sec-'.$key, ['quantity' => $quantity, 'institution_price' => 1.0, 'institution_value' => $quantity, 'cost_basis' => $quantity])],
                [PlaidResponses::investmentSecurity('sec-'.$key, ['name' => ucfirst($key).' Holding Fund', 'ticker_symbol' => strtoupper($key)])],
            );
        });
        $this->answerInvestmentTransactions($plaid, function (array $body) {
            $key = $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));
            $account = 'acc-'.$key.'-brokerage';

            return PlaidResponses::investmentTransactions(
                [PlaidResponses::investmentTransaction('itx-'.$key, $account, 'sec-'.$key, '2026-12-04', ['name' => 'BUY '.ucfirst($key).' Trade Fund', 'amount' => 333.33])],
                1,
                [PlaidResponses::account($account, name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentSecurity('sec-'.$key, ['name' => ucfirst($key).' Holding Fund', 'ticker_symbol' => strtoupper($key)])],
            );
        });
        $this->runInvestmentCheck();
        $this->assertSame(2, DB::table('plaid_investment_transactions')->count(), 'premise: both users\' investment transactions were stored');
        $this->assertSame(2, DB::table('plaid_investment_accounts')->count(), 'premise: and their holdings');
        (new ReindexOperationsJob())->handle();

        return compact('owner', 'other', 'ownerItem', 'otherItem', 'plaid');
    }

    #[Test]
    public function links_list_and_links_show_called_as_the_assistant_would_carry_the_investments_status_and_no_holding_security_or_investment_transaction_of_anyone(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'otherItem' => $otherItem] = $this->ownerWithInvestments();
        $list = $this->offeredCall('plaidIntegration.links.list');
        $show = $this->offeredCall('plaidIntegration.links.show');

        $listed = $this->actingAs($owner, 'api')->json($list['method'], $list['path'])->assertOk();
        $shown = $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $ownerItem, $show['path']))->assertOk();

        $this->assertSame([$ownerItem], array_column($listed->json('data'), 'id'), 'only the owner\'s link');
        foreach ([$listed->json('data.0'), $shown->json('data')] as $item) {
            $this->assertArrayHasKey('investments', $item, 'the status block is carried');
            $this->assertSame('current', $item['investments']['state']);
            $this->assertNotNull($item['investments']['holdings_received_at']);
            $this->assertSame(['investments', 'transactions'], $item['consented_products'], 'with the record');
        }
        $keys = array_merge($this->everyKeyIn($listed->json()), $this->everyKeyIn($shown->json()));
        $this->assertNotEmpty($keys, 'premise: the answers have keys');
        foreach (['holdings', 'holding', 'securities', 'security', 'ticker_symbol', 'quantity', 'price', 'cost_basis', 'investment_transactions', 'plaid_security_id', 'tax_lots'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys, "no {$forbidden} key in what the assistant is given");
        }
        $text = $listed->getContent().$shown->getContent();
        foreach (['Own Holding Fund', 'Oth Holding Fund', 'Own Trade Fund', '1111', '2222', '333.33', $otherItem, 'acc-oth', self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'req-'] as $word) {
            $this->assertStringNotContainsString($word, $text, "the assistant is never given {$word}");
        }
        $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $otherItem, $show['path']))->assertStatus(404);
    }

    #[Test]
    public function the_transactions_the_assistant_lists_never_include_an_investment_transaction_and_the_total_counts_bank_transactions_only(): void
    {
        ['owner' => $owner] = $this->ownerWithInvestments();
        $bank = DB::table('plaid_transactions')->where('user_id', (string) $owner->id)->count();
        $this->assertSame(1, $bank, 'premise: the owner has one bank transaction');
        $call = $this->offeredCall('plaidIntegration.transactions.list');

        $response = $this->actingAs($owner, 'api')->json($call['method'], $call['path'])->assertOk();

        $this->assertSame(1, $response->json('meta.total'), 'only the bank transaction is counted');
        $this->assertCount(1, $response->json('data'));
        $investmentIds = DB::table('plaid_investment_transactions')->where('user_id', (string) $owner->id)->pluck('id')->all();
        $this->assertCount(1, $investmentIds, 'premise: the owner has one investment transaction');
        $this->assertSame([], array_values(array_intersect($investmentIds, array_column($response->json('data'), 'id'))), 'it is not listed');
        foreach (['BUY Own Trade Fund', 'Own Holding Fund', '333.33'] as $word) {
            $this->assertStringNotContainsString($word, $response->getContent(), "nothing of the investment transaction: {$word}");
        }

        // A search naming it finds nothing either.
        $query = $this->actingAs($owner, 'api')->json($call['method'], $call['path'].'?'.http_build_query([$call['params'][array_search('q', $call['params'], true)] => 'Trade Fund']))->assertOk();
        $this->assertSame([], $query->json('data'), 'a search by its name finds nothing');
    }

    #[Test]
    public function no_offered_operation_starts_the_investments_consent_step_or_asks_plaid_for_investment_data(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'plaid' => $plaid] = $this->ownerWithInvestments();
        $this->predateInvestments($ownerItem);
        $checkBefore = DB::table('plaid_investment_checks')->count();

        $offered = DB::table('operation_search_index')->where('operation_id', 'like', 'plaidIntegration.%')->orderBy('operation_id')->get();
        $this->assertSame(
            ['plaidIntegration.links.list', 'plaidIntegration.links.refresh', 'plaidIntegration.links.show', 'plaidIntegration.recurring.list', 'plaidIntegration.transactions.list'],
            $offered->pluck('operation_id')->all(),
            'exactly the five offered operations, none of them an investments one'
        );
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $this->assertStringNotContainsString('investment', strtolower((string) $details['path']), "{$row->operation_id}: names no investments route");
        }

        $before = $plaid->requestCount();
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $path = str_replace('{id}', $ownerItem, '/api'.$details['path']);
            // Even a body naming the consent step changes nothing: no offered route reads it.
            $this->actingAs($owner, 'api')->json(strtoupper($details['method']), $path, ['mode' => 'consent', 'product' => 'investments']);
        }

        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no consent step was started');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $ownerItem)->value('consented_products'), 'and no record changed');
        $this->assertSame([], array_values(array_filter(array_slice($plaid->paths(), $before), fn (string $p) => str_contains($p, 'investment') || str_contains($p, 'link/token') || str_contains($p, '/item/get'))), 'nothing asked Plaid for investment data, a token or consent');
        $this->assertSame($checkBefore, DB::table('plaid_investment_checks')->count(), 'no check row was made');
        $this->assertSame(0, DB::table('plaid_investment_checks')->where('plaid_item_id', $ownerItem)->count());
    }

    // ---- statements (spec 146 G33, FR-033, SC-012) ------------------------------

    /** The words of a statement that no answer the assistant is given may carry. */
    private const STATEMENT_WORDS = ['stmt-own', 'stmt-oth', '2026-03', '2026-04', '.pdf', 'file_name', 'document_state', 'document_bytes', 'posted_on', 'period_year', '/document'];

    /**
     * An owner and another user, each with a link that has a checking account,
     * consented to statements, listed by the real `plaid:check-statements`
     * with two statements each; the owner's newest document is downloaded by a
     * real worker and the other waits. The owner also has one bank transaction.
     * The offered operations are indexed.
     *
     * @return array{owner: \ClarionApp\Backend\Models\User, other: \ClarionApp\Backend\Models\User, ownerItem: string, otherItem: string, plaid: \Tests\Support\ScriptedPlaidTransport}
     */
    private function ownerWithStatements(): array
    {
        $this->travelTo('2026-12-06 09:00:00');
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->sentinelCredentials($other);
        $plaid = $this->scriptPlaidRoutes();
        $ownerItem = $this->linkInvestmentsLink($owner, $plaid, 'own', [['checking', 'depository', 'checking']]);
        $otherItem = $this->linkInvestmentsLink($other, $plaid, 'oth', [['checking', 'depository', 'checking']]);
        $changed = DB::table('plaid_items')->whereIn('id', [$ownerItem, $otherItem])->update(['consented_products' => 'statements,transactions', 'consented_products_at' => Carbon::now()]);
        $this->assertSame(2, $changed, 'premise: both links consented');
        $plaid->routeAlways('/statements/list', function ($request) {
            $key = $this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [
                    PlaidResponses::statement('stmt-'.$key.'-2026-04', 4, 2026, '2026-05-01'),
                    PlaidResponses::statement('stmt-'.$key.'-2026-03', 3, 2026, '2026-04-01'),
                ]),
            ]);
        });
        $plaid->routeAlways('/statements/download', function ($request) {
            $bytes = PlaidResponses::statementPdf(3000, (string) (json_decode((string) $request->getBody(), true)['statement_id'] ?? ''));

            return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes), 'Plaid-Content-Hash' => hash('sha256', $bytes)], $bytes);
        });
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('plaid:check-statements'));
        $this->assertSame(4, DB::table('plaid_statements')->count(), 'premise: both users\' statements were listed');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'premise: documents were requested');
        $this->workQueueOnce();
        $this->assertGreaterThan(0, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: a document was stored');
        $this->assertGreaterThan(0, DB::table('plaid_statements')->where('document_state', 'waiting')->count(), 'premise: and one still waits');
        (new ReindexOperationsJob())->handle();

        return compact('owner', 'other', 'ownerItem', 'otherItem', 'plaid');
    }

    #[Test]
    public function links_list_and_links_show_called_as_the_assistant_would_carry_the_statements_status_and_no_statement_period_state_file_name_or_document_address_of_anyone(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'otherItem' => $otherItem] = $this->ownerWithStatements();
        $list = $this->offeredCall('plaidIntegration.links.list');
        $show = $this->offeredCall('plaidIntegration.links.show');

        $listed = $this->actingAs($owner, 'api')->json($list['method'], $list['path'])->assertOk();
        $shown = $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $ownerItem, $show['path']))->assertOk();

        $this->assertSame([$ownerItem], array_column($listed->json('data'), 'id'), 'only the owner\'s link');
        foreach ([$listed->json('data.0'), $shown->json('data')] as $item) {
            $this->assertArrayHasKey('statements', $item, 'the status block is carried');
            $this->assertSame(['checked_at', 'consent_offered', 'downloading', 'last_stored_at', 'message', 'next_check_at', 'reason', 'state'], $this->sortedKeys($item['statements']), 'and it holds only the status fields, no list of statements');
            $this->assertSame('current', $item['statements']['state']);
            $this->assertSame(['statements', 'transactions'], $item['consented_products'], 'with the record');
        }
        $keys = array_merge($this->everyKeyIn($listed->json()), $this->everyKeyIn($shown->json()));
        $this->assertNotEmpty($keys, 'premise: the answers have keys');
        foreach (['plaid_statement_id', 'statement_id', 'period', 'period_year', 'period_month', 'document', 'document_state', 'document_bytes', 'file_name', 'posted_on', 'openable', 'accounts_statements'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys, "no {$forbidden} key in what the assistant is given");
        }
        $text = $listed->getContent().$shown->getContent();
        foreach (array_merge(self::STATEMENT_WORDS, [$otherItem, 'acc-oth', self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'req-']) as $word) {
            $this->assertStringNotContainsString($word, $text, "the assistant is never given {$word}");
        }
        foreach (DB::table('plaid_statements')->pluck('id') as $id) {
            $this->assertStringNotContainsString((string) $id, $text, 'no statement id of anyone');
        }
        $this->actingAs($owner, 'api')->json($show['method'], str_replace('{id}', $otherItem, $show['path']))->assertStatus(404);
    }

    private function sortedKeys(array $block): array
    {
        $keys = array_keys($block);
        sort($keys);

        return $keys;
    }

    #[Test]
    public function the_transactions_and_recurring_streams_the_assistant_lists_carry_nothing_of_a_statement_and_the_total_counts_bank_transactions_only(): void
    {
        ['owner' => $owner] = $this->ownerWithStatements();
        $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', (string) $owner->id)->count(), 'premise: the owner has one bank transaction');
        $transactions = $this->offeredCall('plaidIntegration.transactions.list');
        $recurring = $this->offeredCall('plaidIntegration.recurring.list');

        $bank = $this->actingAs($owner, 'api')->json($transactions['method'], $transactions['path'])->assertOk();
        $streams = $this->actingAs($owner, 'api')->json($recurring['method'], $recurring['path'])->assertOk();

        $this->assertSame(1, $bank->json('meta.total'), 'only the bank transaction is counted');
        foreach ([$bank, $streams] as $response) {
            $keys = $this->everyKeyIn($response->json());
            foreach (['statements', 'document', 'document_state', 'plaid_statement_id', 'file_name'] as $forbidden) {
                $this->assertNotContains($forbidden, $keys, "no {$forbidden} key");
            }
            foreach (self::STATEMENT_WORDS as $word) {
                $this->assertStringNotContainsString($word, $response->getContent(), "nothing of a statement: {$word}");
            }
        }
        $query = $this->actingAs($owner, 'api')->json($transactions['method'], $transactions['path'].'?'.http_build_query([$transactions['params'][array_search('q', $transactions['params'], true)] => 'stmt']))->assertOk();
        $this->assertSame([], $query->json('data'), 'a search by a statement\'s name finds nothing');
    }

    #[Test]
    public function no_offered_operation_reads_a_statement_starts_the_statements_consent_step_or_asks_plaid_for_statement_data(): void
    {
        ['owner' => $owner, 'ownerItem' => $ownerItem, 'plaid' => $plaid] = $this->ownerWithStatements();
        $checks = DB::table('plaid_statement_checks')->get()->map(fn ($r) => (array) $r)->all();
        $statements = DB::table('plaid_statements')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $offered = DB::table('operation_search_index')->where('operation_id', 'like', 'plaidIntegration.%')->orderBy('operation_id')->get();
        $this->assertSame(
            ['plaidIntegration.links.list', 'plaidIntegration.links.refresh', 'plaidIntegration.links.show', 'plaidIntegration.recurring.list', 'plaidIntegration.transactions.list'],
            $offered->pluck('operation_id')->all(),
            'exactly the five offered operations, none of them a statements one'
        );
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $this->assertStringNotContainsString('statement', strtolower((string) $details['path']), "{$row->operation_id}: names no statements route");
        }

        $before = $plaid->requestCount();
        foreach ($offered as $row) {
            $details = ApiManager::getOperationDetails($row->operation_id);
            $path = str_replace('{id}', $ownerItem, '/api'.$details['path']);
            // Even a body naming the consent step changes nothing: no offered route reads it.
            $this->actingAs($owner, 'api')->json(strtoupper($details['method']), $path, ['mode' => 'consent', 'product' => 'statements']);
        }

        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no consent step was started');
        $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $ownerItem)->value('consented_products'), 'and no record changed');
        $this->assertSame([], array_values(array_filter(array_slice($plaid->paths(), $before), fn (string $p) => str_contains($p, 'statement') || str_contains($p, 'link/token') || str_contains($p, '/item/get'))), 'nothing asked Plaid for statements, a token or consent');
        $this->assertSame($checks, DB::table('plaid_statement_checks')->get()->map(fn ($r) => (array) $r)->all(), 'no check row moved');
        $this->assertSame($statements, DB::table('plaid_statements')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'and no statement row');
    }

    /** @return list<string> every key, at any depth, that names a country */
    private function countryKeysIn(mixed $value, string $path = ''): array
    {
        $found = [];
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                if (is_string($key) && stripos($key, 'countr') !== false) {
                    $found[] = $path.'/'.$key;
                }
                $found = array_merge($found, $this->countryKeysIn($inner, $path.'/'.$key));
            }
        }

        return $found;
    }

    #[Test]
    public function links_list_and_links_show_called_as_the_assistant_would_carry_no_country_for_a_link_made_under_several_or_for_a_link_from_before_the_setting(): void
    {
        $this->travelTo('2026-12-07 09:00:00');
        $maker = $this->makeUser();
        $legacy = $this->makeUser();
        $this->sentinelCredentials($maker);
        $this->sentinelCredentials($legacy);
        $plaid = $this->scriptPlaidRoutes();
        config(['plaid-integration.country_codes' => 'US,GB']);
        $madeItem = $this->linkAndSync($maker, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], [PlaidResponses::account('acc-1')]);
        $legacyItem = $this->linkAndSync($legacy, $plaid, [PlaidResponses::transaction('tx-2', 'acc-1')], [PlaidResponses::account('acc-1')], plaidItemId: 'item-fixture-legacy');
        $this->predateCountries($legacyItem);
        $this->assertSame('US,GB', DB::table('plaid_items')->where('id', $madeItem)->value('country_codes'), 'premise: the link keeps its countries');
        $this->assertNull(DB::table('plaid_items')->where('id', $legacyItem)->value('country_codes'), 'premise: the other link predates the setting');

        (new ReindexOperationsJob())->handle();
        $offered = DB::table('operation_search_index')->where('operation_id', 'like', 'plaidIntegration.%')->orderBy('operation_id')->pluck('operation_id')->all();
        $this->assertSame(
            ['plaidIntegration.links.list', 'plaidIntegration.links.refresh', 'plaidIntegration.links.show', 'plaidIntegration.recurring.list', 'plaidIntegration.transactions.list'],
            $offered,
            'the five offered operations, no more'
        );
        $list = $this->offeredCall('plaidIntegration.links.list');
        $show = $this->offeredCall('plaidIntegration.links.show');

        foreach ([[$maker, $madeItem], [$legacy, $legacyItem]] as [$user, $itemId]) {
            $listed = $this->actingAs($user, 'api')->json($list['method'], $list['path'])->assertOk();
            $shown = $this->actingAs($user, 'api')->json($show['method'], str_replace('{id}', $itemId, $show['path']))->assertOk();
            $resource = $this->actingAs($user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
            $this->assertCount(1, $listed->json('data'), 'the owner\'s one link');
            $this->assertSame($itemId, $listed->json('data.0.id'));
            $this->assertSame($itemId, $shown->json('data.id'));
            foreach ([$listed->json(), $shown->json(), $resource->json(), $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json()] as $body) {
                $this->assertSame([], $this->countryKeysIn($body), 'no key of the response names a country');
            }
            foreach ([$listed, $shown, $resource] as $response) {
                $this->assertStringNotContainsString('US,GB', $response->getContent());
            }
        }
    }
}

