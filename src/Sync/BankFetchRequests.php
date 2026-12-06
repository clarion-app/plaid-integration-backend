<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidBankFetch;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Fetch from bank" (spec 142 research R3): claim, call, record. The ONLY
 * caller of PlaidClient::refreshTransactions(), reached only from the owner's
 * POST /items/{id}/bank-fetch. The sweep, the download job, a retry and the
 * readiness poll never come here.
 *
 *  1. Claim transaction: lock the sync-state row, refuse locally (no Plaid
 *     call), lock the fetch row (created first with insertOrIgnore), refuse
 *     an in-progress fetch or one inside the minimum interval, then write
 *     `requesting`, a new attempt id and requested_at.
 *  2. The call, outside any transaction.
 *  3. Record transaction, fenced by the attempt id: a stale attempt writes
 *     nothing.
 *
 * Lock order (R11): sync-state, then (memo), then the fetch row.
 */
class BankFetchRequests
{
    public const ACCEPTED = 'accepted';
    public const ENDED = 'ended';
    public const REFUSED = 'refused';
    public const STALE = 'stale';

    public function __construct(private readonly PlaidClientFactory $factory)
    {
    }

    /**
     * @return array{result: string, refusal?: array}
     *         `accepted` (202), `ended` (200: failed or stopped), `stale` (a
     *         newer claim owns the row; nothing written) or `refused` (409,
     *         with `refusal` = the 409 body)
     */
    public function request(PlaidItem $item, Carbon $now): array
    {
        $claim = DB::transaction(fn () => $this->claim($item, $now));
        if (isset($claim['refusal'])) {
            return ['result' => self::REFUSED, 'refusal' => $claim['refusal']];
        }

        $this->broadcast($item);

        $failure = null;
        $credential = PlaidCredential::where('user_id', (string) $item->user_id)->first();
        try {
            $this->factory->forBankFetch($credential)->refreshTransactions($claim['token']);
        } catch (PlaidError $e) {
            $failure = $e;
        }

        $result = DB::transaction(fn () => $this->record($item, $claim['attempt'], $failure));
        if ($result !== self::STALE) {
            $this->broadcast($item);
        }

        return ['result' => $result];
    }

    /** @return array{refusal: array}|array{attempt: string, token: string} */
    private function claim(PlaidItem $item, Carbon $now): array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
        $secret = PlaidItemSecret::where('plaid_item_id', $item->id)->first();
        $token = $secret?->access_token;
        $hasToken = is_string($token) && $token !== '';

        $refusal = OnDemandEligibility::refusal($state, LinkAvailability::keysChanged($item), $hasToken, true);
        if ($refusal !== null) {
            return ['refusal' => $refusal];
        }

        // Memo before the fetch row (R11); a live memo refuses without a call.
        $memo = ActionMemos::refusal((string) $item->id, BankFetchState::ACTION, $now);
        if ($memo !== null) {
            return ['refusal' => $memo];
        }

        PlaidBankFetch::insertOrIgnore([[
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $item->id,
            'user_id'       => $item->user_id,
            'state'         => BankFetchState::STATE_IDLE,
            'checks_used'   => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]]);
        $fetch = PlaidBankFetch::where('plaid_item_id', $item->id)->lockForUpdate()->firstOrFail();

        if (BankFetchState::isInProgress($fetch, $now)) {
            return ['refusal' => ['error' => 'in_progress', 'message' => BankFetchState::IN_PROGRESS_MESSAGE, 'retry_at' => null]];
        }
        if ($fetch->requested_at !== null) {
            $soonest = $fetch->requested_at->copy()->addMinutes((int) config('plaid-integration.bank_fetch_min_interval_minutes', 30));
            if ($soonest->greaterThan($now)) {
                return ['refusal' => [
                    'error'    => 'too_soon',
                    'message'  => BankFetchState::TOO_SOON_MESSAGE,
                    'retry_at' => \ClarionApp\PlaidIntegration\Http\Resources\ItemResource::iso($soonest),
                ]];
            }
        }

        $attempt = (string) Str::uuid();
        $fetch->forceFill([
            'state'              => BankFetchState::STATE_REQUESTING,
            'attempt_id'         => $attempt,
            'requested_at'       => $now,
            'accepted_at'        => null,
            'ended_at'           => null,
            'outcome'            => null,
            'message'            => null,
            'last_error_code'    => null,
            'checks_used'        => 0,
            'next_check_at'      => null,
            'check_requested_at' => null,
        ])->save();

        return ['attempt' => $attempt, 'token' => $token];
    }

    private function record(PlaidItem $item, string $attempt, ?PlaidError $failure): string
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
        $fetch = PlaidBankFetch::where('plaid_item_id', $item->id)->lockForUpdate()->first();
        if ($fetch === null || $fetch->attempt_id !== $attempt || $fetch->state !== BankFetchState::STATE_REQUESTING) {
            return self::STALE;
        }

        $now = Carbon::now();
        if ($state === null || TransactionSyncer::isStopped($state)) {
            $fetch->forceFill(['state' => BankFetchState::STATE_ENDED, 'outcome' => BankFetchState::OUTCOME_STOPPED, 'ended_at' => $now])->save();

            return self::ENDED;
        }

        if ($failure === null) {
            ActionMemos::forget((string) $item->id, BankFetchState::ACTION);
            $ladder = BankFetchState::ladder();
            $fetch->forceFill([
                'state'         => BankFetchState::STATE_FOLLOWING_UP,
                'accepted_at'   => $now,
                'checks_used'   => 0,
                'next_check_at' => $now->copy()->addMinutes(PollLadder::offset($ladder, 1)),
            ])->save();

            return self::ACCEPTED;
        }

        $class = OnDemandCatalog::classify($failure, OnDemandCatalog::ACTION_BANK_FETCH);
        $outcome = BankFetchState::OUTCOME_FAILED;
        if ($class['kind'] === OnDemandCatalog::KIND_UNAVAILABLE) {
            // Memo only; the link is not touched (FR-020).
            ActionMemos::remember($item, (string) $item->user_id, BankFetchState::ACTION, $class, $failure->errorCode, $now);
            $outcome = BankFetchState::OUTCOME_UNAVAILABLE;
        } elseif ($class['kind'] === OnDemandCatalog::KIND_LINK) {
            // Exactly what a download records (FR-023).
            (new LinkErrorRecorder())->apply($state, $failure, $class['outcome']);
            $state->save();
            $outcome = BankFetchState::OUTCOME_LINK_ERROR;
        }

        $fetch->forceFill([
            'state'           => BankFetchState::STATE_ENDED,
            'outcome'         => $outcome,
            'message'         => $class['message'],
            'last_error_code' => $failure->errorCode,
            'ended_at'        => $now,
        ])->save();

        return self::ENDED;
    }

    private function broadcast(PlaidItem $item): void
    {
        ItemStatusBroadcast::send($item);
    }
}
