<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Jobs\ReadRealtimeBalanceJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The claim of a real-time reading (spec 142 research R5 step 1, R7). It makes
 * no Plaid call: it locks the link's sync-state row, refuses locally, locks the
 * account's reading row (created first with insertOrIgnore), writes `queued`
 * with a new attempt id, and queues the ONLY ReadRealtimeBalanceJob after the
 * transaction commits. Reached only from POST /accounts/{id}/realtime-balance.
 *
 * Lock order (R11): sync-state, then (memo), then the reading row.
 */
class RealtimeBalanceRequests
{
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';

    /** @return array{result: string, refusal?: array} */
    public function request(PlaidAccount $account, Carbon $now): array
    {
        $claim = DB::transaction(fn () => $this->claim($account, $now));
        if (isset($claim['refusal'])) {
            return ['result' => self::REFUSED, 'refusal' => $claim['refusal']];
        }

        AccountBroadcast::send($account);

        return ['result' => self::ACCEPTED];
    }

    /** @return array{refusal: array}|array{attempt: string} */
    private function claim(PlaidAccount $account, Carbon $now): array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $account->plaid_item_id)->lockForUpdate()->first();
        // A finished removal soft-deletes the link with its accounts: the
        // account is then refused as unavailable, not answered 404.
        $item = PlaidItem::withTrashed()->findOrFail($account->plaid_item_id);
        $fresh = PlaidAccount::withTrashed()->find($account->id);
        $hasSecret = PlaidItemSecret::where('plaid_item_id', $item->id)->exists();

        $refusal = $fresh === null
            ? ['error' => BalanceReadState::ERROR_ACCOUNT_UNAVAILABLE, 'message' => BalanceReadState::UNAVAILABLE_MESSAGE]
            : BalanceReadState::refusalBeforeClaim($state, $fresh, LinkAvailability::keysChanged($item), $hasSecret);
        if ($refusal !== null) {
            return ['refusal' => $refusal];
        }

        // Memo before the reading row (R11); a live memo refuses without a call.
        $memo = ActionMemos::refusal((string) $item->id, BalanceReadState::ACTION, $now);
        if ($memo !== null) {
            return ['refusal' => $memo];
        }

        PlaidBalanceRead::insertOrIgnore([[
            'id'               => (string) Str::uuid(),
            'plaid_account_id' => $account->id,
            'plaid_item_id'    => $item->id,
            'user_id'          => $account->user_id,
            'state'            => BalanceReadState::STATE_IDLE,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]]);
        $reading = PlaidBalanceRead::where('plaid_account_id', $account->id)->lockForUpdate()->firstOrFail();

        if (BalanceReadState::isInProgress($reading, $now)) {
            return ['refusal' => ['error' => 'in_progress', 'message' => BalanceReadState::IN_PROGRESS_MESSAGE, 'retry_at' => null]];
        }
        if ($reading->requested_at !== null) {
            $soonest = BalanceReadState::soonest($reading);
            if ($soonest->greaterThan($now)) {
                return ['refusal' => [
                    'error'    => 'too_soon',
                    'message'  => BalanceReadState::TOO_SOON_MESSAGE,
                    'retry_at' => ItemResource::iso($soonest),
                ]];
            }
        }

        $attempt = (string) Str::uuid();
        $reading->forceFill([
            'state'           => BalanceReadState::STATE_QUEUED,
            'attempt_id'      => $attempt,
            'requested_at'    => $now,
            'started_at'      => null,
            'ended_at'        => null,
            'outcome'         => null,
            'message'         => null,
            'last_error_code' => null,
        ])->save();

        ReadRealtimeBalanceJob::dispatch((string) $account->id, $attempt)->afterCommit();

        return ['attempt' => $attempt];
    }
}
