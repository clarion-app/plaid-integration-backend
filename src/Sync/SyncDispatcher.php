<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY way SyncPlaidItemJob is queued (research R2, R5; plan D2, D11):
 * the exchange, the every-minute sweep (readiness polls, retries, interval
 * runs) and, later, refresh and repair all come through request().
 *
 * Under lockForUpdate on the link's sync-state row it either reports
 * `already_syncing` (the stamps show a sync queued or running, SyncStamps) or
 * stamps sync_requested_at and queues the job after commit. The job never
 * dispatches itself.
 */
class SyncDispatcher
{
    public const QUEUED = 'queued';
    public const ALREADY_SYNCING = 'already_syncing';
    public const MISSING = 'missing';

    public function request(string $itemId): string
    {
        return DB::transaction(function () use ($itemId) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return self::MISSING;
            }

            $now = Carbon::now();
            if (SyncStamps::isSyncing($state, $now)) {
                return self::ALREADY_SYNCING;
            }

            $state->sync_requested_at = $now;
            $state->save();

            SyncPlaidItemJob::dispatch($itemId)->afterCommit();

            return self::QUEUED;
        });
    }
}
