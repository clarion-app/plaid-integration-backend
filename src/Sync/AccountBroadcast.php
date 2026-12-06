<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Events\PlaidAccountChanged;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Broadcasts one account (contracts/api.md §Broadcast). The event() call is in
 * its own try/catch, so a broadcast failure never changes a write's result
 * (CLAUDE.md). Only the exception class is logged: its message could carry
 * transport details.
 */
final class AccountBroadcast
{
    public static function send(PlaidAccount $account): void
    {
        try {
            event(new PlaidAccountChanged($account));
        } catch (Throwable $e) {
            Log::warning('plaid-integration: PlaidAccountChanged broadcast failed', [
                'account_id' => $account->id,
                'exception'  => get_class($e),
            ]);
        }
    }
}
