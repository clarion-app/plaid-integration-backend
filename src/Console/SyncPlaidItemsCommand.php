<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The every-minute sweep (research R2). Requests, through SyncDispatcher, a
 * sync for every link that is due:
 *
 * - its next_retry_at has passed (a readiness poll or, later, a retry), or
 * - with no retry scheduled, COALESCE(last_success_at, last_attempt_at) is
 *   null or older than sync_interval_hours. Measuring from the last attempt
 *   when the link never succeeded keeps a link that failed at its readiness
 *   deadline from being re-queued every minute (orchestrator decision,
 *   recorded in tasks.md).
 *
 * It skips needs_attention, removing and disconnected links, links still
 * syncing_history inside their readiness window (their polls come from
 * next_retry_at), and links under the keys_changed overlay.
 *
 * Minimal version (T041): T055 adds the schedule entry and pending removals.
 */
class SyncPlaidItemsCommand extends Command
{
    protected $signature = 'plaid:sync-items';

    protected $description = 'Request a Plaid download for every link that is due';

    public function handle(SyncDispatcher $dispatcher): int
    {
        $now = Carbon::now();
        $intervalStart = $now->copy()->subHours((int) config('plaid-integration.sync_interval_hours', 6));

        $due = PlaidItemSyncState::query()
            ->whereHas('item', fn (Builder $q) => $q->whereNull('disconnected_at'))
            ->whereNotIn('status', [
                PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
                PlaidItemSyncState::STATUS_REMOVING,
                PlaidItemSyncState::STATUS_DISCONNECTED,
            ])
            ->where(function (Builder $q) use ($now, $intervalStart) {
                $q->where('next_retry_at', '<=', $now)
                    ->orWhere(function (Builder $interval) use ($now, $intervalStart) {
                        $interval->whereNull('next_retry_at')
                            ->where(function (Builder $stale) use ($intervalStart) {
                                $stale->whereRaw('COALESCE(last_success_at, last_attempt_at) IS NULL')
                                    ->orWhereRaw('COALESCE(last_success_at, last_attempt_at) <= ?', [$intervalStart->toDateTimeString()]);
                            })
                            ->whereNot(fn (Builder $window) => $window
                                ->where('status', PlaidItemSyncState::STATUS_SYNCING_HISTORY)
                                ->whereNotNull('readiness_deadline')
                                ->where('readiness_deadline', '>', $now));
                    });
            })
            ->with('item')
            ->get();

        $fingerprints = [];
        foreach ($due as $state) {
            $item = $state->item;
            $userId = (string) $item->user_id;
            if (!array_key_exists($userId, $fingerprints)) {
                $credential = PlaidCredential::where('user_id', $userId)->first();
                $fingerprints[$userId] = $credential ? KeyFingerprint::forCredential($credential) : null;
            }

            if ($fingerprints[$userId] === null || $fingerprints[$userId] !== $item->key_fingerprint) {
                continue; // keys_changed overlay: not syncable (R1)
            }

            $dispatcher->request((string) $item->id);
        }

        return self::SUCCESS;
    }
}
