<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\LogoIds;
use ClarionApp\PlaidIntegration\Http\Requests\TransactionIndexRequest;
use ClarionApp\PlaidIntegration\Http\Resources\TransactionResource;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * GET /transactions (contracts/api.md §Transactions). Reads only the local
 * database, so it works offline (FR-018). Ordered date desc, id desc; 50 per
 * page by default, capped at 100.
 *
 * Filters (FR-014..FR-017): account, inclusive date range, inclusive range on
 * the absolute amount, and a case-insensitive substring search over `name`
 * and `merchant_name` in which `%` and `_` are literal.
 */
class TransactionController
{
    /** The LIKE escape character; it, `%` and `_` are escaped in the search text. */
    private const LIKE_ESCAPE = '!';

    /**
     * List the owner's bank and card transactions, newest first, filtered by account (account_id), date range (from, to), amount range (min_amount, max_amount, without sign), payment channel (payment_channel: online, in_store, other) and text search (q); each shows where, how and by whom when known
     *
     * @operationId plaidIntegration.transactions.list
     */
    public function index(TransactionIndexRequest $request): JsonResponse
    {
        $page = $request->page();
        $perPage = $request->perPage();

        $query = PlaidTransaction::where('user_id', (string) $request->user()->id);
        $this->applyFilters($query, $request->filters());

        $total = (clone $query)->count();
        $rows = $query
            ->with(['account' => fn ($q) => $q->withTrashed()->with(['item' => fn ($i) => $i->withTrashed()->with('syncState')])])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $logoIds = (new LogoIds())->forTransactions($rows);
        foreach ($rows as $row) {
            $row->setAttribute('served_logo_id', $logoIds[$row->id] ?? null);
        }

        return response()->json([
            'data' => TransactionResource::collection($rows)->resolve($request),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }

    /** @param array{account_id?: string, from?: string, to?: string, min_amount?: string, max_amount?: string, q?: string, payment_channel?: string} $filters */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (isset($filters['account_id'])) {
            // The query is already scoped to the caller, so another user's
            // account id simply matches nothing.
            $query->where('plaid_account_id', $filters['account_id']);
        }
        if (isset($filters['from'])) {
            $query->where('date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('date', '<=', $filters['to']);
        }

        // The bounds stay strings and are cast to the column's decimal type in
        // SQL, so the comparison is exact and never passes through a PHP
        // float. (A bare string binding would be compared as text on SQLite.)
        if (isset($filters['min_amount'])) {
            $query->whereRaw('ABS(amount) >= CAST(? AS DECIMAL(19,4))', [$filters['min_amount']]);
        }
        if (isset($filters['max_amount'])) {
            $query->whereRaw('ABS(amount) <= CAST(? AS DECIMAL(19,4))', [$filters['max_amount']]);
        }

        if (isset($filters['payment_channel'])) {
            $query->where('payment_channel', $filters['payment_channel']);
        }

        if (isset($filters['q'])) {
            $this->applySearch($query, $filters['q']);
        }
    }

    /**
     * MariaDB's `utf8mb4_unicode_ci` collation already compares without case
     * (accented letters included). SQLite's LIKE is case-insensitive for ASCII
     * only by default, so there both sides are wrapped in LOWER().
     */
    private function applySearch(Builder $query, string $q): void
    {
        $e = self::LIKE_ESCAPE;
        $pattern = '%'.str_replace([$e, '%', '_'], [$e.$e, $e.'%', $e.'_'], $q).'%';
        $lower = $query->getConnection()->getDriverName() === 'sqlite';

        $condition = $lower
            ? "LOWER(%s) LIKE LOWER(?) ESCAPE '{$e}'"
            : "%s LIKE ? ESCAPE '{$e}'";

        $query->where(function (Builder $w) use ($condition, $pattern) {
            $w->whereRaw(sprintf($condition, 'name'), [$pattern])
                ->orWhereRaw(sprintf($condition, 'merchant_name'), [$pattern]);
        });
    }
}
