<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use InvalidArgumentException;

/**
 * The two per-product questions the consent code asks, answered for each
 * consentable product: does the link have an account the product reports on,
 * and does the institution offer it. Pure. An unknown product throws, so a
 * new product cannot be answered with another product's rule by accident.
 */
final class ProductAccounts
{
    /** @param iterable<PlaidAccount> $accounts */
    public static function hasAny(string $product, iterable $accounts): bool
    {
        return match ($product) {
            'liabilities' => LiabilityAccounts::hasAny($accounts),
            'investments' => InvestmentAccounts::hasAny($accounts),
            'statements'  => StatementAccounts::hasAnyOpen($accounts),
            default       => throw new InvalidArgumentException("Unknown consent product: {$product}"),
        };
    }

    /** @return bool|null the institution's flag for the product; null when it is not known */
    public static function institutionOffers(string $product, ?PlaidInstitution $institution): ?bool
    {
        $flag = match ($product) {
            'liabilities' => 'supports_liabilities',
            'investments' => 'supports_investments',
            'statements'  => 'supports_statements',
            default       => throw new InvalidArgumentException("Unknown consent product: {$product}"),
        };

        return $institution?->getAttribute($flag);
    }
}
