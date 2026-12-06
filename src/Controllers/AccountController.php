<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\Resources\AccountResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Sync\RealtimeBalanceRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Accounts (contracts/api.md §POST /accounts/{id}/realtime-balance). Every
 * query is scoped to the caller; another user's account is a 404.
 */
class AccountController
{
    public function __construct(private readonly RealtimeBalanceRequests $readings)
    {
    }

    /**
     * Ask Plaid to read one account's balance from the bank in real time (billed by Plaid per call); the result arrives in the background
     *
     * POST /accounts/{id}/realtime-balance (contracts/api.md, spec 142): 202
     * {data: Account} with the reading in progress once it is queued; 409
     * {error, message, retry_at?, status?, attention_reason?} when refused
     * locally (no job, no Plaid call); 404 for an account that is not the
     * caller's.
     *
     * @operationId plaidIntegration.accounts.readRealtimeBalance
     */
    public function realtimeBalance(Request $request, string $id): JsonResponse
    {
        $account = PlaidAccount::withTrashed()
            ->where('user_id', (string) $request->user()->id)
            ->where('id', $id)
            ->firstOrFail();

        $outcome = $this->readings->request($account, Carbon::now());
        if ($outcome['result'] === RealtimeBalanceRequests::REFUSED) {
            $refusal = $outcome['refusal'];
            $refusal['message'] = $refusal['message'] ?? null;

            return response()->json($refusal, 409);
        }

        return AccountResource::make(AccountResource::fresh($account))->response()->setStatusCode(202);
    }
}
