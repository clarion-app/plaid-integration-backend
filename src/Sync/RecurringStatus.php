<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use Illuminate\Support\Carbon;

/** Shape-only stub (spec 143 Phase 2 tests); the implementation step fills it in. */
final class RecurringStatus
{
    public static function view(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidRecurringCheck $check,
        ?PlaidActionMemo $memo,
        bool $hasSecret,
        bool $keysChanged,
        Carbon $now,
    ): array {
        return [];
    }
}
