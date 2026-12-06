<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The locked record of a reading (spec 142 research R5 step 4, R6): sync-state
 * row, then the reading row, then the account row (fresh), fenced by the
 * attempt id. A stale attempt, a removed link, a deleted account or a result
 * past the progress limit writes nothing to the account.
 *
 * The reading row is locked by query and never loaded as the account's
 * `balanceRead` relation on the instance that is saved: the bridge publishes
 * toArray() of the saved model, which would carry the relation and its
 * baselines.
 */
class RealtimeBalanceWriter
{
    public const STALE = 'stale';

    /**
     * @param array{current: ?string, available: ?string}|null $answer null: the account was not in Plaid's answer
     * @return string the outcome written, or STALE
     */
    public function record(string $accountId, string $attemptId, ?array $answer, ?PlaidError $failure): string
    {
        // Read before the transaction: its first consistent read must come
        // after the sync-state lock, not before it.
        $itemId = PlaidAccount::withTrashed()->whereKey($accountId)->value('plaid_item_id');
        if ($itemId === null) {
            return self::STALE;
        }

        $result = DB::transaction(fn () => $this->write((string) $itemId, $accountId, $attemptId, $answer, $failure));

        if ($result !== self::STALE) {
            $account = PlaidAccount::withTrashed()->find($accountId);
            if ($account !== null) {
                AccountBroadcast::send($account);
            }
        }

        // A link error changed the link itself (R5 step 4, API §Broadcasts):
        // open screens hear it as they do from a download or a fetch.
        if ($result === BalanceReadState::OUTCOME_LINK_ERROR) {
            $item = PlaidItem::find($itemId);
            if ($item !== null) {
                ItemStatusBroadcast::send($item);
            }
        }

        return $result;
    }

    private function write(string $itemId, string $accountId, string $attemptId, ?array $answer, ?PlaidError $failure): string
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $reading = PlaidBalanceRead::where('plaid_account_id', $accountId)->lockForUpdate()->first();
        if ($reading === null || $reading->attempt_id !== $attemptId || $reading->state !== BalanceReadState::STATE_READING) {
            return self::STALE;
        }
        $account = PlaidAccount::withTrashed()->lockForUpdate()->find($accountId);
        $now = Carbon::now();

        if ($state === null || TransactionSyncer::isStopped($state) || $account === null || $account->trashed()) {
            return $this->end($reading, BalanceReadState::OUTCOME_STOPPED, null, $now);
        }

        // A result past the progress limit is discarded: the owner has been
        // told it did not complete (FR-011).
        if ($now->greaterThanOrEqualTo($reading->requested_at->copy()->addSeconds(BalanceReadState::progressLimit()))) {
            return $this->end($reading, BalanceReadState::OUTCOME_EXPIRED, OnDemandCatalog::EXPIRED_MESSAGE, $now);
        }

        if ($failure !== null) {
            $class = OnDemandCatalog::classify($failure, OnDemandCatalog::ACTION_REALTIME_BALANCE);
            $code = $failure->errorCode;
            switch ($class['kind']) {
                case OnDemandCatalog::KIND_UNAVAILABLE:
                    ActionMemos::remember($itemId, (string) $reading->user_id, BalanceReadState::ACTION, $class, $code, $now);

                    return $this->end($reading, BalanceReadState::OUTCOME_UNAVAILABLE, $class['message'], $now, $code);
                case OnDemandCatalog::KIND_LINK:
                    // Exactly what a download records (FR-023).
                    (new LinkErrorRecorder())->apply($state, $failure, $class['outcome']);
                    $state->save();

                    return $this->end($reading, BalanceReadState::OUTCOME_LINK_ERROR, $class['message'], $now, $code);
                case OnDemandCatalog::KIND_ACCOUNT_MISSING:
                    return $this->end($reading, BalanceReadState::OUTCOME_ACCOUNT_MISSING, $class['message'], $now, $code);
                default: // keys, temporary
                    return $this->end($reading, BalanceReadState::OUTCOME_FAILED, $class['message'], $now, $code);
            }
        }

        if ($answer === null) {
            return $this->end($reading, BalanceReadState::OUTCOME_ACCOUNT_MISSING, OnDemandCatalog::ACCOUNT_MISSING_MESSAGE, $now);
        }

        if ($account->balance_realtime_at === null) {
            // The stored pair is exactly Plaid's last cached pair (R6).
            $reading->baseline_current = $account->current_balance;
            $reading->baseline_available = $account->available_balance;
        }
        $account->current_balance = $answer['current'] ?? null;
        $account->available_balance = $answer['available'] ?? null;
        $account->balance_realtime_at = $now;
        $account->balance_updated_at = $now;
        $account->save();
        ActionMemos::forget($itemId, BalanceReadState::ACTION);

        return $this->end($reading, BalanceReadState::OUTCOME_OK, null, $now);
    }

    private function end(PlaidBalanceRead $reading, string $outcome, ?string $message, Carbon $now, ?string $code = null): string
    {
        $reading->forceFill([
            'state'           => BalanceReadState::STATE_ENDED,
            'outcome'         => $outcome,
            'message'         => $message,
            'last_error_code' => $code,
            'ended_at'        => $now,
        ])->save();

        return $outcome;
    }
}
