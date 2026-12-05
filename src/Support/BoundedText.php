<?php

namespace ClarionApp\PlaidIntegration\Support;

/**
 * The one cut every Plaid-supplied string goes through before it is written
 * (FR-033, research R7). Plaid publishes no maximum lengths, and strict
 * MariaDB refuses an over-long write, so text is cut to its column bound.
 *
 * The cut counts characters, not bytes (MariaDB's VARCHAR(n) bound is in
 * characters), so it never splits a multibyte code point.
 */
final class BoundedText
{
    public static function cut(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            // Invalid UTF-8 would be refused by a utf8mb4 column; keep what is valid.
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        if (mb_strlen($value, 'UTF-8') <= $max) {
            return $value;
        }

        return mb_substr($value, 0, max(0, $max), 'UTF-8');
    }
}
