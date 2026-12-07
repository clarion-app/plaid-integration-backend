<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Events\PlaidStatementsChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Announces a change to a link's statements or to the status shown for them.
 * The event() call is in its own try/catch, so a broadcast failure never
 * changes a write's result; only the exception class is logged.
 */
final class StatementBroadcast
{
    public static function send(string $userId, string $itemId): void
    {
        try {
            event(new PlaidStatementsChanged($userId, $itemId));
        } catch (Throwable $e) {
            Log::warning('plaid-integration: PlaidStatementsChanged broadcast failed', [
                'item_id'   => $itemId,
                'exception' => get_class($e),
            ]);
        }
    }
}
