<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;

/**
 * Which accounts Plaid can report liability detail for: a credit account of
 * any subtype, or a loan that is a student or mortgage loan. A closed or
 * removed account never counts. Pure.
 */
final class LiabilityAccounts
{
    public const LOAN_SUBTYPES = ['student', 'mortgage'];

    public static function isLiabilityAccount(PlaidAccount $account): bool
    {
        if ($account->getAttribute('closed_at') !== null || $account->getAttribute('deleted_at') !== null) {
            return false;
        }

        $type = $account->getAttribute('type');
        if ($type === 'credit') {
            return true;
        }

        return $type === 'loan' && in_array($account->getAttribute('subtype'), self::LOAN_SUBTYPES, true);
    }

    /** @param iterable<PlaidAccount> $accounts */
    public static function hasAny(iterable $accounts): bool
    {
        foreach ($accounts as $account) {
            if (self::isLiabilityAccount($account)) {
                return true;
            }
        }

        return false;
    }
}
