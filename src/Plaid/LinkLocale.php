<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The countries and language one link-token request carries. Both factories
 * produce valid values; the constructor refuses anything else.
 */
final class LinkLocale
{
    /** @param list<string> $countryCodes */
    public function __construct(
        public readonly array $countryCodes,
        public readonly string $language,
    ) {
        if ($countryCodes === [] || count($countryCodes) !== count(array_unique($countryCodes))) {
            throw new InvalidArgumentException('A link locale needs a non-empty list of distinct countries.');
        }

        foreach ($countryCodes as $code) {
            if (!is_string($code) || !in_array($code, PlaidCountries::SUPPORTED, true)) {
                throw new InvalidArgumentException('A link locale country is not supported.');
            }
        }

        if (!in_array($language, PlaidLanguage::SUPPORTED, true)) {
            throw new InvalidArgumentException('A link locale language is not supported.');
        }
    }

    public static function forNewLink(Request $request): self
    {
        return new self(PlaidCountries::offered(), PlaidLanguage::choose($request->header('Accept-Language')));
    }

    public static function forExistingLink(PlaidItem $item, Request $request): self
    {
        return new self(PlaidCountries::forExistingLink($item), PlaidLanguage::choose($request->header('Accept-Language')));
    }

    public function english(): self
    {
        return new self($this->countryCodes, PlaidLanguage::FALLBACK);
    }

    public function isDefaultCountries(): bool
    {
        return $this->countryCodes === PlaidCountries::DEFAULT;
    }
}
