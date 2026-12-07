<?php

namespace Tests\Unit\Sync;

use Carbon\CarbonInterface;
use ClarionApp\PlaidIntegration\Sync\HealthValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The total parsers for Plaid's /item/get and /institutions/get_by_id
 * answers. Both take the decoded response body and return an array keyed by
 * the column each value is written to. The key's presence is the signal:
 *
 * - key absent: keep the stored value (the value was absent, malformed or out
 *   of range);
 * - key present: write that value. For `consent_expires_at` a present `null`
 *   means "no expiry" and clears the stored date.
 *
 * Only the public entry points are exercised.
 */
class HealthValuesTest extends TestCase
{
    private function itemBody(array $item = [], array $status = []): array
    {
        return [
            'item'       => $item + [
                'item_id'                 => 'item-fixture-0001',
                'institution_id'          => 'ins_fixture_1',
                'consent_expiration_time' => '2027-03-01T12:00:00Z',
                'error'                   => null,
            ],
            'status'     => ['transactions' => $status + [
                'last_successful_update' => '2026-12-05T08:00:00Z',
                'last_failed_update'     => null,
            ]],
            'request_id' => 'req-item-get-1',
        ];
    }

    private function instBody(array $institution = []): array
    {
        return [
            'institution' => $institution + [
                'institution_id' => 'ins_fixture_1',
                'name'           => 'First Platypus Bank',
                'url'            => 'https://www.platypus.example',
                'oauth'          => false,
                'status'         => [
                    'transactions_updates' => ['status' => 'HEALTHY'],
                    'item_logins'          => ['status' => 'HEALTHY'],
                ],
            ],
            'request_id'  => 'req-institution-1',
        ];
    }

    private function utc(mixed $value): string
    {
        $this->assertInstanceOf(CarbonInterface::class, $value, 'an instant is returned as a date object');
        $this->assertSame(0, $value->getOffset(), 'the instant is in UTC');

        return $value->format('Y-m-d H:i:s');
    }

    // ---- fromItemGet ---------------------------------------------------

    #[Test]
    public function a_valid_consent_expiry_becomes_a_utc_instant(): void
    {
        $out = HealthValues::fromItemGet($this->itemBody());

        $this->assertArrayHasKey('consent_expires_at', $out);
        $this->assertSame('2027-03-01 12:00:00', $this->utc($out['consent_expires_at']));
    }

    #[Test]
    public function an_offset_expiry_is_converted_to_utc(): void
    {
        $out = HealthValues::fromItemGet($this->itemBody(['consent_expiration_time' => '2027-03-01T12:00:00-05:00']));

        $this->assertSame('2027-03-01 17:00:00', $this->utc($out['consent_expires_at']));
    }

    #[Test]
    public function a_present_null_consent_expiry_is_an_explicit_clear(): void
    {
        $out = HealthValues::fromItemGet($this->itemBody(['consent_expiration_time' => null]));

        $this->assertTrue(array_key_exists('consent_expires_at', $out), 'the key is present');
        $this->assertTrue(is_null($out['consent_expires_at']), 'and its value is null: no expiry');
    }

    #[Test]
    public function an_absent_consent_expiry_is_kept(): void
    {
        $body = $this->itemBody();
        unset($body['item']['consent_expiration_time']);

        $this->assertArrayNotHasKey('consent_expires_at', HealthValues::fromItemGet($body));
    }

    #[Test]
    #[DataProvider('unusableExpiries')]
    public function a_malformed_or_out_of_range_consent_expiry_is_kept(mixed $value): void
    {
        $out = HealthValues::fromItemGet($this->itemBody(['consent_expiration_time' => $value]));

        $this->assertArrayNotHasKey('consent_expires_at', $out);
    }

    public static function unusableExpiries(): array
    {
        return [
            'not a date'      => ['soon'],
            'empty string'    => [''],
            'a number'        => [20270301],
            'a list'          => [['2027-03-01T12:00:00Z']],
            'year 1999'       => ['1999-12-31T23:59:59Z'],
            'year 2100'       => ['2100-01-01T00:00:00Z'],
            'year 9999'       => ['9999-12-31T23:59:59Z'],
            'impossible date' => ['2027-02-30T12:00:00Z'],
        ];
    }

    #[Test]
    public function the_year_bounds_are_inclusive_at_2000_and_2099(): void
    {
        $low = HealthValues::fromItemGet($this->itemBody(['consent_expiration_time' => '2000-01-01T00:00:00Z']));
        $high = HealthValues::fromItemGet($this->itemBody(['consent_expiration_time' => '2099-12-31T23:59:59Z']));

        $this->assertSame('2000-01-01 00:00:00', $this->utc($low['consent_expires_at']));
        $this->assertSame('2099-12-31 23:59:59', $this->utc($high['consent_expires_at']));
    }

    #[Test]
    public function valid_bank_times_become_utc_instants(): void
    {
        $out = HealthValues::fromItemGet($this->itemBody([], [
            'last_successful_update' => '2026-12-05T08:00:00Z',
            'last_failed_update'     => '2026-12-04T22:30:00+02:00',
        ]));

        $this->assertSame('2026-12-05 08:00:00', $this->utc($out['bank_last_success_at']));
        $this->assertSame('2026-12-04 20:30:00', $this->utc($out['bank_last_failure_at']));
    }

    #[Test]
    public function a_present_null_bank_time_is_omitted_not_cleared(): void
    {
        $out = HealthValues::fromItemGet($this->itemBody([], [
            'last_successful_update' => null,
            'last_failed_update'     => null,
        ]));

        $this->assertArrayNotHasKey('bank_last_success_at', $out);
        $this->assertArrayNotHasKey('bank_last_failure_at', $out);
    }

    #[Test]
    public function absent_or_malformed_bank_times_are_omitted(): void
    {
        $absent = $this->itemBody();
        unset($absent['status']['transactions']['last_successful_update']);
        $out = HealthValues::fromItemGet($absent);
        $this->assertArrayNotHasKey('bank_last_success_at', $out);

        $out = HealthValues::fromItemGet($this->itemBody([], [
            'last_successful_update' => 'yesterday',
            'last_failed_update'     => '1999-01-01T00:00:00Z',
        ]));
        $this->assertArrayNotHasKey('bank_last_success_at', $out);
        $this->assertArrayNotHasKey('bank_last_failure_at', $out);

        $out = HealthValues::fromItemGet($this->itemBody([], ['last_failed_update' => '2100-01-01T00:00:00Z']));
        $this->assertArrayNotHasKey('bank_last_failure_at', $out);
    }

    #[Test]
    public function a_valid_institution_id_is_kept_and_an_invalid_one_dropped(): void
    {
        $this->assertSame(
            'ins_fixture-1',
            HealthValues::fromItemGet($this->itemBody(['institution_id' => 'ins_fixture-1']))['institution_id'] ?? null
        );

        $sixtyFour = str_repeat('a', 64);
        $this->assertSame(
            $sixtyFour,
            HealthValues::fromItemGet($this->itemBody(['institution_id' => $sixtyFour]))['institution_id'] ?? null
        );

        foreach ([str_repeat('a', 65), 'ins x!', '', 'ins/1', "ins_1\n", 42, null, ['ins_1']] as $bad) {
            $this->assertArrayNotHasKey(
                'institution_id',
                HealthValues::fromItemGet($this->itemBody(['institution_id' => $bad])),
                'dropped: '.json_encode($bad)
            );
        }
    }

    #[Test]
    public function the_item_error_and_the_institution_name_never_appear_in_the_result(): void
    {
        $out = HealthValues::fromItemGet($this->itemBody([
            'error'            => [
                'error_type'      => 'ITEM_ERROR',
                'error_code'      => 'ITEM_LOGIN_REQUIRED',
                'error_message'   => 'SENTINEL-ITEM-ERROR-TEXT',
                'display_message' => 'SENTINEL-DISPLAY-TEXT',
            ],
            'institution_name' => 'SENTINEL-INSTITUTION-NAME',
        ]));

        $this->assertNotSame([], $out, 'premise: the valid values are parsed');
        $this->assertArrayNotHasKey('error', $out);
        $this->assertArrayNotHasKey('institution_name', $out);
        $this->assertStringNotContainsString('SENTINEL', json_encode($out));
    }

    // ---- fromInstitution -----------------------------------------------

    #[Test]
    public function a_valid_institution_answer_is_parsed(): void
    {
        $out = HealthValues::fromInstitution($this->instBody());

        $this->assertSame('First Platypus Bank', $out['name'] ?? null);
        $this->assertSame('https://www.platypus.example', $out['website'] ?? null);
        $this->assertSame(false, $out['oauth'] ?? null);
        $this->assertSame('healthy', $out['health'] ?? null);
    }

    #[Test]
    public function a_long_name_is_cut_to_255_characters_without_splitting_a_multibyte_character(): void
    {
        // 254 ASCII characters, then a 4-byte character straddling the bound.
        $name = str_repeat('a', 254).'😀'.str_repeat('b', 300);

        $out = HealthValues::fromInstitution($this->instBody(['name' => $name]));

        $this->assertArrayHasKey('name', $out);
        $this->assertSame(255, mb_strlen($out['name'], 'UTF-8'));
        $this->assertTrue(mb_check_encoding($out['name'], 'UTF-8'));
        $this->assertSame(str_repeat('a', 254).'😀', $out['name']);
    }

    #[Test]
    #[DataProvider('unusableNames')]
    public function an_empty_or_whitespace_name_is_dropped(mixed $name): void
    {
        $this->assertArrayNotHasKey('name', HealthValues::fromInstitution($this->instBody(['name' => $name])));
    }

    public static function unusableNames(): array
    {
        return [
            'empty'      => [''],
            'spaces'     => ['   '],
            'whitespace' => ["\t\n \r"],
            'null'       => [null],
            'a number'   => [42],
            'a list'     => [['Bank']],
        ];
    }

    #[Test]
    public function an_absolute_http_or_https_url_with_a_host_is_kept(): void
    {
        foreach (['https://www.platypus.example', 'http://platypus.example/path?q=1'] as $url) {
            $this->assertSame(
                $url,
                HealthValues::fromInstitution($this->instBody(['url' => $url]))['website'] ?? null,
                $url
            );
        }
    }

    #[Test]
    #[DataProvider('unusableUrls')]
    public function a_url_that_is_not_absolute_http_with_a_host_is_dropped(mixed $url): void
    {
        $this->assertArrayNotHasKey('website', HealthValues::fromInstitution($this->instBody(['url' => $url])));
    }

    public static function unusableUrls(): array
    {
        return [
            'relative path'  => ['/banks/platypus'],
            'bare host'      => ['www.platypus.example'],
            'javascript'     => ['javascript:alert(1)'],
            'ftp'            => ['ftp://platypus.example/file'],
            'no host'        => ['https://'],
            'no host, path'  => ['https:///path'],
            'empty'          => [''],
            'null'           => [null],
            'a number'       => [7],
            'a list'         => [['https://platypus.example']],
        ];
    }

    #[Test]
    public function a_url_longer_than_512_characters_is_dropped_not_cut(): void
    {
        $exact = 'https://platypus.example/'.str_repeat('a', 512 - strlen('https://platypus.example/'));
        $this->assertSame(512, strlen($exact), 'premise');

        $this->assertSame($exact, HealthValues::fromInstitution($this->instBody(['url' => $exact]))['website'] ?? null);

        $over = $exact.'a';
        $this->assertArrayNotHasKey('website', HealthValues::fromInstitution($this->instBody(['url' => $over])));
    }

    #[Test]
    public function oauth_is_kept_only_when_it_is_a_boolean(): void
    {
        $this->assertSame(true, HealthValues::fromInstitution($this->instBody(['oauth' => true]))['oauth'] ?? 'absent');
        $this->assertSame(false, HealthValues::fromInstitution($this->instBody(['oauth' => false]))['oauth'] ?? 'absent');

        foreach (['true', 'false', 1, 0, 'yes', null, [], [true]] as $bad) {
            $this->assertArrayNotHasKey(
                'oauth',
                HealthValues::fromInstitution($this->instBody(['oauth' => $bad])),
                'dropped: '.json_encode($bad)
            );
        }
    }

    #[Test]
    #[DataProvider('healthFolds')]
    public function the_two_product_statuses_fold_to_the_worst(?string $updates, ?string $logins, ?string $expected): void
    {
        $status = [];
        if ($updates !== null) {
            $status['transactions_updates'] = ['status' => $updates];
        }
        if ($logins !== null) {
            $status['item_logins'] = ['status' => $logins];
        }

        $out = HealthValues::fromInstitution($this->instBody(['status' => $status]));

        if ($expected === null) {
            $this->assertArrayNotHasKey('health', $out);
        } else {
            $this->assertSame($expected, $out['health'] ?? null);
        }
    }

    public static function healthFolds(): array
    {
        return [
            'both healthy'               => ['HEALTHY', 'HEALTHY', 'healthy'],
            'degraded beats healthy'     => ['HEALTHY', 'DEGRADED', 'degraded'],
            'degraded beats healthy (2)' => ['DEGRADED', 'HEALTHY', 'degraded'],
            'down beats degraded'        => ['DEGRADED', 'DOWN', 'down'],
            'down beats healthy'         => ['DOWN', 'HEALTHY', 'down'],
            'lower case'                 => ['healthy', 'down', 'down'],
            'mixed case'                 => ['Degraded', 'hEaLtHy', 'degraded'],
            'only updates'               => ['DEGRADED', null, 'degraded'],
            'only logins'                => [null, 'DOWN', 'down'],
            'unknown ignored'            => ['HEALTHY', 'BROKEN', 'healthy'],
            'unknown only'               => ['BROKEN', 'WORSE', null],
            'neither present'            => [null, null, null],
        ];
    }

    #[Test]
    public function an_unknown_status_is_ignored_even_beside_a_down_one(): void
    {
        $out = HealthValues::fromInstitution($this->instBody(['status' => [
            'transactions_updates' => ['status' => 'CATASTROPHIC'],
            'item_logins'          => ['status' => 'DOWN'],
        ]]));

        $this->assertSame('down', $out['health'] ?? null);
    }

    #[Test]
    public function health_incident_titles_never_appear_in_the_result(): void
    {
        $out = HealthValues::fromInstitution($this->instBody([
            'status' => [
                'transactions_updates' => [
                    'status'           => 'DEGRADED',
                    'breakdown'        => ['success' => 0.5],
                    'last_status_change' => '2026-12-05T01:00:00Z',
                ],
                'item_logins'          => ['status' => 'HEALTHY'],
                'health_incidents'     => [['title' => 'SENTINEL-INCIDENT-TITLE']],
            ],
            'health_incidents' => [['title' => 'SENTINEL-INCIDENT-TITLE']],
        ]));

        $this->assertSame('degraded', $out['health'] ?? null, 'premise: the status is parsed');
        $this->assertStringNotContainsString('SENTINEL', json_encode($out));
    }

    // ---- totality ------------------------------------------------------

    #[Test]
    #[DataProvider('hostileShapes')]
    public function hostile_shapes_return_an_array_and_never_throw(array $body): void
    {
        $this->assertIsArray(HealthValues::fromItemGet($body));
        $this->assertIsArray(HealthValues::fromInstitution($body));
    }

    public static function hostileShapes(): array
    {
        return [
            'empty'                    => [[]],
            'a list'                   => [[1, 2, 3]],
            'item is a string'         => [['item' => 'x']],
            'item is a list'           => [['item' => ['a', 'b']]],
            'item is null'             => [['item' => null]],
            'status is a string'       => [['status' => 'HEALTHY']],
            'status is a number'       => [['status' => 5]],
            'transactions is a string' => [['status' => ['transactions' => 'ok']]],
            'transactions null'        => [['item' => ['consent_expiration_time' => null], 'status' => ['transactions' => null]]],
            'nested nulls'             => [['item' => ['institution_id' => null], 'status' => ['transactions' => ['last_successful_update' => null]]]],
            'institution a string'     => [['institution' => 'Bank']],
            'institution a list'       => [['institution' => [1, 2]]],
            'institution status str'   => [['institution' => ['status' => 'HEALTHY']]],
            'product status a string'  => [['institution' => ['status' => ['item_logins' => 'DOWN', 'transactions_updates' => 3]]]],
            'product status nested'    => [['institution' => ['status' => ['item_logins' => ['status' => ['DOWN']]]]]],
            'invalid utf-8'            => [['institution' => ['name' => "bad\xC3\x28name", 'url' => "https://x\xFF.example"]]],
            'huge nested'              => [['item' => ['consent_expiration_time' => [[[[['x']]]]]]]],
        ];
    }

    // ---- consented products (the union of Plaid's three lists) ----------

    /** An /item/get body whose item carries exactly the given product lists. */
    private function productsBody(array $lists): array
    {
        $body = $this->itemBody();
        foreach ($lists as $key => $value) {
            $body['item'][$key] = $value;
        }

        return $body;
    }

    #[DataProvider('productReports')]
    #[Test]
    public function the_record_is_the_sorted_union_of_whichever_lists_are_present(array $lists, string $expected): void
    {
        $out = HealthValues::fromItemGet($this->productsBody($lists));

        $this->assertArrayHasKey('consented_products', $out);
        $this->assertSame($expected, $out['consented_products']);
    }

    public static function productReports(): array
    {
        return [
            'the union, not consented wins'      => [['consented_products' => ['transactions'], 'products' => ['transactions', 'liabilities']], 'liabilities,transactions'],
            'consented alone'                    => [['consented_products' => ['liabilities']], 'liabilities'],
            'products alone'                     => [['products' => ['transactions', 'liabilities']], 'liabilities,transactions'],
            'billed alone'                       => [['billed_products' => ['transactions']], 'transactions'],
            'empty consented beside billed'      => [['consented_products' => [], 'billed_products' => ['transactions']], 'transactions'],
            'all three, overlapping'             => [['consented_products' => ['investments'], 'products' => ['transactions'], 'billed_products' => ['transactions', 'liabilities']], 'investments,liabilities,transactions'],
            'sorted whatever the order'          => [['products' => ['transactions', 'auth', 'liabilities']], 'auth,liabilities,transactions'],
            'duplicates dropped'                 => [['consented_products' => ['liabilities', 'liabilities'], 'products' => ['liabilities', 'transactions', 'transactions']], 'liabilities,transactions'],
            'a bad token dropped, a good kept'   => [['products' => ['liabilities', 'Transactions', 'with space', 7, null, ['x'], 'a1', str_repeat('a', 33)]], 'liabilities'],
            'a 32 character token is kept'       => [['products' => [str_repeat('a', 32)]], str_repeat('a', 32)],
            'a non-list beside a list'           => [['consented_products' => 'liabilities', 'products' => ['transactions']], 'transactions'],
        ];
    }

    #[DataProvider('absentReports')]
    #[Test]
    public function no_usable_list_leaves_the_key_absent(array $lists): void
    {
        $this->assertArrayNotHasKey('consented_products', HealthValues::fromItemGet($this->productsBody($lists)));
    }

    public static function absentReports(): array
    {
        return [
            'none of the three'               => [[]],
            'available products is never read' => [['available_products' => ['liabilities']]],
            'all three non-lists'             => [['consented_products' => 'liabilities', 'products' => null, 'billed_products' => 5]],
            'all three empty'                 => [['consented_products' => [], 'products' => [], 'billed_products' => []]],
            'every token invalid'             => [['consented_products' => ['LIABILITIES', 'a b', 3], 'billed_products' => [str_repeat('x', 33), '']]],
        ];
    }

    #[Test]
    public function available_products_adds_nothing_to_the_union(): void
    {
        $out = HealthValues::fromItemGet($this->productsBody(['billed_products' => ['transactions'], 'available_products' => ['liabilities', 'investments']]));

        $this->assertArrayHasKey('consented_products', $out);
        $this->assertSame('transactions', $out['consented_products']);
    }

    #[Test]
    public function a_list_longer_than_255_characters_is_cut_at_a_whole_token(): void
    {
        $tokens = [];
        foreach (range('a', 'e') as $first) {
            foreach (range('a', 'h') as $second) {
                $tokens[] = 'tok_'.$first.$second.'_b';
            }
        }
        $this->assertSame(40, count($tokens));
        $this->assertGreaterThan(255, strlen(implode(',', $tokens)), 'premise: the joined list is too long');
        shuffle($tokens);

        $out = HealthValues::fromItemGet($this->productsBody(['consented_products' => $tokens]));

        $this->assertArrayHasKey('consented_products', $out);
        $sorted = $tokens;
        sort($sorted);
        $expected = [];
        foreach ($sorted as $token) {
            if (strlen(implode(',', [...$expected, $token])) > 255) {
                break;
            }
            $expected[] = $token;
        }
        $this->assertLessThan(count($sorted), count($expected), 'premise: something was cut');
        $this->assertSame(implode(',', $expected), $out['consented_products'], 'the first whole tokens of the sorted list that fit in 255');
        $this->assertLessThanOrEqual(255, strlen($out['consented_products']));
    }

    #[Test]
    public function the_product_report_never_carries_the_item_error_or_the_institution_name(): void
    {
        $out = HealthValues::fromItemGet($this->productsBody([
            'products'         => ['liabilities'],
            'institution_name' => 'SENTINEL-PLAID-SIDE-NAME',
            'error'            => ['error_message' => 'SENTINEL-ERROR-TEXT'],
        ]));

        $this->assertArrayHasKey('consented_products', $out);
        $this->assertStringNotContainsString('SENTINEL', json_encode($out));
    }

    // ---- fromInstitution: does the institution offer liabilities --------

    /** An institution body whose `products` key is exactly $products, or missing when $present is false. */
    private function institutionProducts(mixed $products, bool $present = true): array
    {
        $body = $this->instBody();
        if ($present) {
            $body['institution']['products'] = $products;
        }

        return $body;
    }

    #[DataProvider('institutionOffers')]
    #[Test]
    public function an_institution_products_list_gives_supports_liabilities(array $products, bool $expected): void
    {
        $out = HealthValues::fromInstitution($this->institutionProducts($products));

        $this->assertArrayHasKey('supports_liabilities', $out);
        $this->assertSame($expected, $out['supports_liabilities']);
    }

    public static function institutionOffers(): array
    {
        return [
            'offers it'                       => [['transactions', 'liabilities'], true],
            'transactions only'               => [['transactions'], false],
            'an empty list'                   => [[], false],
            'non-strings ignored, one found'  => [['transactions', 7, null, 'liabilities'], true],
            'only non-strings'                => [[7, null, ['liabilities']], false],
            'a different case is not a match' => [['Liabilities'], false],
        ];
    }

    #[DataProvider('institutionProductsUnusable')]
    #[Test]
    public function an_institution_without_a_products_list_leaves_the_key_absent(mixed $products, bool $present): void
    {
        $this->assertArrayNotHasKey('supports_liabilities', HealthValues::fromInstitution($this->institutionProducts($products, $present)));
    }

    public static function institutionProductsUnusable(): array
    {
        return [
            'absent' => [null, false],
            'null'   => [null, true],
            'string' => ['liabilities', true],
            'object' => [['liabilities' => true, 'transactions' => true], true],
        ];
    }

    // ---- fromInstitution: does the institution offer statements ----------

    public static function statementOffers(): array
    {
        return [
            'offers it'                       => [['transactions', 'statements'], true],
            'all three'                       => [['transactions', 'liabilities', 'investments', 'statements'], true],
            'the others without it'           => [['transactions', 'liabilities', 'investments'], false],
            'transactions only'               => [['transactions'], false],
            'an empty list'                   => [[], false],
            'non-strings ignored, one found'  => [['transactions', 7, null, 'statements'], true],
            'only non-strings'                => [[7, null, ['statements']], false],
            'a different case is not a match' => [['Statements'], false],
            'a longer name is not a match'    => [['statements_extra', 'statement'], false],
        ];
    }

    #[DataProvider('statementOffers')]
    #[Test]
    public function an_institution_products_list_gives_supports_statements_and_leaves_the_other_two_flags_as_they_were(array $products, bool $expected): void
    {
        $out = HealthValues::fromInstitution($this->institutionProducts($products));

        $this->assertArrayHasKey('supports_statements', $out);
        $this->assertSame($expected, $out['supports_statements']);
        $this->assertArrayHasKey('supports_liabilities', $out);
        $this->assertArrayHasKey('supports_investments', $out);
        $this->assertSame(in_array('liabilities', $products, true), $out['supports_liabilities']);
        $this->assertSame(in_array('investments', $products, true), $out['supports_investments']);
    }

    #[DataProvider('institutionProductsUnusable')]
    #[Test]
    public function an_institution_without_a_products_list_leaves_the_statements_key_absent_and_the_others_too(mixed $products, bool $present): void
    {
        $out = HealthValues::fromInstitution($this->institutionProducts($products, $present));

        $this->assertArrayNotHasKey('supports_statements', $out);
        $this->assertArrayNotHasKey('supports_liabilities', $out);
        $this->assertArrayNotHasKey('supports_investments', $out);
    }

    #[Test]
    public function the_products_list_changes_none_of_the_other_institution_keys(): void
    {
        $with = HealthValues::fromInstitution($this->institutionProducts(['transactions', 'liabilities']));
        $without = HealthValues::fromInstitution($this->institutionProducts(null, false));

        $this->assertEqualsCanonicalizing(['name', 'website', 'oauth', 'health'], array_keys($without), 'no product key beside the four existing ones');
        $this->assertEqualsCanonicalizing(['name', 'website', 'oauth', 'health', 'supports_liabilities', 'supports_investments', 'supports_statements'], array_keys($with), 'exactly three product keys');
        unset($with['supports_liabilities'], $with['supports_investments'], $with['supports_statements']);
        $this->assertEquals($without, $with);
    }

    // ---- fromInstitution: does the institution offer investments --------

    public static function investmentOffers(): array
    {
        return [
            'offers it'                       => [['transactions', 'investments'], true],
            'all three'                       => [['transactions', 'liabilities', 'investments'], true],
            'liabilities without it'          => [['transactions', 'liabilities'], false],
            'transactions only'               => [['transactions'], false],
            'an empty list'                   => [[], false],
            'non-strings ignored, one found'  => [['transactions', 7, null, 'investments'], true],
            'only non-strings'                => [[7, null, ['investments']], false],
            'a different case is not a match' => [['Investments'], false],
            'a longer name is not a match'    => [['investments_extra', 'investment'], false],
        ];
    }

    #[DataProvider('investmentOffers')]
    #[Test]
    public function an_institution_products_list_gives_supports_investments(array $products, bool $expected): void
    {
        $out = HealthValues::fromInstitution($this->institutionProducts($products));

        $this->assertArrayHasKey('supports_investments', $out);
        $this->assertSame($expected, $out['supports_investments']);
    }

    #[DataProvider('institutionProductsUnusable')]
    #[Test]
    public function an_institution_without_a_products_list_leaves_the_investments_key_absent(mixed $products, bool $present): void
    {
        $this->assertArrayNotHasKey('supports_investments', HealthValues::fromInstitution($this->institutionProducts($products, $present)));
    }

    #[DataProvider('investmentOffers')]
    #[Test]
    public function the_liabilities_key_is_unchanged_by_what_investments_says(array $products, bool $ignored): void
    {
        $out = HealthValues::fromInstitution($this->institutionProducts($products));

        $this->assertArrayHasKey('supports_liabilities', $out);
        $this->assertSame(in_array('liabilities', $products, true), $out['supports_liabilities'], 'liabilities answers from its own entry only');
    }
}
