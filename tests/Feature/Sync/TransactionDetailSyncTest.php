<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What a download keeps of the detail Plaid sends with each transaction
 * (FR-001..FR-006, FR-026, SC-004, SC-008). Links go through POST /items and
 * every download is the queued SyncPlaidItemJob on a real worker; only
 * Plaid's HTTP answers are scripted.
 */
class TransactionDetailSyncTest extends TestCase
{
    use LinksInstitutions;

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
        return [PlaidResponses::account('acc-1'), PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card')];
    }

    private function tx(string $plaidId): ?PlaidTransaction
    {
        return PlaidTransaction::withTrashed()->find(DeterministicId::transaction($this->user->id, $plaidId));
    }

    /** @return array<string, mixed> the stored detail columns of one row, as raw database values */
    private function stored(string $plaidId): array
    {
        $row = (array) \Illuminate\Support\Facades\DB::table('plaid_transactions')
            ->where('user_id', $this->user->id)->where('plaid_transaction_id', $plaidId)->first();

        return array_intersect_key($row, array_flip(self::DETAIL_COLUMNS));
    }

    private function noDetail(): array
    {
        return array_fill_keys(self::DETAIL_COLUMNS, null);
    }

    private function partialDetail(): array
    {
        return [
            'payment_channel' => 'in store',
            'website'         => 'partial.example',
            'location'        => ['city' => 'Portland', 'region' => 'OR'],
            'payment_meta'    => ['reference_number' => 'REF-PARTIAL'],
        ];
    }

    #[Test]
    public function a_full_a_partial_and_a_no_detail_transaction_each_keep_exactly_what_plaid_sent(): void
    {
        $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-full', 'acc-1', detail: PlaidResponses::fullDetail()),
            PlaidResponses::transaction('tx-partial', 'acc-1', detail: $this->partialDetail()),
            PlaidResponses::transaction('tx-none', 'acc-1', detail: ['payment_channel' => null]),
        ], $this->accounts());

        $full = $this->stored('tx-full');
        $this->assertSame('online', $full['payment_channel']);
        $this->assertSame('fixturecoffee.example', $full['merchant_website']);
        $this->assertSame('eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd', $full['merchant_entity_id']);
        $this->assertSame('HIGH', $full['category_confidence']);
        $this->assertSame('2026-12-01 10:15:30', $full['transaction_datetime']);
        $this->assertSame('2026-12-01 09:00:00', $full['authorized_datetime']);
        $this->assertSame('1042', $full['check_number']);
        $this->assertSame('Pat Example', $full['account_owner']);
        $this->assertSame('FIXTURE COFFEE #12 SEATTLE WA 4521', $full['original_description']);
        $this->assertSame('https://plaid-merchant-logos.plaid.com/fixture_coffee_1.png', $full['logo_url']);
        $this->assertSame('https://plaid-category-icons.plaid.com/PFC_FOOD_AND_DRINK.png', $full['category_icon_url']);
        $this->assertSame('12 Pike Street', $full['location_address']);
        $this->assertSame('Seattle', $full['location_city']);
        $this->assertSame('WA', $full['location_region']);
        $this->assertSame('98101', $full['location_postal_code']);
        $this->assertSame('US', $full['location_country']);
        $this->assertSame('12', $full['location_store_number']);
        $this->assertEqualsWithDelta(47.608013, (float) $full['location_lat'], 0.0000001);
        $this->assertEqualsWithDelta(-122.335167, (float) $full['location_lon'], 0.0000001);
        $this->assertSame('REF-0001', $full['payment_reference_number']);
        $this->assertSame('PPD-0001', $full['payment_ppd_id']);
        $this->assertSame('Fixture Coffee Ltd', $full['payment_payee']);
        $this->assertSame('Pat Example', $full['payment_payer']);
        $this->assertSame('Pat Example Trust', $full['payment_by_order_of']);
        $this->assertSame('ACH', $full['payment_method']);
        $this->assertSame('Fixture Processor', $full['payment_processor']);
        $this->assertSame('Morning coffee', $full['payment_reason']);
        $counterparties = json_decode((string) $full['counterparties'], true);
        $this->assertSame(['Fixture Coffee', 'Fixture Pay'], array_column($counterparties, 'name'));
        $this->assertSame('payment_app', $counterparties[1]['type']);

        $partial = $this->stored('tx-partial');
        $this->assertSame(array_merge($this->noDetail(), [
            'payment_channel'          => 'in_store',
            'merchant_website'         => 'partial.example',
            'category_confidence'      => 'VERY_HIGH',
            'location_city'            => 'Portland',
            'location_region'          => 'OR',
            'payment_reference_number' => 'REF-PARTIAL',
        ]), $partial, 'only what Plaid sent is stored; nothing else is blank, zero or midnight');

        $this->assertSame(array_merge($this->noDetail(), ['category_confidence' => 'VERY_HIGH']), $this->stored('tx-none'),
            'a transaction with no detail has every detail column null (the category confidence is the fixture category\'s own)');
    }

    #[Test]
    public function every_page_of_the_download_asks_for_the_original_description_and_nothing_else_is_requested(): void
    {
        $response = $this->postItem($this->user, $this->plaid);
        $response->assertStatus(201);

        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1', detail: PlaidResponses::fullDetail())], hasMore: true, nextCursor: 'cursor-p1', updateStatus: 'INITIAL_UPDATE_COMPLETE'),
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-2', 'acc-1')], hasMore: true, nextCursor: 'cursor-p2', updateStatus: 'INITIAL_UPDATE_COMPLETE'),
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1')], hasMore: false, nextCursor: 'cursor-p3', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $this->accounts());

        $bodies = $this->plaid->bodiesFor('/transactions/sync');
        $this->assertCount(3, $bodies, 'premise: three pages were requested');
        foreach ($bodies as $i => $body) {
            $this->assertTrue($body['options']['include_original_description'] ?? null, 'page '.($i + 1).' asks for the original description');
            $this->assertSame(['include_original_description'], array_keys($body['options']), 'no other option is sent');
        }

        $this->assertSame([], array_values(array_diff(
            array_unique($this->plaid->paths()),
            ['/item/public_token/exchange', '/transactions/sync', '/accounts/get']
        )), 'no endpoint beyond those of spec 137 is called (FR-002, SC-008)');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame('FIXTURE COFFEE #12 SEATTLE WA 4521', $this->stored('tx-1')['original_description']);
    }

    #[Test]
    public function a_pending_transaction_that_posts_hands_over_to_the_posted_rows_detail(): void
    {
        $itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-pending', 'acc-1', pending: true, detail: ['payment_channel' => 'online', 'website' => 'pending.example']),
        ], $this->accounts());

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-posted', 'acc-1', pendingTransactionId: 'tx-pending', detail: [
                    'payment_channel' => 'in store',
                    'datetime'        => '2026-12-03T17:00:00Z',
                    'location'        => ['city' => 'Boise', 'lat' => 43.615, 'lon' => -116.2023],
                ])],
                removed: ['tx-pending'],
                nextCursor: 'cursor-2',
            ),
        ], $this->accounts());

        $this->assertTrue($this->tx('tx-pending')->trashed(), 'the pending row is soft-deleted');
        $posted = $this->stored('tx-posted');
        $this->assertSame('in_store', $posted['payment_channel']);
        $this->assertNull($posted['merchant_website'], 'nothing is carried over from the pending row');
        $this->assertSame('2026-12-03 17:00:00', $posted['transaction_datetime']);
        $this->assertSame('Boise', $posted['location_city']);
    }

    #[Test]
    public function a_modified_transaction_takes_the_latest_detail_and_a_dropped_value_becomes_null(): void
    {
        $itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1', detail: [
                'check_number' => '1042',
                'location'     => ['city' => 'Seattle', 'address' => '12 Pike Street', 'lat' => 47.608013, 'lon' => -122.335167],
                'website'      => 'first.example',
            ]),
        ], $this->accounts());
        $this->assertSame('1042', $this->stored('tx-1')['check_number'], 'premise');
        $this->assertNull($this->stored('tx-1')['authorized_datetime'], 'premise: not yet known');

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(modified: [PlaidResponses::transaction('tx-1', 'acc-1', detail: [
                'check_number'        => null,
                'authorized_datetime' => '2026-12-02T08:30:00+00:00',
                'location'            => ['city' => 'Tacoma', 'address' => null, 'lat' => 47.2529, 'lon' => -122.4443],
                'website'             => 'second.example',
            ])], nextCursor: 'cursor-2'),
        ], $this->accounts());

        $row = $this->stored('tx-1');
        $this->assertNull($row['check_number'], 'a value Plaid stops sending is cleared (FR-004)');
        $this->assertSame('2026-12-02 08:30:00', $row['authorized_datetime']);
        $this->assertSame('Tacoma', $row['location_city']);
        $this->assertNull($row['location_address']);
        $this->assertEqualsWithDelta(47.2529, (float) $row['location_lat'], 0.0000001);
        $this->assertSame('second.example', $row['merchant_website']);
        $this->assertSame(1, PlaidTransaction::withTrashed()->where('user_id', $this->user->id)->count(), 'one row, never a second');
    }

    #[Test]
    public function a_removed_transaction_is_soft_deleted_with_its_detail(): void
    {
        $itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1', detail: PlaidResponses::fullDetail()),
        ], $this->accounts());

        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(removed: ['tx-1'], nextCursor: 'cursor-2')], $this->accounts());

        $row = $this->tx('tx-1');
        $this->assertTrue($row->trashed());
        $this->assertSame([], $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'),
            'neither the row nor its detail is returned');
    }

    #[Test]
    public function replaying_the_same_page_publishes_nothing_for_transactions(): void
    {
        $bridge = $this->enableRecordingBridge();
        $page = [
            PlaidResponses::transaction('tx-full', 'acc-1', detail: PlaidResponses::fullDetail()),
            PlaidResponses::transaction('tx-partial', 'acc-1', detail: $this->partialDetail()),
        ];
        $itemId = $this->linkAndSync($this->user, $this->plaid, $page, $this->accounts());
        $this->assertNotSame([], $bridge->payloadsFor('plaid_transactions'), 'premise: the first download published');
        $this->assertNotNull(
            json_decode((string) ($bridge->payloadsFor('plaid_transactions')[0]['tableData']['counterparties'] ?? 'null'), true) ?? null,
            'premise: the payload carries counterparties'
        );

        $bridge->reset();
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(modified: $page, nextCursor: 'cursor-2')], $this->accounts());

        $this->assertSame([], $bridge->payloadsFor('plaid_transactions'),
            'an unchanged replay, coordinates and counterparties included, publishes nothing (R1, R7)');
    }

    #[Test]
    public function a_hostile_entry_among_ordinary_ones_never_stops_the_download(): void
    {
        $counterparties = [];
        for ($i = 0; $i < 25; $i++) {
            $counterparties[] = ['name' => str_repeat('n', 2000), 'type' => str_repeat('t', 900), 'website' => ['x'], 'entity_id' => str_repeat('e', 500)];
        }
        $hostile = PlaidResponses::transaction('tx-hostile', 'acc-1', detail: [
            'payment_channel'     => ['online'],
            'website'             => str_repeat('w', 5000),
            'merchant_entity_id'  => str_repeat('e', 5000),
            'datetime'            => 'not a time',
            'authorized_datetime' => '2026-12-04',
            'check_number'        => str_repeat('9', 5000),
            'account_owner'       => ['a'],
            'original_description' => str_repeat("\u{1F375}", 3000),
            'logo_url'            => 'javascript:alert(1)',
            'location'            => 'Seattle',
            'payment_meta'        => ['payee' => ['x'], 'reason' => str_repeat('r', 5000)],
            'counterparties'      => $counterparties,
            'personal_finance_category' => ['confidence_level' => 99],
        ]);
        $hostileLocation = PlaidResponses::transaction('tx-hostile-2', 'acc-1', detail: [
            'location' => ['lat' => 91.5, 'lon' => 'east', 'address' => str_repeat('a', 4000)],
        ]);

        $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-ok-1', 'acc-1', detail: PlaidResponses::fullDetail()),
            $hostile,
            PlaidResponses::transaction('tx-ok-2', 'acc-1', detail: $this->partialDetail()),
            $hostileLocation,
            PlaidResponses::transaction('tx-ok-3', 'acc-1'),
        ], $this->accounts());

        $this->assertSame(5, PlaidTransaction::where('user_id', $this->user->id)->count(), 'every transaction is stored (FR-006)');
        $row = $this->stored('tx-hostile');
        $this->assertNull($row['payment_channel']);
        $this->assertNull($row['merchant_entity_id']);
        $this->assertNull($row['transaction_datetime']);
        $this->assertNull($row['authorized_datetime']);
        $this->assertNull($row['logo_url']);
        $this->assertSame(512, mb_strlen((string) $row['original_description']));
        $this->assertCount(10, json_decode((string) $row['counterparties'], true), 'at most ten counterparties are kept');
        $this->assertNull($this->stored('tx-hostile-2')['location_lat']);
        $this->assertSame(255, mb_strlen((string) $this->stored('tx-hostile-2')['location_address']));
        $this->assertSame('Seattle', $this->stored('tx-ok-1')['location_city'], 'the ordinary entries keep their detail');
        $this->assertSame('Portland', $this->stored('tx-ok-2')['location_city']);
    }
}
