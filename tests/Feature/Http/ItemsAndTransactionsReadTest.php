<?php

namespace Tests\Feature\Http;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\Feature\Concerns\ServesLogos;
use Tests\Feature\Concerns\StoresLogoBytes;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T031 — GET /items and GET /transactions (unfiltered) over state built by
 * the real link-and-sync path (contracts/api.md §Links, §Transactions;
 * data-model.md "syncing"; FR-003, FR-013, FR-014, FR-017, FR-027, SC-008).
 */
class ItemsAndTransactionsReadTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, SeedsLogoRows, ServesLogos, StoresLogoBytes;

    private const ITEM_KEYS = [
        'id', 'institution_name', 'status', 'syncing', 'attention_reason', 'message',
        'no_transactions_reported', 'revoke_unconfirmed', 'last_success_at', 'last_attempt_at', 'accounts', 'connection_health', 'institution',
        'bank_fetch', 'consented_products', 'consented_products_at', 'liabilities', 'investments', 'statements',
    ];

    private const BANK_FETCH_KEYS = [
        'offered', 'reason', 'state', 'requested_at', 'in_progress_until', 'ended_at', 'outcome', 'message', 'retry_at',
    ];

    private const INSTITUTION_KEYS = ['name', 'website', 'oauth', 'health', 'health_checked_at', 'problem_reported', 'logo_id'];

    private const CONNECTION_HEALTH_KEYS = [
        'consent_expires_at', 'consent_state', 'consent_warning', 'bank_last_success_at', 'bank_last_failure_at',
        'bank_latest_failed', 'stale', 'checked_at', 'problem',
    ];

    private const ACCOUNT_KEYS = [
        'id', 'name', 'official_name', 'mask', 'type', 'subtype', 'currency_code',
        'current_balance', 'available_balance', 'balance_updated_at', 'closed', 'disconnected',
        'credit_limit', 'credit_utilization',
        'balance_source', 'balance_realtime_at', 'realtime_balance', 'liability',
    ];

    private const REALTIME_BALANCE_KEYS = [
        'offered', 'reason', 'state', 'requested_at', 'in_progress_until', 'ended_at', 'outcome', 'message', 'retry_at',
    ];

    private const TRANSACTION_KEYS = [
        'id', 'account_id', 'account_name', 'date', 'authorized_date', 'name', 'merchant_name',
        'amount', 'direction', 'currency_code', 'category_primary', 'category_detailed', 'pending',
        'account_disconnected',
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'location', 'payment_meta', 'counterparties',
        'logo_id',
    ];

    private function accounts(): array
    {
        return [
            PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '0000', type: 'depository', subtype: 'checking', current: 1234.56, available: 1200.0),
            PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card', current: 25.5, available: null,
                isoCurrencyCode: 'CAD'),
        ];
    }

    private function assertNoSecretIn(string $text): void
    {
        foreach ([self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, '"cursor"', '"access_token"', '"secret"', 'cursor-item-fixture'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
    }

    private function getItem($user, string $itemId): array
    {
        $response = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        foreach ($response->json('data') as $item) {
            if ($item['id'] === $itemId) {
                return $item;
            }
        }
        $this->fail("item {$itemId} is not listed");
    }

    #[Test]
    public function get_items_returns_items_with_nested_accounts_money_as_strings_and_no_secret(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1'),
        ], $this->accounts());

        $response = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        $this->assertNoSecretIn($response->getContent());
        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertCount(1, $response->json('data'));

        $item = $response->json('data.0');
        $this->assertEqualsCanonicalizing(self::ITEM_KEYS, array_keys($item));
        $this->assertEqualsCanonicalizing(self::CONNECTION_HEALTH_KEYS, array_keys($item['connection_health']));
        $this->assertNull($item['institution'], 'a link never checked has no institution details');
        $this->assertSame($itemId, $item['id']);
        $this->assertSame('First Platypus Bank', $item['institution_name']);
        $this->assertSame('active', $item['status']);
        $this->assertFalse($item['syncing']);
        $this->assertNull($item['attention_reason']);
        $this->assertFalse($item['no_transactions_reported']);
        $this->assertFalse($item['revoke_unconfirmed']);
        $this->assertIsString($item['last_success_at']);
        $this->assertSame('2026-12-04T10:00:00', substr($item['last_success_at'], 0, 19));

        $this->assertCount(2, $item['accounts']);
        $byId = array_column($item['accounts'], null, 'id');
        $checking = $byId[DeterministicId::account($user->id, 'acc-1')];
        $this->assertEqualsCanonicalizing(self::ACCOUNT_KEYS, array_keys($checking));
        $this->assertSame('Fixture Checking', $checking['name']);
        $this->assertSame('0000', $checking['mask']);
        $this->assertSame('depository', $checking['type']);
        $this->assertSame('checking', $checking['subtype']);
        $this->assertSame('USD', $checking['currency_code']);
        $this->assertSame('1234.5600', $checking['current_balance'], 'money is a decimal string, never a JSON number');
        $this->assertSame('1200.0000', $checking['available_balance']);
        $this->assertIsString($checking['balance_updated_at']);
        $this->assertFalse($checking['closed']);
        $this->assertFalse($checking['disconnected']);

        $card = $byId[DeterministicId::account($user->id, 'acc-2')];
        $this->assertSame('25.5000', $card['current_balance']);
        $this->assertNull($card['available_balance']);
        $this->assertSame('CAD', $card['currency_code']);
    }

    #[Test]
    public function syncing_is_derived_from_the_sync_state_stamps(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, [], $this->accounts());
        $lockSeconds = (int) config('plaid-integration.lock_seconds');

        $this->assertFalse($this->getItem($user, $itemId)['syncing'], 'nothing requested after the first download finished');

        // Requested through the one dispatcher: true.
        $this->travel(1)->minutes();
        $this->app->make(SyncDispatcher::class)->request($itemId);
        $this->assertTrue($this->getItem($user, $itemId)['syncing'], 'true after SyncDispatcher::request()');

        // A running job's heartbeat keeps it true past lock_seconds from the request.
        $this->travel($lockSeconds + 60)->seconds();
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update([
            'sync_started_at'   => Carbon::now()->subSeconds($lockSeconds),
            'sync_heartbeat_at' => Carbon::now()->subSeconds(5),
        ]);
        $this->assertTrue($this->getItem($user, $itemId)['syncing'], 'still true while the job heartbeats');

        // The job finishes: false.
        $this->runQueuedSync($plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-2')], $this->accounts());
        $this->assertFalse($this->getItem($user, $itemId)['syncing'], 'false after sync_finished_at');

        // A request whose job never ran (crashed worker) stops counting after lock_seconds.
        $this->travel(1)->minutes();
        $this->app->make(SyncDispatcher::class)->request($itemId);
        $this->assertTrue($this->getItem($user, $itemId)['syncing']);
        $this->travel($lockSeconds + 1)->seconds();
        $this->assertFalse($this->getItem($user, $itemId)['syncing'], 'a stale request older than lock_seconds is not syncing');
    }

    #[Test]
    public function get_transactions_unfiltered_is_date_desc_id_desc_50_per_page_with_derived_fields(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $transactions = [];
        for ($i = 1; $i <= 57; $i++) {
            // Several rows share each date, so the id tiebreak matters.
            $date = Carbon::parse('2026-11-01')->addDays($i % 9)->toDateString();
            $transactions[] = PlaidResponses::transaction("tx-{$i}", 'acc-1', amount: $i + 0.25, date: $date, name: "Fixture Shop {$i}");
        }
        $transactions[] = PlaidResponses::transaction('tx-refund', 'acc-1', amount: -10.0, date: '2026-12-02', name: 'Fixture Refund');
        $transactions[] = PlaidResponses::transaction('tx-cad', 'acc-2', amount: 5.0, date: '2026-12-03', name: 'Fixture Maple Cafe',
            isoCurrencyCode: 'CAD');
        $transactions[] = PlaidResponses::transaction('tx-bare', 'acc-1', amount: 1.0, date: '2026-12-01', name: 'Fixture Bare',
            merchantName: null, categoryPrimary: null, categoryDetailed: null);
        $this->linkAndSync($user, $plaid, $transactions, $this->accounts());

        $page1 = $this->actingAs($user, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertNoSecretIn($page1->getContent());
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 60], $page1->json('meta'));
        $this->assertCount(50, $page1->json('data'));

        $page2 = $this->getJson($this->api('/transactions?page=2'))->assertOk();
        $this->assertSame(['page' => 2, 'per_page' => 50, 'total' => 60], $page2->json('meta'));
        $this->assertCount(10, $page2->json('data'));

        // Order: date desc, then id desc.
        $expected = PlaidTransaction::where('user_id', $user->id)->get(['id', 'date'])
            ->map(fn ($t) => ['id' => $t->id, 'date' => $t->date])->all();
        usort($expected, fn ($a, $b) => [$b['date'], $b['id']] <=> [$a['date'], $a['id']]);
        $returned = array_merge($page1->json('data'), $page2->json('data'));
        $this->assertSame(array_column($expected, 'id'), array_column($returned, 'id'));

        $rows = array_column($returned, null, 'id');
        foreach ($returned as $row) {
            $this->assertEqualsCanonicalizing(self::TRANSACTION_KEYS, array_keys($row), 'every row has every field, nulls included');
        }

        $out = $rows[DeterministicId::transaction($user->id, 'tx-1')];
        $this->assertSame('1.2500', $out['amount']);
        $this->assertSame('out', $out['direction'], 'a positive amount is money out');
        $this->assertSame(DeterministicId::account($user->id, 'acc-1'), $out['account_id']);
        $this->assertSame('Fixture Checking', $out['account_name']);
        $this->assertSame('USD', $out['currency_code']);
        $this->assertFalse($out['pending']);
        $this->assertFalse($out['account_disconnected']);

        $in = $rows[DeterministicId::transaction($user->id, 'tx-refund')];
        $this->assertSame('-10.0000', $in['amount']);
        $this->assertSame('in', $in['direction'], 'a negative amount is money in');

        $cad = $rows[DeterministicId::transaction($user->id, 'tx-cad')];
        $this->assertSame('CAD', $cad['currency_code'], 'the currency is per row');
        $this->assertSame('Fixture Card', $cad['account_name']);
        $this->assertSame('2026-12-03', $cad['date']);

        $bare = $rows[DeterministicId::transaction($user->id, 'tx-bare')];
        $this->assertArrayHasKey('merchant_name', $bare);
        $this->assertNull($bare['merchant_name'], 'a missing merchant is null, never omitted');
        $this->assertNull($bare['category_primary']);
        $this->assertNull($bare['category_detailed']);
    }

    #[Test]
    public function logo_id_is_the_stored_picture_id_and_null_for_every_other_state_with_one_lookup_per_page(): void
    {
        $user = $this->makeUser();
        $address = fn (string $name) => 'https://logos.example.test/'.$name.'.png';

        $image = $this->imageRow(100);
        $this->storedRow($address('stored'), $image);
        foreach (['pending', 'retrying', 'refused', 'unavailable'] as $status) {
            $this->merchantRow($address($status), ['status' => $status, 'attempts' => 1]);
        }
        $ids = [];
        foreach (['stored', 'pending', 'retrying', 'refused', 'unavailable', 'unknown'] as $name) {
            $ids[$name] = $this->peerTransaction($user->id, $address($name));
        }
        $ids['none'] = $this->peerTransaction($user->id, null);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $rows = array_column($this->actingAs($user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'), null, 'id');
        $lookups = array_filter($queries, fn (string $sql) => str_contains($sql, 'plaid_merchant_logos'));

        $this->assertCount(7, $rows);
        foreach ($rows as $row) {
            $this->assertArrayHasKey('logo_id', $row, 'every row has the key, null included');
        }
        $this->assertArrayHasKey('logo_id', $rows[$ids['stored']]);
        $this->assertSame($image, $rows[$ids['stored']]['logo_id'], 'a stored logo gives the picture id');
        foreach (['pending', 'retrying', 'refused', 'unavailable', 'unknown', 'none'] as $name) {
            $this->assertArrayHasKey('logo_id', $rows[$ids[$name]], "{$name}: key present");
            $this->assertNull($rows[$ids[$name]]['logo_id'], "{$name}: no logo");
        }
        $this->assertCount(1, $lookups, 'one lookup for the whole page: '.implode(' | ', $lookups));
    }

    #[Test]
    public function the_logo_lookup_stays_one_query_when_the_page_grows(): void
    {
        $user = $this->makeUser();
        $image = $this->imageRow(100);
        for ($i = 0; $i < 30; $i++) {
            $url = "https://logos.example.test/many-{$i}.png";
            $this->storedRow($url, $image);
            $this->peerTransaction($user->id, $url);
        }

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $rows = $this->actingAs($user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');

        $this->assertCount(30, $rows);
        $this->assertCount(30, array_column($rows, 'logo_id'), 'every row carries logo_id');
        $this->assertSame(array_fill(0, 30, $image), array_column($rows, 'logo_id'), 'thirty rows, thirty logo ids');
        $this->assertCount(1, array_filter($queries, fn (string $sql) => str_contains($sql, 'plaid_merchant_logos')), 'still one lookup');
    }

    #[Test]
    public function another_user_sees_nothing_of_mine_and_gets_404_for_my_item(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->sentinelCredentials($a);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($a, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], $this->accounts());

        $this->actingAs($a, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->assertJsonPath('data.id', $itemId);

        $this->actingAs($b, 'api')->getJson($this->api('/items'))->assertOk()->assertExactJson(['data' => []]);
        $this->actingAs($b, 'api')->getJson($this->api('/transactions'))->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
        $this->actingAs($b, 'api')->getJson($this->api('/items/'.$itemId))->assertStatus(404);
    }

    #[Test]
    public function unauthenticated_reads_are_401(): void
    {
        $this->getJson($this->api('/items'))->assertStatus(401);
        $this->getJson($this->api('/transactions'))->assertStatus(401);
    }

    #[Test]
    public function the_backfill_marker_and_its_start_time_appear_in_no_response_and_no_broadcast(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], $this->accounts());
        $this->markAsPredatingDetail($itemId);
        $broadcasts = $this->recordBroadcasts();

        $this->travel(5)->minutes();
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('plaid:sync-items'));
        $this->assertSame('running', \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('detail_backfill'),
            'premise: the re-download is running');
        $reads = function () use ($user, $itemId): array {
            return [
                'GET /items'        => $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->getContent(),
                'GET /items/{id}'   => $this->actingAs($user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->getContent(),
                'GET /transactions' => $this->actingAs($user, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent(),
            ];
        };
        $running = $reads();

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-1', 'acc-1', detail: PlaidResponses::fullDetail())],
                nextCursor: 'cursor-backfill',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], $this->accounts());
        $this->assertSame('done', \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('detail_backfill'), 'premise: it completed');
        $done = $reads();

        $this->assertNotSame([], $broadcasts->broadcasts, 'premise: the download broadcast its status');
        $bodies = array_merge($running, $done, ['broadcasts' => json_encode($broadcasts->broadcasts)]);
        foreach ($bodies as $where => $body) {
            foreach (['detail_backfill', 'detail_backfill_started_at'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body, "{$where} never carries {$forbidden}");
            }
        }
    }

    #[Test]
    public function a_checked_institution_is_one_object_with_exactly_its_own_keys(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], $this->accounts());
        $institutionId = (string) \Illuminate\Support\Facades\DB::table('plaid_items')->where('id', $itemId)->value('institution_id');
        $this->assertNotSame('', $institutionId, 'premise: the link recorded its institution id');
        \Illuminate\Support\Facades\DB::table('plaid_institutions')->insert([
            'id' => DeterministicId::institution($user->id, $institutionId), 'user_id' => $user->id, 'institution_id' => $institutionId,
            'name' => 'Platypus Bank', 'website' => 'https://www.platypus.example', 'oauth' => true, 'health' => 'degraded',
            'health_checked_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        $institution = $this->getItem($user, $itemId)['institution'];

        $this->assertEqualsCanonicalizing(self::INSTITUTION_KEYS, array_keys($institution));
        $this->assertSame('Platypus Bank', $institution['name']);
        $this->assertSame('https://www.platypus.example', $institution['website']);
        $this->assertTrue($institution['oauth']);
        $this->assertSame('degraded', $institution['health']);
        $this->assertSame('2026-12-04T09:00:00Z', $institution['health_checked_at']);
        $this->assertTrue($institution['problem_reported']);
    }

    /** The owner's institution row, as a health check would have stored it. */
    private function storeInstitutionRow(string $userId, string $institutionId): void
    {
        DB::table('plaid_institutions')->insert([
            'id' => DeterministicId::institution($userId, $institutionId), 'user_id' => $userId, 'institution_id' => $institutionId,
            'name' => 'Platypus Bank', 'website' => 'https://www.platypus.example', 'oauth' => false, 'health' => 'healthy',
            'health_checked_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
    }

    /** A signed-in owner with one synced link to $institutionId (its institution row stored). @return array{0: \ClarionApp\Backend\Models\User, 1: string, 2: \Tests\Support\ScriptedPlaidTransport} */
    private function ownerWithLink(string $institutionId = 'ins_logo', string $plaidItemId = 'item-fixture-0001'): array
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync(
            $user, $plaid, [PlaidResponses::transaction('tx-'.$plaidItemId, 'acc-1')], $this->accounts(),
            $this->linkRequestBody($institutionId), $plaidItemId,
        );
        $this->storeInstitutionRow($user->id, $institutionId);

        return [$user, $itemId, $plaid];
    }

    #[Test]
    public function institution_logo_id_is_the_served_id_of_a_live_non_empty_logo_and_null_for_every_other_state(): void
    {
        [$user, $itemId] = $this->ownerWithLink('ins_logo');
        $this->assertArrayHasKey('logo_id', $this->getItem($user, $itemId)['institution'], 'the key is present, null included');
        $this->assertNull($this->getItem($user, $itemId)['institution']['logo_id'], 'no logo row yet');

        $logo = $this->institutionPicture($user->id, 'ins_logo', $this->pictureBytes('png'));
        $this->assertSame($logo->served_id, $this->getItem($user, $itemId)['institution']['logo_id'], 'a live logo gives its served id');
        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $this->getItem($user, $itemId)['institution']['logo_id']);

        DB::table('plaid_institution_logos')->where('id', $logo->id)->update(['byte_size' => 0, 'data' => '']);
        $this->assertArrayHasKey('logo_id', $this->getItem($user, $itemId)['institution']);
        $this->assertNull($this->getItem($user, $itemId)['institution']['logo_id'], 'an emptied logo gives null');

        DB::table('plaid_institution_logos')->where('id', $logo->id)->update(['byte_size' => 90, 'data' => base64_encode('x'), 'deleted_at' => Carbon::now()]);
        $this->assertNull($this->getItem($user, $itemId)['institution']['logo_id'], 'a soft-deleted logo gives null');
    }

    #[Test]
    public function another_owners_logo_for_the_same_institution_is_never_shown(): void
    {
        [$user, $itemId] = $this->ownerWithLink('ins_logo');
        $other = $this->makeUser();
        $this->institutionPicture($other->id, 'ins_logo', $this->pictureBytes('png'));

        $institution = $this->getItem($user, $itemId)['institution'];

        $this->assertArrayHasKey('logo_id', $institution);
        $this->assertNull($institution['logo_id']);
    }

    #[Test]
    public function with_no_institution_row_institution_stays_null_even_when_a_logo_row_exists(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], $this->accounts(), $this->linkRequestBody('ins_logo'));
        $logo = $this->institutionPicture($user->id, 'ins_logo', $this->pictureBytes('png'));
        $this->assertNotSame('', $logo->served_id, 'premise: a logo row exists');

        $this->assertNull($this->getItem($user, $itemId)['institution']);
    }

    #[Test]
    public function the_list_looks_logos_up_in_one_query_however_many_links_there_are(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $served = [];
        foreach (['a', 'b', 'c'] as $n => $key) {
            $institutionId = 'ins_'.$key;
            $this->linkAndSync(
                $user, $plaid, [PlaidResponses::transaction('tx-'.$key, 'acc-'.$key)],
                [PlaidResponses::account('acc-'.$key, mask: sprintf('%04d', $n + 1))],
                $this->linkRequestBody($institutionId, 'Bank '.$key, [['id' => 'acc-'.$key, 'mask' => sprintf('%04d', $n + 1), 'type' => 'depository', 'subtype' => 'checking']], 'public-'.$key),
                'item-'.$key,
            );
            $this->storeInstitutionRow($user->id, $institutionId);
            $served[$institutionId] = $this->institutionPicture($user->id, $institutionId, $this->pictureBytes('png', 100 + $n))->served_id;
        }

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $items = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $lookups = array_filter($queries, fn (string $sql) => str_contains($sql, 'plaid_institution_logos'));

        $this->assertCount(3, $items);
        $this->assertEqualsCanonicalizing(array_values($served), array_map(fn (array $i) => $i['institution']['logo_id'] ?? null, $items));
        $this->assertCount(1, $lookups, 'one extra query for the list: '.implode(' | ', $lookups));
    }

    #[Test]
    public function the_single_link_and_every_write_response_carry_the_institution_logo_id(): void
    {
        [$user, $itemId, $plaid] = $this->ownerWithLink('ins_logo');
        $served = $this->institutionPicture($user->id, 'ins_logo', $this->pictureBytes('png'))->served_id;

        $seen = [];
        $shown = $this->actingAs($user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
        $this->assertSame('Platypus Bank', $shown->json('data.institution.name'), 'premise: the institution is shown');
        $seen['GET /items/{id}'] = $shown->json('data.institution.logo_id');

        // a second link to the same institution
        $created = $this->postItem(
            $user, $plaid,
            $this->linkRequestBody('ins_logo', 'First Platypus Bank', [['id' => 'acc-2', 'mask' => '4242', 'type' => 'depository', 'subtype' => 'savings']], 'public-two'),
            'item-fixture-0002', self::SENTINEL_ACCESS_TOKEN.'-two',
        );
        $created->assertStatus(201);
        $this->assertSame('Platypus Bank', $created->json('data.institution.name'), 'premise: the institution is shown');
        $seen['POST /items'] = $created->json('data.institution.logo_id');

        $repaired = $this->actingAs($user, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'accounts']);
        $repaired->assertOk();
        $seen['POST /items/{id}/repaired'] = $repaired->json('data.institution.logo_id');

        $removed = $this->actingAs($user, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'));
        $removed->assertStatus(202);
        $seen['DELETE /items/{id}'] = $removed->json('data.institution.logo_id');

        $this->assertSame([
            'GET /items/{id}' => $served, 'POST /items' => $served, 'POST /items/{id}/repaired' => $served, 'DELETE /items/{id}' => $served,
        ], $seen);
    }

    #[Test]
    public function the_write_responses_carry_a_null_logo_id_when_there_is_no_logo(): void
    {
        [$user, $itemId] = $this->ownerWithLink('ins_logo');

        $shown = $this->actingAs($user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->json('data.institution');

        $this->assertArrayHasKey('logo_id', $shown);
        $this->assertNull($shown['logo_id']);
    }

    // ----------------------------------------------------------- spec 142 T027: bank_fetch

    #[Test]
    public function every_item_carries_bank_fetch_with_exactly_the_apis_keys_and_an_idle_link_is_offered(): void
    {
        $this->setUpFetchLink();

        $item = $this->itemJson();
        $this->assertEqualsCanonicalizing(self::ITEM_KEYS, array_keys($item), 'the exact Item key set, bank_fetch included');
        $bankFetch = $item['bank_fetch'];
        $this->assertEqualsCanonicalizing(self::BANK_FETCH_KEYS, array_keys($bankFetch));
        $this->assertTrue($bankFetch['offered']);
        $this->assertSame('idle', $bankFetch['state']);
        foreach (['reason', 'requested_at', 'in_progress_until', 'ended_at', 'outcome', 'message', 'retry_at'] as $key) {
            $this->assertNull($bankFetch[$key], "an idle, offered fetch has a null {$key}");
        }

        $single = $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->json('data');
        $this->assertSame($bankFetch, $single['bank_fetch'], 'GET /items/{id} carries the same object');
        $this->assertStringNotContainsString('attempt_id', json_encode($item));
        $this->assertStringNotContainsString('last_error_code', json_encode($item));
    }

    /** @return array<string, array{0: string}> */
    public static function refusalScenarios(): array
    {
        return [
            'not_syncable (needs attention)' => ['not_syncable'],
            'not_syncable (keys changed)'    => ['keys_changed'],
            'other_node'                     => ['other_node'],
            'history_downloading'            => ['history_downloading'],
            'in_progress'                    => ['in_progress'],
            'too_soon'                       => ['too_soon'],
        ];
    }

    #[DataProvider('refusalScenarios')]
    #[Test]
    public function offered_is_false_with_the_409_code_and_sentence_whenever_the_post_would_be_refused(string $scenario): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $state = fn () => PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        switch ($scenario) {
            case 'not_syncable':
                $state()->forceFill(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED',
                    'last_error_message' => 'Your institution needs you to sign in again. Use Repair to reconnect this link.'])->save();
                break;
            case 'keys_changed':
                $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
                    'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
                ])->assertOk();
                break;
            case 'other_node':
                \ClarionApp\PlaidIntegration\Models\PlaidItemSecret::where('plaid_item_id', $this->itemId)->forceDelete();
                break;
            case 'history_downloading':
                $state()->forceFill(['update_status' => 'NOT_READY'])->save();
                break;
            case 'in_progress':
                $this->acceptFetch();
                break;
            case 'too_soon':
                $this->acceptFetch();
                $this->sweepMinutes(20);
                $this->travelTo($this->acceptedAt->copy()->addMinutes(25));
                break;
        }

        $bankFetch = $this->bankFetchJson();
        $refusal = $this->postFetch();
        $refusal->assertStatus(409);

        $this->assertFalse($bankFetch['offered'], 'offered is false when the POST would be refused');
        $this->assertSame($refusal->json('error'), $bankFetch['reason'], 'reason is the 409 code');
        $this->assertSame($refusal->json('message'), $bankFetch['message'], 'message is the 409 sentence');
        $this->assertNotNull($bankFetch['message']);
        $this->assertSame($refusal->json('retry_at') === null, $bankFetch['retry_at'] === null);
        if ($refusal->json('retry_at') !== null) {
            $this->assertTrue(Carbon::parse($refusal->json('retry_at'))->equalTo(Carbon::parse($bankFetch['retry_at'])), 'retry_at is the same instant');
        }
        if ($scenario === 'in_progress') {
            $this->assertSame('in_progress', $bankFetch['state']);
        }
        if ($scenario === 'too_soon') {
            $this->assertSame('ended', $bankFetch['state']);
            $this->assertNotNull($bankFetch['retry_at']);
        }
    }

    #[Test]
    public function in_progress_until_is_the_computed_display_bound(): void
    {
        $this->setUpFetchLink();
        $this->acceptFetch();

        // following_up: accepted_at + ladder total (15) + margin (5).
        $until = $this->bankFetchJson()['in_progress_until'];
        $this->assertNotNull($until);
        $this->assertSame($this->acceptedAt->copy()->addMinutes(20)->toDateTimeString(), Carbon::parse($until)->toDateTimeString());

        // requesting (a request whose process is still answering): requested_at + call timeout + 60 s.
        DB::table('plaid_bank_fetches')->delete();
        $requestedAt = Carbon::now();
        DB::table('plaid_bank_fetches')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'plaid_item_id' => $this->itemId, 'user_id' => $this->user->id,
            'state' => 'requesting', 'attempt_id' => (string) \Illuminate\Support\Str::uuid(), 'requested_at' => $requestedAt->toDateTimeString(),
            'checks_used' => 0, 'created_at' => $requestedAt->toDateTimeString(), 'updated_at' => $requestedAt->toDateTimeString(),
        ]);
        $bankFetch = $this->bankFetchJson();
        $this->assertSame('in_progress', $bankFetch['state']);
        $this->assertSame(
            $requestedAt->copy()->addSeconds((int) config('plaid-integration.bank_fetch_http_timeout_seconds') + 60)->toDateTimeString(),
            Carbon::parse($bankFetch['in_progress_until'])->toDateTimeString()
        );
    }

    #[Test]
    public function get_items_adds_no_per_item_query_for_bank_fetch(): void
    {
        $this->setUpFetchLink();
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet());
        $reads = function (): array {
            $queries = [];
            DB::listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            $count = fn (string $table) => count(array_filter($queries, fn (string $sql) => str_contains($sql, $table)));

            return [
                'plaid_bank_fetches'  => $count('plaid_bank_fetches'),
                'plaid_action_memos'  => $count('plaid_action_memos'),
                'plaid_credentials'   => $count('plaid_credentials'),
                'plaid_item_secrets'  => $count('plaid_item_secrets'),
            ];
        };
        $this->seedFetchRow($this->itemId, 'ended');
        $one = $reads();

        foreach (['b', 'c', 'd'] as $key) {
            $id = $this->linkAndSync($this->user, $this->plaid, [PlaidResponses::transaction('tx-'.$key, 'acc-'.$key)], [PlaidResponses::account('acc-'.$key)],
                $this->linkRequestBody(institutionId: 'ins_'.$key, institutionName: 'Fixture Bank '.$key, accounts: [['id' => 'acc-'.$key, 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']]),
                'item-'.$key);
            $this->seedFetchRow($id, $key === 'b' ? 'idle' : 'ended');
        }
        $four = $reads();

        $this->assertSame(1, $four['plaid_bank_fetches'], 'one eager load of the fetch rows, however many links');
        $this->assertSame($one, $four, 'GET /items reads each of these tables as often for four links as for one');
        $this->assertLessThanOrEqual(1, $four['plaid_action_memos']);
        $this->assertLessThanOrEqual(1, $four['plaid_credentials'], 'the keys are read once per request, not per item');
    }

    private function seedFetchRow(string $itemId, string $state): void
    {
        $now = Carbon::now()->toDateTimeString();
        DB::table('plaid_bank_fetches')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $this->user->id,
            'state' => $state, 'checks_used' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    // ------------------------------------------------- spec 142 T048: the balance fields of an Account

    private function seedReadingRow(string $accountId, string $itemId, string $state, ?string $outcome = null): void
    {
        $now = Carbon::now()->toDateTimeString();
        DB::table('plaid_balance_reads')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'plaid_account_id' => $accountId, 'plaid_item_id' => $itemId, 'user_id' => $this->user->id,
            'state' => $state, 'attempt_id' => (string) \Illuminate\Support\Str::uuid(), 'requested_at' => $now, 'ended_at' => $outcome === null ? null : $now,
            'outcome' => $outcome, 'message' => null, 'last_error_code' => 'INSTITUTION_NOT_RESPONDING',
            'baseline_current' => '12.3400', 'baseline_available' => '5.6700', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    #[Test]
    public function every_account_carries_the_three_balance_fields_and_an_existing_account_reads_cached_and_idle(): void
    {
        $this->setUpFetchLink();

        $item = $this->itemJson();
        $this->assertCount(1, $item['accounts']);
        $account = $item['accounts'][0];
        $this->assertEqualsCanonicalizing(self::ACCOUNT_KEYS, array_keys($account), 'the exact Account key set (FR-029: nothing else moves)');
        $this->assertSame('cached', $account['balance_source'], 'an account that predates the feature is cached');
        $this->assertNull($account['balance_realtime_at']);
        $this->assertEqualsCanonicalizing(self::REALTIME_BALANCE_KEYS, array_keys($account['realtime_balance']), "exactly the API's keys");
        $this->assertTrue($account['realtime_balance']['offered']);
        $this->assertSame('idle', $account['realtime_balance']['state']);
        foreach (['reason', 'requested_at', 'in_progress_until', 'ended_at', 'outcome', 'message', 'retry_at'] as $key) {
            $this->assertNull($account['realtime_balance'][$key], "an idle, offered account has a null {$key}");
        }

        $single = $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->json('data');
        $this->assertSame($account, $single['accounts'][0], 'GET /items/{id} carries the same Account');
    }

    #[Test]
    public function balance_source_is_realtime_if_and_only_if_balance_realtime_at_is_set(): void
    {
        $this->setUpFetchLink();
        $accountId = DB::table('plaid_accounts')->value('id');

        DB::table('plaid_accounts')->where('id', $accountId)->update(['balance_realtime_at' => '2026-12-05 10:00:30']);
        $account = $this->itemJson()['accounts'][0];
        $this->assertSame('realtime', $account['balance_source'] ?? null);
        $this->assertSame('2026-12-05T10:00:30', substr((string) $account['balance_realtime_at'], 0, 19));

        DB::table('plaid_accounts')->where('id', $accountId)->update(['balance_realtime_at' => null]);
        $account = $this->itemJson()['accounts'][0];
        $this->assertSame('cached', $account['balance_source'] ?? null);
        $this->assertArrayHasKey('balance_realtime_at', $account);
        $this->assertNull($account['balance_realtime_at']);
    }

    #[Test]
    public function no_attempt_id_baseline_or_error_code_appears_anywhere_in_the_body(): void
    {
        $this->setUpFetchLink();
        $accountId = (string) DB::table('plaid_accounts')->value('id');
        $this->seedReadingRow($accountId, $this->itemId, 'ended', 'failed');
        $row = DB::table('plaid_balance_reads')->first();

        $body = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->getContent();
        $single = $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->getContent();

        $account = json_decode($body, true)['data'][0]['accounts'][0];
        $this->assertArrayHasKey('realtime_balance', $account, 'premise: the reading is shown');
        $this->assertSame('ended', $account['realtime_balance']['state']);
        foreach ([$body, $single] as $text) {
            foreach (['attempt_id', 'baseline', 'last_error_code', 'INSTITUTION_NOT_RESPONDING', (string) $row->attempt_id, '12.34', '5.67'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text, "the body carries no {$forbidden}");
            }
        }
    }

    #[Test]
    public function get_items_adds_no_per_account_query_for_the_balance_reads(): void
    {
        $this->setUpFetchLink();
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet());
        $reads = function (): array {
            $queries = [];
            DB::listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            $count = fn (string $table) => count(array_filter($queries, fn (string $sql) => str_contains($sql, $table)));

            return ['plaid_balance_reads' => $count('plaid_balance_reads'), 'plaid_action_memos' => $count('plaid_action_memos')];
        };
        $one = $reads();
        $this->assertSame(1, $one['plaid_balance_reads'], 'one eager load of the reading rows for one link');

        foreach (['b', 'c', 'd'] as $key) {
            $this->linkAndSync($this->user, $this->plaid, [PlaidResponses::transaction('tx-'.$key, 'acc-'.$key)],
                [PlaidResponses::account('acc-'.$key), PlaidResponses::account('acc-'.$key.'-2')],
                $this->linkRequestBody(institutionId: 'ins_'.$key, institutionName: 'Fixture Bank '.$key, accounts: [['id' => 'acc-'.$key, 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']]),
                'item-'.$key);
        }
        foreach (DB::table('plaid_accounts')->get() as $i => $account) {
            if ($i % 2 === 0) {
                $this->seedReadingRow((string) $account->id, (string) $account->plaid_item_id, 'ended', 'ok');
            }
        }
        $this->assertGreaterThanOrEqual(7, DB::table('plaid_accounts')->count(), 'premise: many accounts');
        $many = $reads();

        $this->assertSame(1, $many['plaid_balance_reads'], 'one eager load of the reading rows, however many accounts');
        $this->assertLessThanOrEqual(1, $many['plaid_action_memos']);
    }
}
