<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * Placeholder: inert until the language phase is implemented.
 */
final class PlaidLanguage
{
    public const SUPPORTED = [];

    public const FALLBACK = 'en';

    public const ALIASES = [];

    public const MAX_HEADER_BYTES = 0;

    public const MAX_ENTRIES = 0;

    public static function choose(?string $acceptLanguage): string
    {
        return 'en';
    }
}
