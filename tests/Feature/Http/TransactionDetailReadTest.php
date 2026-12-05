<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * GET /transactions with the stored detail (contracts/api.md §Row shape;
 * research R2, R3, R6; FR-013, FR-015, FR-016, FR-027, SC-007). Rows come
 * from the real link-and-sync path.
 */
class TransactionDetailReadTest extends TestCase
{
    use LinksInstitutions;

    private const DETAIL_KEYS = [
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'location', 'payment_meta', 'counterparties',
    ];

    private const LOCATION_KEYS = ['address', 'city', 'region', 'postal_code', 'country', 'store_number', 'lat', 'lon'];

    private const PAYMENT_META_KEYS = [
        'reference_number', 'ppd_id', 'payee', 'payer', 'by_order_of', 'payment_method', 'payment_processor', 'reason',
    ];

    private const COUNTERPARTY_KEYS = ['name', 'type', 'website', 'entity_id', 'confidence_level'];

    private User $user;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-04 10:00:00');
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1')];
    }

    private function seedRows(): void
    {
        $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-full', 'acc-1', date: '2026-12-01', detail: PlaidResponses::fullDetail()),
            PlaidResponses::transaction('tx-none', 'acc-1', date: '2026-11-30', detail: ['payment_channel' => null]),
        ], $this->accounts());
    }

    /** @return array<string, array> the rows of GET /transactions, keyed by Plaid transaction id */
    private function rows(?User $as = null): array
    {
        $user = $as ?? $this->user;
        $data = $this->actingAs($user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $byId = [];
        foreach (['tx-full', 'tx-none', 'tx-b'] as $plaidId) {
            $byId[DeterministicId::transaction($user->id, $plaidId)] = $plaidId;
        }
        $out = [];
        foreach ($data as $row) {
            $out[$byId[$row['id']] ?? $row['id']] = $row;
        }

        return $out;
    }

    private function body(?User $as = null): string
    {
        return $this->actingAs($as ?? $this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent();
    }

    #[Test]
    public function a_full_detail_row_returns_every_field_with_its_exact_value(): void
    {
        $this->seedRows();

        $row = $this->rows()['tx-full'];

        foreach (self::DETAIL_KEYS as $key) {
            $this->assertArrayHasKey($key, $row, "{$key} is always present");
        }
        $this->assertSame('online', $row['payment_channel']);
        $this->assertSame('fixturecoffee.example', $row['merchant_website']);
        $this->assertSame('eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd', $row['merchant_entity_id']);
        $this->assertSame('HIGH', $row['category_confidence']);
        $this->assertSame('2026-12-01T10:15:30Z', $row['transaction_datetime']);
        $this->assertSame('2026-12-01T09:00:00Z', $row['authorized_datetime']);
        $this->assertSame('1042', $row['check_number']);
        $this->assertSame('Pat Example', $row['account_owner']);
        $this->assertSame('FIXTURE COFFEE #12 SEATTLE WA 4521', $row['original_description']);
        $this->assertSame([
            'address' => '12 Pike Street', 'city' => 'Seattle', 'region' => 'WA', 'postal_code' => '98101',
            'country' => 'US', 'store_number' => '12', 'lat' => '47.608013', 'lon' => '-122.335167',
        ], $row['location']);
        $this->assertSame([
            'reference_number' => 'REF-0001', 'ppd_id' => 'PPD-0001', 'payee' => 'Fixture Coffee Ltd', 'payer' => 'Pat Example',
            'by_order_of' => 'Pat Example Trust', 'payment_method' => 'ACH', 'payment_processor' => 'Fixture Processor',
            'reason' => 'Morning coffee',
        ], $row['payment_meta']);
        $this->assertSame([
            ['name' => 'Fixture Coffee', 'type' => 'merchant', 'website' => 'fixturecoffee.example',
             'entity_id' => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd', 'confidence_level' => 'VERY_HIGH'],
            ['name' => 'Fixture Pay', 'type' => 'payment_app', 'website' => 'fixturepay.example',
             'entity_id' => null, 'confidence_level' => 'MEDIUM'],
        ], $row['counterparties']);
        $this->assertSame('2026-12-01', $row['date'], 'date keeps its spec 137 meaning');
        $this->assertNull($row['authorized_date']);
    }

    #[Test]
    public function the_decimals_are_strings_and_the_shapes_are_fixed(): void
    {
        $this->seedRows();
        $rows = $this->rows();

        $this->assertIsString($rows['tx-full']['location']['lat'], 'lat is a JSON string, never a number');
        $this->assertIsString($rows['tx-full']['location']['lon']);
        foreach ($rows as $plaidId => $row) {
            $this->assertSame(self::LOCATION_KEYS, array_keys($row['location']), "{$plaidId} location keys and order");
            $this->assertSame(self::PAYMENT_META_KEYS, array_keys($row['payment_meta']), "{$plaidId} payment_meta keys and order");
            $this->assertSame($row['location']['lat'] === null, $row['location']['lon'] === null, 'lat and lon are both present or both null');
            $this->assertIsArray($row['counterparties']);
            $this->assertTrue(array_is_list($row['counterparties']));
            foreach ($row['counterparties'] as $entry) {
                $this->assertSame(self::COUNTERPARTY_KEYS, array_keys($entry), 'exactly the five keys of the contract, in order');
            }
        }
        $this->assertStringContainsString('"lat":"47.608013"', $this->body());
    }

    #[Test]
    public function a_row_with_no_detail_returns_objects_of_nulls_and_an_empty_list(): void
    {
        $this->seedRows();

        $row = $this->rows()['tx-none'];

        $this->assertNull($row['payment_channel']);
        $this->assertNull($row['merchant_website']);
        $this->assertNull($row['transaction_datetime']);
        $this->assertNull($row['authorized_datetime']);
        $this->assertNull($row['original_description']);
        $this->assertSame(array_fill_keys(self::LOCATION_KEYS, null), $row['location']);
        $this->assertSame(array_fill_keys(self::PAYMENT_META_KEYS, null), $row['payment_meta']);
        $this->assertSame([], $row['counterparties']);
        $this->assertStringContainsString('"location":{"address":null', $this->body(), 'an object, not a list');
        $this->assertStringContainsString('"counterparties":[]', $this->body());
    }

    #[Test]
    public function an_unreadable_stored_counterparty_value_reads_as_an_empty_list(): void
    {
        $this->seedRows();

        foreach (['{not json', '"a string"', '{"name":"x"}', '17', ''] as $stored) {
            DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-full')->update(['counterparties' => $stored]);

            $row = $this->rows()['tx-full'];
            $this->assertSame([], $row['counterparties'], 'stored '.json_encode($stored));
            $this->assertSame('Seattle', $row['location']['city'], 'the rest of the row is unaffected');
        }
    }

    #[Test]
    public function the_response_never_carries_a_logo_address_or_internal_field(): void
    {
        $this->seedRows();

        $body = $this->body();

        foreach (['logo_url', 'category_icon_url', 'cursor', 'detail_backfill', 'plaid-merchant-logos', 'plaid-category-icons', 'fixture_coffee_1', 'fixture_coffee_2', 'fixture_pay_1'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, $forbidden);
        }
        foreach ($this->rows() as $row) {
            foreach (['location', 'payment_meta'] as $object) {
                $this->assertArrayNotHasKey('user_id', $row[$object]);
            }
            foreach ($row['counterparties'] as $entry) {
                $this->assertArrayNotHasKey('user_id', $entry);
            }
        }
    }

    #[Test]
    public function reading_never_calls_plaid_and_returns_the_detail_for_links_in_every_status(): void
    {
        $variants = [
            'failed'          => ['institution' => 'ins_f', 'account' => 'acc-f', 'mask' => '1111'],
            'needs_attention' => ['institution' => 'ins_n', 'account' => 'acc-n', 'mask' => '2222'],
            'disconnected'    => ['institution' => 'ins_d', 'account' => 'acc-d', 'mask' => '3333'],
        ];
        $itemIds = [];
        foreach ($variants as $status => $v) {
            $itemIds[$status] = $this->linkAndSync(
                $this->user,
                $this->plaid,
                [PlaidResponses::transaction("tx-{$status}", $v['account'], detail: PlaidResponses::fullDetail())],
                [PlaidResponses::account($v['account'], mask: $v['mask'])],
                $this->linkRequestBody($v['institution'], 'Bank '.$status, [['id' => $v['account'], 'mask' => $v['mask'], 'type' => 'depository', 'subtype' => 'checking']]),
                'item-'.$status,
            );
        }
        PlaidItemSyncState::where('plaid_item_id', $itemIds['failed'])->update(['status' => PlaidItemSyncState::STATUS_FAILED]);
        PlaidItemSyncState::where('plaid_item_id', $itemIds['needs_attention'])->update(['status' => PlaidItemSyncState::STATUS_NEEDS_ATTENTION, 'attention_reason' => 'login_required']);
        PlaidItemSyncState::where('plaid_item_id', $itemIds['disconnected'])->update(['status' => PlaidItemSyncState::STATUS_DISCONNECTED]);
        PlaidItem::where('id', $itemIds['disconnected'])->update(['disconnected_at' => now()]);

        $silent = $this->scriptPlaidRoutes();
        $data = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');

        $this->assertCount(3, $data);
        foreach ($data as $row) {
            $this->assertSame('Seattle', $row['location']['city']);
            $this->assertSame('FIXTURE COFFEE #12 SEATTLE WA 4521', $row['original_description']);
            $this->assertCount(2, $row['counterparties']);
        }
        $this->assertSame([], $silent->paths(), 'the read makes no Plaid call');
        $this->assertSame([], $silent->unscriptedCalls());
    }

    #[Test]
    public function the_stored_time_is_read_as_utc_whatever_the_default_time_zone(): void
    {
        $this->seedRows();
        $expected = $this->rows()['tx-full'];

        $before = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $row = $this->rows()['tx-full'];
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertSame('2026-12-01T10:15:30Z', $row['transaction_datetime']);
        $this->assertSame('2026-12-01T09:00:00Z', $row['authorized_datetime']);
        $this->assertSame($expected['transaction_datetime'], $row['transaction_datetime']);
        $this->assertSame('2026-12-01', $row['date'], 'the plain dates do not move either');
    }

    #[Test]
    public function the_date_times_end_in_z_and_nothing_else_is_an_offset(): void
    {
        $this->seedRows();
        $row = $this->rows()['tx-full'];

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $row['transaction_datetime']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $row['authorized_datetime']);
    }

    #[Test]
    public function another_users_list_never_contains_the_owners_rows_or_detail(): void
    {
        $this->seedRows();
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $this->linkAndSync($other, $this->plaid, [
            PlaidResponses::transaction('tx-b', 'acc-1', detail: ['payment_channel' => 'online', 'location' => ['city' => 'Elsewhere']]),
        ], $this->accounts(), null, 'item-other');

        $rows = $this->rows($other);

        $this->assertSame(['tx-b'], array_keys($rows), 'only the other user\'s own row');
        $this->assertSame('Elsewhere', $rows['tx-b']['location']['city']);
        $body = $this->body($other);
        foreach (['Seattle', 'FIXTURE COFFEE', 'Pat Example', 'fixturecoffee.example', 'REF-0001'] as $ownersValue) {
            $this->assertStringNotContainsString($ownersValue, $body, $ownersValue);
        }
    }

    #[Test]
    public function logo_id_is_a_node_id_or_null_never_an_address_and_the_detail_keys_are_unchanged(): void
    {
        $cdn = $this->startLogoStandIn();
        $this->bindLogoStandIn($cdn);
        $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-full', 'acc-1', date: '2026-12-01', detail: ['logo_url' => $cdn->url('/coffee.png')] + PlaidResponses::fullDetail()),
            PlaidResponses::transaction('tx-none', 'acc-1', date: '2026-11-30', detail: ['payment_channel' => null]),
        ], $this->accounts());
        $this->runLogoWork(5);

        $rows = $this->rows();
        $body = $this->body();

        foreach (self::DETAIL_KEYS as $key) {
            $this->assertArrayHasKey($key, $rows['tx-full'], "{$key} is still served");
        }
        $this->assertArrayHasKey('logo_id', $rows['tx-full']);
        $this->assertIsString($rows['tx-full']['logo_id'], 'the downloaded logo has an id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $rows['tx-full']['logo_id'], 'a UUID, never a URL');
        $this->assertArrayHasKey('logo_id', $rows['tx-none']);
        $this->assertNull($rows['tx-none']['logo_id'], 'no address, no logo');
        foreach ([\Tests\Support\LogoStandInServer::HOST, 'logo_url', 'coffee.png'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "the body never carries '{$forbidden}'");
        }
    }
}
