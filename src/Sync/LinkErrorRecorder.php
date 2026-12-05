<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;

/** STUB (spec 142 T006-T013): shape only; the body of recordItemError() moves here in T019. */
class LinkErrorRecorder
{
    public function apply(PlaidItemSyncState $locked, PlaidError $e, string $outcome): void
    {
    }
}
