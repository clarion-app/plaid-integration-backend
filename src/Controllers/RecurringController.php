<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\Requests\RecurringIndexRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /recurring and GET /recurring/{id} (spec 143 contracts/api.md).
 * SHAPE-ONLY STUB until Phase 3's implementation: the list answers nothing
 * and the detail answers 404, each with its final doc comment.
 */
class RecurringController
{
    /**
     * List the owner's recurring payments and income found by Plaid, such as subscriptions and salary, with how often each repeats, average and last amount in its own currency, next expected date and whether it ended; narrow by link (item_id), account (account_id) or hide ended ones (include_ended)
     *
     * @operationId plaidIntegration.recurring.list
     */
    public function index(RecurringIndexRequest $request): JsonResponse
    {
        return response()->json(['data' => [], 'links' => []]);
    }

    /**
     * Show one of the owner's recurring payments with the transactions it groups, newest first
     *
     * @operationId plaidIntegration.recurring.show
     */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
