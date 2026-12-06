<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;

/**
 * Why a link cannot be asked for its liabilities now, first match wins.
 * Rows 1 to 6 are RecurringEligibility's, in the same order; the rest are
 * this feature's. Pure: it reads rows the caller has already locked or
 * loaded and runs no query, so the claim and the screen cannot disagree.
 */
final class LiabilityEligibility
{
    public const REMOVED = RecurringEligibility::REMOVED;
    public const OTHER_NODE = RecurringEligibility::OTHER_NODE;
    public const PAUSED = RecurringEligibility::PAUSED;
    public const WAITING = RecurringEligibility::WAITING;
    public const NOT_CONSENTED = 'not_consented';
    public const NO_ACCOUNTS = 'no_accounts';

    /**
     * @param bool $keysChanged         the owner's keys are missing or differ from the link's
     * @param bool $hasSecret           a non-trashed secret row exists on this node
     * @param bool $hasLiabilityAccounts the link has a card or a student or mortgage loan
     *
     * @return string|null removed | other_node | paused | waiting | not_consented | no_accounts, or null when the link may be asked
     */
    public static function refusal(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        bool $keysChanged,
        bool $hasSecret,
        bool $hasLiabilityAccounts,
        Carbon $now,
    ): ?string {
        // Rows 1 to 6.
        $refusal = RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret);
        if ($refusal !== null) {
            return $refusal;
        }

        // Row 6a: the bank permission has run out, so the link shows as needing attention.
        if (self::consentExpired($item, $state, $now)) {
            return self::PAUSED;
        }

        // Row 7.
        if (!$item->hasConsented('liabilities')) {
            return self::NOT_CONSENTED;
        }

        // Row 8.
        if (!$hasLiabilityAccounts) {
            return self::NO_ACCOUNTS;
        }

        return null;
    }

    /**
     * The computed `consent_expired` overlay: a link that can download whose
     * bank permission is past, by the same test the item resource uses.
     */
    public static function consentExpired(PlaidItem $item, ?PlaidItemSyncState $state, Carbon $now): bool
    {
        if ($state === null || !in_array($state->status, [
            PlaidItemSyncState::STATUS_SYNCING_HISTORY,
            PlaidItemSyncState::STATUS_ACTIVE,
            PlaidItemSyncState::STATUS_FAILED,
        ], true)) {
            return false;
        }

        // A copy carries the state, so the check never loads a relation on the caller's model.
        $copy = clone $item;
        $copy->setRelation('syncState', $state);

        return ConnectionHealth::consentState($copy, $now) === ConnectionHealth::CONSENT_EXPIRED;
    }
}
