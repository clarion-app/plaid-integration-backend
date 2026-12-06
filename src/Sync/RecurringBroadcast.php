<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Events\PlaidRecurringStreamsChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Announces a recorded recurring check (spec 143 research R12). The event()
 * call is in its own try/catch, so a broadcast failure never changes a
 * write's result; only the exception class is logged.
 */
final class RecurringBroadcast
{
    public static function send(string $userId, string $itemId): void
    {
        try {
            event(new PlaidRecurringStreamsChanged($userId, $itemId));
        } catch (Throwable $e) {
            Log::warning('plaid-integration: PlaidRecurringStreamsChanged broadcast failed', [
                'item_id'   => $itemId,
                'exception' => get_class($e),
            ]);
        }
    }
}
