<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Http\Request;

/**
 * Placeholder: inert until the locale value is implemented.
 */
final class LinkLocale
{
    /** @param list<string> $countryCodes */
    public function __construct(
        public readonly array $countryCodes,
        public readonly string $language,
    ) {
    }

    public static function forNewLink(Request $request): self
    {
        return new self([], 'en');
    }

    public static function forExistingLink(PlaidItem $item, Request $request): self
    {
        return new self([], 'en');
    }

    public function english(): self
    {
        return new self([], 'en');
    }

    public function isDefaultCountries(): bool
    {
        return false;
    }
}
