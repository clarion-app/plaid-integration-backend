<?php

namespace Tests\Unit\Sync;

use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\LiabilityAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * LiabilityAnswer::parse() is pure. Every body here is built by PlaidResponses::liabilitiesGet() and
 * decoded through the real PlaidClient decoding path with
 * LiabilityAnswer::EXACT_KEYS, so every number arrives as the exact string
 * Plaid sent.
 *
 * parse($body, $userId) returns the value arrays keyed by the deterministic
 * account id, or null for a malformed answer.
 */
class LiabilityAnswerTest extends TestCase
{
    private const USER = '8a6f2c1e-0d4b-4f7a-9c3e-144000000042';

    /** Every column of a liability value array the answer decides. */
    private const VALUE_COLUMNS = [
        'kind', 'aprs', 'is_overdue',
        'last_payment_amount', 'last_payment_date', 'last_statement_balance', 'last_statement_issue_date',
        'minimum_payment_amount', 'next_payment_due_date',
        'interest_rate_percentage', 'interest_rate_type',
        'origination_principal_amount', 'origination_date', 'outstanding_interest_amount', 'expected_payoff_date',
        'loan_name', 'loan_status_type', 'loan_status_end_date', 'repayment_plan_type', 'repayment_plan_description',
        'maturity_date', 'next_monthly_payment', 'past_due_amount', 'current_late_fee', 'escrow_balance',
        'loan_type_description', 'loan_term',
    ];

    private const STUDENT_ONLY = [
        'outstanding_interest_amount', 'expected_payoff_date', 'loan_name', 'loan_status_type',
        'loan_status_end_date', 'repayment_plan_type', 'repayment_plan_description',
    ];

    private const MORTGAGE_ONLY = [
        'maturity_date', 'next_monthly_payment', 'past_due_amount', 'current_late_fee', 'escrow_balance',
        'loan_type_description', 'loan_term', 'interest_rate_type',
    ];

    /**
     * The body as post() hands it over: the response JSON through the
     * client's own decode() with the liability exact keys. $rawTokens swaps a
     * quoted placeholder for the exact JSON token Plaid would send
     * ('"__RAW__"' => '1e-5').
     *
     * @param array<string, string> $rawTokens
     */
    private function decoded(?array $credit, ?array $student, ?array $mortgage, array $rawTokens = []): array
    {
        $json = json_encode(PlaidResponses::liabilitiesGet($credit, $student, $mortgage)['body']);

        return $this->decodeJson(strtr($json, $rawTokens));
    }

    private function decodeJson(string $json): array
    {
        $body = (new ReflectionMethod(PlaidClient::class, 'decode'))->invoke(null, $json, LiabilityAnswer::EXACT_KEYS);
        $this->assertIsArray($body, 'premise: the real decoding path returns the body');

        return $body;
    }

    /** @return array<string, array<string, mixed>>|null */
    private function parse(?array $credit, ?array $student = null, ?array $mortgage = null, array $rawTokens = []): ?array
    {
        return LiabilityAnswer::parse($this->decoded($credit, $student, $mortgage, $rawTokens), self::USER);
    }

    private function accountKey(string $accountId): string
    {
        return DeterministicId::account(self::USER, $accountId);
    }

    /** The one value array a one-entry answer yields. */
    private function only(?array $parsed): array
    {
        $this->assertIsArray($parsed, 'a valid answer');
        $this->assertCount(1, $parsed, 'exactly one account is kept');

        return array_values($parsed)[0];
    }

    private function credit(array $overrides = [], array $rawTokens = []): array
    {
        return $this->only($this->parse([PlaidResponses::creditLiability('acc-card', $overrides)], null, null, $rawTokens));
    }

    private function student(array $overrides = [], array $rawTokens = []): array
    {
        return $this->only($this->parse(null, [PlaidResponses::studentLiability('acc-student', $overrides)], null, $rawTokens));
    }

    private function mortgage(array $overrides = [], array $rawTokens = []): array
    {
        return $this->only($this->parse(null, null, [PlaidResponses::mortgageLiability('acc-mortgage', $overrides)], $rawTokens));
    }

    /** The key exists and holds null (a missing key is a different, wrong, answer). */
    private function assertNullAt(array $value, string $key, string $message = ''): void
    {
        $this->assertArrayHasKey($key, $value, $message !== '' ? $message : $key);
        $this->assertNull($value[$key], $message !== '' ? $message : $key);
    }

    private function assertValueAt(mixed $expected, array $value, string $key, string $message = ''): void
    {
        $this->assertArrayHasKey($key, $value, $message !== '' ? $message : $key);
        $this->assertSame($expected, $value[$key], $message !== '' ? $message : $key);
    }

    private function long(int $n, string $unit = 'é€漢'): string
    {
        return mb_substr(str_repeat($unit, $n), 0, $n);
    }

    #[Test]
    public function a_credit_entry_is_read_field_by_field_under_the_stored_column_names(): void
    {
        $parsed = $this->parse([PlaidResponses::creditLiability('acc-card')]);

        $this->assertIsArray($parsed);
        $this->assertSame([$this->accountKey('acc-card')], array_keys($parsed), 'keyed by the deterministic account id');
        $value = $parsed[$this->accountKey('acc-card')];

        $this->assertValueAt('credit', $value, 'kind');
        $this->assertValueAt(false, $value, 'is_overdue');
        $this->assertValueAt('120.0000', $value, 'last_payment_amount');
        $this->assertValueAt('2026-11-20', $value, 'last_payment_date');
        $this->assertValueAt('1542.3300', $value, 'last_statement_balance');
        $this->assertValueAt('2026-11-28', $value, 'last_statement_issue_date');
        $this->assertValueAt('35.0000', $value, 'minimum_payment_amount');
        $this->assertValueAt('2026-12-23', $value, 'next_payment_due_date');
    }

    #[Test]
    public function a_student_entry_is_read_field_by_field_under_the_stored_column_names(): void
    {
        $value = $this->student();

        $this->assertValueAt('student', $value, 'kind');
        $this->assertValueAt('5.250000', $value, 'interest_rate_percentage');
        $this->assertValueAt(false, $value, 'is_overdue');
        $this->assertValueAt('250.0000', $value, 'last_payment_amount');
        $this->assertValueAt('2026-11-15', $value, 'last_payment_date');
        $this->assertValueAt('18250.4000', $value, 'last_statement_balance');
        $this->assertValueAt('2026-11-01', $value, 'last_statement_issue_date');
        $this->assertValueAt('250.0000', $value, 'minimum_payment_amount');
        $this->assertValueAt('2026-12-15', $value, 'next_payment_due_date');
        $this->assertValueAt('20000.0000', $value, 'origination_principal_amount');
        $this->assertValueAt('2024-09-01', $value, 'origination_date');
        $this->assertValueAt('310.7500', $value, 'outstanding_interest_amount');
        $this->assertValueAt('2034-06-30', $value, 'expected_payoff_date');
        $this->assertValueAt('Fixture Direct Loan', $value, 'loan_name');
        $this->assertValueAt('repayment', $value, 'loan_status_type');
        $this->assertValueAt('2034-06-30', $value, 'loan_status_end_date');
        $this->assertValueAt('standard', $value, 'repayment_plan_type');
        $this->assertValueAt('Standard repayment', $value, 'repayment_plan_description');
        $this->assertValueAt('[]', $value, 'aprs', 'a loan has no APR list');
    }

    #[Test]
    public function a_mortgage_entry_is_read_field_by_field_under_the_stored_column_names(): void
    {
        $value = $this->mortgage();

        $this->assertValueAt('mortgage', $value, 'kind');
        $this->assertValueAt('3.875000', $value, 'interest_rate_percentage', 'the mortgage rate is interest_rate.percentage');
        $this->assertValueAt('fixed', $value, 'interest_rate_type');
        $this->assertValueAt('0.0000', $value, 'current_late_fee');
        $this->assertValueAt('2450.1000', $value, 'escrow_balance');
        $this->assertValueAt('1850.0000', $value, 'last_payment_amount');
        $this->assertValueAt('2026-12-01', $value, 'last_payment_date');
        $this->assertValueAt('30 year', $value, 'loan_term');
        $this->assertValueAt('conventional', $value, 'loan_type_description');
        $this->assertValueAt('2051-01-01', $value, 'maturity_date');
        $this->assertValueAt('1850.0000', $value, 'next_monthly_payment');
        $this->assertValueAt('2027-01-01', $value, 'next_payment_due_date');
        $this->assertValueAt('2021-01-01', $value, 'origination_date');
        $this->assertValueAt('350000.0000', $value, 'origination_principal_amount');
        $this->assertValueAt('0.0000', $value, 'past_due_amount');
        $this->assertValueAt('[]', $value, 'aprs');
    }

    #[Test]
    public function every_value_array_carries_every_column_and_those_of_the_other_kinds_are_null(): void
    {
        foreach (['credit' => $this->credit(), 'student' => $this->student(), 'mortgage' => $this->mortgage()] as $kind => $value) {
            foreach (self::VALUE_COLUMNS as $column) {
                $this->assertArrayHasKey($column, $value, "{$kind}: {$column} is always present so a kind change nulls it");
            }
        }

        $credit = $this->credit();
        foreach (array_merge(self::STUDENT_ONLY, self::MORTGAGE_ONLY, ['interest_rate_percentage', 'origination_principal_amount', 'origination_date']) as $column) {
            $this->assertNullAt($credit, $column, "credit: {$column}");
        }
        foreach (self::MORTGAGE_ONLY as $column) {
            $this->assertNullAt($this->student(), $column, "student: {$column}");
        }
        foreach (self::STUDENT_ONLY as $column) {
            $this->assertNullAt($this->mortgage(), $column, "mortgage: {$column}");
        }
    }

    #[Test]
    public function an_account_seen_in_an_earlier_array_is_skipped_in_a_later_one_and_the_first_wins(): void
    {
        $parsed = $this->parse(
            [PlaidResponses::creditLiability('acc-dup', ['minimum_payment_amount' => 11.0])],
            [PlaidResponses::studentLiability('acc-dup', ['minimum_payment_amount' => 22.0]), PlaidResponses::studentLiability('acc-s2', ['minimum_payment_amount' => 33.0])],
            [PlaidResponses::mortgageLiability('acc-s2'), PlaidResponses::mortgageLiability('acc-m', ['past_due_amount' => 0.0])],
        );

        $this->assertIsArray($parsed);
        $this->assertSame(
            [$this->accountKey('acc-dup'), $this->accountKey('acc-s2'), $this->accountKey('acc-m')],
            array_keys($parsed),
            'credit, student and mortgage order; a repeated account id is skipped'
        );
        $this->assertValueAt('credit', $parsed[$this->accountKey('acc-dup')], 'kind');
        $this->assertValueAt('11.0000', $parsed[$this->accountKey('acc-dup')], 'minimum_payment_amount');
        $this->assertValueAt('student', $parsed[$this->accountKey('acc-s2')], 'kind');
        $this->assertValueAt('mortgage', $parsed[$this->accountKey('acc-m')], 'kind');
    }

    #[Test]
    public function an_entry_with_an_unusable_account_id_is_skipped_and_the_others_are_kept(): void
    {
        $skipped = [
            'a 65-character account id' => PlaidResponses::creditLiability(str_repeat('a', 65)),
            'an account id with a space' => PlaidResponses::creditLiability('bad id'),
            'an empty account id'        => PlaidResponses::creditLiability(''),
            'a null account id'          => PlaidResponses::creditLiability('x', ['account_id' => null]),
            'a missing account id'       => array_diff_key(PlaidResponses::creditLiability('x'), ['account_id' => 1]),
            'an account id with a slash' => PlaidResponses::creditLiability('a/b'),
        ];
        $kept = [
            PlaidResponses::creditLiability(str_repeat('k', 64)),
            PlaidResponses::creditLiability('A-b_9'),
        ];

        $parsed = $this->parse(array_merge($kept, array_values($skipped)));

        $this->assertIsArray($parsed);
        $this->assertSame(
            [$this->accountKey(str_repeat('k', 64)), $this->accountKey('A-b_9')],
            array_keys($parsed),
            'a 64-character id is allowed; every unusable entry is skipped, the others kept'
        );
    }

    #[Test]
    public function the_account_key_is_the_owners_deterministic_account_id(): void
    {
        $parsed = $this->parse([PlaidResponses::creditLiability('acc-77')]);

        $this->assertIsArray($parsed);
        $this->assertArrayHasKey(DeterministicId::account(self::USER, 'acc-77'), $parsed);
        $this->assertArrayNotHasKey(DeterministicId::account('someone-else', 'acc-77'), $parsed);
    }

    #[Test]
    public function credit_aprs_are_a_json_string_in_plaids_order_with_every_entry_kept(): void
    {
        $value = $this->credit();

        $this->assertIsString($value['aprs'] ?? null, 'aprs is a JSON string, never an array');
        $this->assertSame([
            ['type' => 'purchase_apr', 'percentage' => '15.240000', 'balance_subject_to_apr' => '1200.0000', 'interest_charge_amount' => '15.2100'],
            ['type' => 'special', 'percentage' => '0.000000', 'balance_subject_to_apr' => '300.5000', 'interest_charge_amount' => '0.0000'],
            ['type' => 'special', 'percentage' => '9.990000', 'balance_subject_to_apr' => '80.0000', 'interest_charge_amount' => '0.6600'],
        ], json_decode($value['aprs'], true), 'three entries, two of one type both kept, Plaid order, exact strings');
    }

    #[Test]
    public function an_unrecognised_apr_type_is_kept_under_its_cut_name_and_a_non_object_entry_is_skipped(): void
    {
        $value = $this->credit(['aprs' => [
            ['apr_percentage' => 3.5, 'apr_type' => 'brand_new_apr', 'balance_subject_to_apr' => null, 'interest_charge_amount' => null],
            'not an object',
            7,
            ['apr_percentage' => 4.5, 'apr_type' => $this->long(60), 'balance_subject_to_apr' => null, 'interest_charge_amount' => null],
        ]]);

        $aprs = json_decode((string) ($value['aprs'] ?? ''), true);
        $this->assertCount(2, $aprs, 'the two non-object entries are skipped');
        $this->assertSame('brand_new_apr', $aprs[0]['type']);
        $this->assertSame('3.500000', $aprs[0]['percentage']);
        $this->assertNull($aprs[0]['balance_subject_to_apr']);
        $this->assertSame($this->long(32), $aprs[1]['type'], 'a type is cut to 32 characters, never split');
    }

    #[Test]
    public function an_apr_whose_percentage_cannot_be_read_keeps_its_type_with_a_null_percentage(): void
    {
        $value = $this->credit(['aprs' => [
            ['apr_percentage' => 'twelve', 'apr_type' => 'cash_apr', 'balance_subject_to_apr' => 10.0, 'interest_charge_amount' => 1.0],
            ['apr_percentage' => null, 'apr_type' => 'penalty_apr', 'balance_subject_to_apr' => null, 'interest_charge_amount' => null],
            ['apr_type' => 'special'],
        ]]);

        $aprs = json_decode((string) ($value['aprs'] ?? ''), true);
        $this->assertSame(['cash_apr', 'penalty_apr', 'special'], array_column($aprs, 'type'));
        $this->assertArrayHasKey('percentage', $aprs[0]);
        $this->assertNull($aprs[0]['percentage']);
        $this->assertSame('10.0000', $aprs[0]['balance_subject_to_apr'], 'the other numbers of the entry are kept');
        $this->assertNull($aprs[1]['percentage']);
        $this->assertNull($aprs[2]['percentage']);
        $this->assertArrayHasKey('interest_charge_amount', $aprs[2]);
        $this->assertNull($aprs[2]['interest_charge_amount']);
    }

    #[Test]
    public function seventeen_aprs_keep_the_first_sixteen_and_none_is_an_empty_list(): void
    {
        $many = [];
        for ($i = 1; $i <= 17; $i++) {
            $many[] = ['apr_percentage' => $i, 'apr_type' => 'special', 'balance_subject_to_apr' => null, 'interest_charge_amount' => null];
        }

        $aprs = json_decode((string) ($this->credit(['aprs' => $many])['aprs'] ?? ''), true);
        $this->assertCount(16, $aprs, 'at most MAX_APRS entries');
        $this->assertSame('1.000000', $aprs[0]['percentage']);
        $this->assertSame('16.000000', $aprs[15]['percentage'], 'the first sixteen, in order');

        $this->assertSame('[]', $this->credit(['aprs' => []])['aprs'] ?? null);
        $this->assertSame('[]', $this->credit(['aprs' => null])['aprs'] ?? null);
        $this->assertSame('[]', $this->credit(['aprs' => 'nope'])['aprs'] ?? null);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function moneyCases(): array
    {
        return [
            'zero'                         => ['0', '0.0000'],
            'negative zero'                => ['-0', '0.0000'],
            'a negative'                   => ['-12.5', '-12.5000'],
            'a fraction'                   => ['12.5', '12.5000'],
            'an integer'                   => ['300', '300.0000'],
            'rounded half up at scale 4'   => ['10.12345', '10.1235'],
            'fifteen integer digits'       => ['123456789012345.6789', '123456789012345.6789'],
            'sixteen integer digits'       => ['1234567890123456', null],
            'twenty digits'                => ['12345678901234567890', null],
            'a tiny exponent'              => ['1e-5', '0.0000'],
            'a negative exponent form'     => ['-1.5E+2', '-150.0000'],
            'an exponent to fifteen digits' => ['1.23456789012345E+14', '123456789012345.0000'],
            'an exponent of magnitude 41'  => ['1e41', null],
            'an exponent of magnitude -41' => ['1e-41', null],
            'just under the carry'         => ['999999999999999.99994', '999999999999999.9999'],
            'the carry case'               => ['999999999999999.99995', null],
        ];
    }

    #[Test]
    #[DataProvider('moneyCases')]
    public function money_follows_the_scale_four_rule_with_the_digit_limit_on_the_rounded_value(string $token, ?string $expected): void
    {
        $value = $this->credit(['last_payment_amount' => '__RAW__'], ['"__RAW__"' => $token]);

        if ($expected === null) {
            $this->assertNullAt($value, 'last_payment_amount', "'{$token}' is not storable");
        } else {
            $this->assertValueAt($expected, $value, 'last_payment_amount', "'{$token}'");
        }
    }

    #[Test]
    public function a_carry_in_one_amount_nulls_only_that_field_and_every_other_value_is_stored(): void
    {
        $value = $this->credit(
            ['last_payment_amount' => '__RAW__'],
            ['"__RAW__"' => '999999999999999.99995']
        );

        $this->assertNullAt($value, 'last_payment_amount');
        $this->assertValueAt('1542.3300', $value, 'last_statement_balance');
        $this->assertValueAt('35.0000', $value, 'minimum_payment_amount');
        $this->assertValueAt('2026-11-20', $value, 'last_payment_date');
        $this->assertSame(3, count(json_decode((string) ($value['aprs'] ?? ''), true)), 'the APRs are untouched');
    }

    #[Test]
    public function a_boolean_or_an_array_in_an_amount_is_null(): void
    {
        $value = $this->credit(['last_payment_amount' => true, 'last_statement_balance' => ['x' => 1], 'minimum_payment_amount' => 'twelve']);

        $this->assertNullAt($value, 'last_payment_amount');
        $this->assertNullAt($value, 'last_statement_balance');
        $this->assertNullAt($value, 'minimum_payment_amount');
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function rateCases(): array
    {
        return [
            'six decimals'                  => ['5.25', '5.250000'],
            'nine decimals round half up'   => ['15.2412345678', '15.241235'],
            'a tiny exponent'               => ['1e-5', '0.000010'],
            'zero'                          => ['0', '0.000000'],
            'a negative'                    => ['-3.5', '-3.500000'],
            'five integer digits'           => ['12345.5', null],
            'four integer digits'           => ['1234.5', '1234.500000'],
            'just under the carry'          => ['9999.9999994', '9999.999999'],
            'the rate carry'                => ['9999.9999995', null],
            'an exponent form'              => ['2.5E+1', '25.000000'],
        ];
    }

    #[Test]
    #[DataProvider('rateCases')]
    public function a_rate_follows_the_scale_six_rule_and_is_never_a_float(string $token, ?string $expected): void
    {
        $student = $this->student(['interest_rate_percentage' => '__RAW__'], ['"__RAW__"' => $token]);
        $mortgage = $this->mortgage(['interest_rate' => ['percentage' => '__RAW__', 'type' => 'fixed']], ['"__RAW__"' => $token]);

        foreach (['student' => $student, 'mortgage' => $mortgage] as $kind => $value) {
            if ($expected === null) {
                $this->assertNullAt($value, 'interest_rate_percentage', "{$kind} '{$token}'");
            } else {
                $this->assertValueAt($expected, $value, 'interest_rate_percentage', "{$kind} '{$token}'");
            }
        }
    }

    #[Test]
    public function each_apr_number_follows_the_same_rules_as_the_columns(): void
    {
        $value = $this->credit(['aprs' => [[
            'apr_percentage'         => '__R1__',
            'apr_type'               => 'purchase_apr',
            'balance_subject_to_apr' => '__R2__',
            'interest_charge_amount' => '__R3__',
        ], [
            'apr_percentage'         => '__R4__',
            'apr_type'               => 'cash_apr',
            'balance_subject_to_apr' => '__R5__',
            'interest_charge_amount' => '__R6__',
        ]]], [
            '"__R1__"' => '15.2412345678',
            '"__R2__"' => '1e-5',
            '"__R3__"' => '999999999999999.99995',
            '"__R4__"' => '9999.9999995',
            '"__R5__"' => '-1.5E+2',
            '"__R6__"' => '1234567890123456',
        ]);

        $aprs = json_decode((string) ($value['aprs'] ?? ''), true);
        $this->assertCount(2, $aprs);
        $this->assertSame('15.241235', $aprs[0]['percentage']);
        $this->assertSame('0.0000', $aprs[0]['balance_subject_to_apr']);
        $this->assertNull($aprs[0]['interest_charge_amount'], 'the money carry nulls the field');
        $this->assertNull($aprs[1]['percentage'], 'the rate carry nulls the percentage and the type is kept');
        $this->assertSame('cash_apr', $aprs[1]['type']);
        $this->assertSame('-150.0000', $aprs[1]['balance_subject_to_apr']);
        $this->assertNull($aprs[1]['interest_charge_amount'], 'sixteen integer digits');
    }

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function dateCases(): array
    {
        return [
            'a valid date'            => ['2026-12-23', '2026-12-23'],
            'a leap day'              => ['2028-02-29', '2028-02-29'],
            'the first year allowed'  => ['1900-01-01', '1900-01-01'],
            'the last year allowed'   => ['2199-12-31', '2199-12-31'],
            'a day that does not exist' => ['2026-02-30', null],
            'before 1900'             => ['1899-12-31', null],
            'after 2199'              => ['2200-01-01', null],
            'text'                    => ['soon', null],
            'a timestamp'             => ['2026-12-23T10:00:00Z', null],
            'a number'                => [20261223, null],
            'null'                    => [null, null],
        ];
    }

    #[Test]
    #[DataProvider('dateCases')]
    public function dates_are_plain_calendar_dates_in_range_or_null(mixed $sent, ?string $expected): void
    {
        $credit = $this->credit(['last_payment_date' => $sent, 'last_statement_issue_date' => $sent, 'next_payment_due_date' => $sent]);
        $student = $this->student(['expected_payoff_date' => $sent, 'origination_date' => $sent, 'loan_status' => ['end_date' => $sent, 'type' => 'repayment']]);
        $mortgage = $this->mortgage(['maturity_date' => $sent, 'origination_date' => $sent]);

        $checks = [
            [$credit, ['last_payment_date', 'last_statement_issue_date', 'next_payment_due_date']],
            [$student, ['expected_payoff_date', 'origination_date', 'loan_status_end_date']],
            [$mortgage, ['maturity_date', 'origination_date']],
        ];
        foreach ($checks as [$value, $columns]) {
            foreach ($columns as $column) {
                if ($expected === null) {
                    $this->assertNullAt($value, $column);
                } else {
                    $this->assertValueAt($expected, $value, $column);
                }
            }
        }
    }

    #[Test]
    public function is_overdue_is_a_boolean_or_null(): void
    {
        $this->assertValueAt(true, $this->credit(['is_overdue' => true]), 'is_overdue');
        $this->assertValueAt(false, $this->credit(['is_overdue' => false]), 'is_overdue');
        $this->assertNullAt($this->credit(['is_overdue' => null]), 'is_overdue');
        $this->assertNullAt($this->student(['is_overdue' => null]), 'is_overdue');
    }

    #[Test]
    public function the_mortgage_rate_type_is_lower_cased_when_fixed_or_variable_and_cut_otherwise(): void
    {
        $this->assertValueAt('fixed', $this->mortgage(['interest_rate' => ['percentage' => 3.5, 'type' => 'FIXED']]), 'interest_rate_type');
        $this->assertValueAt('variable', $this->mortgage(['interest_rate' => ['percentage' => 3.5, 'type' => 'Variable']]), 'interest_rate_type');
        $this->assertValueAt(
            str_repeat('x', 16),
            $this->mortgage(['interest_rate' => ['percentage' => 3.5, 'type' => str_repeat('x', 20)]]),
            'interest_rate_type',
            'any other text is kept, cut to 16'
        );
    }

    #[Test]
    public function text_is_cut_to_its_column_bound_by_characters_not_bytes(): void
    {
        $student = $this->student([
            'loan_name'      => $this->long(600, 'é€漢'),
            'loan_status'    => ['end_date' => '2034-06-30', 'type' => $this->long(100, '€漢é')],
            'repayment_plan' => ['description' => $this->long(600, '漢é€'), 'type' => $this->long(100, 'é漢€')],
        ]);
        $mortgage = $this->mortgage([
            'loan_type_description' => $this->long(600, 'é€漢'),
            'loan_term'             => $this->long(100, '€漢é'),
        ]);

        $this->assertValueAt($this->long(255, 'é€漢'), $student, 'loan_name', 'a cut, not a rewrite, and no split code point');
        $this->assertValueAt($this->long(32, '€漢é'), $student, 'loan_status_type');
        $this->assertValueAt($this->long(255, '漢é€'), $student, 'repayment_plan_description');
        $this->assertValueAt($this->long(48, 'é漢€'), $student, 'repayment_plan_type');
        $this->assertValueAt($this->long(255, 'é€漢'), $mortgage, 'loan_type_description');
        $this->assertValueAt($this->long(64, '€漢é'), $mortgage, 'loan_term');
        foreach ([$student['loan_name'], $mortgage['loan_term']] as $text) {
            $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
        }
    }

    #[Test]
    public function empty_strings_are_null(): void
    {
        $student = $this->student([
            'loan_name'      => '',
            'loan_status'    => ['end_date' => null, 'type' => ''],
            'repayment_plan' => ['description' => '', 'type' => ''],
        ]);
        $mortgage = $this->mortgage(['loan_type_description' => '', 'loan_term' => '']);

        foreach (['loan_name', 'loan_status_type', 'repayment_plan_description', 'repayment_plan_type'] as $column) {
            $this->assertNullAt($student, $column);
        }
        foreach (['loan_type_description', 'loan_term'] as $column) {
            $this->assertNullAt($mortgage, $column);
        }
    }

    #[Test]
    public function nothing_sensitive_is_kept_anywhere_in_the_output(): void
    {
        $parsed = $this->parse(
            [PlaidResponses::creditLiability('acc-card')],
            [PlaidResponses::studentLiability('acc-student')],
            [PlaidResponses::mortgageLiability('acc-mortgage')],
        );

        $this->assertIsArray($parsed);
        $this->assertCount(3, $parsed);
        $text = json_encode($parsed);
        foreach ([
            'account_number', 'payment_reference_number', 'servicer_address', 'property_address', 'guarantor',
            'sequence_number', 'disbursement_dates', 'has_pmi', 'has_prepayment_penalty', 'ytd_',
            'SENTINEL-STUDENT-ACCOUNT-NUMBER', 'SENTINEL-MORTGAGE-ACCOUNT-NUMBER', 'SENTINEL-GUARANTOR',
            'SENTINEL-PAYMENT-REFERENCE', 'SENTINEL-SEQUENCE', 'SENTINEL-SERVICER', 'SENTINEL-PROPERTY',
            '812.5', '1900.25', '11800', '9400',
        ] as $needle) {
            $this->assertStringNotContainsString($needle, $text, "{$needle} is never stored");
        }
        foreach ($parsed as $value) {
            $this->assertSame([], array_diff(array_keys($value), array_merge(self::VALUE_COLUMNS, ['plaid_account_id'])), 'only decided columns are present');
        }
    }

    #[Test]
    public function a_malformed_answer_is_null_and_a_valid_empty_one_is_an_empty_list(): void
    {
        foreach ([
            'an empty object'            => [],
            'liabilities a list'         => ['liabilities' => [['credit' => []]]],
            'liabilities a scalar'       => ['liabilities' => 'none'],
            'liabilities a number'       => ['liabilities' => 5],
            'liabilities null'           => ['liabilities' => null],
            'liabilities missing'        => ['accounts' => [], 'request_id' => 'r'],
        ] as $label => $body) {
            $this->assertNull(LiabilityAnswer::parse($body, self::USER), "{$label} is malformed");
        }

        $this->assertSame([], LiabilityAnswer::parse($this->decoded(null, null, null), self::USER), 'all three arrays null: valid, nothing');
        $this->assertSame([], LiabilityAnswer::parse($this->decodeJson('{"liabilities":{}}'), self::USER), 'liabilities: {} is valid, nothing');
    }

    #[Test]
    public function an_answer_with_only_the_credit_array_is_valid(): void
    {
        $body = $this->decodeJson(json_encode(['liabilities' => ['credit' => [PlaidResponses::creditLiability('acc-card')]], 'request_id' => 'r']));

        $parsed = LiabilityAnswer::parse($body, self::USER);
        $this->assertIsArray($parsed);
        $this->assertSame([$this->accountKey('acc-card')], array_keys($parsed));
    }

    #[Test]
    public function the_exact_keys_are_the_sixteen_numbers_the_answer_carries(): void
    {
        $this->assertSame([
            'apr_percentage', 'balance_subject_to_apr', 'interest_charge_amount', 'last_payment_amount',
            'last_statement_balance', 'minimum_payment_amount', 'interest_rate_percentage',
            'origination_principal_amount', 'outstanding_interest_amount', 'current_late_fee', 'escrow_balance',
            'next_monthly_payment', 'past_due_amount', 'percentage', 'ytd_interest_paid', 'ytd_principal_paid',
        ], LiabilityAnswer::EXACT_KEYS);
    }
}
