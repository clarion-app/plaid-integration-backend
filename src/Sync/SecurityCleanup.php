<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Models\PlaidSecurity;

/**
 * Soft-deletes the securities of one owner that nothing of the owner still
 * refers to, after a link's investment rows were removed. The caller holds
 * the owner lock inside its transaction, so no check of the same owner can
 * add a reference between the reads here and the deletes.
 *
 * A security is referred to by a holding of a live investment account or by
 * a live investment transaction. Every deletion goes through the model so
 * the bridge publishes it.
 */
final class SecurityCleanup
{
    /** @return int how many securities were soft-deleted */
    public function forOwner(string $userId): int
    {
        $referred = [];

        foreach (PlaidInvestmentAccount::where('user_id', $userId)->get() as $account) {
            foreach ($account->holdingList() as $holding) {
                if ($holding['security_id'] !== null) {
                    $referred[$holding['security_id']] = true;
                }
            }
        }

        $fromTransactions = PlaidInvestmentTransaction::where('user_id', $userId)
            ->whereNotNull('security_id')
            ->distinct()
            ->pluck('security_id');
        foreach ($fromTransactions as $securityId) {
            $referred[(string) $securityId] = true;
        }

        $deleted = 0;
        foreach (PlaidSecurity::where('user_id', $userId)->get() as $security) {
            if (isset($referred[(string) $security->getKey()])) {
                continue;
            }
            $security->delete();
            $deleted++;
        }

        return $deleted;
    }
}
