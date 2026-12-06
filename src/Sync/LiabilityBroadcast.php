<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Events\PlaidLiabilitiesChanged;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Announces a recorded liability check. The event() call is in its own
 * try/catch, so a broadcast failure never changes a write's result; only the
 * exception class is logged.
 */
final class LiabilityBroadcast
{
    public static function send(string $userId, string $itemId): void
    {
        try {
            event(new PlaidLiabilitiesChanged($userId, $itemId));
        } catch (Throwable $e) {
            Log::warning('plaid-integration: PlaidLiabilitiesChanged broadcast failed', [
                'item_id'   => $itemId,
                'exception' => get_class($e),
            ]);
        }
    }
}
