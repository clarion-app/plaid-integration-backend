<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * Chooses the language of Plaid's sign-in flow from an Accept-Language
 * header. Pure: the header never leaves this class except as one of the
 * supported codes.
 *
 * The supported list follows the language field of Plaid's
 * `/link/token/create` page (read 2026-12-07).
 */
final class PlaidLanguage
{
    public const SUPPORTED = [
        'da', 'nl', 'en', 'et', 'fr', 'de', 'ht', 'hi', 'it',
        'lv', 'lt', 'nb', 'pl', 'pt', 'ro', 'es', 'sv', 'vi',
    ];

    public const FALLBACK = 'en';

    public const ALIASES = ['no' => 'nb'];

    public const MAX_HEADER_BYTES = 1024;

    public const MAX_ENTRIES = 32;

    public static function choose(?string $acceptLanguage): string
    {
        if ($acceptLanguage === null || $acceptLanguage === ''
            || strlen($acceptLanguage) > self::MAX_HEADER_BYTES
            || !mb_check_encoding($acceptLanguage, 'UTF-8')) {
            return self::FALLBACK;
        }

        $entries = [];
        foreach (array_slice(explode(',', $acceptLanguage), 0, self::MAX_ENTRIES) as $position => $raw) {
            $parts = explode(';', $raw);
            $tag = trim($parts[0]);

            if ($tag === '' || $tag === '*'
                || !preg_match('/^[A-Za-z]{1,8}(?:[-_][A-Za-z0-9]{1,8})*$/', $tag)) {
                continue;
            }

            $quality = 1.0;
            if (count($parts) > 2) {
                continue;
            }
            if (count($parts) === 2) {
                if (!preg_match('/^\s*q=(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)\s*$/i', $parts[1], $match)) {
                    continue;
                }
                $quality = (float) $match[1];
            }
            if ($quality <= 0.0) {
                continue;
            }

            $entries[] = [$quality, $position, strtolower($tag)];
        }

        usort($entries, fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        foreach ($entries as [, , $tag]) {
            if (in_array($tag, self::SUPPORTED, true)) {
                return $tag;
            }

            $base = preg_split('/[-_]/', $tag)[0];
            $base = self::ALIASES[$base] ?? $base;
            if (in_array($base, self::SUPPORTED, true)) {
                return $base;
            }
        }

        return self::FALLBACK;
    }
}
