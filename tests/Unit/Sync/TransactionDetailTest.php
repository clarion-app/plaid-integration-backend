<?php

namespace Tests\Unit\Sync;

use ClarionApp\PlaidIntegration\Sync\TransactionDetail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * The mapping from one Plaid transaction entry to the detail columns of
 * plaid_transactions (research R5-R7, FR-003, FR-006..FR-009). Only the
 * public entry point is driven; every expected value is a literal.
 */
class TransactionDetailTest extends TestCase
{
    private const TEXT_BOUNDS = [
        'merchant_website'         => 255,
        'check_number'             => 64,
        'account_owner'            => 255,
        'original_description'     => 512,
        'location_address'         => 255,
        'location_city'            => 128,
        'location_region'          => 128,
        'location_postal_code'     => 32,
        'location_country'         => 32,
        'location_store_number'    => 64,
        'payment_reference_number' => 128,
        'payment_ppd_id'           => 128,
        'payment_payee'            => 255,
        'payment_payer'            => 255,
        'payment_by_order_of'      => 255,
        'payment_method'           => 64,
        'payment_processor'        => 128,
        'payment_reason'           => 255,
    ];

    /** The Plaid-shaped place of each text column inside an entry: [path..., key]. */
    private const TEXT_SOURCES = [
        'merchant_website'         => ['website'],
        'check_number'             => ['check_number'],
        'account_owner'            => ['account_owner'],
        'original_description'     => ['original_description'],
        'location_address'         => ['location', 'address'],
        'location_city'            => ['location', 'city'],
        'location_region'          => ['location', 'region'],
        'location_postal_code'     => ['location', 'postal_code'],
        'location_country'         => ['location', 'country'],
        'location_store_number'    => ['location', 'store_number'],
        'payment_reference_number' => ['payment_meta', 'reference_number'],
        'payment_ppd_id'           => ['payment_meta', 'ppd_id'],
        'payment_payee'            => ['payment_meta', 'payee'],
        'payment_payer'            => ['payment_meta', 'payer'],
        'payment_by_order_of'      => ['payment_meta', 'by_order_of'],
        'payment_method'           => ['payment_meta', 'payment_method'],
        'payment_processor'        => ['payment_meta', 'payment_processor'],
        'payment_reason'           => ['payment_meta', 'reason'],
    ];

    private const COUNTERPARTY_KEYS = ['name', 'type', 'website', 'logo_url', 'entity_id', 'confidence_level'];

    private function entry(array $detail = []): array
    {
        return PlaidResponses::transaction('tx-1', 'acc-1', detail: $detail);
    }

    private function map(array $detail = []): array
    {
        return TransactionDetail::fromEntry($this->entry($detail));
    }

    /** @param list<string> $path */
    private function nested(array $path, mixed $value): array
    {
        if (count($path) === 1) {
            return [$path[0] => $value];
        }

        return [$path[0] => [$path[1] => $value]];
    }

    private function counterparties(array $mapped): array
    {
        return $mapped['counterparties'] === null ? [] : json_decode($mapped['counterparties'], true, 512, JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function a_full_entry_maps_every_column_to_its_exact_value(): void
    {
        $mapped = $this->map(PlaidResponses::fullDetail());

        $this->assertSame([
            'payment_channel'          => 'online',
            'merchant_website'         => 'fixturecoffee.example',
            'merchant_entity_id'       => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd',
            'category_confidence'      => 'HIGH',
            'transaction_datetime'     => '2026-12-01 10:15:30',
            'authorized_datetime'      => '2026-12-01 09:00:00',
            'check_number'             => '1042',
            'account_owner'            => 'Pat Example',
            'original_description'     => 'FIXTURE COFFEE #12 SEATTLE WA 4521',
            'logo_url'                 => 'https://plaid-merchant-logos.plaid.com/fixture_coffee_1.png',
            'category_icon_url'        => 'https://plaid-category-icons.plaid.com/PFC_FOOD_AND_DRINK.png',
            'location_address'         => '12 Pike Street',
            'location_city'            => 'Seattle',
            'location_region'          => 'WA',
            'location_postal_code'     => '98101',
            'location_country'         => 'US',
            'location_store_number'    => '12',
            'location_lat'             => '47.608013',
            'location_lon'             => '-122.335167',
            'payment_reference_number' => 'REF-0001',
            'payment_ppd_id'           => 'PPD-0001',
            'payment_payee'            => 'Fixture Coffee Ltd',
            'payment_payer'            => 'Pat Example',
            'payment_by_order_of'      => 'Pat Example Trust',
            'payment_method'           => 'ACH',
            'payment_processor'        => 'Fixture Processor',
            'payment_reason'           => 'Morning coffee',
            'counterparties'           => '[{"name":"Fixture Coffee","type":"merchant","website":"fixturecoffee.example",'
                .'"logo_url":"https://plaid-merchant-logos.plaid.com/fixture_coffee_2.png",'
                .'"entity_id":"eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd","confidence_level":"VERY_HIGH"},'
                .'{"name":"Fixture Pay","type":"payment_app","website":"fixturepay.example",'
                .'"logo_url":"https://plaid-merchant-logos.plaid.com/fixture_pay_1.png",'
                .'"entity_id":null,"confidence_level":"MEDIUM"}]',
        ], $mapped);
    }

    #[Test]
    public function an_entry_with_no_detail_maps_every_column_to_null(): void
    {
        $mapped = $this->map([
            'payment_channel' => null, 'location' => null, 'payment_meta' => null, 'counterparties' => null,
            'personal_finance_category' => null,
        ]);

        $this->assertCount(28, $mapped, 'every detail column is present');
        $this->assertSame(array_fill_keys(array_keys($mapped), null), $mapped);
    }

    /** @return iterable<string, array{0: mixed, 1: ?string}> */
    public static function channels(): iterable
    {
        yield 'in store' => ['in store', 'in_store'];
        yield 'online' => ['online', 'online'];
        yield 'other' => ['other', 'other'];
        yield 'undocumented' => ['kiosk', 'other'];
        yield 'empty string' => ['', null];
        yield 'missing' => [null, null];
        yield 'integer' => [3, null];
        yield 'list' => [['online'], null];
    }

    #[Test]
    #[DataProvider('channels')]
    public function the_payment_channel_is_normalised(mixed $given, ?string $expected): void
    {
        $this->assertSame($expected, $this->map(['payment_channel' => $given])['payment_channel']);
    }

    /** @return iterable<string, array{0: mixed, 1: ?string}> */
    public static function confidences(): iterable
    {
        foreach (['VERY_HIGH', 'HIGH', 'MEDIUM', 'LOW', 'UNKNOWN'] as $level) {
            yield "documented {$level}" => [$level, $level];
        }
        yield 'lower case' => ['high', null];
        yield 'undocumented' => ['CERTAIN', null];
        yield 'integer' => [4, null];
        yield 'null' => [null, null];
    }

    #[Test]
    #[DataProvider('confidences')]
    public function the_category_confidence_is_one_of_the_five_documented_values_or_null(mixed $given, ?string $expected): void
    {
        $mapped = $this->map(['personal_finance_category' => ['primary' => 'X', 'detailed' => 'Y', 'confidence_level' => $given]]);

        $this->assertSame($expected, $mapped['category_confidence']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function textColumns(): iterable
    {
        foreach (array_keys(self::TEXT_BOUNDS) as $column) {
            yield $column => [$column];
        }
    }

    #[Test]
    #[DataProvider('textColumns')]
    public function a_text_field_of_the_wrong_type_or_only_whitespace_is_null(string $column): void
    {
        $path = self::TEXT_SOURCES[$column];

        foreach ([42, 4.5, true, ['a'], ['k' => 'v'], '', '   ', "\t\n "] as $given) {
            $mapped = $this->map($this->nested($path, $given));
            $this->assertNull($mapped[$column], "{$column} from ".json_encode($given));
        }
    }

    #[Test]
    #[DataProvider('textColumns')]
    public function a_text_field_three_times_its_bound_is_cut_to_exactly_its_bound(string $column): void
    {
        $bound = self::TEXT_BOUNDS[$column];
        $path = self::TEXT_SOURCES[$column];

        $mapped = $this->map($this->nested($path, str_repeat('x', $bound * 3)));

        $this->assertSame($bound, mb_strlen((string) $mapped[$column]), "{$column} is cut to {$bound} characters");
        $this->assertSame(str_repeat('x', $bound), $mapped[$column]);
    }

    #[Test]
    #[DataProvider('textColumns')]
    public function a_multibyte_character_at_the_cut_point_is_never_split(string $column): void
    {
        $bound = self::TEXT_BOUNDS[$column];
        $path = self::TEXT_SOURCES[$column];
        // Four-byte characters straddle every byte offset a byte-wise cut could pick.
        $given = str_repeat("\u{1F375}", $bound * 3);

        $mapped = $this->map($this->nested($path, $given));

        $this->assertTrue(mb_check_encoding((string) $mapped[$column], 'UTF-8'), "{$column} holds valid UTF-8");
        $this->assertSame($bound, mb_strlen((string) $mapped[$column]));
        $this->assertSame(str_repeat("\u{1F375}", $bound), $mapped[$column]);
    }

    #[Test]
    public function a_merchant_entity_id_over_its_bound_is_null_not_cut(): void
    {
        $this->assertSame(str_repeat('e', 64), $this->map(['merchant_entity_id' => str_repeat('e', 64)])['merchant_entity_id']);
        $this->assertNull($this->map(['merchant_entity_id' => str_repeat('e', 65)])['merchant_entity_id']);
        $this->assertNull($this->map(['merchant_entity_id' => 12345])['merchant_entity_id']);
    }

    /** @return iterable<string, array{0: mixed, 1: bool}> */
    public static function urls(): iterable
    {
        yield 'https' => ['https://logos.example/a.png', true];
        yield 'exactly 512 characters' => ['https://logos.example/'.str_repeat('a', 512 - 22), true];
        yield 'http' => ['http://logos.example/a.png', false];
        yield 'relative' => ['/images/a.png', false];
        yield 'protocol relative' => ['//logos.example/a.png', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'data' => ['data:image/png;base64,AAAA', false];
        yield '513 characters' => ['https://logos.example/'.str_repeat('a', 513 - 22), false];
        yield 'integer' => [7, false];
        yield 'list' => [['https://logos.example/a.png'], false];
        yield 'empty' => ['', false];
    }

    #[Test]
    #[DataProvider('urls')]
    public function the_two_logo_addresses_keep_only_https_within_the_bound(mixed $given, bool $kept): void
    {
        $mapped = $this->map(['logo_url' => $given, 'personal_finance_category_icon_url' => $given]);

        foreach (['logo_url', 'category_icon_url'] as $column) {
            if ($kept) {
                $this->assertSame($given, $mapped[$column], $column);
            } else {
                $this->assertNull($mapped[$column], $column);
            }
        }
    }

    /** @return iterable<string, array{0: mixed, 1: ?string}> */
    public static function dateTimes(): iterable
    {
        yield 'zulu' => ['2026-12-01T10:15:30Z', '2026-12-01 10:15:30'];
        yield 'positive offset' => ['2026-12-01T10:15:30+02:00', '2026-12-01 08:15:30'];
        yield 'negative offset crossing midnight' => ['2026-12-01T22:30:00-05:00', '2026-12-02 03:30:00'];
        yield 'fractional seconds' => ['2026-12-01T10:15:30.250Z', '2026-12-01 10:15:30'];
        yield 'no seconds' => ['2026-12-01T10:15Z', '2026-12-01 10:15:00'];
        yield 'date only' => ['2026-12-04', null];
        yield 'no offset' => ['2026-12-01T10:15:30', null];
        yield 'garbage' => ['yesterday at noon', null];
        yield 'impossible date' => ['2026-02-31T10:00:00Z', null];
        yield 'impossible hour' => ['2026-12-01T25:00:00Z', null];
        yield 'before 1970' => ['1969-12-31T23:59:59Z', null];
        yield 'integer' => [1764584130, null];
        yield 'list' => [['2026-12-01T10:15:30Z'], null];
        yield 'empty' => ['', null];
    }

    #[Test]
    #[DataProvider('dateTimes')]
    public function both_date_times_are_stored_as_utc_or_null(mixed $given, ?string $expected): void
    {
        $mapped = $this->map(['datetime' => $given, 'authorized_datetime' => $given]);

        $this->assertSame($expected, $mapped['transaction_datetime']);
        $this->assertSame($expected, $mapped['authorized_datetime']);
    }

    #[Test]
    public function the_mapping_does_not_depend_on_the_default_time_zone(): void
    {
        $before = date_default_timezone_get();
        date_default_timezone_set('Pacific/Auckland');
        try {
            $mapped = $this->map(['datetime' => '2026-12-01T10:15:30Z', 'authorized_datetime' => '2026-12-01T10:15:30+02:00']);
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertSame('2026-12-01 10:15:30', $mapped['transaction_datetime']);
        $this->assertSame('2026-12-01 08:15:30', $mapped['authorized_datetime']);
    }

    /** @return iterable<string, array{0: mixed, 1: mixed, 2: ?string, 3: ?string}> */
    public static function coordinates(): iterable
    {
        yield 'valid floats' => [40.740352, -74.001761, '40.740352', '-74.001761'];
        yield 'valid numeric strings' => ['40.74', '-74', '40.740000', '-74.000000'];
        yield 'integers' => [10, 20, '10.000000', '20.000000'];
        yield 'extremes' => [90, -180, '90.000000', '-180.000000'];
        yield 'explicit zero pair is supplied and kept' => [0, 0, '0.000000', '0.000000'];
        yield 'more than six decimals' => [40.7403524, -74.0017614, '40.740352', '-74.001761'];
        yield 'latitude out of range' => [91, 10, null, null];
        yield 'longitude out of range' => [10, -181, null, null];
        yield 'NaN' => [NAN, 10, null, null];
        yield 'infinite' => [10, INF, null, null];
        yield 'non-numeric string' => ['north', 10, null, null];
        yield 'list' => [[1], 10, null, null];
        yield 'latitude only' => [40.5, null, null, null];
        yield 'longitude only' => [null, 10.5, null, null];
        yield 'neither' => [null, null, null, null];
    }

    #[Test]
    #[DataProvider('coordinates')]
    public function coordinates_are_both_valid_or_both_null(mixed $lat, mixed $lon, ?string $expectedLat, ?string $expectedLon): void
    {
        $mapped = $this->map(['location' => ['city' => 'Seattle', 'lat' => $lat, 'lon' => $lon]]);

        $this->assertSame($expectedLat, $mapped['location_lat']);
        $this->assertSame($expectedLon, $mapped['location_lon']);
        $this->assertSame('Seattle', $mapped['location_city'], 'a bad coordinate does not take the address with it');
    }

    #[Test]
    public function a_missing_coordinate_never_becomes_zero(): void
    {
        $mapped = $this->map(['location' => ['city' => 'Seattle']]);

        $this->assertNull($mapped['location_lat']);
        $this->assertNull($mapped['location_lon']);
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function notObjects(): iterable
    {
        yield 'missing' => [null];
        yield 'string' => ['Seattle'];
        yield 'integer' => [5];
        yield 'list' => [['a', 'b']];
        yield 'empty list' => [[]];
    }

    #[Test]
    #[DataProvider('notObjects')]
    public function a_location_that_is_not_an_object_leaves_every_part_null(mixed $given): void
    {
        $mapped = $this->map(['location' => $given]);

        foreach (array_keys(self::TEXT_SOURCES) as $column) {
            if (str_starts_with($column, 'location_')) {
                $this->assertNull($mapped[$column], $column);
            }
        }
        $this->assertNull($mapped['location_lat']);
        $this->assertNull($mapped['location_lon']);
    }

    #[Test]
    #[DataProvider('notObjects')]
    public function a_payment_meta_that_is_not_an_object_leaves_every_part_null(mixed $given): void
    {
        $mapped = $this->map(['payment_meta' => $given]);

        foreach (array_keys(self::TEXT_SOURCES) as $column) {
            if (str_starts_with($column, 'payment_')) {
                $this->assertNull($mapped[$column], $column);
            }
        }
    }

    #[Test]
    #[DataProvider('notObjects')]
    public function a_personal_finance_category_that_is_not_an_object_leaves_the_confidence_null(mixed $given): void
    {
        $this->assertNull($this->map(['personal_finance_category' => $given])['category_confidence']);
    }

    #[Test]
    public function twenty_five_counterparties_keep_at_most_ten_in_plaids_order_skipping_nameless_and_non_arrays(): void
    {
        $given = [];
        for ($i = 1; $i <= 25; $i++) {
            $given[] = ['name' => "Counterparty {$i}", 'type' => 'merchant'];
        }
        // Make some of the first fourteen unusable: they are skipped, not counted.
        $given[1] = ['type' => 'merchant', 'website' => 'nameless.example'];
        $given[3] = 'not an entry';
        $given[5] = ['name' => '   ', 'type' => 'merchant'];
        $given[7] = ['name' => ['nested'], 'type' => 'merchant'];
        $given[9] = 17;

        $kept = $this->counterparties($this->map(['counterparties' => $given]));

        $this->assertSame(
            ['Counterparty 1', 'Counterparty 3', 'Counterparty 5', 'Counterparty 7', 'Counterparty 9',
             'Counterparty 11', 'Counterparty 12', 'Counterparty 13', 'Counterparty 14', 'Counterparty 15'],
            array_column($kept, 'name')
        );
    }

    #[Test]
    public function each_counterparty_has_exactly_the_six_keys_in_a_fixed_order_with_the_per_field_rules(): void
    {
        $kept = $this->counterparties($this->map(['counterparties' => [[
            'name'             => str_repeat('n', 2000),
            'type'             => str_repeat('t', 100),
            'website'          => str_repeat('w', 2000),
            'logo_url'         => 'http://insecure.example/a.png',
            'entity_id'        => str_repeat('e', 65),
            'confidence_level' => 'CERTAIN',
            'extra_key'        => 'ignored',
        ]]]));

        $this->assertCount(1, $kept);
        $this->assertSame(self::COUNTERPARTY_KEYS, array_keys($kept[0]), 'fixed key order, no extra key');
        $this->assertSame(str_repeat('n', 255), $kept[0]['name']);
        $this->assertSame(str_repeat('t', 32), $kept[0]['type']);
        $this->assertSame(str_repeat('w', 255), $kept[0]['website']);
        $this->assertNull($kept[0]['logo_url'], 'a non-https address is null');
        $this->assertNull($kept[0]['entity_id'], 'an over-long identity is null, not cut');
        $this->assertNull($kept[0]['confidence_level'], 'an undocumented level is null');
    }

    #[Test]
    public function a_counterparty_with_only_a_name_keeps_the_other_five_keys_as_null(): void
    {
        $kept = $this->counterparties($this->map(['counterparties' => [['name' => 'Only A Name']]]));

        $this->assertSame([[
            'name' => 'Only A Name', 'type' => null, 'website' => null,
            'logo_url' => null, 'entity_id' => null, 'confidence_level' => null,
        ]], $kept);
    }

    #[Test]
    public function an_empty_counterparty_result_is_null_never_an_empty_list(): void
    {
        foreach ([[], null, 'Uber', [['type' => 'merchant']], ['x', 5, null]] as $given) {
            $this->assertNull($this->map(['counterparties' => $given])['counterparties'], json_encode($given));
        }
    }

    #[Test]
    public function the_counterparty_json_keeps_unicode_and_slashes_literal_and_is_deterministic(): void
    {
        $given = [['name' => 'Café München', 'website' => 'https://café.example/a/b', 'type' => 'merchant']];

        $first = $this->map(['counterparties' => $given])['counterparties'];
        $second = $this->map(['counterparties' => $given])['counterparties'];

        $this->assertSame($first, $second, 'the same input encodes to the same string (R1)');
        $this->assertStringContainsString('Café München', (string) $first);
        $this->assertStringContainsString('https://café.example/a/b', (string) $first);
        $this->assertStringNotContainsString('\\u', (string) $first);
        $this->assertStringNotContainsString('\\/', (string) $first);
    }

    /** @return iterable<string, array{0: array}> */
    public static function hostileShapes(): iterable
    {
        $deep = [];
        for ($i = 0; $i < 100; $i++) {
            $deep = [$deep];
        }

        yield 'every field a list' => [[
            'payment_channel' => ['a'], 'website' => ['a'], 'merchant_entity_id' => ['a'], 'datetime' => ['a'],
            'authorized_datetime' => ['a'], 'check_number' => ['a'], 'account_owner' => ['a'],
            'original_description' => ['a'], 'logo_url' => ['a'], 'personal_finance_category_icon_url' => ['a'],
            'location' => ['address' => ['a'], 'lat' => ['a'], 'lon' => ['a']],
            'payment_meta' => ['payee' => ['a']], 'counterparties' => [['name' => ['a']]],
            'personal_finance_category' => ['confidence_level' => ['a']],
        ]];
        yield 'every field an object' => [[
            'payment_channel' => (object) [], 'website' => (object) [], 'datetime' => (object) [],
            'location' => (object) ['lat' => (object) []], 'payment_meta' => (object) [], 'counterparties' => (object) [],
        ]];
        yield 'scalars where objects belong' => [['location' => 5, 'payment_meta' => true, 'counterparties' => 'x', 'personal_finance_category' => 1.5]];
        yield 'invalid utf-8' => [['website' => "\xC3\x28", 'account_owner' => "\xFF\xFE", 'location' => ['city' => "\xA0\xA1"],
            'counterparties' => [['name' => "\xC3\x28"]]]];
        yield 'nulls and booleans' => [['website' => false, 'check_number' => true, 'datetime' => false, 'location' => ['lat' => true, 'lon' => false]]];
        yield 'deep nesting' => [['location' => $deep, 'payment_meta' => $deep, 'counterparties' => $deep]];
        yield 'huge counterparty list' => [['counterparties' => array_fill(0, 5000, ['name' => str_repeat('n', 5000)])]];
        yield 'numeric strings as coordinates with spaces' => [['location' => ['lat' => ' 12 ', 'lon' => "1e999"]]];
        yield 'empty entry' => [[]];
    }

    #[Test]
    #[DataProvider('hostileShapes')]
    public function no_input_makes_the_mapping_throw(array $detail): void
    {
        $mapped = TransactionDetail::fromEntry($this->entry($detail));

        $this->assertIsArray($mapped);
        foreach ($mapped as $column => $value) {
            $this->assertTrue($value === null || is_string($value), "{$column} is a string or null");
            if (is_string($value)) {
                $this->assertTrue(mb_check_encoding($value, 'UTF-8'), "{$column} holds valid UTF-8");
            }
        }
    }
}
