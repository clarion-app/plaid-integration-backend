<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Broadcasts a link's status (contracts/api.md §Broadcast). The event() call
 * is in its own try/catch, so a broadcast failure never changes a write's
 * result (CLAUDE.md). Only the exception class is logged: its message could
 * carry transport details.
 */
final class ItemStatusBroadcast
{
    public static function send(PlaidItem $item): void
    {
        try {
            event(new PlaidItemStatusChanged($item));
        } catch (Throwable $e) {
            Log::warning('plaid-integration: PlaidItemStatusChanged broadcast failed', [
                'item_id'   => $item->id,
                'exception' => get_class($e),
            ]);
        }
    }
}
