<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidItem;

/**
 * Placeholder: inert until the countries phase is implemented.
 */
final class PlaidCountries
{
    public const SUPPORTED = [];

    public const DEFAULT = [];

    public const MAX_TOKENS = 0;

    /** @return array{valid: list<string>, invalid: list<string>} */
    public static function configured(): array
    {
        return ['valid' => [], 'invalid' => []];
    }

    /** @return list<string> */
    public static function offered(): array
    {
        return [];
    }

    public static function newLinkRefusal(): ?string
    {
        return null;
    }

    /** @return list<string> */
    public static function forExistingLink(PlaidItem $item): array
    {
        return [];
    }

    /** @return list<string> */
    public static function forInstitution(string $userId, string $institutionId): array
    {
        return [];
    }

    /** @param list<string> $codes */
    public static function encode(array $codes): ?string
    {
        return null;
    }

    /** @return list<string> */
    public static function decode(?string $stored): array
    {
        return [];
    }
}
