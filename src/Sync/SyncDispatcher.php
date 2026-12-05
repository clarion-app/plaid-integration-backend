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
 * Under lockForUpdate on the link's sync-state row it refuses a link that is
 * needs_attention, removing or disconnected (`not_syncable`), reports
 * `already_syncing` (the stamps show a sync queued or running, SyncStamps) or
 * stamps sync_requested_at and queues the job after commit. The job never
 * dispatches itself.
 */
class SyncDispatcher
{
    public const QUEUED = 'queued';
    public const ALREADY_SYNCING = 'already_syncing';
    public const MISSING = 'missing';
    public const NOT_SYNCABLE = 'not_syncable';
    public const NOT_PENDING = 'not_pending';

    /** Stored states no download may be requested in (data-model.md state machine). */
    public const UNSYNCABLE_STATUSES = [
        PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
        PlaidItemSyncState::STATUS_REMOVING,
        PlaidItemSyncState::STATUS_DISCONNECTED,
    ];

    public function request(string $itemId): string
    {
        return DB::transaction(function () use ($itemId) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return self::MISSING;
            }
            if (in_array($state->status, self::UNSYNCABLE_STATUSES, true)) {
                return self::NOT_SYNCABLE;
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

    /**
     * Start the one-time detail re-download of an earlier link: the only code
     * that resets a cursor. Clearing readiness_deadline lets a NOT_READY
     * answer open a fresh readiness window instead of failing the link on its
     * long-past link-time deadline.
     */
    public function requestDetailBackfill(string $itemId): string
    {
        return DB::transaction(function () use ($itemId) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return self::MISSING;
            }
            if (in_array($state->status, self::UNSYNCABLE_STATUSES, true)) {
                return self::NOT_SYNCABLE;
            }

            $now = Carbon::now();
            if (SyncStamps::isSyncing($state, $now)) {
                return self::ALREADY_SYNCING;
            }
            if ($state->detail_backfill !== 'pending') {
                return self::NOT_PENDING;
            }

            $state->cursor = null;
            $state->readiness_deadline = null;
            $state->detail_backfill = 'running';
            $state->detail_backfill_started_at = $now;
            $state->sync_requested_at = $now;
            $state->save();

            SyncPlaidItemJob::dispatch($itemId)->afterCommit();

            return self::QUEUED;
        });
    }
}
