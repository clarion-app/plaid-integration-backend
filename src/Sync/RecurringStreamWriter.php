<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use Illuminate\Support\Carbon;

/**
 * Brings stored streams in line with Plaid's answer (spec 143 research R5).
 * SHAPE-ONLY STUB until Phase 3's implementation: it writes nothing.
 */
final class RecurringStreamWriter
{
    public function record(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): void
    {
    }
}
