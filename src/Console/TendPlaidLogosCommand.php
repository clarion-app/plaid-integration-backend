<?php

namespace ClarionApp\PlaidIntegration\Console;

use Illuminate\Console\Command;

/**
 * STUB (spec 141 Phase 3 tests): shape only, returns SUCCESS and does
 * nothing. T046 implements it and schedules it.
 */
class TendPlaidLogosCommand extends Command
{
    protected $signature = 'plaid:tend-logos';

    protected $description = 'Discover, fetch and tidy merchant logos (queues at most one fetch job)';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
