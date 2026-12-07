<?php

namespace ClarionApp\PlaidIntegration\Statements;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;

/**
 * The name a statement document is offered under, and the header that carries
 * it. Pure. The name is built from the institution's name, the account's name
 * and mask and the statement's period; no id, no official account name and no
 * run of more than four digits in a name ever appears in it.
 */
final class StatementFileName
{
    private const MAX_LENGTH = 120;

    public static function for(PlaidStatement $statement, ?PlaidAccount $account, ?PlaidInstitution $institution): string
    {
        $parts = [self::clean((string) $institution?->getAttribute('name'), true) ?: 'Statement'];

        if ($account !== null) {
            $parts[] = self::clean((string) $account->getAttribute('name'), true);
            $parts[] = self::clean((string) $account->getAttribute('mask'), false);
        }
        $parts[] = self::period($statement);

        $base = self::collapse(implode(' ', array_filter($parts, fn (string $part) => $part !== '')));

        return rtrim(mb_substr($base, 0, self::MAX_LENGTH)).'.pdf';
    }

    /** The `Content-Disposition` value: an ASCII fallback and the RFC 6266 UTF-8 form. */
    public static function contentDisposition(string $name, bool $attachment): string
    {
        $fallback = preg_replace('/[^\x20-\x7e]/u', '_', $name) ?? '_';
        $fallback = str_replace(['\\', '"'], '', $fallback);

        return sprintf(
            "%s; filename=\"%s\"; filename*=UTF-8''%s",
            $attachment ? 'attachment' : 'inline',
            $fallback,
            rawurlencode($name)
        );
    }

    private static function period(PlaidStatement $statement): string
    {
        $year = $statement->getAttribute('period_year');
        $month = $statement->getAttribute('period_month');
        if ($year !== null && $month !== null) {
            return sprintf('%04d-%02d', (int) $year, (int) $month);
        }

        $posted = $statement->getAttribute('posted_on');
        if (is_string($posted) && preg_match('/^\d{4}-\d{2}/', $posted, $m) === 1) {
            return $m[0];
        }

        return 'unknown-period';
    }

    /** Removes control characters and the characters a file name cannot carry; optionally every run of more than four digits. */
    private static function clean(string $text, bool $dropLongDigitRuns): string
    {
        $text = preg_replace('/[\x00-\x1f\x7f]/u', '', $text) ?? '';
        $text = str_replace(str_split("\"\\/:*?<>|;"), '', $text);
        if ($dropLongDigitRuns) {
            $text = preg_replace('/\d{5,}/', '', $text) ?? '';
        }

        return self::collapse($text);
    }

    private static function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
