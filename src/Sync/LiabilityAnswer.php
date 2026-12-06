<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\PlaidLiability;
use ClarionApp\PlaidIntegration\Support\BoundedText;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Throwable;

/**
 * Reads a /liabilities/get answer into the value arrays the writer stores.
 * Pure: no query, no model, no clock.
 *
 * The body is what PlaidClient::getLiabilities() returns, with every number
 * in EXACT_KEYS kept as the exact string Plaid sent. Nothing is read except
 * the keys listed here, so an account or reference number, an address or a
 * guarantor can never reach a column.
 */
final class LiabilityAnswer
{
    /** Every number the answer carries, decoded as an exact string and never as a PHP float. */
    public const EXACT_KEYS = [
        'apr_percentage',
        'balance_subject_to_apr',
        'interest_charge_amount',
        'last_payment_amount',
        'last_statement_balance',
        'minimum_payment_amount',
        'interest_rate_percentage',
        'origination_principal_amount',
        'outstanding_interest_amount',
        'current_late_fee',
        'escrow_balance',
        'next_monthly_payment',
        'past_due_amount',
        'percentage',
        'ytd_interest_paid',
        'ytd_principal_paid',
    ];

    private const MONEY_SCALE = 4;
    private const MONEY_DIGITS = 15;
    private const RATE_SCALE = 6;
    private const RATE_DIGITS = 4;
    private const MAX_EXPONENT = 40;

    /** Every column the answer decides, null until a kind fills it. */
    private const COLUMNS = [
        'kind', 'aprs', 'is_overdue',
        'last_payment_amount', 'last_payment_date', 'last_statement_balance', 'last_statement_issue_date',
        'minimum_payment_amount', 'next_payment_due_date',
        'interest_rate_percentage', 'interest_rate_type',
        'origination_principal_amount', 'origination_date', 'outstanding_interest_amount', 'expected_payoff_date',
        'loan_name', 'loan_status_type', 'loan_status_end_date', 'repayment_plan_type', 'repayment_plan_description',
        'maturity_date', 'next_monthly_payment', 'past_due_amount', 'current_late_fee', 'escrow_balance',
        'loan_type_description', 'loan_term',
    ];

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, array<string, mixed>>|null value arrays keyed by
     *         DeterministicId::account(), in credit, student, mortgage order;
     *         null when the answer is malformed (nothing may be written)
     */
    public static function parse(array $body, string $userId): ?array
    {
        $liabilities = $body['liabilities'] ?? null;
        if (!is_array($liabilities) || ($liabilities !== [] && array_is_list($liabilities))) {
            return null;
        }

        $out = [];
        $seen = [];

        foreach (['credit', 'student', 'mortgage'] as $kind) {
            $entries = $liabilities[$kind] ?? null;
            if (!is_array($entries)) {
                continue;
            }

            foreach ($entries as $entry) {
                if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                    continue;
                }

                $accountId = $entry['account_id'] ?? null;
                if (!is_string($accountId) || preg_match('/^[A-Za-z0-9_\-]{1,64}\z/', $accountId) !== 1) {
                    continue;
                }
                if (isset($seen[$accountId])) {
                    continue;
                }
                $seen[$accountId] = true;

                $out[DeterministicId::account($userId, $accountId)] = match ($kind) {
                    'credit'   => self::credit($entry),
                    'student'  => self::student($entry),
                    'mortgage' => self::mortgage($entry),
                };
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function blank(string $kind): array
    {
        return ['kind' => $kind, 'aprs' => '[]'] + array_fill_keys(self::COLUMNS, null);
    }

    /** @return array<string, mixed> */
    private static function credit(array $entry): array
    {
        $value = self::blank('credit');
        $value['aprs'] = self::aprs($entry['aprs'] ?? null);
        $value['is_overdue'] = self::bool($entry['is_overdue'] ?? null);
        $value['last_payment_amount'] = self::money($entry['last_payment_amount'] ?? null);
        $value['last_payment_date'] = self::date($entry['last_payment_date'] ?? null);
        $value['last_statement_balance'] = self::money($entry['last_statement_balance'] ?? null);
        $value['last_statement_issue_date'] = self::date($entry['last_statement_issue_date'] ?? null);
        $value['minimum_payment_amount'] = self::money($entry['minimum_payment_amount'] ?? null);
        $value['next_payment_due_date'] = self::date($entry['next_payment_due_date'] ?? null);

        return $value;
    }

    /** @return array<string, mixed> */
    private static function student(array $entry): array
    {
        $status = self::object($entry['loan_status'] ?? null);
        $plan = self::object($entry['repayment_plan'] ?? null);

        $value = self::blank('student');
        $value['is_overdue'] = self::bool($entry['is_overdue'] ?? null);
        $value['last_payment_amount'] = self::money($entry['last_payment_amount'] ?? null);
        $value['last_payment_date'] = self::date($entry['last_payment_date'] ?? null);
        $value['last_statement_balance'] = self::money($entry['last_statement_balance'] ?? null);
        $value['last_statement_issue_date'] = self::date($entry['last_statement_issue_date'] ?? null);
        $value['minimum_payment_amount'] = self::money($entry['minimum_payment_amount'] ?? null);
        $value['next_payment_due_date'] = self::date($entry['next_payment_due_date'] ?? null);
        $value['interest_rate_percentage'] = self::rate($entry['interest_rate_percentage'] ?? null);
        $value['origination_principal_amount'] = self::money($entry['origination_principal_amount'] ?? null);
        $value['origination_date'] = self::date($entry['origination_date'] ?? null);
        $value['outstanding_interest_amount'] = self::money($entry['outstanding_interest_amount'] ?? null);
        $value['expected_payoff_date'] = self::date($entry['expected_payoff_date'] ?? null);
        $value['loan_name'] = self::text($entry['loan_name'] ?? null, 255);
        $value['loan_status_type'] = self::text($status['type'] ?? null, 32);
        $value['loan_status_end_date'] = self::date($status['end_date'] ?? null);
        $value['repayment_plan_type'] = self::text($plan['type'] ?? null, 48);
        $value['repayment_plan_description'] = self::text($plan['description'] ?? null, 255);

        return $value;
    }

    /** @return array<string, mixed> */
    private static function mortgage(array $entry): array
    {
        $rate = self::object($entry['interest_rate'] ?? null);

        $value = self::blank('mortgage');
        $value['last_payment_amount'] = self::money($entry['last_payment_amount'] ?? null);
        $value['last_payment_date'] = self::date($entry['last_payment_date'] ?? null);
        $value['next_payment_due_date'] = self::date($entry['next_payment_due_date'] ?? null);
        $value['interest_rate_percentage'] = self::rate($rate['percentage'] ?? null);
        $value['interest_rate_type'] = self::rateType($rate['type'] ?? null);
        $value['origination_principal_amount'] = self::money($entry['origination_principal_amount'] ?? null);
        $value['origination_date'] = self::date($entry['origination_date'] ?? null);
        $value['maturity_date'] = self::date($entry['maturity_date'] ?? null);
        $value['next_monthly_payment'] = self::money($entry['next_monthly_payment'] ?? null);
        $value['past_due_amount'] = self::money($entry['past_due_amount'] ?? null);
        $value['current_late_fee'] = self::money($entry['current_late_fee'] ?? null);
        $value['escrow_balance'] = self::money($entry['escrow_balance'] ?? null);
        $value['loan_type_description'] = self::text($entry['loan_type_description'] ?? null, 255);
        $value['loan_term'] = self::text($entry['loan_term'] ?? null, 64);

        return $value;
    }

    /** The APR list as a JSON string: at most MAX_APRS entries, Plaid's order, nothing merged. */
    private static function aprs(mixed $raw): string
    {
        $list = [];

        if (is_array($raw) && array_is_list($raw)) {
            foreach ($raw as $entry) {
                if (!is_array($entry) || $entry === [] || array_is_list($entry)) {
                    continue;
                }
                if (count($list) >= PlaidLiability::MAX_APRS) {
                    break;
                }

                $type = is_string($entry['apr_type'] ?? null) ? BoundedText::cut($entry['apr_type'], 32) : null;

                $list[] = [
                    'type'                   => ($type === null || $type === '') ? 'unknown' : $type,
                    'percentage'             => self::rate($entry['apr_percentage'] ?? null),
                    'balance_subject_to_apr' => self::money($entry['balance_subject_to_apr'] ?? null),
                    'interest_charge_amount' => self::money($entry['interest_charge_amount'] ?? null),
                ];
            }
        }

        return (string) json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function money(mixed $raw): ?string
    {
        return self::decimal($raw, self::MONEY_SCALE, self::MONEY_DIGITS);
    }

    private static function rate(mixed $raw): ?string
    {
        return self::decimal($raw, self::RATE_SCALE, self::RATE_DIGITS);
    }

    /**
     * A plain or exponent-form number at $scale (bcmath half-up, never a
     * float), null when it is not a number, its exponent is beyond
     * MAX_EXPONENT, or the rounded value has more than $digits integer
     * digits (so a carry such as 999999999999999.99995 is refused too).
     */
    private static function decimal(mixed $raw, int $scale, int $digits): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            if (is_float($raw) && !is_finite($raw)) {
                return null;
            }
            $raw = is_int($raw) ? (string) $raw : sprintf('%.15F', $raw);
        }
        if (!is_string($raw)) {
            return null;
        }

        $raw = trim($raw);
        if (preg_match('/^-?\d+(\.\d+)?\z/', $raw) !== 1) {
            if (preg_match('/^-?\d+(\.\d+)?[eE]([+-]?\d+)\z/', $raw, $m) !== 1 || abs((int) $m[2]) > self::MAX_EXPONENT) {
                return null;
            }
        }

        try {
            $value = PlainDecimalCast::normalize($raw, $scale);
        } catch (Throwable) {
            return null;
        }
        if ($value === null) {
            return null;
        }

        $integer = explode('.', ltrim($value, '-'), 2)[0];
        if (strlen($integer) > $digits) {
            return null;
        }

        return $value;
    }

    private static function date(mixed $raw): ?string
    {
        if (!is_string($raw) || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $raw, $m) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($year < 1900 || $year > 2199 || !checkdate($month, $day, $year)) {
            return null;
        }

        return $raw;
    }

    private static function bool(mixed $raw): ?bool
    {
        return is_bool($raw) ? $raw : null;
    }

    private static function text(mixed $raw, int $max): ?string
    {
        if (!is_string($raw)) {
            return null;
        }

        $cut = BoundedText::cut($raw, $max);

        return ($cut === null || $cut === '') ? null : $cut;
    }

    private static function rateType(mixed $raw): ?string
    {
        $text = self::text($raw, 16);
        if ($text === null) {
            return null;
        }

        $lower = strtolower($text);

        return in_array($lower, ['fixed', 'variable'], true) ? $lower : $text;
    }

    /** @return array<string, mixed> */
    private static function object(mixed $raw): array
    {
        return (is_array($raw) && !array_is_list($raw)) ? $raw : [];
    }
}
