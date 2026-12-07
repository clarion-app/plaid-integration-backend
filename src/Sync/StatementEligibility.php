<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;

/**
 * Why a link cannot be asked for its statements now, first match wins. Rows 1
 * to 6 are RecurringEligibility's and row 6a is the liability expiry rule, so
 * the claim and the screen cannot disagree; rows 7 and 8 are this feature's.
 * Never LiabilityEligibility::refusal() or InvestmentEligibility::refusal():
 * their last rows are about other products. Pure: it reads rows the caller has
 * already locked or loaded and runs no query.
 */
final class StatementEligibility
{
    public const REMOVED = RecurringEligibility::REMOVED;
    public const OTHER_NODE = RecurringEligibility::OTHER_NODE;
    public const PAUSED = RecurringEligibility::PAUSED;
    public const WAITING = RecurringEligibility::WAITING;
    public const NOT_CONSENTED = 'not_consented';
    public const NO_ACCOUNTS = 'no_accounts';

    /**
     * @param bool $keysChanged          the owner's keys are missing or differ from the link's
     * @param bool $hasSecret            a non-trashed secret row exists on this node
     * @param bool $hasStatementAccounts the link has a statement account, closed or not
     *
     * @return string|null removed | other_node | paused | waiting | not_consented | no_accounts, or null when the link may be asked
     */
    public static function refusal(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        bool $keysChanged,
        bool $hasSecret,
        bool $hasStatementAccounts,
        Carbon $now,
    ): ?string {
        // Rows 1 to 6.
        $refusal = RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret);
        if ($refusal !== null) {
            return $refusal;
        }

        // Row 6a: the bank permission has run out, so the link shows as needing attention.
        if (LiabilityEligibility::consentExpired($item, $state, $now)) {
            return self::PAUSED;
        }

        // Row 7.
        if (!$item->hasConsented('statements')) {
            return self::NOT_CONSENTED;
        }

        // Row 8.
        if (!$hasStatementAccounts) {
            return self::NO_ACCOUNTS;
        }

        return null;
    }
}
