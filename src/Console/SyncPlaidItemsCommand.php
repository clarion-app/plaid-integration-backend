<?php

namespace ClarionApp\PlaidIntegration\Console;

use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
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
 * The due-link query is backed by the index on next_retry_at. The provider
 * schedules this command every minute with withoutOverlapping
 * (sweep_mutex_minutes).
 *
 * It also re-queues pending removals: a `removing` link whose next_retry_at
 * has passed gets a RemovePlaidItemJob (never a download), which retries the
 * revoke (data-model.md §Removal semantics). The job is ShouldBeUnique by
 * item id, so a second sweep before it runs queues nothing more.
 */
class SyncPlaidItemsCommand extends Command
{
    protected $signature = 'plaid:sync-items';

    protected $description = 'Request a Plaid download for every link that is due';

    public function handle(SyncDispatcher $dispatcher): int
    {
        $now = Carbon::now();

        $this->requeuePendingRemovals($now);

        $intervalStart = $now->copy()->subHours((int) config('plaid-integration.sync_interval_hours', 6));

        $due = PlaidItemSyncState::query()
            ->whereHas('item', fn (Builder $q) => $q->whereNull('disconnected_at'))
            ->whereNotIn('status', SyncDispatcher::UNSYNCABLE_STATUSES)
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
                $fingerprints[$userId] = LinkAvailability::fingerprintOf(PlaidCredential::where('user_id', $userId)->first());
            }

            if (LinkAvailability::keysChangedAgainst($item, $fingerprints[$userId])) {
                continue; // keys_changed overlay: not syncable (R1)
            }

            $dispatcher->request((string) $item->id);
        }

        return self::SUCCESS;
    }

    /** Removals whose revoke is due for another try (R5). */
    private function requeuePendingRemovals(Carbon $now): void
    {
        $pending = PlaidItemSyncState::query()
            ->where('status', PlaidItemSyncState::STATUS_REMOVING)
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', $now)
            ->whereHas('item')
            ->pluck('plaid_item_id');

        foreach ($pending as $itemId) {
            RemovePlaidItemJob::dispatch((string) $itemId);
        }
    }
}
