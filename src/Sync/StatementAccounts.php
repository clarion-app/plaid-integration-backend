<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;

/**
 * Which accounts statements concern. Three definitions, each used by the
 * readers and writers that need exactly it. Pure.
 *
 * - held: any account of the link that is not removed, of any type and closed
 *   or not. A statement Plaid lists for a held account is recorded.
 * - statement account: a held account of type `depository`. A closed one still
 *   counts, because its final statements are still wanted.
 * - open statement account: a statement account that is not closed. It decides
 *   whether statements are offered and whether a refresh is owed.
 */
final class StatementAccounts
{
    public const TYPE = 'depository';

    public static function isHeldAccount(PlaidAccount $account): bool
    {
        return $account->getAttribute('deleted_at') === null;
    }

    public static function isStatementAccount(PlaidAccount $account): bool
    {
        return self::isHeldAccount($account) && $account->getAttribute('type') === self::TYPE;
    }

    public static function isOpenStatementAccount(PlaidAccount $account): bool
    {
        return self::isStatementAccount($account) && $account->getAttribute('closed_at') === null;
    }

    /** @param iterable<PlaidAccount> $accounts */
    public static function hasAny(iterable $accounts): bool
    {
        foreach ($accounts as $account) {
            if (self::isStatementAccount($account)) {
                return true;
            }
        }

        return false;
    }

    /** @param iterable<PlaidAccount> $accounts */
    public static function hasAnyOpen(iterable $accounts): bool
    {
        foreach ($accounts as $account) {
            if (self::isOpenStatementAccount($account)) {
                return true;
            }
        }

        return false;
    }
}
