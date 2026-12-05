<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Accounts (contracts/api.md §POST /accounts/{id}/realtime-balance). Every
 * query is scoped to the caller; another user's account is a 404.
 */
class AccountController
{
    /**
     * Ask Plaid to read one account's balance from the bank in real time (billed by Plaid per call); the result arrives in the background
     *
     * POST /accounts/{id}/realtime-balance (contracts/api.md, spec 142). SHAPE-ONLY
     * STUB until T055: answers 404. Final: 202 {data: Account} with the reading
     * in progress; 409 {error, message, retry_at?, status?, attention_reason?}
     * when refused locally (no job, no Plaid call); 404 for an account that is
     * not the caller's.
     *
     * @operationId plaidIntegration.accounts.readRealtimeBalance
     */
    public function realtimeBalance(Request $request, string $id): JsonResponse
    {
        abort(404);
    }
}
