<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\AccountBroadcast;
use ClarionApp\PlaidIntegration\Sync\BalanceReadState;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\OnDemandEligibility;
use ClarionApp\PlaidIntegration\Sync\RealtimeBalanceWriter;
use ClarionApp\PlaidIntegration\Sync\TransactionSyncer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One real-time balance reading (spec 142 research R5 steps 2-3): the start
 * fence, the ONLY PlaidClient::getRealtimeBalance() call, then the record.
 *
 * The payload is (accountId, attemptId) only. The fence is a database claim,
 * so a duplicated or redelivered job finds state != queued and makes no call.
 * $tries = 1 and there is no backoff, retryUntil or re-dispatch: a failed
 * reading ends and the owner asks again; a billed call is never repeated by
 * the queue.
 */
class ReadRealtimeBalanceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly string $accountId, public readonly string $attemptId)
    {
        $this->timeout = (int) config('plaid-integration.balance_http_timeout_seconds', 60) + 15;
        $this->onQueue((string) config('plaid-integration.balance_queue', 'default'));
    }

    public function handle(PlaidClientFactory $factory, RealtimeBalanceWriter $writer): void
    {
        // Read before the transaction: its first consistent read must come
        // after the sync-state lock, not before it.
        $account = PlaidAccount::withTrashed()->find($this->accountId);
        if ($account === null) {
            return;
        }

        $fence = DB::transaction(fn () => $this->fence((string) $account->plaid_item_id));
        if ($fence === null) {
            return;
        }

        AccountBroadcast::send($account);
        if (!isset($fence['token'])) {
            return;
        }

        $answer = null;
        $failure = null;
        try {
            $answer = $factory->forRealtimeBalance($fence['credential'])
                ->getRealtimeBalance($fence['token'], $fence['plaid_account_id']);
        } catch (PlaidError $e) {
            $failure = $e;
        }

        $writer->record($this->accountId, $this->attemptId, $answer, $failure);
    }

    /**
     * Start fence (R5 step 2) under the sync-state then reading-row locks.
     * Null: nothing was claimed by this payload, nothing written.
     *
     * @return array{credential: PlaidCredential, token: string, plaid_account_id: string}|array{}|null
     */
    private function fence(string $itemId): ?array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $reading = PlaidBalanceRead::where('plaid_account_id', $this->accountId)->lockForUpdate()->first();
        if ($reading === null || $reading->attempt_id !== $this->attemptId || $reading->state !== BalanceReadState::STATE_QUEUED) {
            return null;
        }
        $account = PlaidAccount::withTrashed()->find($this->accountId);
        if ($account === null) {
            return null;
        }

        $now = Carbon::now();
        $item = PlaidItem::find($account->plaid_item_id);
        $credential = $item === null ? null : PlaidCredential::where('user_id', (string) $item->user_id)->first();
        $secret = $item === null ? null : PlaidItemSecret::where('plaid_item_id', $item->id)->first();
        $token = $secret?->access_token;
        $hasToken = is_string($token) && $token !== '';

        $stopped = $item === null
            || $credential === null
            || $account->trashed()
            || $state === null
            || TransactionSyncer::isStopped($state)
            || $item->disconnected_at !== null
            || OnDemandEligibility::refusal($state, LinkAvailability::keysChanged($item, $credential), $hasToken, false) !== null;
        if ($stopped) {
            $reading->forceFill([
                'state'    => BalanceReadState::STATE_ENDED,
                'outcome'  => BalanceReadState::OUTCOME_STOPPED,
                'ended_at' => $now,
            ])->save();

            return [];
        }

        if ($now->greaterThan($reading->requested_at->copy()->addSeconds(BalanceReadState::startWindow()))) {
            $reading->forceFill([
                'state'    => BalanceReadState::STATE_ENDED,
                'outcome'  => BalanceReadState::OUTCOME_EXPIRED,
                'message'  => OnDemandCatalog::EXPIRED_MESSAGE,
                'ended_at' => $now,
            ])->save();

            return [];
        }

        $reading->forceFill(['state' => BalanceReadState::STATE_READING, 'started_at' => $now])->save();

        return ['credential' => $credential, 'token' => $token, 'plaid_account_id' => (string) $account->plaid_account_id];
    }
}
