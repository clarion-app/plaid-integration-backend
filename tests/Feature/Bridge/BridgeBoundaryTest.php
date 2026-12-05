<?php

namespace Tests\Feature\Bridge;

use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\ServesLogos;
use Tests\Feature\Concerns\StoresLogoBytes;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * T033 — what the first download publishes to the multichain bridge
 * (constitution §III, research R3, FR-028, FR-032, SC-004, SC-007), driven
 * through POST /items and the queued job with a recording bridge.
 */
class BridgeBoundaryTest extends TestCase
{
    use ChecksHealth, ServesLogos, SeedsLogoRows, StoresLogoBytes;

    private const BRIDGED = ['plaid_items', 'plaid_accounts', 'plaid_transactions'];
    private const UNBRIDGED = ['plaid_credentials', 'plaid_item_secrets', 'plaid_item_sync_states'];

    private function transactions(): array
    {
        return [
            PlaidResponses::transaction('tx-1', 'acc-1', amount: 42.15),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund'),
        ];
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1'), PlaidResponses::account('acc-2', mask: '4444')];
    }

    #[Test]
    public function the_first_sync_publishes_items_accounts_and_transactions_and_nothing_secret(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();

        $this->linkAndSync($user, $plaid, $this->transactions(), $this->accounts());

        $streams = array_unique($bridge->streams());
        foreach (self::BRIDGED as $stream) {
            $this->assertContains($stream, $streams, "{$stream} is published");
        }
        $publishedIds = fn (string $stream) => array_values(array_unique(array_column(array_column($bridge->payloadsFor($stream), 'tableData'), 'id')));
        $this->assertCount(2, $publishedIds('plaid_transactions'), 'both transactions are published');
        $this->assertCount(2, $publishedIds('plaid_accounts'), 'both accounts are published');

        $tables = array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published));
        foreach (self::UNBRIDGED as $table) {
            $this->assertNotContains($table, $tables, "{$table} is never published");
            $this->assertNotContains($table, $streams, "{$table} is never published");
        }
        $this->assertSame([], array_values(array_diff($tables, self::BRIDGED)), 'only the three bridged tables publish');

        $text = $bridge->allPayloadText();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'cursor', 'access_token'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    #[Test]
    public function a_second_unchanged_sync_publishes_nothing(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $this->linkAndSync($user, $plaid, $this->transactions(), $this->accounts());
        $this->assertNotSame([], $bridge->published, 'premise: the first sync published');

        // The next interval-based run replays the same transactions and
        // reports the same accounts and balances.
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $bridge->reset();
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(modified: $this->transactions(), nextCursor: 'cursor-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $this->accounts());

        $this->assertSame([], $bridge->streams(), 'an unchanged sync publishes nothing (SC-004)');
    }
    private const DETAIL_COLUMNS = [
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'logo_url', 'category_icon_url',
        'location_address', 'location_city', 'location_region', 'location_postal_code',
        'location_country', 'location_store_number', 'location_lat', 'location_lon',
        'payment_reference_number', 'payment_ppd_id', 'payment_payee', 'payment_payer',
        'payment_by_order_of', 'payment_method', 'payment_processor', 'payment_reason',
        'counterparties',
    ];

    /** The last payload published for one transaction row, by its Plaid id. */
    private function lastPublished(RecordingMultiChain $bridge, string $userId, string $plaidId): ?array
    {
        $id = DeterministicId::transaction($userId, $plaidId);
        $found = null;
        foreach ($bridge->payloadsFor('plaid_transactions') as $entry) {
            if (($entry['tableData']['id'] ?? null) === $id) {
                $found = $entry['tableData'];
            }
        }

        return $found;
    }

    #[Test]
    public function the_detail_replicates_with_the_transaction_including_the_two_logo_addresses_and_a_string_counterparty_list(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();

        $itemId = $this->linkAndSync($user, $plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1', detail: PlaidResponses::fullDetail()),
        ], $this->accounts());

        $data = $this->lastPublished($bridge, $user->id, 'tx-1');
        $this->assertNotNull($data, 'premise: the transaction was published');
        foreach (self::DETAIL_COLUMNS as $column) {
            $this->assertArrayHasKey($column, $data, "{$column} replicates with the row");
            $this->assertNotNull($data[$column], "{$column} carries its value");
        }
        $this->assertSame('https://plaid-merchant-logos.plaid.com/fixture_coffee_1.png', $data['logo_url']);
        $this->assertSame('https://plaid-category-icons.plaid.com/PFC_FOOD_AND_DRINK.png', $data['category_icon_url']);
        $this->assertSame('online', $data['payment_channel']);
        $this->assertSame('2026-12-01 10:15:30', $data['transaction_datetime']);
        $this->assertIsString($data['counterparties'], 'a string, never an array or object');
        $this->assertSame(['Fixture Coffee', 'Fixture Pay'], array_column(json_decode($data['counterparties'], true), 'name'));
        $this->assertSame('47.608013', (string) $data['location_lat']);

        // A later update publishes the changed detail like any other change.
        $bridge->reset();
        $changed = PlaidResponses::fullDetail();
        $changed['location']['city'] = 'Tacoma';
        $changed['counterparties'] = [['name' => 'Changed Merchant', 'type' => 'merchant']];
        $changed['check_number'] = null;
        $this->syncAgain($itemId, $plaid, [
            PlaidResponses::syncPage(modified: [PlaidResponses::transaction('tx-1', 'acc-1', detail: $changed)], nextCursor: 'cursor-2'),
        ], $this->accounts());

        $updated = $this->lastPublished($bridge, $user->id, 'tx-1');
        $this->assertNotNull($updated, 'the update is published');
        $this->assertSame('Tacoma', $updated['location_city']);
        $this->assertNull($updated['check_number'], 'a dropped value replicates as null');
        $this->assertSame(['Changed Merchant'], array_column(json_decode($updated['counterparties'], true), 'name'));

        // A removal publishes the soft delete with the detail still in the payload.
        $bridge->reset();
        $this->syncAgain($itemId, $plaid, [PlaidResponses::syncPage(removed: ['tx-1'], nextCursor: 'cursor-3')], $this->accounts());

        $deleted = $this->lastPublished($bridge, $user->id, 'tx-1');
        $this->assertNotNull($deleted, 'the removal is published');
        $this->assertNotNull($deleted['deleted_at'], 'as a soft delete');
        $this->assertSame('Tacoma', $deleted['location_city']);
        $this->assertSame('https://plaid-merchant-logos.plaid.com/fixture_coffee_1.png', $deleted['logo_url']);
    }

    #[Test]
    public function removing_a_link_without_keeping_its_data_publishes_each_transaction_as_a_soft_delete_with_its_detail(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkAndSync($user, $plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1', detail: PlaidResponses::fullDetail()),
            PlaidResponses::transaction('tx-2', 'acc-1', detail: ['location' => ['city' => 'Boise'], 'website' => 'boise.example']),
        ], $this->accounts());
        $this->assertCount(2, $this->actingAs($user, 'api')->getJson($this->api('/transactions'))->json('data'), 'premise');

        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $bridge->reset();
        $this->travel(1)->minutes();
        $this->actingAs($user, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $first = $this->lastPublished($bridge, $user->id, 'tx-1');
        $second = $this->lastPublished($bridge, $user->id, 'tx-2');
        $this->assertNotNull($first, 'tx-1 is published');
        $this->assertNotNull($second, 'tx-2 is published');
        foreach ([$first, $second] as $data) {
            $this->assertNotNull($data['deleted_at'], 'as a soft delete');
        }
        $this->assertSame('Seattle', $first['location_city'], 'the payload still carries the detail columns');
        $this->assertSame('REF-0001', $first['payment_reference_number']);
        $this->assertSame('Boise', $second['location_city']);
        $this->assertSame([], $this->actingAs($user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'),
            'GET /transactions no longer returns them');
    }

    #[Test]
    public function the_account_credit_limit_replicates_with_the_account(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();

        $this->linkAndSync($user, $plaid, [], [
            PlaidResponses::account('acc-1', 'Fixture Card', '1111', 'credit', 'credit card', 1700.0, 3300.0, limit: '5000.00'),
            PlaidResponses::account('acc-2', 'Fixture Checking', '2222'),
        ]);

        $byPlaidId = [];
        foreach ($bridge->payloadsFor('plaid_accounts') as $entry) {
            $byPlaidId[$entry['tableData']['plaid_account_id']] = $entry['tableData'];
        }
        $this->assertArrayHasKey('credit_limit', $byPlaidId['acc-1'], 'the payload carries credit_limit');
        $this->assertSame('5000.0000', $byPlaidId['acc-1']['credit_limit']);
        $this->assertArrayHasKey('credit_limit', $byPlaidId['acc-2']);
        $this->assertNull($byPlaidId['acc-2']['credit_limit'], 'an account without a limit replicates null');
    }

    #[Test]
    public function the_backfill_marker_and_its_start_time_never_reach_the_bridge(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkAndSync($user, $plaid, $this->transactions(), $this->accounts());
        $this->markAsPredatingDetail($itemId);
        $bridge->reset();

        // The one-time re-download of an existing link, through the sweep and the queued job.
        $this->travel(5)->minutes();
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->assertSame('running', \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('detail_backfill'),
            'premise: the sweep started the re-download');
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [
                    PlaidResponses::transaction('tx-1', 'acc-1', amount: 42.15, detail: PlaidResponses::fullDetail()),
                    PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund', detail: PlaidResponses::fullDetail()),
                ],
                nextCursor: 'cursor-backfill',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], $this->accounts());
        $this->assertSame('done', \Illuminate\Support\Facades\DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('detail_backfill'), 'premise: it completed');

        $this->assertNotSame([], $bridge->payloadsFor('plaid_transactions'), 'premise: the detail replicates');
        $text = $bridge->allPayloadText();
        foreach (['detail_backfill', 'detail_backfill_started_at'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
        $this->assertNotContains('plaid_item_sync_states', array_unique($bridge->streams()), 'the sync state is never published');
        $this->assertSame([], array_values(array_diff(
            array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published)),
            self::BRIDGED
        )), 'only the three bridged tables publish');
    }

    #[Test]
    public function a_health_poll_publishes_the_item_and_its_institution_and_never_the_poll_tables_or_a_secret(): void
    {
        $this->travelTo('2026-12-05 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, fn (array $body) => PlaidResponses::itemGet(
            '2027-03-01T00:00:00Z',
            '2026-12-05T08:00:00Z',
            '2026-12-04T08:00:00Z',
            'ins_bridge',
            ['item' => ['error' => ['error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'error_message' => 'ECHO-'.self::SENTINEL_SECRET]]],
        ));
        $itemId = $this->linkPollable($user, $plaid, 'bridge', 'ins_bridge');
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $streams = array_unique($bridge->streams());
        $this->assertContains('plaid_items', $streams, 'the item is published with its health columns');
        $this->assertContains('plaid_institutions', $streams, 'the institution is published');
        foreach (['plaid_item_health_polls', 'plaid_institution_polls', 'plaid_item_sync_states', 'plaid_item_secrets', 'plaid_credentials'] as $never) {
            $this->assertNotContains($never, $streams, "{$never} is never published");
        }
        $tables = array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published));
        $this->assertSame([], array_values(array_diff($tables, ['plaid_items', 'plaid_institutions'])), 'a poll publishes only those two tables');

        $items = $bridge->payloadsFor('plaid_items');
        $item = end($items)['tableData'];
        $this->assertSame($itemId, $item['id']);
        $this->assertSame('2027-03-01', substr((string) $item['consent_expires_at'], 0, 10));
        $this->assertNotNull($item['bank_last_success_at']);
        $this->assertNotNull($item['bank_last_failure_at']);
        $this->assertNotNull($item['health_checked_at']);
        $this->assertArrayHasKey('disconnected_at', $item, 'the payload states the current disconnected_at');
        $this->assertNull($item['disconnected_at'], 'null on a live link');
        $this->assertSame('ins_bridge', $item['institution_id']);

        $institutions = $bridge->payloadsFor('plaid_institutions');
        $institution = end($institutions)['tableData'];
        $this->assertSame(DeterministicId::institution($user->id, 'ins_bridge'), $institution['id']);
        $this->assertSame($user->id, $institution['user_id']);
        $this->assertSame('First Platypus Bank', $institution['name']);

        $text = $bridge->allPayloadText();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'ECHO-', 'access_token', 'SENTINEL-INCIDENT', 'incident'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    private function scriptLogoAnswer(\Tests\Support\ScriptedPlaidTransport $plaid): void
    {
        $logo = base64_encode($this->pictureBytes('png'));
        $this->scriptHealth($plaid, null, fn (array $body) => PlaidResponses::institution((string) $body['institution_id'], logo: $logo));
    }

    #[Test]
    public function the_institution_logo_is_published_with_its_deterministic_id_and_no_secret(): void
    {
        $this->travelTo('2026-12-05 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptLogoAnswer($plaid);
        $this->linkPollable($user, $plaid, 'logo', 'ins_logo');
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $logos = $bridge->payloadsFor('plaid_institution_logos');
        $this->assertCount(1, $logos, 'the institution logo is published once');
        $row = $logos[0]['tableData'];
        $this->assertSame(DeterministicId::institutionLogo($user->id, 'ins_logo'), $row['id']);
        $this->assertSame($user->id, $row['user_id']);
        $this->assertSame('ins_logo', $row['institution_id']);
        $this->assertSame(DB::table('plaid_institution_logos')->value('served_id'), $row['served_id']);
        $this->assertNotSame('', (string) $row['data'], 'the picture travels so a peer can serve it');
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'access_token'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $bridge->allPayloadText(), "no bridge payload carries {$forbidden}");
        }
    }

    #[Test]
    public function merchant_logos_and_their_pictures_are_never_published(): void
    {
        $bridge = $this->enableRecordingBridge();
        $image = new \ClarionApp\PlaidIntegration\Models\PlaidLogoImage();
        $image->forceFill([
            'content_sha256' => hash('sha256', 'p'), 'format' => 'png', 'width' => 8, 'height' => 8, 'byte_size' => 3, 'data' => 'abc',
        ])->save();
        $merchant = new \ClarionApp\PlaidIntegration\Models\PlaidMerchantLogo();
        $merchant->forceFill(['url' => 'https://logos.example.test/a.png', 'status' => 'stored', 'attempts' => 1, 'image_id' => $image->id])->save();
        $merchant->forceFill(['status' => 'unavailable'])->save();

        $this->assertSame(1, DB::table('plaid_logo_images')->count(), 'premise: both rows were written through the models');
        $this->assertSame(1, DB::table('plaid_merchant_logos')->count());
        $streams = $bridge->streams();
        $this->assertNotContains('plaid_merchant_logos', $streams);
        $this->assertNotContains('plaid_logo_images', $streams);
        $this->assertSame([], $bridge->published, 'nothing at all was published');
    }

    #[Test]
    public function a_failing_logo_publish_leaves_the_institution_write_and_the_result_unchanged_and_the_next_check_keeps_the_logo(): void
    {
        $this->travelTo('2026-12-05 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptLogoAnswer($plaid);
        $this->linkPollable($user, $plaid, 'fail', 'ins_fail');
        $spy = new class extends \Tests\Support\RecordingMultiChain {
            public bool $failLogos = true;

            public function publish($stream, $key, $value)
            {
                if ($this->failLogos && $stream === 'plaid_institution_logos') {
                    throw new \RuntimeException('the chain is down');
                }

                return parent::publish($stream, $key, $value);
            }
        };
        $this->app->singleton('multichain', fn () => $spy);
        \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);

        $this->assertSame(0, Artisan::call('plaid:check-health'), 'the command still succeeds');

        $institution = DB::table('plaid_institutions')->where('user_id', $user->id)->first();
        $this->assertNotNull($institution, 'the institution write stays');
        $this->assertSame('First Platypus Bank', $institution->name);
        $this->assertNotSame([], $spy->payloadsFor('plaid_institutions'), 'and it was published');

        // The bridge is back a day later: the logo is kept then.
        $spy->failLogos = false;
        $this->travelTo(\Illuminate\Support\Carbon::now()->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, DB::table('plaid_institution_logos')->count(), 'the next daily check keeps the logo');
        $this->assertCount(1, $spy->payloadsFor('plaid_institution_logos'));
    }
}
