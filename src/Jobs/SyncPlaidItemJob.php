<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\AccountUpdater;
use ClarionApp\PlaidIntegration\Sync\ItemStatusBroadcast;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\TransactionSyncer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Downloads one link's transactions, accounts and balances (research R2, R5).
 *
 * - Queued ONLY through SyncDispatcher, with the item id as its only payload.
 *   It never dispatches itself: a readiness poll or retry is written as
 *   next_retry_at and the every-minute sweep requests it (finding H1).
 * - ShouldBeUnique by item id with uniqueFor = lock_seconds (finding M1), and
 *   a Cache::lock('plaid-sync:{id}') inside handle() as a second guard.
 * - $tries = 1: retries follow the schedule stored in the database.
 * - Stamps last_attempt_at and sync_started_at on entry, sync_heartbeat_at
 *   after each page (TransactionSyncer) and sync_finished_at in a finally.
 */
class SyncPlaidItemJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const READINESS_FAILED_MESSAGE = 'Your institution did not make its transactions available in time. Clarion will try again later; if this keeps happening, remove the link and link it again.';

    public int $tries = 1;

    public int $timeout;

    public int $uniqueFor;

    public function __construct(public readonly string $itemId)
    {
        $this->timeout = (int) config('plaid-integration.job_timeout');
        $this->uniqueFor = (int) config('plaid-integration.lock_seconds');
        $this->onQueue((string) config('plaid-integration.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return $this->itemId;
    }

    public function handle(PlaidClientFactory $factory, TransactionSyncer $syncer, AccountUpdater $accounts): void
    {
        $item = PlaidItem::find($this->itemId);
        if ($item === null) {
            return;
        }

        $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->first();
        if ($state === null || in_array($state->status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true)) {
            return;
        }

        $lock = Cache::lock('plaid-sync:'.$item->id, (int) config('plaid-integration.lock_seconds'));
        if (!$lock->get()) {
            return;
        }

        try {
            $now = Carbon::now();
            $state->sync_started_at = $now;
            $state->last_attempt_at = $now;
            $state->save();
            ItemStatusBroadcast::send($item);

            try {
                $this->run($item, $state, $factory, $syncer, $accounts);
            } finally {
                $state->sync_finished_at = Carbon::now();
                $state->save();
                ItemStatusBroadcast::send($item);
            }
        } finally {
            $lock->release();
        }
    }

    private function run(PlaidItem $item, PlaidItemSyncState $state, PlaidClientFactory $factory, TransactionSyncer $syncer, AccountUpdater $accounts): void
    {
        // Keys missing or changed: the link is not syncable (the keys_changed
        // overlay, R1). Nothing is written to the link.
        $credential = PlaidCredential::where('user_id', $item->user_id)->first();
        if ($credential === null || LinkAvailability::keysChanged($item, $credential)) {
            return;
        }

        $accessToken = $item->secret?->access_token;
        if (!is_string($accessToken) || $accessToken === '') {
            return;
        }

        $client = $factory->forCredential($credential);

        try {
            $outcome = $syncer->sync($item, $state, $client, $accessToken);
            if ($outcome === TransactionSyncer::STOPPED) {
                return; // removal committed: write nothing more (R5)
            }
            if ($outcome === TransactionSyncer::NOT_READY_YET) {
                $this->writeState($state, fn (PlaidItemSyncState $locked) => $this->scheduleReadinessPoll($locked));

                return;
            }

            $accounts->update($item, $client, $accessToken);
        } catch (PlaidError $e) {
            $this->writeState($state, fn (PlaidItemSyncState $locked) => $this->recordFailure($locked, $e));

            return;
        }

        $this->writeState($state, fn (PlaidItemSyncState $locked) => $this->recordSuccess($locked));
    }

    /**
     * Apply $change to the link's sync-state row under lockForUpdate, unless
     * the link is being removed or is disconnected (R5), then bring the job's
     * copy in step with the row.
     */
    private function writeState(PlaidItemSyncState $state, callable $change): void
    {
        $written = DB::transaction(function () use ($state, $change) {
            $locked = PlaidItemSyncState::whereKey($state->getKey())->lockForUpdate()->first();
            if ($locked === null || TransactionSyncer::isStopped($locked)) {
                return $locked;
            }

            $change($locked);
            $locked->save();

            return $locked;
        });

        if ($written !== null) {
            $state->setRawAttributes($written->getAttributes(), true);
        }
    }

    /**
     * A failed download (T054, research R5). An item error goes to
     * recordItemError(); otherwise the link becomes `failed` with a
     * plain message from ErrorCatalog, and the next attempt is written as
     * next_retry_at from retry_ladder_minutes for the sweep to request. The
     * job never queues itself. Once the ladder is used up, next_retry_at is
     * cleared and the interval-based run applies. Stored transactions and the
     * cursor are untouched (FR-023).
     */
    private function recordFailure(PlaidItemSyncState $state, PlaidError $error): void
    {
        $outcome = ErrorCatalog::outcome($error);
        if ($outcome !== ErrorCatalog::OUTCOME_RETRY) {
            $this->recordItemError($state, $error, $outcome);

            return;
        }

        // A failure streak counts from the first failure after a success,
        // readiness poll or other state.
        $failures = $state->status === PlaidItemSyncState::STATUS_FAILED ? (int) $state->retry_count + 1 : 1;
        $delay = ErrorCatalog::retryDelayMinutes($failures);

        $state->status = PlaidItemSyncState::STATUS_FAILED;
        $state->last_error_code = $error->errorCode;
        $state->last_error_message = ErrorCatalog::message($error);
        $state->retry_count = min(255, $failures);
        $state->next_retry_at = $delay === null ? null : Carbon::now()->addMinutes($delay);
    }

    /**
     * An item error (T070, research R5): needs_attention with the code (or
     * transactions_unavailable) as attention_reason, or disconnected when the
     * access token no longer works. Nothing is retried: next_retry_at is
     * cleared and the sweep skips both states until the user repairs or
     * removes the link. The cursor and stored rows are kept (FR-021, FR-023).
 * A disconnect also force-deletes the dead access token.
     */
    private function recordItemError(PlaidItemSyncState $state, PlaidError $error, string $outcome): void
    {
        $state->status = $outcome === ErrorCatalog::OUTCOME_DISCONNECT
            ? PlaidItemSyncState::STATUS_DISCONNECTED
            : PlaidItemSyncState::STATUS_NEEDS_ATTENTION;
        $state->attention_reason = ErrorCatalog::attentionReason($error);
        $state->last_error_code = $error->errorCode;
        $state->last_error_message = ErrorCatalog::message($error);
        $state->retry_count = 0;
        $state->next_retry_at = null;

        if ($outcome === ErrorCatalog::OUTCOME_DISCONNECT) {
            // Plaid reports the token dead: it is force-deleted here, inside
            // the locked state write (data-model.md PlaidItemSecret, FR-025).
            // disconnected_at stays null (it marks a removal by the user), and
            // the link stays removable; with no token left, its removal makes
            // no Plaid call.
            foreach (PlaidItemSecret::withTrashed()->where('plaid_item_id', $state->plaid_item_id)->get() as $secret) {
                $secret->forceDelete();
            }
        }
    }

    /**
     * NOT_READY (R2): inside the readiness window, write the next poll as
     * next_retry_at for the sweep; once the deadline has passed, the link
     * fails and polling stops.
     */
    private function scheduleReadinessPoll(PlaidItemSyncState $state): void
    {
        $now = Carbon::now();
        $ladder = array_values((array) config('plaid-integration.readiness_poll_minutes', [1]));
        if ($ladder === []) {
            $ladder = [1];
        }

        if ($state->readiness_deadline === null) {
            $state->readiness_deadline = $now->copy()->addMinutes(array_sum($ladder));
        }

        if (!$now->lessThan($state->readiness_deadline)) {
            $state->status = PlaidItemSyncState::STATUS_FAILED;
            $state->next_retry_at = null;
            $state->retry_count = 0;
            $state->last_error_code = null;
            $state->last_error_message = self::READINESS_FAILED_MESSAGE;

            return;
        }

        $step = min((int) $state->retry_count, count($ladder) - 1);
        $state->next_retry_at = $now->copy()->addMinutes((int) $ladder[$step]);
        $state->retry_count = min(255, (int) $state->retry_count + 1);
    }

    /** The data-model state machine on success. */
    private function recordSuccess(PlaidItemSyncState $state): void
    {
        $state->last_success_at = Carbon::now();
        $state->retry_count = 0;
        $state->next_retry_at = null;
        $state->last_error_code = null;
        $state->last_error_message = null;
        $state->attention_reason = null;

        if ($state->update_status === 'HISTORICAL_UPDATE_COMPLETE') {
            $state->status = PlaidItemSyncState::STATUS_ACTIVE;
        } elseif ($state->status === PlaidItemSyncState::STATUS_FAILED) {
            $state->status = PlaidItemSyncState::STATUS_SYNCING_HISTORY;
        }
    }
}
