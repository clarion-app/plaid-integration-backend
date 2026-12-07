<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Sync\PollableLinks;

/**
 * The one place that knows which countries Clarion offers and which a link
 * keeps. It is the only reader of `plaid-integration.country_codes` and the
 * only decoder of `plaid_items.country_codes`. It never throws, logs or
 * echoes an invalid token.
 *
 * The supported list follows the country_codes field of Plaid's
 * `/link/token/create` page (read 2026-12-07).
 */
final class PlaidCountries
{
    public const SUPPORTED = [
        'US', 'GB', 'ES', 'NL', 'FR', 'IE', 'CA', 'DE', 'IT', 'PL',
        'DK', 'NO', 'SE', 'EE', 'LT', 'LV', 'PT', 'BE', 'AT', 'FI',
    ];

    public const DEFAULT = ['US'];

    public const MAX_TOKENS = 64;

    /**
     * The setting, split into the codes Plaid supports and the entries it
     * does not. Empty tokens are skipped. Missing, empty or blank gives
     * DEFAULT. More than MAX_TOKENS non-empty tokens invalidate the whole
     * setting.
     *
     * @return array{valid: list<string>, invalid: list<string>}
     */
    public static function configured(): array
    {
        $setting = config('plaid-integration.country_codes');

        if ($setting === null) {
            $entries = [];
        } elseif (is_string($setting)) {
            $entries = preg_split('/[\s,]+/', $setting) ?: [];
        } elseif (is_array($setting)) {
            $entries = array_values($setting);
        } else {
            return ['valid' => [], 'invalid' => ['?']];
        }

        $valid = [];
        $invalid = [];
        $tokens = 0;

        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                $tokens++;
                $invalid[] = '?';
                continue;
            }

            $token = strtoupper(trim($entry));
            if ($token === '') {
                continue;
            }

            $tokens++;
            if (in_array($token, self::SUPPORTED, true)) {
                if (!in_array($token, $valid, true)) {
                    $valid[] = $token;
                }
            } elseif (!in_array($token, $invalid, true)) {
                $invalid[] = $token;
            }
        }

        if ($tokens > self::MAX_TOKENS) {
            return ['valid' => [], 'invalid' => ['?']];
        }

        if ($tokens === 0) {
            return ['valid' => self::DEFAULT, 'invalid' => []];
        }

        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /** @return list<string> */
    public static function offered(): array
    {
        return self::configured()['valid'];
    }

    public static function newLinkRefusal(): ?string
    {
        return self::configured()['invalid'] === [] ? null : ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE;
    }

    /**
     * The link's own countries, whatever the setting says now.
     *
     * @return list<string>
     */
    public static function forExistingLink(PlaidItem $item): array
    {
        $own = self::decode($item->getAttribute('country_codes'));

        return $own === [] ? self::DEFAULT : $own;
    }

    /**
     * The union of the own countries of the pair's pollable links, oldest
     * link first, codes in first-seen order. Never reads the setting.
     *
     * @return list<string>
     */
    public static function forInstitution(string $userId, string $institutionId): array
    {
        $links = PollableLinks::query()
            ->where('plaid_items.user_id', $userId)
            ->where('plaid_items.institution_id', $institutionId)
            ->orderBy('plaid_items.created_at')
            ->orderBy('plaid_items.id')
            ->get();

        $codes = [];
        foreach ($links as $link) {
            foreach (self::forExistingLink($link) as $code) {
                if (!in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        }

        return $codes === [] ? self::DEFAULT : $codes;
    }

    /** @param list<string> $codes */
    public static function encode(array $codes): ?string
    {
        return $codes === [] ? null : implode(',', $codes);
    }

    /** @return list<string> */
    public static function decode(?string $stored): array
    {
        if ($stored === null || $stored === '') {
            return [];
        }

        $codes = [];
        foreach (explode(',', $stored) as $part) {
            $code = strtoupper(trim($part));
            if (in_array($code, self::SUPPORTED, true) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
