<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Support\BoundedText;
use ClarionApp\PlaidIntegration\Support\DeterministicId;

/**
 * What a /transactions/recurring/get answer says, as the stored column values
 * (spec 143 research R1). Pure: no query, no model, no clock.
 *
 * Direction comes from which array a stream is in, never from the sign. Text
 * is cut to its column bound here (FR-020) and every id is validated, never
 * cut. Nothing beyond R1's fields is read, so no ignored Plaid field can
 * reach a column.
 */
final class RecurringAnswer
{
    private const ID_PATTERN = '/^[A-Za-z0-9_\-]{1,64}$/D';

    private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/D';

    private const AMOUNT_PATTERN = '/^-?\d+(\.\d+)?$/D';

    /** The most integer digits decimal(19,4) holds. */
    private const MAX_INTEGER_DIGITS = 15;

    private const FREQUENCIES = ['WEEKLY', 'BIWEEKLY', 'SEMI_MONTHLY', 'MONTHLY', 'ANNUALLY', 'UNKNOWN'];

    private const STATUSES = ['MATURE', 'EARLY_DETECTION', 'TOMBSTONED', 'UNKNOWN'];

    /**
     * @return array<string, array<string, mixed>>|null streams keyed by plaid_stream_id,
     *         or null when the answer is not a streams answer (R1 answer-level validity)
     */
    public static function parse(array $body, string $userId): ?array
    {
        $inflow = $body['inflow_streams'] ?? null;
        $outflow = $body['outflow_streams'] ?? null;
        if (!is_array($inflow) || !array_is_list($inflow) || !is_array($outflow) || !array_is_list($outflow)) {
            return null;
        }

        $streams = [];
        foreach (['inflow' => $inflow, 'outflow' => $outflow] as $direction => $list) {
            foreach ($list as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $value = self::stream($raw, $direction, $userId);
                if ($value === null || isset($streams[$value['plaid_stream_id']])) {
                    continue;
                }
                $streams[$value['plaid_stream_id']] = $value;
            }
        }

        return $streams;
    }

    /** @return array<string, mixed>|null null when the stream's identity is unusable */
    private static function stream(array $raw, string $direction, string $userId): ?array
    {
        $streamId = $raw['stream_id'] ?? null;
        $accountId = $raw['account_id'] ?? null;
        if (!is_string($streamId) || !preg_match(self::ID_PATTERN, $streamId) || !is_string($accountId) || $accountId === '') {
            return null;
        }

        $category = is_array($raw['personal_finance_category'] ?? null) ? $raw['personal_finance_category'] : [];
        $average = self::money($raw['average_amount'] ?? null);
        $last = self::money($raw['last_amount'] ?? null);

        return [
            'plaid_stream_id'              => $streamId,
            'plaid_account_id'             => DeterministicId::account($userId, $accountId),
            'direction'                    => $direction,
            'description'                  => self::text($raw['description'] ?? null, 512) ?? '',
            'merchant_name'                => self::text($raw['merchant_name'] ?? null, 255),
            'frequency'                    => self::oneOf($raw['frequency'] ?? null, self::FREQUENCIES),
            'category_primary'             => self::text($category['primary'] ?? null, 128),
            'category_detailed'            => self::text($category['detailed'] ?? null, 128),
            'average_amount'               => $average['amount'],
            'average_currency_code'        => $average['code'],
            'average_currency_is_official' => $average['official'],
            'last_amount'                  => $last['amount'],
            'last_currency_code'           => $last['code'],
            'last_currency_is_official'    => $last['official'],
            'first_date'                   => self::date($raw['first_date'] ?? null),
            'last_date'                    => self::date($raw['last_date'] ?? null),
            'predicted_next_date'          => self::date($raw['predicted_next_date'] ?? null),
            'plaid_is_active'              => ($raw['is_active'] ?? false) === true,
            'plaid_status'                 => self::oneOf($raw['status'] ?? null, self::STATUSES),
            'transaction_ids'              => self::transactionIds($raw['transaction_ids'] ?? null),
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return BoundedText::cut($value, $max);
    }

    /** @param list<string> $allowed the last entry is the fallback */
    private static function oneOf(mixed $value, array $allowed): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : 'UNKNOWN';
    }

    /** @return array{amount: ?string, code: ?string, official: bool} */
    private static function money(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];

        $iso = self::text($raw['iso_currency_code'] ?? null, 16);
        $unofficial = self::text($raw['unofficial_currency_code'] ?? null, 16);

        return [
            'amount'   => self::amount($raw['amount'] ?? null),
            'code'     => $iso ?? $unofficial,
            'official' => $iso !== null,
        ];
    }

    /** The exact plain decimal at scale 4, or null when it is not one or does not fit. */
    private static function amount(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match(self::AMOUNT_PATTERN, $value)) {
            return null;
        }

        $normalized = PlainDecimalCast::normalize($value, 4);
        if ($normalized === null) {
            return null;
        }

        $integerPart = explode('.', ltrim($normalized, '-'))[0];
        if (strlen(ltrim($integerPart, '0')) > self::MAX_INTEGER_DIGITS) {
            return null;
        }

        return $normalized;
    }

    private static function date(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match(self::DATE_PATTERN, $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    /** A JSON string of the valid, distinct ids in order, the newest MAX_TRANSACTION_IDS kept. */
    private static function transactionIds(mixed $value): string
    {
        $ids = [];
        foreach (is_array($value) ? $value : [] as $id) {
            if (is_string($id) && preg_match(self::ID_PATTERN, $id)) {
                $ids[$id] = true;
            }
        }

        $ids = array_keys($ids);
        // PHP turns an all-digit string key into an int; ids are strings.
        $ids = array_map('strval', $ids);
        $ids = array_slice($ids, -PlaidRecurringStream::MAX_TRANSACTION_IDS);

        return json_encode(array_values($ids), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
