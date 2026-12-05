<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;

/**
 * SHAPE-ONLY STUB (spec 142 Phase 4 tests; replaced by T059). The pure
 * `realtime_balance` object of an Account (API §Account). Today: idle, offered.
 */
final class BalanceReadState
{
    /**
     * @return array{offered: bool, reason: ?string, state: string, requested_at: ?string,
     *               in_progress_until: ?string, ended_at: ?string, outcome: ?string,
     *               message: ?string, retry_at: ?string}
     */
    public static function view(
        ?PlaidBalanceRead $row,
        ?PlaidItemSyncState $syncState,
        PlaidItem $item,
        PlaidAccount $account,
        ?PlaidActionMemo $memo,
        bool $hasSecret,
        bool $keysChanged,
        Carbon $now,
    ): array {
        return [
            'offered' => true, 'reason' => null, 'state' => 'idle', 'requested_at' => null,
            'in_progress_until' => null, 'ended_at' => null, 'outcome' => null, 'message' => null, 'retry_at' => null,
        ];
    }
}
