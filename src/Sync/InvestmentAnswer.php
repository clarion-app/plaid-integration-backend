<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Support\BoundedText;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Throwable;

/**
 * Reads the two investments answers into the value arrays the writer stores.
 * Pure: no query, no model, no clock.
 *
 * The bodies are what PlaidClient::getInvestmentHoldings() and
 * getInvestmentTransactions() return, with every number in EXACT_KEYS kept as
 * the exact string Plaid sent. Nothing is read except the keys listed here, so
 * a licensed identifier, a tax lot or an option or bond detail can never reach
 * a column.
 */
final class InvestmentAnswer
{
    /** Every number the two answers carry, decoded as an exact string and never as a PHP float. */
    public const EXACT_KEYS = [
        'quantity',
        'price',
        'fees',
        'institution_price',
        'institution_value',
        'cost_basis',
    ];

    /** The largest total Plaid may report; it keeps the window total inside its column. */
    public const MAX_TOTAL = 1000000;

    private const MONEY_SCALE = 6;
    private const MONEY_DIGITS = 18;
    private const QUANTITY_SCALE = 10;
    private const QUANTITY_DIGITS = 22;
    private const PRICE_SCALE = 10;
    private const PRICE_DIGITS = 18;
    private const MAX_EXPONENT = 40;

    private const ID_PATTERN = '/^[A-Za-z0-9_\-]{1,64}\z/';

    /**
     * @param array<string, mixed> $body
     *
     * @return array{
     *     covered: list<string>,
     *     holdings: array<string, list<array<string, mixed>>>,
     *     encoded: array<string, array{json: string, count: int, truncated: bool}>,
     *     securities: array<string, array<string, mixed>>
     * }|null Plaid account ids throughout. `covered` is every investment
     *         account the answer lists plus every account it holds something
     *         for; `holdings` holds the entries that fit the bounds, in
     *         Plaid's order, and `encoded` their stored JSON. Null when the
     *         answer is malformed (nothing may be written).
     */
    public static function holdings(array $body, string $userId): ?array
    {
        $holdings = $body['holdings'] ?? null;
        if (!is_array($holdings) || !array_is_list($holdings)) {
            return null;
        }

        $covered = [];
        foreach (self::list($body['accounts'] ?? null) as $account) {
            $id = self::id($account['account_id'] ?? null);
            if ($id !== null && ($account['type'] ?? null) === 'investment') {
                $covered[$id] = true;
            }
        }

        $byAccount = [];
        foreach ($holdings as $holding) {
            if (!is_array($holding) || ($holding !== [] && array_is_list($holding))) {
                continue;
            }

            $accountId = self::id($holding['account_id'] ?? null);
            if ($accountId === null) {
                continue;
            }

            $covered[$accountId] = true;
            $securityId = self::id($holding['security_id'] ?? null);
            $currency = self::currency($holding);

            $byAccount[$accountId][] = [
                'security_id'          => $securityId === null ? null : DeterministicId::security($userId, $securityId),
                'quantity'             => self::decimal($holding['quantity'] ?? null, self::QUANTITY_SCALE, self::QUANTITY_DIGITS),
                'price'                => self::decimal($holding['institution_price'] ?? null, self::PRICE_SCALE, self::PRICE_DIGITS),
                'price_as_of'          => self::date($holding['institution_price_as_of'] ?? null),
                'value'                => self::decimal($holding['institution_value'] ?? null, self::MONEY_SCALE, self::MONEY_DIGITS),
                'cost_basis'           => self::decimal($holding['cost_basis'] ?? null, self::MONEY_SCALE, self::MONEY_DIGITS),
                'currency_code'        => $currency[0],
                'currency_is_official' => $currency[1],
            ];
        }

        // Plaid's order first, then the covered accounts that hold nothing.
        $kept = [];
        $encoded = [];
        $order = array_merge(array_keys($byAccount), array_diff(array_keys($covered), array_keys($byAccount)));
        foreach ($order as $accountId) {
            [$list, $json, $truncated] = self::bound($byAccount[$accountId] ?? []);
            $kept[$accountId] = $list;
            $encoded[$accountId] = ['json' => $json, 'count' => count($list), 'truncated' => $truncated];
        }

        return [
            'covered'    => array_map('strval', array_keys($covered)),
            'holdings'   => $kept,
            'encoded'    => $encoded,
            'securities' => self::securities(self::list($body['securities'] ?? null), $userId),
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{
     *     total: int,
     *     raw_count: int,
     *     accounts: list<string>,
     *     rows: array<string, array<string, mixed>>,
     *     securities: array<string, array<string, mixed>>
     * }|null `rows` is keyed by DeterministicId::investmentTransaction(),
     *         carries Plaid's account id and may hold a transaction for an
     *         account Clarion does not (the writer skips it). `raw_count` is
     *         the number of entries Plaid sent, before any skip. Null when
     *         the answer is malformed.
     */
    public static function transactions(array $body, string $userId): ?array
    {
        $entries = $body['investment_transactions'] ?? null;
        $total = $body['total_investment_transactions'] ?? null;
        if (!is_array($entries) || !array_is_list($entries)) {
            return null;
        }
        if (!is_int($total) || $total < 0 || $total > self::MAX_TOTAL) {
            return null;
        }

        $accounts = [];
        foreach (self::list($body['accounts'] ?? null) as $account) {
            $id = self::id($account['account_id'] ?? null);
            if ($id !== null && ($account['type'] ?? null) === 'investment') {
                $accounts[$id] = true;
            }
        }

        $rows = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                continue;
            }

            $plaidId = self::id($entry['investment_transaction_id'] ?? null);
            $accountId = self::id($entry['account_id'] ?? null);
            $date = self::date($entry['date'] ?? null);
            if ($plaidId === null || $accountId === null || $date === null) {
                continue;
            }

            $id = DeterministicId::investmentTransaction($userId, $plaidId);
            if (isset($rows[$id])) {
                continue;
            }

            $securityId = self::id($entry['security_id'] ?? null);
            $currency = self::currency($entry);
            $accounts[$accountId] = true;

            $rows[$id] = [
                'id'                              => $id,
                'plaid_investment_transaction_id' => $plaidId,
                'account_id'                      => $accountId,
                'security_id'                     => $securityId === null ? null : DeterministicId::security($userId, $securityId),
                'date'                            => $date,
                'type'                            => self::text($entry['type'] ?? null, 16),
                'subtype'                         => self::text($entry['subtype'] ?? null, 48),
                'name'                            => self::text($entry['name'] ?? null, 255),
                'quantity'                        => self::decimal($entry['quantity'] ?? null, self::QUANTITY_SCALE, self::QUANTITY_DIGITS),
                'price'                           => self::decimal($entry['price'] ?? null, self::PRICE_SCALE, self::PRICE_DIGITS),
                'amount'                          => self::decimal($entry['amount'] ?? null, self::MONEY_SCALE, self::MONEY_DIGITS),
                'fees'                            => self::decimal($entry['fees'] ?? null, self::MONEY_SCALE, self::MONEY_DIGITS),
                'currency_code'                   => $currency[0],
                'currency_is_official'            => $currency[1],
            ];
        }

        return [
            'total'      => $total,
            'raw_count'  => count($entries),
            'accounts'   => array_map('strval', array_keys($accounts)),
            'rows'       => $rows,
            'securities' => self::securities(self::list($body['securities'] ?? null), $userId),
        ];
    }

    /**
     * The securities an answer describes, keyed by Plaid's security id. A
     * security with an unreadable id is not stored; one with neither name nor
     * ticker is.
     *
     * @param array<int, mixed> $list
     *
     * @return array<string, array<string, mixed>>
     */
    public static function securities(array $list, string $userId): array
    {
        $out = [];

        foreach ($list as $security) {
            if (!is_array($security)) {
                continue;
            }

            $plaidId = self::id($security['security_id'] ?? null);
            if ($plaidId === null || isset($out[$plaidId])) {
                continue;
            }

            $currency = self::currency($security);

            $out[$plaidId] = [
                'id'                   => DeterministicId::security($userId, $plaidId),
                'plaid_security_id'    => $plaidId,
                'name'                 => self::text($security['name'] ?? null, 255),
                'ticker_symbol'        => self::text($security['ticker_symbol'] ?? null, 32),
                'type'                 => self::text($security['type'] ?? null, 32),
                'currency_code'        => $currency[0],
                'currency_is_official' => $currency[1],
            ];
        }

        return $out;
    }

    /**
     * The longest prefix of $entries, in Plaid's order, that fits the entry
     * and byte bounds, and its stored JSON. The JSON is pure ASCII
     * (no JSON_UNESCAPED_UNICODE), so its bytes equal its characters.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return array{0: list<array<string, mixed>>, 1: string, 2: bool} kept entries, JSON, whether any were dropped
     */
    private static function bound(array $entries): array
    {
        $kept = [];
        $pieces = [];
        $bytes = 2; // the brackets

        foreach ($entries as $entry) {
            $piece = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $next = $bytes + strlen($piece) + ($kept === [] ? 0 : 1);

            if (count($kept) >= PlaidInvestmentAccount::MAX_HOLDINGS || $next > PlaidInvestmentAccount::MAX_HOLDINGS_BYTES) {
                return [$kept, '['.implode(',', $pieces).']', true];
            }

            $kept[] = $entry;
            $pieces[] = $piece;
            $bytes = $next;
        }

        return [$kept, '['.implode(',', $pieces).']', false];
    }

    /** @return array<int, mixed> */
    private static function list(mixed $raw): array
    {
        return (is_array($raw) && array_is_list($raw)) ? $raw : [];
    }

    /** An identity is never cut: it is readable as it is, or it is not. */
    private static function id(mixed $raw): ?string
    {
        return (is_string($raw) && preg_match(self::ID_PATTERN, $raw) === 1) ? $raw : null;
    }

    /**
     * The ISO code when Plaid gives one, else the unofficial code, cut to the
     * column; official only for the ISO code.
     *
     * @return array{0: ?string, 1: bool}
     */
    private static function currency(array $entry): array
    {
        $iso = self::text($entry['iso_currency_code'] ?? null, 16);
        if ($iso !== null) {
            return [$iso, true];
        }

        return [self::text($entry['unofficial_currency_code'] ?? null, 16), false];
    }

    /**
     * A plain or exponent-form number at $scale (bcmath half-up, never a
     * float), null when it is not a number, its exponent is beyond
     * MAX_EXPONENT, or the rounded value has more than $digits integer
     * digits (so a carry such as 999999999999999999.9999995 is refused too).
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

    private static function text(mixed $raw, int $max): ?string
    {
        if (!is_string($raw)) {
            return null;
        }

        $cut = BoundedText::cut($raw, $max);

        return ($cut === null || $cut === '') ? null : $cut;
    }
}
