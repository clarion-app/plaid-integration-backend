<?php

namespace Tests\Feature\Bridge;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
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
    use \Tests\Feature\Concerns\FetchesFromBank, \Tests\Feature\Concerns\ReadsRealtimeBalance;
    use \Tests\Feature\Concerns\ChecksRecurring;
    use \Tests\Feature\Concerns\ChecksLiabilities, \Tests\Feature\Concerns\ChecksInvestments {
        \Tests\Feature\Concerns\ChecksLiabilities::linkSnapshot insteadof \Tests\Feature\Concerns\ChecksInvestments;
        \Tests\Feature\Concerns\ChecksLiabilities::linkKeyOfToken insteadof \Tests\Feature\Concerns\ChecksInvestments;
    }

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

    // ------------------------------------------------------------ spec 142 (T079)

    /** @return list<string> every key at every depth of every published plaid_accounts payload */
    private function accountPayloadKeys(RecordingMultiChain $bridge): array
    {
        $keys = [];
        foreach ($bridge->payloadsFor('plaid_accounts') as $entry) {
            array_walk_recursive($entry, function ($value, $key) use (&$keys) {
                $keys[] = (string) $key;
            });
            $stack = [$entry];
            while ($stack) {
                $node = array_pop($stack);
                foreach ($node as $key => $value) {
                    $keys[] = (string) $key;
                    if (is_array($value)) {
                        $stack[] = $value;
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    private function assertAccountPayloadsAreClean(RecordingMultiChain $bridge, string $when): void
    {
        $keys = $this->accountPayloadKeys($bridge);
        $this->assertContains('balance_realtime_at', $keys, "premise ({$when}): the published account carries the mark column");
        foreach (['balance_read', 'baseline_current', 'baseline_available'] as $forbidden) {
            $this->assertNotContains($forbidden, $keys, "no published plaid_accounts payload carries {$forbidden} ({$when})");
        }
    }

    /** The last plaid_accounts payload published for one account, or null. */
    private function lastAccountPayload(RecordingMultiChain $bridge, string $plaidAccountId): ?array
    {
        $id = $this->accountId($plaidAccountId);
        $found = null;
        foreach ($bridge->payloadsFor('plaid_accounts') as $entry) {
            if (($entry['tableData']['id'] ?? null) === $id) {
                $found = $entry['tableData'];
            }
        }

        return $found;
    }

    #[Test]
    public function a_reading_publishes_the_account_with_its_mark_and_no_payload_ever_carries_the_reading_row_or_its_baselines(): void
    {
        $this->setUpBalanceLink();
        $bridge = $this->enableRecordingBridge();

        // After a reading.
        $this->readBalance('acc-2', 400.5, 599.5);
        $payload = $this->lastAccountPayload($bridge, 'acc-2');
        $this->assertNotNull($payload, 'premise: the reading published the account');
        $this->assertSame('400.5000', $payload['current_balance']);
        $this->assertArrayHasKey('balance_realtime_at', $payload, 'the mark column replicates with the account');
        $this->assertNotNull($payload['balance_realtime_at'], 'the mark replicates with the account');
        $this->assertTrue(\Illuminate\Support\Carbon::parse($payload['balance_realtime_at'])->equalTo(\Illuminate\Support\Carbon::now()), 'and carries the reading time');
        $this->assertAccountPayloadsAreClean($bridge, 'after a reading');

        // After a list that eager-loads the reading rows, and then a download that saves the account.
        $this->itemJson();
        $this->downloadCard($bridge, 300.0, 280.0, 'the cache moved somewhere else');
        $moved = $this->lastAccountPayload($bridge, 'acc-2');
        $this->assertSame('300.0000', $moved['current_balance']);
        $this->assertArrayHasKey('balance_realtime_at', $moved);
        $this->assertNull($moved['balance_realtime_at'], 'the mark is cleared in the published payload');
    }

    /** One later download of the card account, then the clean-payload check on everything published so far. */
    private function downloadCard(RecordingMultiChain $bridge, float $cardCurrent, float $cardAvailable, string $when): void
    {
        $before = count($bridge->payloadsFor('plaid_accounts'));
        $this->itemJson();
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-bridge-'.$before.'-'.$cardCurrent)],
            $this->balanceAccounts(110.0, 100.0, $cardCurrent, $cardAvailable));
        $this->itemJson();
        $this->assertAccountPayloadsAreClean($bridge, 'after a download: '.$when);
    }

    #[Test]
    public function a_download_of_a_marked_account_publishes_clean_payloads_in_each_of_the_three_cases(): void
    {
        $this->setUpBalanceLink();
        $bridge = $this->enableRecordingBridge();
        $this->readBalance('acc-2', 400.5, 599.5); // the cache said 250.0 / 750.0
        $bridge->reset();

        // C = B: Plaid's cache has not moved: nothing is written, nothing published.
        $this->downloadCardQuietly($bridge, 250.0, 750.0);
        $this->assertSame([], $bridge->payloadsFor('plaid_accounts'), 'C = B publishes nothing');

        // C = R: the cache caught up with the reading: only the baseline moves, nothing published.
        $this->downloadCardQuietly($bridge, 400.5, 599.5);
        $this->assertSame([], $bridge->payloadsFor('plaid_accounts'), 'C = R publishes nothing');

        // C other: the cache moved: the account is published with the mark cleared, and still no reading row.
        $this->downloadCard($bridge, 300.0, 280.0, 'C is another pair');
        $payload = $this->lastAccountPayload($bridge, 'acc-2');
        $this->assertNotNull($payload, 'the changed account is published');
        $this->assertSame('300.0000', $payload['current_balance']);
        $this->assertArrayHasKey('balance_realtime_at', $payload);
        $this->assertNull($payload['balance_realtime_at']);
    }

    private function downloadCardQuietly(RecordingMultiChain $bridge, float $cardCurrent, float $cardAvailable): void
    {
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-quiet-'.$cardCurrent)],
            $this->balanceAccounts(110.0, 100.0, $cardCurrent, $cardAvailable));
        $this->itemJson();
    }

    #[Test]
    public function the_three_new_tables_the_token_the_keys_and_a_stand_in_echo_never_reach_the_bridge(): void
    {
        $this->setUpBalanceLink();
        $bridge = $this->enableRecordingBridge();
        $echo = 'Plaid stand-in rejected '.self::SENTINEL_SECRET.' for '.self::SENTINEL_ACCESS_TOKEN;
        $this->plaid->route('/transactions/refresh', PlaidResponses::error('INVALID_REQUEST', 'INVALID_FIELD', $echo, 400, $echo));
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/bank-fetch'))->assertStatus(200);
        $this->plaid->route(self::BALANCE_PATH, PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', $echo, 500, $echo));
        $this->requestReading('acc-1');
        $this->travel(5)->seconds();
        $this->runReadingJob();
        $this->travel(6)->minutes();
        $this->readBalance('acc-2', 400.5, 599.5);
        $this->assertNotSame([], $bridge->published, 'premise: something was published');

        $tables = array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published));
        $this->assertSame([], array_values(array_diff($tables, ['plaid_items', 'plaid_accounts', 'plaid_transactions'])), 'only the three bridged tables publish');
        $this->assertSame([], array_values(array_diff($bridge->streams(), self::BRIDGED)));
        foreach (['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos'] as $table) {
            $this->assertNotContains($table, $tables, "{$table} is never published");
            $this->assertNotContains($table, $bridge->streams());
        }
        $text = $bridge->allPayloadText();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'access_token', 'Plaid stand-in rejected', 'attempt_id', 'baseline_'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    #[Test]
    public function a_fetch_that_finds_nothing_publishes_nothing_beyond_what_its_downloads_publish(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $bridge = $this->enableRecordingBridge();

        $this->acceptFetch();
        $queued = $this->sweepMinutes(20);

        $this->assertSame([1, 3, 6, 10, 15], $queued, 'premise: all five checks ran');
        $this->assertSame('nothing_new', $this->bankFetchJson()['outcome']);
        $this->assertSame([], $bridge->streams(), 'the request, its five checks and its end published nothing');
    }

    /** @var list<string> keys no published stream or item row may carry: loaded relations */
    private const RELATION_KEYS = [
        'item', 'account', 'accounts', 'recurring_check', 'recurringCheck', 'sync_state', 'syncState', 'secret',
        'action_memos', 'actionMemos', 'transactions', 'streams', 'recurring_streams',
    ];

    /** Every key at any depth of one published payload. */
    private function allKeys(array $payload): array
    {
        $keys = [];
        array_walk_recursive($payload, function ($value, $key) use (&$keys) {
            $keys[] = (string) $key;
        });
        // array_walk_recursive skips the keys of nested arrays themselves.
        $walk = function (array $level) use (&$walk, &$keys) {
            foreach ($level as $key => $value) {
                $keys[] = (string) $key;
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($payload);

        return array_values(array_unique($keys));
    }

    private function stream(string $id, array $overrides = []): array
    {
        return PlaidResponses::stream($overrides + ['stream_id' => $id, 'account_id' => 'acc-1', 'description' => 'BRIDGE '.$id, 'transaction_ids' => ['tx-1', 'tx-2']]);
    }

    /** A link with held transactions, a bridge that records, and Plaid answering two streams (and one ignored extra field each). */
    private function recurringBridgeLink(): array
    {
        $this->travelTo('2026-12-05 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, $this->transactions(), $this->accounts());
        $this->answerStreams($plaid, [$this->stream('BR-IN')], [$this->stream('BR-OUT', ['merchant_name' => 'Bridge Out'])]);
        $bridge = $this->enableRecordingBridge();

        return [$user, $plaid, $itemId, $bridge];
    }

    #[Test]
    public function after_a_successful_check_the_streams_publish_with_a_string_for_transaction_ids_and_no_relation_and_the_item_with_its_received_time(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->recurringBridgeLink();

        $this->assertSame(0, Artisan::call('plaid:check-recurring'));

        $this->assertCount(1, $plaid->bodiesFor('/transactions/recurring/get'), 'premise: Plaid was asked');
        $streamPayloads = $bridge->payloadsFor('plaid_recurring_streams');
        $this->assertNotSame([], $streamPayloads, 'the streams are published');
        $this->assertEqualsCanonicalizing(
            [DeterministicId::recurringStream($user->id, 'BR-IN'), DeterministicId::recurringStream($user->id, 'BR-OUT')],
            array_values(array_unique(array_column(array_column($streamPayloads, 'tableData'), 'id'))),
            'with their deterministic ids'
        );
        foreach ($streamPayloads as $entry) {
            $data = $entry['tableData'];
            $this->assertIsString($data['transaction_ids'], 'transaction_ids is a string, never an array');
            $this->assertSame(['tx-1', 'tx-2'], json_decode($data['transaction_ids'], true));
            foreach ($data as $key => $value) {
                $this->assertFalse(is_array($value), "{$key} is not an array in a published stream");
            }
            $this->assertSame([], array_values(array_intersect($this->allKeys($data), self::RELATION_KEYS)), 'no relation key rides along');
        }

        $itemPayloads = array_values(array_filter($bridge->payloadsFor('plaid_items'), fn (array $e) => ($e['tableData']['id'] ?? null) === $itemId));
        $this->assertNotSame([], $itemPayloads, 'the item is published');
        $last = end($itemPayloads)['tableData'];
        $this->assertArrayHasKey('recurring_received_at', $last);
        $this->assertNotNull($last['recurring_received_at'], 'carrying the time the streams were received');
        foreach ($itemPayloads as $entry) {
            foreach ($entry['tableData'] as $key => $value) {
                $this->assertFalse(is_array($value), "{$key} is not an array in a published item");
            }
            $this->assertSame([], array_values(array_intersect($this->allKeys($entry['tableData']), self::RELATION_KEYS)), 'the item carries no relation key');
        }

        $tables = array_values(array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published)));
        $this->assertSame([], array_values(array_diff($tables, ['plaid_items', 'plaid_recurring_streams'])), 'nothing else publishes');
        $text = $bridge->allPayloadText();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'access_token', 'req-recurring-get-1', 'Transfer', 'is_user_modified', 'updated_datetime'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    #[Test]
    public function the_check_row_the_memo_and_the_change_counter_are_never_published_not_after_a_failure_and_not_after_reading_everything(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->recurringBridgeLink();
        // A second link whose answer is "recurring is not available": a memo-producing failure.
        $this->linkForRecurring($user, $plaid, 'memo');
        $this->answerStreamsWith($plaid, function (array $body) {
            return ($body['access_token'] ?? '') === $this->accessTokenFor('memo')
                ? PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT', null, 400)
                : PlaidResponses::recurringGet([$this->stream('BR-IN')], [$this->stream('BR-OUT')]);
        });
        $bridge->reset();

        $this->assertSame(0, Artisan::call('plaid:check-recurring'));
        $this->assertSame(2, DB::table('plaid_recurring_checks')->count(), 'premise: both links have a check row');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('action', 'recurring_streams')->count(), 'premise: the failure left a memo');
        $this->assertGreaterThan(0, (int) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('transactions_change_seq'), 'premise: the download counted a change');

        // Read everything through the routes, which eager-load the check, the memo and the sync state.
        $this->actingAs($user, 'api')->getJson($this->api('/recurring'))->assertOk();
        $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        foreach (DB::table('plaid_recurring_streams')->pluck('id') as $id) {
            $this->actingAs($user, 'api')->getJson($this->api('/recurring/'.$id))->assertOk();
        }

        $tables = array_values(array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published)));
        foreach (['plaid_recurring_checks', 'plaid_action_memos', 'plaid_item_sync_states'] as $table) {
            $this->assertNotContains($table, $tables, "{$table} is never published");
            $this->assertNotContains($table, $bridge->streams());
        }
        $this->assertSame([], array_values(array_diff($bridge->streams(), ['plaid_items', 'plaid_recurring_streams'])));
        foreach ($bridge->published as $published) {
            $keys = $this->allKeys($published['entry'] ?? []);
            foreach (['transactions_change_seq', 'seen_change_seq', 'claimed_change_seq', 'outcome', 'retry_at', 'requested_at'] as $perNode) {
                $this->assertNotContains($perNode, $keys, "no published row carries the per-node column {$perNode}");
            }
        }
    }

    #[Test]
    public function an_answer_that_changes_nothing_publishes_no_stream_again(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->recurringBridgeLink();
        $this->assertSame(0, Artisan::call('plaid:check-recurring'));
        $this->assertNotSame([], $bridge->payloadsFor('plaid_recurring_streams'), 'premise: the first answer published the streams');

        // A download that changes a row, then the hour: Plaid is asked again and answers the same streams.
        $this->travel(1)->minutes();
        $this->syncAgain($itemId, $plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', amount: 5)], nextCursor: 'cursor-br-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $this->accounts());
        $this->travel(61)->minutes();
        $bridge->reset();

        $this->assertSame(0, Artisan::call('plaid:check-recurring'));

        $this->assertCount(2, $plaid->bodiesFor('/transactions/recurring/get'), 'premise: Plaid was asked a second time');
        $this->assertSame([], $bridge->payloadsFor('plaid_recurring_streams'), 'the same streams are not published again');
        $this->assertSame([], array_values(array_diff($bridge->streams(), ['plaid_items'])), 'only the received time moves');
    }

    // ---- liability detail (spec 144 G23, FR-027) ---------------------------

    /** The last payload of each published row of $stream, by row id. */
    private function lastPayloadsById(RecordingMultiChain $bridge, string $stream): array
    {
        $last = [];
        foreach ($bridge->payloadsFor($stream) as $entry) {
            $last[(string) ($entry['tableData']['id'] ?? '')] = $entry['tableData'];
        }

        return $last;
    }

    /** A link with a card and a student loan, consented through a health check, a recording bridge, and the card and loan answered. */
    private function liabilityBridgeLink(): array
    {
        $this->travelTo('2026-12-06 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $itemId = $this->linkAccountsLink($user, $plaid, 'lb', [['card', 'credit', 'credit card'], ['student', 'loan', 'student']]);
        $bridge = $this->enableRecordingBridge();
        $this->grantByHealthCheck($plaid);
        $this->answerLiabilities($plaid, PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-lb-card')],
            student: [PlaidResponses::studentLiability('acc-lb-student')],
        ));

        return [$user, $plaid, $itemId, $bridge];
    }

    /** Every published liability payload is scalar, has no relation key and carries aprs as a string. */
    private function assertLiabilityPayloadsAreClean(RecordingMultiChain $bridge, string $userId, string $itemId, string $when): array
    {
        $published = $this->lastPayloadsById($bridge, 'plaid_liabilities');
        $this->assertEqualsCanonicalizing(
            [DeterministicId::liability($userId, 'acc-lb-card'), DeterministicId::liability($userId, 'acc-lb-student')],
            array_keys($published),
            "{$when}: both rows are published, with their deterministic ids"
        );
        foreach ($bridge->payloadsFor('plaid_liabilities') as $entry) {
            $data = $entry['tableData'];
            $this->assertArrayHasKey('aprs', $data);
            $this->assertIsString($data['aprs'], "{$when}: aprs is a string, never an array");
            foreach ($data as $key => $value) {
                $this->assertFalse(is_array($value), "{$when}: {$key} is not an array in a published liability");
            }
            $this->assertSame([], array_values(array_intersect($this->allKeys($data), self::RELATION_KEYS)), "{$when}: no relation key rides along");
            $this->assertSame($userId, $data['user_id']);
            $this->assertSame($itemId, $data['plaid_item_id']);
        }
        // The stored column itself is the JSON list, not a JSON string holding one.
        foreach (DB::table('plaid_liabilities')->pluck('aprs') as $stored) {
            $decoded = json_decode((string) $stored, true);
            $this->assertIsArray($decoded, "{$when}: the stored aprs decodes to a list");
            $this->assertTrue(array_is_list($decoded), "{$when}: the stored aprs is a list");
        }

        return $published;
    }

    #[Test]
    public function after_a_successful_check_and_after_a_later_one_the_liabilities_publish_with_aprs_as_a_string_and_the_item_with_its_record_as_a_string(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->liabilityBridgeLink();

        $this->assertSame(0, $this->runLiabilityCheck());

        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: Plaid was asked');
        $published = $this->assertLiabilityPayloadsAreClean($bridge, (string) $user->id, $itemId, 'first check');
        $card = $published[DeterministicId::liability((string) $user->id, 'acc-lb-card')];
        $this->assertGreaterThanOrEqual(2, count(json_decode($card['aprs'], true)), 'premise: it carries the APR entries');

        $items = $this->lastPayloadsById($bridge, 'plaid_items');
        $this->assertArrayHasKey($itemId, $items, 'the item is published');
        $this->assertArrayHasKey('consented_products', $items[$itemId]);
        $this->assertIsString($items[$itemId]['consented_products'], 'the record is a string');
        $this->assertSame('liabilities,transactions', $items[$itemId]['consented_products']);
        foreach ($bridge->payloadsFor('plaid_items') as $entry) {
            foreach ($entry['tableData'] as $key => $value) {
                $this->assertFalse(is_array($value), "{$key} is not an array in a published item");
            }
            $this->assertSame([], array_values(array_intersect($this->allKeys($entry['tableData']), self::RELATION_KEYS)), 'the item carries no relation key');
        }

        // The routine check a day later updates the rows that are already stored: rows read back from the table.
        $bridge->reset();
        $this->travel(25)->hours();
        $this->assertSame(0, $this->runLiabilityCheck());
        $this->assertCount(2, $this->liabilityRequests($plaid), 'premise: Plaid was asked again');
        $this->assertCount(2, $bridge->payloadsFor('plaid_liabilities'), 'premise: both stored rows were published again');
        $this->assertLiabilityPayloadsAreClean($bridge, (string) $user->id, $itemId, 'second check');
    }

    #[Test]
    public function an_institution_published_after_a_health_check_carries_supports_liabilities_as_a_boolean_or_null(): void
    {
        $this->travelTo('2026-12-06 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkAccountsLink($user, $plaid, 'inst', [['card', 'credit', 'credit card']]);
        $bridge = $this->enableRecordingBridge();

        $this->grantByHealthCheck($plaid, institutionProducts: ['liabilities', 'transactions']);
        $this->assertNotSame([], $bridge->payloadsFor('plaid_institutions'), 'premise: the institution was published');
        foreach ($bridge->payloadsFor('plaid_institutions') as $entry) {
            $this->assertArrayHasKey('supports_liabilities', $entry['tableData']);
            $this->assertTrue($entry['tableData']['supports_liabilities'], 'true, as a boolean, when the institution lists the product');
            $this->assertIsBool($entry['tableData']['supports_liabilities']);
        }
    }

    #[Test]
    public function the_check_row_the_consent_step_the_keys_refusal_and_the_memo_are_never_published_nor_any_secret_or_stand_in_echo(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->liabilityBridgeLink();
        $echo = 'ECHO-'.self::SENTINEL_SECRET.'-'.self::SENTINEL_ACCESS_TOKEN;

        // A link made before the feature, which completes the consent step.
        $step = $this->linkAccountsLink($user, $plaid, 'step', [['card', 'credit', 'credit card']]);
        $this->predateLiabilities($step);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate('link-sandbox-bridge-consent'));
        $plaid->routeAlways('/item/get', fn (\Psr\Http\Message\RequestInterface $request) => PlaidResponses::itemGet(
            lastSuccess: '2026-12-06T08:00:00Z',
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $bridge->reset();

        $this->actingAs($user, 'api')->postJson($this->api('/link-token'), ['item_id' => $step, 'mode' => 'consent', 'product' => 'liabilities'])->assertOk();
        $this->actingAs($user, 'api')->postJson($this->api('/items/'.$step.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities'])->assertOk();
        $this->assertSame(1, DB::table('plaid_consent_steps')->where('plaid_item_id', $step)->count(), 'premise: the step has a row');
        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $step)->value('consented_products'), 'premise: the consent completed');

        // A memo-producing failure on a third link, and a keys refusal for a new link's token.
        $memo = $this->linkAccountsLink($user, $plaid, 'memo', [['card', 'credit', 'credit card']]);
        $this->recordConsent([$memo]);
        $this->answerLiabilitiesWith($plaid, fn (array $body) => ($body['access_token'] ?? '') === $this->accessTokenFor('memo')
            ? PlaidResponses::error('INVALID_REQUEST', 'PRODUCTS_NOT_SUPPORTED', $echo, 400, $echo)
            : PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-lb-card')], student: [PlaidResponses::studentLiability('acc-lb-student')]));
        $this->travel(25)->hours();
        $this->assertSame(0, $this->runLiabilityCheck());
        $this->assertSame(1, DB::table('plaid_action_memos')->where('action', 'liabilities')->count(), 'premise: the failure left a memo');
        $plaid->route('/link/token/create', PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT', $echo, 400, $echo), PlaidResponses::linkTokenCreate('link-sandbox-bridge-new'));
        $this->actingAs($user, 'api')->postJson($this->api('/link-token'), [])->assertOk();
        $this->assertSame(1, DB::table('plaid_product_refusals')->count(), 'premise: the keys refusal is remembered');
        $this->assertSame(3, DB::table('plaid_liability_checks')->count(), 'premise: every link has a check row');

        // Read everything through the routes, which eager-load the check, the steps, the memos and the sync state.
        $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        foreach ([$itemId, $step, $memo] as $id) {
            $this->actingAs($user, 'api')->getJson($this->api('/items/'.$id))->assertOk();
        }

        $this->assertNotSame([], $bridge->published, 'premise: something was published');
        foreach (['plaid_liability_checks', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_sync_states'] as $table) {
            $this->assertNotContains($table, $bridge->streams(), "{$table} is never published");
        }
        $this->assertSame([], array_values(array_diff(array_unique($bridge->streams()), ['plaid_items', 'plaid_accounts', 'plaid_transactions', 'plaid_liabilities', 'plaid_institutions'])));
        foreach ($bridge->published as $published) {
            $keys = $this->allKeys($published['entry'] ?? []);
            foreach (['attempt_id', 'confirm_attempts', 'claimed_at', 'outcome', 'retry_at', 'requested_at', 'confirm_started_at'] as $perNode) {
                $this->assertNotContains($perNode, $keys, "no published row carries the per-node column {$perNode}");
            }
        }
        $text = $bridge->allPayloadText();
        foreach ([
            self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'access_token', 'ECHO-', $echo,
            'SENTINEL-STUDENT-ACCOUNT-NUMBER', 'SENTINEL-MORTGAGE-ACCOUNT-NUMBER', 'account_number',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    // ---- investments (spec 145 G5, G25, FR-030) -------------------------------

    /** @var list<string> keys no published investment row may carry: loaded relations */
    private const INVESTMENT_RELATION_KEYS = [
        'item', 'account', 'accounts', 'sync_state', 'syncState', 'secret', 'security', 'securities', 'investment_check',
        'investmentCheck', 'investment_accounts', 'investmentAccounts', 'investment_receipts', 'investmentReceipts',
        'investment_transactions', 'investmentTransactions', 'receipt', 'receipts', 'action_memos', 'actionMemos', 'consent_steps', 'consentSteps',
    ];

    /** @var list<array> the entries the transactions answer serves */
    private array $investmentEntries = [];

    /** A link with investment accounts, the bridge recording from before the link exists, consent recorded, the answers scripted; nothing checked yet. */
    private function investmentBridgeLink(): array
    {
        $this->travelTo('2026-12-06 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkWithInvestmentAccounts($user, $plaid);
        $this->grantInvestmentsByHealthCheck($plaid);
        $this->investmentEntries = [
            PlaidResponses::investmentTransaction('itx-a', 'acc-brokerage', 'sec-fund', '2026-12-05'),
            PlaidResponses::investmentTransaction('itx-b', 'acc-brokerage', 'sec-cash', '2026-12-04', ['type' => 'cash', 'subtype' => 'dividend', 'amount' => -12.25]),
            PlaidResponses::investmentTransaction('itx-c', 'acc-401k', 'sec-fund', '2026-12-03'),
        ];
        $this->answerHoldings($plaid, $this->fullHoldingsAnswer());
        $this->answerInvestmentEntries($plaid, fn () => $this->investmentEntries);

        return [$user, $plaid, $itemId, $bridge];
    }

    #[Test]
    public function every_published_investment_row_carries_only_scalars_the_holdings_as_a_json_string_and_the_stored_column_is_a_list(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->investmentBridgeLink();
        $bridge->reset();

        $this->assertSame(0, $this->runInvestmentCheck());

        $this->assertCount(2, $this->investmentRequests($plaid), 'premise: Plaid was asked for holdings and transactions');
        $streams = ['plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions'];
        foreach ($streams as $stream) {
            $payloads = $bridge->payloadsFor($stream);
            $this->assertNotSame([], $payloads, "premise: {$stream} was published");
            foreach ($payloads as $entry) {
                $this->assertSame($stream, $entry['tableName']);
                foreach ($entry['tableData'] as $key => $value) {
                    $this->assertTrue($value === null || is_scalar($value), "{$stream}.{$key} is a scalar or null, never an array or object");
                }
                $this->assertSame([], array_values(array_intersect($this->allKeys($entry['tableData']), self::INVESTMENT_RELATION_KEYS)), "{$stream}: no relation key rides along");
                $this->assertSame((string) $user->id, $entry['tableData']['user_id']);
            }
        }

        $published = $this->lastPayloadsById($bridge, 'plaid_investment_accounts');
        $this->assertCount(3, $published, 'the three investment accounts');
        foreach ($published as $id => $data) {
            $this->assertArrayHasKey('holdings', $data);
            $this->assertIsString($data['holdings'], 'the holdings are a JSON string');
            $decoded = json_decode($data['holdings'], true);
            $this->assertIsArray($decoded, 'which decodes to a list, not to another string');
            $this->assertTrue(array_is_list($decoded));
            $this->assertSame($itemId, $data['plaid_item_id']);
            $this->assertSame($data['holdings'], (string) DB::table('plaid_investment_accounts')->where('id', $id)->value('holdings'), 'and it is the stored text itself');
        }
        // The stored column read raw is the list, not a JSON string holding one (the spec 144 lesson).
        foreach (DB::table('plaid_investment_accounts')->pluck('holdings') as $stored) {
            $list = json_decode((string) $stored, true);
            $this->assertIsArray($list, 'the stored holdings decode to a list');
            $this->assertTrue(array_is_list($list));
        }
        $brokerage = $published[DeterministicId::investmentAccount((string) $user->id, 'acc-brokerage')];
        $this->assertCount(4, json_decode($brokerage['holdings'], true), 'the brokerage\'s four positions are all in the one string');
        foreach ($bridge->payloadsFor('plaid_investment_transactions') as $entry) {
            $this->assertSame($itemId, $entry['tableData']['plaid_item_id']);
        }
    }

    #[Test]
    public function one_changed_holdings_replacement_is_one_investment_account_publish_carrying_the_whole_new_list(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->investmentBridgeLink();
        $this->assertSame(0, $this->runInvestmentCheck());
        $this->assertCount(3, $bridge->payloadsFor('plaid_investment_accounts'), 'premise: the first check published the three accounts');
        $bridge->reset();

        // A day later the brokerage has sold its cash position; the other two accounts are as they were.
        $changed = $this->fullHoldingsAnswer();
        $changed['body']['holdings'] = array_values(array_filter($changed['body']['holdings'], fn (array $h) => $h['security_id'] !== 'sec-cash'));
        $this->answerHoldings($plaid, $changed);
        $this->travel(25)->hours();
        $this->assertSame(0, $this->runInvestmentCheck());

        $accounts = $bridge->payloadsFor('plaid_investment_accounts');
        $this->assertCount(1, $accounts, 'one publish for the whole replacement, not one per position');
        $data = $accounts[0]['tableData'];
        $this->assertSame(DeterministicId::investmentAccount((string) $user->id, 'acc-brokerage'), $data['id'], 'the brokerage');
        $list = json_decode($data['holdings'], true);
        $this->assertCount(3, $list, 'carrying the whole new list: three positions are left');
        $this->assertSame(3, (int) $data['holdings_count']);
        $this->assertNotContains(DeterministicId::security((string) $user->id, 'sec-cash'), array_column($list, 'security_id'), 'the sold position is gone from it');
        $this->assertSame($data['holdings'], (string) DB::table('plaid_investment_accounts')->where('id', $data['id'])->value('holdings'));
    }

    #[Test]
    public function an_institution_published_by_a_health_check_carries_supports_investments_as_a_boolean_or_null(): void
    {
        $this->travelTo('2026-12-06 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkWithInvestmentAccounts($user, $plaid);
        $bridge = $this->enableRecordingBridge();

        // The institution gives no list of its products: the flag stays null, and is published as null.
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(), consentedProducts: ['transactions']));
        $plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(omit: ['institution.products']));
        $this->runHealthCheck();
        $published = $bridge->payloadsFor('plaid_institutions');
        $this->assertNotSame([], $published, 'premise: the institution was published');
        foreach ($published as $entry) {
            // A flag that was never set is not an attribute of the new row, so the key is left out; the peer's insert leaves its column null. It is never false.
            if (array_key_exists('supports_investments', $entry['tableData'])) {
                $this->assertNull($entry['tableData']['supports_investments'], 'null, not false, when nothing was said');
            }
            $this->assertNotSame(false, $entry['tableData']['supports_investments'] ?? null, 'never false when nothing was said');
        }

        // Later it lists the product: a boolean.
        $bridge->reset();
        $this->travel(10)->days();
        $this->grantInvestmentsByHealthCheck($plaid);
        $published = $bridge->payloadsFor('plaid_institutions');
        $this->assertNotSame([], $published, 'premise: the institution was published again');
        foreach ($published as $entry) {
            $this->assertSame(true, $entry['tableData']['supports_investments'], 'true, as a boolean, when the institution lists the product');
        }
    }

    #[Test]
    public function the_check_row_the_owner_lock_the_consent_step_and_every_secret_stay_off_the_bridge_through_a_check_and_a_consent_step(): void
    {
        [$user, $plaid, $itemId, $bridge] = $this->investmentBridgeLink();
        $echo = 'ECHO-'.self::SENTINEL_SECRET.'-'.self::SENTINEL_ACCESS_TOKEN;
        $this->assertSame(0, $this->runInvestmentCheck());

        // A link from before the feature takes the consent step.
        $step = $this->linkInvestmentsLink($user, $plaid, 'step', [['brokerage', 'investment', 'brokerage']]);
        $this->predateInvestments($step, allowEmpty: true);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate('link-sandbox-bridge-investments'));
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(lastSuccess: '2026-12-06T08:00:00Z', consentedProducts: ['investments', 'transactions']));
        $this->assertSame('granted', $this->completeConsent($user, $step, 'investments')->json('consent.outcome'), 'premise: the step was granted');

        // A failed answer leaves a memo, carrying the echoed words.
        $plaid->routeAlways(self::HOLDINGS_PATH, fn () => PlaidResponses::error('INVALID_REQUEST', 'PRODUCTS_NOT_SUPPORTED', $echo, 400, $echo));
        $this->travel(25)->hours();
        $this->assertSame(0, $this->runInvestmentCheck());
        $this->assertGreaterThan(0, DB::table('plaid_action_memos')->where('action', 'investments')->count(), 'premise: a failure left a memo');
        $this->assertGreaterThan(0, DB::table('plaid_investment_checks')->count(), 'premise: the check rows exist');
        $this->assertGreaterThan(0, DB::table('plaid_investment_owner_locks')->count(), 'premise: the owner lock row exists');

        $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        $this->actingAs($user, 'api')->getJson($this->api('/investments'))->assertOk();

        $this->assertNotSame([], $bridge->published, 'premise: something was published');
        foreach (['plaid_investment_checks', 'plaid_investment_owner_locks', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_sync_states', 'plaid_credentials', 'plaid_item_secrets'] as $table) {
            $this->assertNotContains($table, $bridge->streams(), "{$table} is never published");
        }
        $this->assertSame([], array_values(array_diff(array_unique($bridge->streams()), ['plaid_items', 'plaid_accounts', 'plaid_transactions', 'plaid_institutions', 'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions'])), 'only the bridged streams');
        foreach ($bridge->published as $published) {
            $keys = $this->allKeys($published['entry'] ?? []);
            foreach (['attempt_id', 'recent_requests', 'next_offset', 'window_start', 'window_end', 'window_total', 'seen_count', 'incomplete_reads', 'holdings_outcome', 'transactions_outcome', 'locked_at', 'confirm_attempts', 'claimed_at'] as $perNode) {
                $this->assertNotContains($perNode, $keys, "no published row carries the per-node column {$perNode}");
            }
        }
        $text = $bridge->allPayloadText();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'access_token', 'ECHO-', $echo,
            'SENTINEL-SECURITY-SUBTYPE', 'SENTINEL-ISIN', 'SENTINEL-CUSIP', 'SENTINEL-TAX-LOT', 'SENTINEL-CANCEL-TRANSACTION', 'tax_lots', 'vested_value'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    // ---- statements -------------------------------------------------------------------------------

    /** The columns the data model gives plaid_statements, and nothing else. */
    private const STATEMENT_COLUMNS = [
        'id', 'user_id', 'plaid_item_id', 'plaid_account_id', 'plaid_statement_id', 'period_year', 'period_month', 'posted_on',
        'document_state', 'document_bytes', 'stored_at', 'created_at', 'updated_at', 'deleted_at',
    ];

    /** @var list<string> keys a relation or a per-node table would add to a published statement row */
    private const STATEMENT_FOREIGN_KEYS = [
        'item', 'account', 'user', 'download', 'downloads', 'statement_check', 'statementCheck', 'check', 'sync_state', 'syncState',
        'accounts', 'statements', 'attempt_id', 'file_name', 'file_bytes', 'download_attempt_id', 'download_statement_id', 'download_started_at',
        'download_queued_at', 'recent_requests', 'outcome', 'message', 'next_attempt_at', 'attempts', 'retry_at', 'storage_full_at',
    ];

    /**
     * A user with a link that has one checking account, consented to
     * statements, the bridge recording from before the link exists, Plaid's
     * list and documents scripted; nothing listed yet.
     *
     * @return array{0: \ClarionApp\Backend\Models\User, 1: \Tests\Support\ScriptedPlaidTransport, 2: string, 3: RecordingMultiChain}
     */
    private function statementBridgeLink(): array
    {
        $this->travelTo('2026-12-06 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkAndSync($user, $plaid, [PlaidResponses::transaction('tx-1', 'acc-1')], [PlaidResponses::account('acc-1')]);
        \ClarionApp\PlaidIntegration\Models\PlaidItem::findOrFail($itemId)->forceFill(['consented_products' => 'statements,transactions', 'consented_products_at' => Carbon::now()])->save();
        $plaid->routeAlways('/statements/list', fn () => PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-1', [
                PlaidResponses::statement('stmt-bridge-april', 4, 2026, '2026-05-01'),
                PlaidResponses::statement('stmt-bridge-march', 3, 2026, '2026-04-01'),
            ]),
        ]));
        $plaid->routeAlways('/statements/download', function ($request) {
            $bytes = PlaidResponses::statementPdf(3000, (string) (json_decode((string) $request->getBody(), true)['statement_id'] ?? ''));

            return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes), 'Plaid-Content-Hash' => hash('sha256', $bytes)], $bytes);
        });

        return [$user, $plaid, $itemId, $bridge];
    }

    /** Run the real list check, then a real worker for each queued download job. */
    private function listAndDownloadStatements(): void
    {
        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        for ($i = 0; $i < 10 && DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->count() > 0; $i++) {
            $this->workQueueOnce();
            Artisan::call('plaid:check-statements');
        }
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function every_published_statement_row_carries_only_the_data_models_columns_as_scalars_with_the_deterministic_id_and_no_relation_or_per_node_key(): void
    {
        [$user, , $itemId, $bridge] = $this->statementBridgeLink();
        $bridge->reset();

        $this->listAndDownloadStatements();

        $payloads = $bridge->payloadsFor('plaid_statements');
        $this->assertNotSame([], $payloads, 'premise: statements were published');
        foreach ($payloads as $entry) {
            $this->assertSame('plaid_statements', $entry['tableName']);
            $data = $entry['tableData'];
            $this->assertSame([], array_values(array_diff(array_keys($data), self::STATEMENT_COLUMNS)), 'no column the data model does not give');
            foreach ($data as $key => $value) {
                $this->assertTrue($value === null || is_scalar($value), "plaid_statements.{$key} is a scalar or null, never an array or object");
            }
            $this->assertSame([], array_values(array_intersect($this->allKeys($data), self::STATEMENT_FOREIGN_KEYS)), 'no relation or per-node key rides along');
            $this->assertSame(DeterministicId::statement((string) $user->id, (string) $data['plaid_statement_id']), $data['id'], 'the id is the deterministic one, never a random uuid');
            $this->assertSame($itemId, $data['plaid_item_id']);
            $this->assertSame((string) $user->id, $data['user_id']);
        }
        $last = [];
        foreach ($payloads as $entry) {
            $last[$entry['tableData']['id']] = $entry['tableData'];
        }
        $this->assertCount(2, $last, 'the two statements');
        foreach ($last as $data) {
            $this->assertSame('stored', $data['document_state'], 'the last publish of each is its stored state');
            $this->assertSame(3000, (int) $data['document_bytes']);
            $this->assertNotNull($data['stored_at']);
        }
    }

    #[Test]
    public function a_document_record_publishes_one_update_per_statement_carrying_the_stored_state_and_a_later_identical_check_publishes_nothing(): void
    {
        [, $plaid, , $bridge] = $this->statementBridgeLink();
        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        $this->assertCount(2, $bridge->payloadsFor('plaid_statements'), 'premise: the list published each statement once');
        $this->assertSame(['waiting', 'waiting'], array_column(array_column($bridge->payloadsFor('plaid_statements'), 'tableData'), 'document_state'));
        $bridge->reset();

        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $first = $bridge->payloadsFor('plaid_statements');
        $this->assertCount(1, $first, 'one document recorded, one update');
        $this->assertSame('stored', $first[0]['tableData']['document_state']);
        $this->assertSame('stmt-bridge-april', $first[0]['tableData']['plaid_statement_id'], 'the newest period came first');
        $bridge->reset();
        $this->listAndDownloadStatements();
        $this->assertCount(1, $bridge->payloadsFor('plaid_statements'), 'the other document, one more update');
        $this->assertSame('stmt-bridge-march', $bridge->payloadsFor('plaid_statements')[0]['tableData']['plaid_statement_id']);
        $bridge->reset();

        $this->travel(25)->hours();
        $this->listAndDownloadStatements();

        $this->assertCount(2, array_filter($plaid->requests(), fn (array $r) => $r['path'] === '/statements/list'), 'premise: Plaid was asked again');
        $this->assertSame([], $bridge->payloadsFor('plaid_statements'), 'an identical answer publishes nothing');
    }

    #[Test]
    public function the_check_row_the_download_row_the_store_lock_the_memo_and_every_secret_and_file_name_stay_off_the_bridge_after_a_check_a_download_and_a_failed_list(): void
    {
        [$user, $plaid, , $bridge] = $this->statementBridgeLink();
        $echo = 'ECHO-'.self::SENTINEL_SECRET.'-'.self::SENTINEL_ACCESS_TOKEN;
        $this->listAndDownloadStatements();
        $this->assertSame(2, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: both documents are stored');
        $files = DB::table('plaid_statement_downloads')->pluck('file_name')->all();
        $this->assertCount(2, $files, 'premise: the download rows name their files');

        // A failed answer leaves a memo carrying echoed words.
        $plaid->routeAlways('/statements/list', fn () => PlaidResponses::error('INVALID_REQUEST', 'PRODUCTS_NOT_SUPPORTED', $echo, 400, $echo));
        $this->travel(25)->hours();
        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        $this->assertGreaterThan(0, DB::table('plaid_action_memos')->where('action', 'statements')->count(), 'premise: the failure left a memo');
        $this->assertGreaterThan(0, DB::table('plaid_statement_checks')->count(), 'premise: the check row exists');
        $this->assertGreaterThan(0, DB::table('plaid_statement_store_locks')->count(), 'premise: the store lock row exists');

        $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        $this->actingAs($user, 'api')->getJson($this->api('/statements'))->assertOk();

        $this->assertNotSame([], $bridge->published, 'premise: something was published');
        foreach (['plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_item_sync_states', 'plaid_credentials', 'plaid_item_secrets'] as $table) {
            $this->assertNotContains($table, $bridge->streams(), "{$table} is never published");
        }
        $this->assertSame([], array_values(array_diff(array_unique($bridge->streams()), ['plaid_items', 'plaid_accounts', 'plaid_transactions', 'plaid_institutions', 'plaid_statements'])), 'only the bridged streams');
        foreach ($bridge->published as $published) {
            $keys = $this->allKeys($published['entry'] ?? []);
            foreach (['attempt_id', 'recent_requests', 'download_attempt_id', 'download_queued_at', 'file_name', 'file_bytes', 'refresh_outcome', 'refresh_unavailable_until', 'storage_full_at', 'next_attempt_at', 'retry_at'] as $perNode) {
                $this->assertNotContains($perNode, $keys, "no published row carries the per-node column {$perNode}");
            }
        }
        $text = $bridge->allPayloadText();
        $forbidden = array_merge([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'access_token', 'ECHO-', $echo, 'SENTINEL-FULL-NUMBER', '.cps', '%PDF'], $files);
        foreach ($forbidden as $word) {
            $this->assertStringNotContainsString($word, $text, "no bridge payload carries {$word}");
        }
    }

    // ---- the link's countries (spec 147 G21, R3) ------------------------------

    /**
     * Run every writer that republishes a link, one after the other, through
     * the real routes, commands and worker: a health check, a repair after a
     * login failure with the download it queues, and a product consent step.
     * Returns, per writer, the payloads published for this link.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function publishedByEachLinkWriter(User $user, \Tests\Support\ScriptedPlaidTransport $plaid, RecordingMultiChain $bridge, string $itemId, string $key): array
    {
        $published = [];
        $collect = function (string $writer) use (&$published, $bridge, $itemId): void {
            $published[$writer] = [];
            foreach ($bridge->payloadsFor('plaid_items') as $payload) {
                if (($payload['tableData']['id'] ?? null) === $itemId) {
                    $published[$writer][] = $payload['tableData'];
                }
            }
            $bridge->reset();
        };
        $accounts = [PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: $this->maskFor($key.'-card'), type: 'credit', subtype: 'credit card')];
        $bridge->reset();

        // A health check.
        $this->grantByHealthCheck($plaid, ['transactions'], ['transactions']);
        $collect('health check');

        // A repair: the login fails, the owner repairs, the queued download runs.
        $this->requestSync($itemId);
        $plaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate('link-sandbox-country-repair'));
        $this->actingAs($user, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId])->assertOk();
        $this->travel(1)->minutes();
        $this->actingAs($user, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'repair'])->assertOk();
        $collect('repair');

        // The download the repair queued.
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-country-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $accounts);
        $collect('sync');

        // A consent step.
        $this->predateLiabilities($itemId);
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $this->completeConsent($user, $itemId)->assertOk();
        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the consent completed');
        $collect('consent');

        return $published;
    }

    #[Test]
    public function a_new_link_publishes_its_countries_and_every_later_writer_republishes_them_unchanged(): void
    {
        $this->travelTo('2026-12-06 09:00:00');
        config(['plaid-integration.country_codes' => 'us, gb']);
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();

        $itemId = $this->linkAccountsLink($user, $plaid, 'cc', [['card', 'credit', 'credit card']]);

        $created = [];
        foreach ($bridge->payloadsFor('plaid_items') as $payload) {
            if (($payload['tableData']['id'] ?? null) === $itemId) {
                $created[] = $payload['tableData'];
            }
        }
        $this->assertNotSame([], $created, 'premise: the link was published');
        foreach ($created as $data) {
            $this->assertArrayHasKey('country_codes', $data, 'the link is published with its countries');
            $this->assertSame('US,GB', $data['country_codes']);
        }

        $byWriter = $this->publishedByEachLinkWriter($user, $plaid, $bridge, $itemId, 'cc');

        foreach (['health check', 'repair', 'consent'] as $writer) {
            $this->assertNotSame([], $byWriter[$writer], "premise: the {$writer} republished the link");
        }
        foreach ($byWriter as $writer => $payloads) {
            foreach ($payloads as $data) {
                $this->assertArrayHasKey('country_codes', $data, "the {$writer} republishes the countries");
                $this->assertSame('US,GB', $data['country_codes'], "the {$writer} leaves them unchanged");
            }
        }
        $this->assertSame('US,GB', DB::table('plaid_items')->where('id', $itemId)->value('country_codes'));
    }

    #[Test]
    public function a_link_that_predates_the_countries_is_never_given_a_value_by_any_writer(): void
    {
        $this->travelTo('2026-12-06 09:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkAccountsLink($user, $plaid, 'cn', [['card', 'credit', 'credit card']]);

        // The migration leaves an existing row with NULL.
        $this->assertSame(1, DB::table('plaid_items')->where('id', $itemId)->update(['country_codes' => null]));
        config(['plaid-integration.country_codes' => 'us, gb']);

        $byWriter = $this->publishedByEachLinkWriter($user, $plaid, $bridge, $itemId, 'cn');

        $this->assertNull(DB::table('plaid_items')->where('id', $itemId)->value('country_codes'), 'no writer gave the link a value');
        $total = 0;
        foreach ($byWriter as $writer => $payloads) {
            foreach ($payloads as $data) {
                $total++;
                $this->assertArrayHasKey('country_codes', $data, "the {$writer} republishes the column");
                $this->assertNull($data['country_codes'], "the {$writer} publishes NULL, not a value");
            }
        }
        $this->assertGreaterThan(0, $total, 'premise: the writers republished the link');
    }
}

