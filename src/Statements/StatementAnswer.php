<?php

namespace ClarionApp\PlaidIntegration\Statements;

/**
 * Reads Plaid's list of statements into the four values Clarion keeps for
 * each one. Pure: no query, no clock, and it never decides which accounts
 * Clarion holds (the writer does).
 *
 * An identity is never cut: an account or statement id that fails its pattern
 * skips the entry. A year and month that are not both usable become both null,
 * and an unusable posted date becomes null, with the statement kept.
 */
final class StatementAnswer
{
    private const ACCOUNT_ID = '/^[A-Za-z0-9_\-]{1,64}$/D';

    private const STATEMENT_ID = '/^[A-Za-z0-9_\-]{1,128}$/D';

    private const POSTED = '/^(\d{4})-(\d{2})-(\d{2})$/D';

    /**
     * @param  array<string, mixed>  $body  the decoded answer
     * @return array<string, list<array{plaid_statement_id: string, period_year: ?int, period_month: ?int, posted_on: ?string}>>|null
     *                                                                                                                                  keyed by Plaid account id, in Plaid's order; null when the answer is malformed
     */
    public static function parse(array $body): ?array
    {
        $accounts = $body['accounts'] ?? null;
        if (!is_array($accounts) || !array_is_list($accounts)) {
            return null;
        }

        $out = [];
        foreach ($accounts as $account) {
            if (!is_array($account)) {
                continue;
            }

            $accountId = $account['account_id'] ?? null;
            if (!is_string($accountId) || preg_match(self::ACCOUNT_ID, $accountId) !== 1) {
                continue;
            }

            $out[$accountId] ??= [];

            $statements = $account['statements'] ?? null;
            if (!is_array($statements) || !array_is_list($statements)) {
                continue;
            }

            foreach ($statements as $statement) {
                $entry = is_array($statement) ? self::entry($statement) : null;
                if ($entry !== null) {
                    $out[$accountId][] = $entry;
                }
            }
        }

        return $out;
    }

    /** @return array{plaid_statement_id: string, period_year: ?int, period_month: ?int, posted_on: ?string}|null */
    private static function entry(array $statement): ?array
    {
        $id = $statement['statement_id'] ?? null;
        if (!is_string($id) || preg_match(self::STATEMENT_ID, $id) !== 1) {
            return null;
        }

        $year = $statement['year'] ?? null;
        $month = $statement['month'] ?? null;
        $periodKnown = is_int($year) && is_int($month) && $year >= 1900 && $year <= 2199 && $month >= 1 && $month <= 12;

        return [
            'plaid_statement_id' => $id,
            'period_year'        => $periodKnown ? $year : null,
            'period_month'       => $periodKnown ? $month : null,
            'posted_on'          => self::postedOn($statement['date_posted'] ?? null),
        ];
    }

    private static function postedOn(mixed $value): ?string
    {
        if (!is_string($value) || preg_match(self::POSTED, $value, $m) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($year < 1900 || $year > 2199 || !checkdate($month, $day, $year)) {
            return null;
        }

        return $value;
    }
}
