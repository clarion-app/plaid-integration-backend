<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;

/** Shape-only stub (spec 143 Phase 2 tests); the implementation step fills it in. */
final class RecurringEligibility
{
    public static function refusal(PlaidItem $item, ?PlaidItemSyncState $state, bool $keysChanged, bool $hasSecret): ?string
    {
        return null;
    }
}
