<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * SHAPE-ONLY STUB (spec 142 Phase 4 tests; replaced by T056). One real-time
 * balance reading: start fence, the ONLY getRealtimeBalance() call, record.
 * Payload is (accountId, attemptId) only. Today handle() does nothing.
 */
class ReadRealtimeBalanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $accountId, public readonly string $attemptId)
    {
    }

    public function handle(): void
    {
    }
}
