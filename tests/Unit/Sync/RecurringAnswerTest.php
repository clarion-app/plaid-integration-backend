<?php

namespace Tests\Unit\Sync;

use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\RecurringAnswer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Research R1 (the read table and answer validity), D11, G12, FR-020:
 * RecurringAnswer::parse() is pure. Every body here is built by
 * PlaidResponses::recurringGet()/stream() and decoded through the real
 * PlaidClient decoding path (its private decode(), the one post() uses), so
 * every amount arrives as the exact string Plaid sent.
 *
 * parse($body, $userId) returns the streams keyed by plaid_stream_id, each a
 * value array with exactly VALUE_KEYS, or null for a malformed answer.
 */
class RecurringAnswerTest extends TestCase
{
    private const USER = '8a6f2c1e-0d4b-4f7a-9c3e-143000000042';

    /** The keys of every stream value array, which are the stored columns the answer decides. */
    private const VALUE_KEYS = [
        'plaid_stream_id', 'plaid_account_id', 'direction', 'description', 'merchant_name', 'frequency',
        'category_primary', 'category_detailed',
        'average_amount', 'average_currency_code', 'average_currency_is_official',
        'last_amount', 'last_currency_code', 'last_currency_is_official',
        'first_date', 'last_date', 'predicted_next_date',
        'plaid_is_active', 'plaid_status', 'transaction_ids',
    ];

    /**
     * The body as post() hands it over: the response JSON through the
     * client's own decode(). $rawTokens swaps a quoted placeholder for the
     * exact JSON token Plaid would send ("__RAW__" => '123456789012345.25').
     *
     * @param list<array> $inflow
     * @param list<array> $outflow
     * @param array<string, string> $rawTokens
     */
    private function decoded(array $inflow, array $outflow, array $rawTokens = []): array
    {
        $json = json_encode(PlaidResponses::recurringGet($inflow, $outflow)['body']);
        $json = strtr($json, $rawTokens);

        $body = (new ReflectionMethod(PlaidClient::class, 'decode'))->invoke(null, $json);
        $this->assertIsArray($body, 'premise: the real decoding path returns the body');

        return $body;
    }

    /** @return array<string, array<string, mixed>>|null */
    private function parse(array $inflow, array $outflow = [], array $rawTokens = []): ?array
    {
        return RecurringAnswer::parse($this->decoded($inflow, $outflow, $rawTokens), self::USER);
    }

    /** The one stream a one-stream answer yields (fails when it yields none or more). */
    private function only(?array $parsed): array
    {
        $this->assertIsArray($parsed, 'a valid answer');
        $this->assertCount(1, $parsed, 'exactly one stream is kept');

        return array_values($parsed)[0];
    }

    /** One stream, inflow, with $overrides, and what parse() makes of it. */
    private function one(array $overrides, array $rawTokens = []): array
    {
        return $this->only($this->parse([PlaidResponses::stream($overrides)], [], $rawTokens));
    }

    /** The key exists and holds null (a missing key is a different, wrong, answer). */
    private function assertNullAt(array $stream, string $key, string $message = ''): void
    {
        $this->assertArrayHasKey($key, $stream, $message !== '' ? $message : $key);
        $this->assertNull($stream[$key], $message !== '' ? $message : $key);
    }

    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }

    #[Test]
    public function a_default_stream_is_read_field_by_field_into_exactly_the_stored_columns(): void
    {
        $parsed = $this->parse([PlaidResponses::stream()], []);

        $this->assertIsArray($parsed);
        $this->assertSame(['stream-fixture-1'], array_keys($parsed), 'keyed by plaid_stream_id');
        $this->assertSame($this->sorted([
            'plaid_stream_id'              => 'stream-fixture-1',
            'plaid_account_id'             => DeterministicId::account(self::USER, 'acc-1'),
            'direction'                    => 'inflow',
            'description'                  => 'ACME PAYROLL',
            'merchant_name'                => 'Acme Payroll',
            'frequency'                    => 'MONTHLY',
            'category_primary'             => 'INCOME',
            'category_detailed'            => 'INCOME_WAGES',
            'average_amount'               => '-2500.5000',
            'average_currency_code'        => 'USD',
            'average_currency_is_official' => true,
            'last_amount'                  => '-2500.5000',
            'last_currency_code'           => 'USD',
            'last_currency_is_official'    => true,
            'first_date'                   => '2026-01-01',
            'last_date'                    => '2026-11-01',
            'predicted_next_date'          => '2026-12-01',
            'plaid_is_active'              => true,
            'plaid_status'                 => 'MATURE',
            'transaction_ids'              => '["txn-stream-1-a","txn-stream-1-b"]',
        ]), $this->sorted($parsed['stream-fixture-1']));
    }

    #[Test]
    public function the_direction_comes_from_the_array_never_from_the_sign(): void
    {
        $parsed = $this->parse(
            [PlaidResponses::stream(['stream_id' => 'refund-in', 'average_amount' => ['amount' => 40.0], 'last_amount' => ['amount' => 40.0]])],
            [PlaidResponses::stream(['stream_id' => 'credit-out', 'average_amount' => ['amount' => -15.0], 'last_amount' => ['amount' => -15.0]])],
        );

        $this->assertIsArray($parsed);
        $this->assertSame(['refund-in', 'credit-out'], array_keys($parsed));
        $this->assertSame('inflow', $parsed['refund-in']['direction'] ?? null, 'a positive amount in the inflow array is still inflow');
        $this->assertSame('outflow', $parsed['credit-out']['direction'] ?? null, 'a negative amount in the outflow array is still outflow');
        $this->assertSame('40.0000', $parsed['refund-in']['average_amount'] ?? null, 'the sign is kept as Plaid sent it');
        $this->assertSame('-15.0000', $parsed['credit-out']['average_amount'] ?? null);
    }

    #[Test]
    public function a_stream_id_seen_twice_in_one_answer_keeps_the_first(): void
    {
        $parsed = $this->parse(
            [
                PlaidResponses::stream(['stream_id' => 'dup', 'description' => 'first']),
                PlaidResponses::stream(['stream_id' => 'dup', 'description' => 'second same array']),
            ],
            [
                PlaidResponses::stream(['stream_id' => 'dup', 'description' => 'third other array']),
                PlaidResponses::stream(['stream_id' => 'other', 'description' => 'kept']),
            ],
        );

        $this->assertIsArray($parsed);
        $this->assertSame(['dup', 'other'], array_keys($parsed));
        $this->assertSame('first', $parsed['dup']['description'] ?? null, 'first wins, in either array');
        $this->assertSame('inflow', $parsed['dup']['direction'] ?? null);
    }

    #[Test]
    public function a_stream_with_an_unusable_identity_is_skipped_and_the_others_are_kept(): void
    {
        $skipped = [
            'a 65-character stream id'    => PlaidResponses::stream(['stream_id' => str_repeat('s', 65)]),
            'a stream id with a space'    => PlaidResponses::stream(['stream_id' => 'bad id']),
            'an empty stream id'          => PlaidResponses::stream(['stream_id' => '']),
            'a stream id with a slash'    => PlaidResponses::stream(['stream_id' => 'a/b']),
            'a missing stream id'         => PlaidResponses::stream(['stream_id' => PlaidResponses::OMIT]),
            'an empty account id'         => PlaidResponses::stream(['stream_id' => 'no-account', 'account_id' => '']),
            'a missing account id'        => PlaidResponses::stream(['stream_id' => 'no-account-2', 'account_id' => PlaidResponses::OMIT]),
        ];
        $kept = [
            PlaidResponses::stream(['stream_id' => str_repeat('k', 64)]),
            PlaidResponses::stream(['stream_id' => 'A-b_9']),
        ];

        $parsed = $this->parse(array_merge($kept, array_values($skipped)), [PlaidResponses::stream(['stream_id' => 'out-ok'])]);

        $this->assertIsArray($parsed);
        $this->assertSame([str_repeat('k', 64), 'A-b_9', 'out-ok'], array_keys($parsed), 'a 64-character id is allowed; every unusable stream is skipped, the others kept');
    }

    #[Test]
    public function the_account_is_the_deterministic_account_id_of_the_owner_and_no_row_is_needed(): void
    {
        $stream = $this->one(['account_id' => 'acc-77']);

        $this->assertSame(DeterministicId::account(self::USER, 'acc-77'), $stream['plaid_account_id'] ?? null);
        $this->assertNotSame(DeterministicId::account('someone-else', 'acc-77'), $stream['plaid_account_id'] ?? null);
    }

    #[Test]
    public function text_is_cut_to_its_column_bound_by_characters_not_bytes(): void
    {
        $long = fn (int $n, string $unit) => mb_substr(str_repeat($unit, $n), 0, $n);

        $stream = $this->one([
            'description'               => $long(600, 'é€漢'),
            'merchant_name'             => $long(300, '€漢é'),
            'personal_finance_category' => ['primary' => $long(200, '漢é€'), 'detailed' => $long(200, 'é漢€')],
        ]);

        $this->assertSame(512, mb_strlen((string) ($stream['description'] ?? '')));
        $this->assertSame($long(512, 'é€漢'), $stream['description'] ?? null, 'a cut, not a rewrite, and no split code point');
        $this->assertSame(255, mb_strlen((string) ($stream['merchant_name'] ?? '')));
        $this->assertSame(128, mb_strlen((string) ($stream['category_primary'] ?? '')));
        $this->assertSame(128, mb_strlen((string) ($stream['category_detailed'] ?? '')));
        $this->assertTrue(mb_check_encoding((string) $stream['description'], 'UTF-8'));
    }

    #[Test]
    public function a_missing_description_is_an_empty_string_and_empty_merchant_and_categories_are_null(): void
    {
        $absent = $this->one(['description' => PlaidResponses::OMIT, 'merchant_name' => '', 'personal_finance_category' => ['primary' => '', 'detailed' => '']]);
        $this->assertSame('', $absent['description'] ?? null, 'the column is NOT NULL');
        $this->assertNullAt($absent, 'merchant_name');
        $this->assertNullAt($absent, 'category_primary');
        $this->assertNullAt($absent, 'category_detailed');

        $nulls = $this->one(['description' => null, 'merchant_name' => null, 'personal_finance_category' => null]);
        $this->assertSame('', $nulls['description'] ?? null);
        $this->assertNullAt($nulls, 'merchant_name');
        $this->assertNullAt($nulls, 'category_primary');
        $this->assertNullAt($nulls, 'category_detailed');

        $this->assertSame('Acme Payroll', $this->one([])['merchant_name'] ?? null, 'premise: the default merchant is kept');
    }

    #[Test]
    public function frequency_and_status_outside_their_sets_become_unknown(): void
    {
        foreach (['WEEKLY', 'BIWEEKLY', 'SEMI_MONTHLY', 'MONTHLY', 'ANNUALLY', 'UNKNOWN'] as $frequency) {
            $this->assertSame($frequency, $this->one(['frequency' => $frequency])['frequency'] ?? null, $frequency);
        }
        foreach (['DAILY', 'monthly', '', 'QUARTERLY'] as $frequency) {
            $this->assertSame('UNKNOWN', $this->one(['frequency' => $frequency])['frequency'] ?? null, "'{$frequency}'");
        }
        $this->assertSame('UNKNOWN', $this->one(['frequency' => PlaidResponses::OMIT])['frequency'] ?? null, 'missing');
        $this->assertSame('UNKNOWN', $this->one(['frequency' => null])['frequency'] ?? null, 'null');

        foreach (['MATURE', 'EARLY_DETECTION', 'TOMBSTONED', 'UNKNOWN'] as $status) {
            $this->assertSame($status, $this->one(['status' => $status])['plaid_status'] ?? null, $status);
        }
        foreach (['WEIRD', 'mature', ''] as $status) {
            $this->assertSame('UNKNOWN', $this->one(['status' => $status])['plaid_status'] ?? null, "'{$status}'");
        }
        $this->assertSame('UNKNOWN', $this->one(['status' => PlaidResponses::OMIT])['plaid_status'] ?? null, 'missing');
    }

    #[Test]
    public function amounts_arrive_as_exact_strings_normalised_to_scale_four_with_the_sign_kept(): void
    {
        $cases = [
            'a fraction'                   => ['12.5', '12.5000'],
            'an integer'                   => ['300', '300.0000'],
            'a negative'                   => ['-42.15', '-42.1500'],
            'rounded half up at scale 4'   => ['10.12345', '10.1235'],
            'fifteen integer digits'       => ['123456789012345.25', '123456789012345.2500'],
            'zero'                         => ['0', '0.0000'],
        ];

        foreach ($cases as $label => [$token, $expected]) {
            $stream = $this->one(
                ['average_amount' => ['amount' => '__RAW__'], 'last_amount' => ['amount' => '__RAW__']],
                ['"__RAW__"' => $token],
            );

            $this->assertSame($expected, $stream['average_amount'] ?? 'missing', "{$label}: average");
            $this->assertSame($expected, $stream['last_amount'] ?? 'missing', "{$label}: last");
        }
    }

    #[Test]
    public function an_amount_too_large_not_a_plain_decimal_or_missing_is_null_and_the_stream_is_kept(): void
    {
        $unusable = [
            'a 20-digit amount'            => '12345678901234567890',
            'sixteen integer digits'       => '1234567890123456.5',
            'an exponent form'             => '5e3',
        ];

        foreach ($unusable as $label => $token) {
            $stream = $this->one(
                ['average_amount' => ['amount' => '__RAW__'], 'last_amount' => ['amount' => '__RAW__']],
                ['"__RAW__"' => $token],
            );

            $this->assertNullAt($stream, 'average_amount', "{$label}: average");
            $this->assertNullAt($stream, 'last_amount', "{$label}: last");
            $this->assertSame('stream-fixture-1', $stream['plaid_stream_id'] ?? null, "{$label}: the stream is kept");
        }

        $text = $this->one(['average_amount' => ['amount' => 'twelve'], 'last_amount' => ['amount' => null]]);
        $this->assertNullAt($text, 'average_amount', 'a non-decimal string');
        $this->assertNullAt($text, 'last_amount', 'a null amount');

        $gone = $this->one(['average_amount' => PlaidResponses::OMIT, 'last_amount' => PlaidResponses::OMIT]);
        $this->assertNullAt($gone, 'average_amount', 'a missing average_amount object');
        $this->assertNullAt($gone, 'last_currency_code', 'and no currency of its own');
        $this->assertFalse($gone['last_currency_is_official'] ?? 'missing');
    }

    #[Test]
    public function each_amount_keeps_its_own_currency_the_iso_code_first_then_the_unofficial_one(): void
    {
        $stream = $this->one([
            'average_amount' => ['iso_currency_code' => 'EUR', 'unofficial_currency_code' => 'XBT'],
            'last_amount'    => ['iso_currency_code' => null, 'unofficial_currency_code' => 'BTC'],
        ]);

        $this->assertSame('EUR', $stream['average_currency_code'] ?? null, 'ISO wins when both are given');
        $this->assertTrue($stream['average_currency_is_official'] ?? null);
        $this->assertSame('BTC', $stream['last_currency_code'] ?? null, 'the unofficial code when there is no ISO code');
        $this->assertFalse($stream['last_currency_is_official'] ?? null, 'official only when the ISO code was given');

        $none = $this->one(['average_amount' => ['iso_currency_code' => null, 'unofficial_currency_code' => null]]);
        $this->assertNullAt($none, 'average_currency_code');
        $this->assertFalse($none['average_currency_is_official'] ?? null);

        $this->assertSame('USD', $this->one(['last_amount' => ['iso_currency_code' => 'GBP']])['average_currency_code'] ?? null, 'the two currencies are independent');
    }

    #[Test]
    public function an_over_long_unofficial_currency_code_is_cut_to_sixteen_characters(): void
    {
        $stream = $this->one(['last_amount' => ['iso_currency_code' => null, 'unofficial_currency_code' => str_repeat('€', 40)]]);

        $this->assertSame(str_repeat('€', 16), $stream['last_currency_code'] ?? null);
        $this->assertFalse($stream['last_currency_is_official'] ?? null);
    }

    #[Test]
    public function a_date_is_kept_only_when_it_is_a_real_calendar_date_in_year_month_day_form(): void
    {
        $this->assertSame(
            ['2024-02-29', '2026-12-31', '2026-01-01'],
            array_map(
                fn (string $d) => $this->one(['first_date' => $d])['first_date'] ?? 'missing',
                ['2024-02-29', '2026-12-31', '2026-01-01']
            ),
            'real dates, a leap day included'
        );

        foreach (['2026-02-30', '2026-13-01', '2026-00-10', '20261201', '2026-1-5', '2026-12-01T00:00:00Z', '', 'tomorrow', ' 2026-12-01'] as $bad) {
            $stream = $this->one(['first_date' => $bad, 'last_date' => $bad, 'predicted_next_date' => $bad]);

            $this->assertNullAt($stream, 'first_date', "'{$bad}' first_date");
            $this->assertNullAt($stream, 'last_date', "'{$bad}' last_date");
            $this->assertNullAt($stream, 'predicted_next_date', "'{$bad}' predicted_next_date");
        }

        $nulls = $this->one(['first_date' => null, 'last_date' => PlaidResponses::OMIT, 'predicted_next_date' => 20261201]);
        $this->assertNullAt($nulls, 'first_date');
        $this->assertNullAt($nulls, 'last_date');
        $this->assertNullAt($nulls, 'predicted_next_date', 'a number is not a date');
    }

    #[Test]
    public function is_active_is_false_when_missing(): void
    {
        $this->assertTrue($this->one(['is_active' => true])['plaid_is_active'] ?? null);
        $this->assertFalse($this->one(['is_active' => false])['plaid_is_active'] ?? null);
        $this->assertFalse($this->one(['is_active' => PlaidResponses::OMIT])['plaid_is_active'] ?? 'missing');
        $this->assertFalse($this->one(['is_active' => null])['plaid_is_active'] ?? 'missing');
    }

    #[Test]
    public function transaction_ids_are_validated_de_duplicated_ordered_and_stored_as_a_json_string(): void
    {
        $ids = ['txn-1', str_repeat('t', 70), 'has space', '', 5, null, 'txn-2', 'txn-1', 'A_b-3', str_repeat('u', 64), ['nested'], 'txn-2'];

        $stream = $this->one(['transaction_ids' => $ids]);

        $this->assertIsString($stream['transaction_ids'] ?? null, 'a JSON string, never an array');
        $this->assertSame(
            '["txn-1","txn-2","A_b-3","'.str_repeat('u', 64).'"]',
            $stream['transaction_ids'] ?? null,
            'bad ids (70 characters, a space, empty, non-string) and duplicates dropped; the order kept'
        );
    }

    #[Test]
    public function only_the_last_five_hundred_transaction_ids_are_kept(): void
    {
        $ids = array_map(fn (int $i) => sprintf('txn-%04d', $i), range(1, 600));

        $stream = $this->one(['transaction_ids' => $ids]);

        $kept = json_decode((string) ($stream['transaction_ids'] ?? '[]'), true);
        $this->assertIsArray($kept);
        $this->assertCount(500, $kept);
        $this->assertSame('txn-0101', $kept[0], 'the newest 500 of 600 survive (Plaid lists by date)');
        $this->assertSame('txn-0600', $kept[499]);
    }

    #[Test]
    public function no_usable_transaction_ids_is_the_empty_json_list(): void
    {
        foreach ([
            'missing' => PlaidResponses::OMIT,
            'null'    => null,
            'empty'   => [],
            'all bad' => [str_repeat('x', 70), 'a b', ''],
        ] as $label => $value) {
            $stream = $this->one(['transaction_ids' => $value]);

            $this->assertSame('[]', $stream['transaction_ids'] ?? 'missing', $label);
        }
    }

    #[Test]
    public function the_ignored_fields_never_appear_in_the_output(): void
    {
        $stream = $this->one([
            'category'                    => ['SENTINEL-CATEGORY'],
            'is_user_modified'            => true,
            'last_user_modified_datetime' => '2026-12-03T00:00:00Z',
            'updated_datetime'            => '2026-12-03T11:11:11Z',
            'personal_finance_category'   => ['confidence_level' => 'SENTINEL-CONFIDENCE'],
        ]);

        $this->assertSame($this->sorted(array_flip(self::VALUE_KEYS)), $this->sorted(array_flip(array_keys($stream))), 'exactly the stored columns');
        $this->assertStringNotContainsString('SENTINEL', json_encode($stream));
        foreach (['category', 'is_user_modified', 'updated_datetime', 'last_user_modified_datetime', 'confidence_level'] as $ignored) {
            $this->assertArrayNotHasKey($ignored, $stream);
        }
    }

    #[Test]
    public function an_answer_is_valid_only_when_both_stream_arrays_are_present_lists(): void
    {
        $stream = PlaidResponses::stream();

        $malformed = [
            'an empty body'            => [],
            'only the inflow array'    => ['inflow_streams' => [$stream]],
            'only the outflow array'   => ['outflow_streams' => [$stream]],
            'inflow an object'         => ['inflow_streams' => ['a' => $stream], 'outflow_streams' => []],
            'outflow an object'        => ['inflow_streams' => [], 'outflow_streams' => ['a' => $stream]],
            'inflow a string'          => ['inflow_streams' => 'none', 'outflow_streams' => []],
            'outflow a number'         => ['inflow_streams' => [], 'outflow_streams' => 0],
            'inflow null'              => ['inflow_streams' => null, 'outflow_streams' => []],
            'a Plaid-shaped other body' => ['accounts' => [], 'request_id' => 'req-x'],
        ];
        foreach ($malformed as $label => $body) {
            $this->assertNull(RecurringAnswer::parse($body, self::USER), "{$label} is malformed, so no stream may be written");
        }

        $this->assertSame([], RecurringAnswer::parse(['inflow_streams' => [], 'outflow_streams' => []], self::USER), 'two empty lists are a valid answer with no streams');
        $this->assertIsArray(RecurringAnswer::parse(['inflow_streams' => [$stream], 'outflow_streams' => []], self::USER), 'premise: a well-formed body parses');
        $this->assertCount(1, RecurringAnswer::parse(['inflow_streams' => [$stream], 'outflow_streams' => []], self::USER));
    }
}
