<?php

namespace ClarionApp\PlaidIntegration\Console;

use Illuminate\Console\Command;

/**
 * Asks Plaid for each eligible link's recurring streams (spec 143 research
 * R2). SHAPE-ONLY STUB until Phase 3's implementation: it is registered and
 * scheduled, and does nothing.
 */
class CheckRecurringStreamsCommand extends Command
{
    protected $signature = 'plaid:check-recurring';

    protected $description = 'Ask Plaid for the recurring payments of each link';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
