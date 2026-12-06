<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidBankFetch;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The sweep's fetch step (spec 142 research R4): requests the follow-up
 * downloads of an accepted fetch through SyncDispatcher and ends the fetch.
 * It is the last step of `plaid:sync-items`. The download job never writes a
 * fetch row and never queues itself.
 *
 * One indexed query on (state, next_check_at) selects the `following_up` and
 * `requesting` rows, so a node with no fetch in progress pays one query. Each
 * row is handled in its own transaction, locking the sync-state row and then
 * the fetch row (R11). The first rule that ends the fetch applies:
 *
 *  1. the link is no longer eligible: stopped;
 *  2. a download that started after acceptance (in a later second) changed a
 *     row: found;
 *  3. an outstanding check whose download has finished: nothing_new after the
 *     last check, otherwise the next check is timed from acceptance (and may
 *     be requested in this same run, rule 4);
 *  5. past acceptance + the ladder's total + the margin: no_result;
 *  4. a check is due: it is counted and requested through SyncDispatcher.
 */
class BankFetchFollowUp
{
    public function advance(SyncDispatcher $dispatcher, Carbon $now): void
    {
        $rows = PlaidBankFetch::query()
            ->whereIn('state', [BankFetchState::STATE_FOLLOWING_UP, BankFetchState::STATE_REQUESTING])
            ->get(['id', 'plaid_item_id']);

        foreach ($rows as $row) {
            $changed = false;
            try {
                $changed = DB::transaction(fn () => $this->step((string) $row->plaid_item_id, $dispatcher, $now));
            } catch (Throwable $e) {
                Log::warning('plaid-integration: a fetch follow-up step failed for item '.$row->plaid_item_id);
            }

            if ($changed) {
                $item = PlaidItem::find($row->plaid_item_id);
                if ($item !== null) {
                    ItemStatusBroadcast::send($item);
                }
            }
        }
    }

    /** @return bool whether the fetch's `state` changed */
    private function step(string $itemId, SyncDispatcher $dispatcher, Carbon $now): bool
    {
        $sync = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $fetch = PlaidBankFetch::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        if ($fetch === null) {
            return false;
        }

        if ($fetch->state === BankFetchState::STATE_REQUESTING) {
            // A request whose process died: nothing is in progress past its bound.
            $until = BankFetchState::inProgressUntil($fetch);
            if ($until === null || $now->lessThan($until)) {
                return false;
            }

            return $this->end($fetch, BankFetchState::OUTCOME_NO_RESULT, $now);
        }
        if ($fetch->state !== BankFetchState::STATE_FOLLOWING_UP || $fetch->accepted_at === null) {
            return false;
        }

        // Rule 1.
        if (!$this->eligible($sync, $itemId)) {
            return $this->end($fetch, BankFetchState::OUTCOME_STOPPED, $now);
        }

        // Rule 2: only a download that started after acceptance counts. Both
        // stamps keep whole seconds, so a download that started earlier in the
        // same second as acceptance carries the same stored second; it started
        // before Plaid accepted the fetch, so only a later second counts. A
        // check is never requested within a minute of acceptance.
        if ($sync->transactions_changed_at !== null && $sync->transactions_changed_at->getTimestamp() > $fetch->accepted_at->getTimestamp()) {
            return $this->end($fetch, BankFetchState::OUTCOME_FOUND, $now);
        }

        $ladder = BankFetchState::ladder();

        // Rule 3.
        if ($fetch->check_requested_at !== null) {
            $finished = $sync->sync_finished_at !== null
                && $sync->sync_finished_at->greaterThanOrEqualTo($fetch->check_requested_at)
                && !SyncStamps::isSyncing($sync, $now);
            if (!$finished) {
                return $this->pastDeadline($fetch, $now);
            }

            if ($fetch->checks_used >= count($ladder)) {
                return $this->end($fetch, BankFetchState::OUTCOME_NOTHING_NEW, $now);
            }
            $fetch->forceFill([
                'check_requested_at' => null,
                'next_check_at'      => $fetch->accepted_at->copy()->addMinutes(PollLadder::offset($ladder, $fetch->checks_used + 1)),
            ])->save();
        }

        // Rule 5, before another check is requested.
        if ($this->pastDeadline($fetch, $now)) {
            return true;
        }

        // Rule 4.
        if ($fetch->next_check_at === null || $fetch->next_check_at->greaterThan($now) || $fetch->checks_used >= count($ladder)) {
            return false;
        }

        $outcome = $dispatcher->request($itemId);
        if ($outcome === SyncDispatcher::NOT_SYNCABLE || $outcome === SyncDispatcher::MISSING) {
            return $this->end($fetch, BankFetchState::OUTCOME_STOPPED, $now);
        }

        // QUEUED, or ALREADY_SYNCING: the running download is the check.
        $fetch->forceFill([
            'checks_used'        => $fetch->checks_used + 1,
            'check_requested_at' => $now,
            'next_check_at'      => null,
        ])->save();

        return false;
    }

    private function pastDeadline(PlaidBankFetch $fetch, Carbon $now): bool
    {
        if ($now->lessThan(BankFetchState::deadline($fetch))) {
            return false;
        }

        return $this->end($fetch, BankFetchState::OUTCOME_NO_RESULT, $now);
    }

    private function end(PlaidBankFetch $fetch, string $outcome, Carbon $now): bool
    {
        $fetch->forceFill([
            'state'              => BankFetchState::STATE_ENDED,
            'outcome'            => $outcome,
            'ended_at'           => $now,
            'next_check_at'      => null,
            'check_requested_at' => null,
        ])->save();

        return true;
    }

    /** The link may still be downloaded for: status, soft deletion, keys and token (R4 rule 1). */
    private function eligible(?PlaidItemSyncState $sync, string $itemId): bool
    {
        if ($sync === null || in_array($sync->status, SyncDispatcher::UNSYNCABLE_STATUSES, true)) {
            return false;
        }

        $item = PlaidItem::find($itemId);
        if ($item === null || $item->disconnected_at !== null) {
            return false;
        }
        if (LinkAvailability::keysChanged($item, PlaidCredential::where('user_id', (string) $item->user_id)->first())) {
            return false;
        }

        return PlaidItemSecret::where('plaid_item_id', $itemId)->exists();
    }
}
