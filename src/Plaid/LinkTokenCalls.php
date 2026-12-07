<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * One request's link-token calls: one client and one locale, so every
 * /link/token/create of the request carries the same countries and language.
 */
final class LinkTokenCalls
{
    public function __construct(
        private readonly PlaidClient $client,
        private LinkLocale $locale,
    ) {
    }

    private bool $retriedInEnglish = false;

    /** True once this request's one English retry has been made. */
    public function retriedInEnglish(): bool
    {
        return $this->retriedInEnglish;
    }

    public function locale(): LinkLocale
    {
        return $this->locale;
    }

    /** @return array<string, mixed> */
    public function create(
        string $clientUserId,
        ?string $accessToken = null,
        bool $accountSelection = false,
        ?array $updateProducts = null,
        ?array $optionalProducts = null,
        ?array $productOptions = null,
    ): array {
        $call = fn () => $this->client->createLinkToken(
            $clientUserId,
            $accessToken,
            $accountSelection,
            $updateProducts,
            $optionalProducts,
            $productOptions,
            locale: $this->locale,
        );

        try {
            return $call();
        } catch (PlaidError $error) {
            // A refusal that names the language is retried once in English; a country refusal is never retried.
            if (
                $this->retriedInEnglish
                || $this->locale->language === PlaidLanguage::FALLBACK
                || ! ErrorCatalog::isLanguageRefusal($error)
                || ErrorCatalog::isCountryRefusal($error, $this->locale->countryCodes)
            ) {
                throw $error;
            }

            $this->retriedInEnglish = true;
            $this->locale = $this->locale->english();

            return $call();
        }
    }
}
