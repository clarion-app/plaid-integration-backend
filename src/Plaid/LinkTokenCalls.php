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
        private readonly LinkLocale $locale,
    ) {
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
        return $this->client->createLinkToken(
            $clientUserId,
            $accessToken,
            $accountSelection,
            $updateProducts,
            $optionalProducts,
            $productOptions,
            locale: $this->locale,
        );
    }
}
