<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Revokes a link at Plaid and finishes its removal (data-model.md §Removal
 * semantics). T077 stub: no behaviour yet (T078).
 */
class RemovePlaidItemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public readonly string $itemId)
    {
    }

    public function handle(): void
    {
    }
}
