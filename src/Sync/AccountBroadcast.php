<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;

/**
 * SHAPE-ONLY STUB (spec 142 Phase 4 tests; replaced by T060). Fires
 * PlaidAccountChanged inside its own try/catch. Today it does nothing.
 */
final class AccountBroadcast
{
    public static function send(PlaidAccount $account): void
    {
    }
}
