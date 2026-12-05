<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\Resources\TransactionResource;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /transactions (contracts/api.md §Transactions). Reads only the local
 * database, so it works offline (FR-018). Ordered date desc, id desc; 50 per
 * page by default, at most 100.
 *
 * US1 scope (T042): unfiltered. The filters and search land in US3.
 */
class TransactionController
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 50);

        $query = PlaidTransaction::where('user_id', (string) $request->user()->id);

        $total = (clone $query)->count();
        $rows = $query
            ->with(['account' => fn ($q) => $q->withTrashed()->with(['item' => fn ($i) => $i->withTrashed()])])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        return response()->json([
            'data' => TransactionResource::collection($rows)->resolve($request),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }
}
