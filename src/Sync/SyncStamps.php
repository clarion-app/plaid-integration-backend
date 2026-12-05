<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;

/**
 * "A download is queued or running" (data-model.md, research R5), derived
 * from the sync-state stamps, never from the cache lock:
 *
 *   sync_requested_at > coalesce(sync_finished_at, epoch)
 *   and the latest of requested/started/heartbeat is younger than lock_seconds.
 *
 * So a crashed job stops counting after lock_seconds and the next request is
 * accepted. Used by SyncDispatcher (already_syncing) and ItemResource (syncing).
 */
final class SyncStamps
{
    public static function isSyncing(PlaidItemSyncState $state, ?Carbon $now = null): bool
    {
        $requested = $state->sync_requested_at;
        if ($requested === null) {
            return false;
        }

        $finished = $state->sync_finished_at;
        if ($finished !== null && !$requested->greaterThan($finished)) {
            return false;
        }

        $latest = $requested;
        foreach ([$state->sync_started_at, $state->sync_heartbeat_at] as $stamp) {
            if ($stamp !== null && $stamp->greaterThan($latest)) {
                $latest = $stamp;
            }
        }

        $now ??= Carbon::now();
        $lockSeconds = (int) config('plaid-integration.lock_seconds');

        return $latest->copy()->addSeconds($lockSeconds)->greaterThan($now);
    }
}
