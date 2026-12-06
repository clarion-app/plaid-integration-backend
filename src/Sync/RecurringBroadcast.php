<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * Announces a recorded recurring check (spec 143 research R12). Shape only
 * until Phase 4's implementation: it does nothing yet.
 */
final class RecurringBroadcast
{
    public static function send(string $userId, string $itemId): void
    {
    }
}
