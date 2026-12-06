<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;

/**
 * Which accounts Plaid can report investments for: an account of type
 * `investment` of any subtype, unless it is closed or removed. The one
 * definition every reader and writer of investment data uses. Pure.
 */
final class InvestmentAccounts
{
    public const TYPE = 'investment';

    public static function isInvestmentAccount(PlaidAccount $account): bool
    {
        if ($account->getAttribute('closed_at') !== null || $account->getAttribute('deleted_at') !== null) {
            return false;
        }

        return $account->getAttribute('type') === self::TYPE;
    }

    /** @param iterable<PlaidAccount> $accounts */
    public static function hasAny(iterable $accounts): bool
    {
        foreach ($accounts as $account) {
            if (self::isInvestmentAccount($account)) {
                return true;
            }
        }

        return false;
    }
}
