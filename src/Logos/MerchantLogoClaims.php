<?php

namespace ClarionApp\PlaidIntegration\Logos;

use ClarionApp\PlaidIntegration\Models\PlaidMerchantLogo;

/**
 * STUB (spec 141 Phase 3 tests): shape only. T045 and T046a implement it.
 */
class MerchantLogoClaims
{
    public function nextCandidate(): ?PlaidMerchantLogo
    {
        return null;
    }

    /** @return ?string the claim token, or null when the claim was lost */
    public function claim(PlaidMerchantLogo $row): ?string
    {
        return null;
    }
}
