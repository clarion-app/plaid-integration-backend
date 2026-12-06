<?php

namespace ClarionApp\PlaidIntegration\Sync;

/** Shape-only stub (spec 143 Phase 2 tests); the implementation step fills it in. */
final class RecurringAnswer
{
    /**
     * @return array<string, array<string, mixed>>|null streams keyed by plaid_stream_id, or null when malformed
     */
    public static function parse(array $body, string $userId): ?array
    {
        return [];
    }
}
