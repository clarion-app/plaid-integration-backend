<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Illuminate\Support\Carbon;

/**
 * The claim of one recurring-streams request (spec 143 research R4).
 * SHAPE-ONLY STUB until Phase 3's implementation: it never claims.
 */
final class RecurringCheckClaims
{
    public function claim(string $itemId, Carbon $now): ?RecurringClaim
    {
        return null;
    }
}
