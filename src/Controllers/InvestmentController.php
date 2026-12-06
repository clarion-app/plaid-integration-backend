<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\Requests\InvestmentIndexRequest;
use ClarionApp\PlaidIntegration\Http\Requests\InvestmentTransactionsRequest;
use ClarionApp\PlaidIntegration\Http\Resources\InvestmentAccountResource;
use ClarionApp\PlaidIntegration\Http\Resources\InvestmentTransactionResource;
use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentReceipt;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidSecurity;
use ClarionApp\PlaidIntegration\Sync\InvestmentStatus;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * GET /investments and GET /investments/transactions (contracts/api.md).
 * They read only the local database, so they work offline and never cause a
 * Plaid call. Every query is scoped to the caller; another user's link or
 * account is a 404 with the body of an unknown id. Relations are loaded only
 * on instances that are never saved.
 */
class InvestmentController
{
    /** The relations a link's investments status reads, loaded once for the whole list. */
    private const LINK_RELATIONS = ['syncState', 'accounts', 'investmentCheck', 'investmentReceipts', 'actionMemos', 'consentSteps'];

    /**
     * List the owner's investment accounts with their current holdings and securities, grouped by link
     *
     * @operationId plaidIntegration.investments.list
     */
    public function index(InvestmentIndexRequest $request): JsonResponse
    {
        $userId = (string) $request->user()->id;
        $filters = $request->filters();

        // The holdings and receipt rows are read in one transaction so each
        // account's set is paired with its own time.
        $body = DB::transaction(fn () => $this->read($userId, $filters, $request));

        return $body === null ? $this->notFound() : response()->json($body);
    }

    /**
     * List an investment account's transactions, newest first
     *
     * @operationId plaidIntegration.investments.transactions
     */
    public function transactions(InvestmentTransactionsRequest $request): JsonResponse
    {
        $userId = (string) $request->user()->id;
        $accountId = $request->accountId();

        if (!$this->knowsAccount($userId, $accountId)) {
            return $this->notFound();
        }

        $page = $request->page();
        $perPage = $request->perPage();
        $from = $request->filled('from') ? (string) $request->query('from') : null;
        $to = $request->filled('to') ? (string) $request->query('to') : null;

        $query = PlaidInvestmentTransaction::where('user_id', $userId)
            ->where('plaid_account_id', $accountId)
            ->when($from !== null, fn ($q) => $q->where('date', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('date', '<=', $to));

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('date')->orderBy('id')->forPage($page, $perPage)->get();

        $securityIds = $rows->pluck('security_id')->filter()->unique()->values()->all();
        $securities = $securityIds === []
            ? collect()
            : PlaidSecurity::where('user_id', $userId)->whereIn('id', $securityIds)->get()->keyBy('id');

        return response()->json([
            'data' => $rows->map(fn (PlaidInvestmentTransaction $row) => (new InvestmentTransactionResource(['row' => $row, 'securities' => $securities]))->resolve($request))->all(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total],
        ]);
    }

    /**
     * @param array{item_id?: string, account_id?: string} $filters
     *
     * @return array{data: list<array>, links: list<array>}|null null when a filtered id is not the caller's
     */
    private function read(string $userId, array $filters, InvestmentIndexRequest $request): ?array
    {
        $accountFilter = $filters['account_id'] ?? null;
        $itemFilter = $filters['item_id'] ?? null;

        if ($itemFilter !== null && !PlaidItem::where('user_id', $userId)->where('id', $itemFilter)->exists()) {
            return null;
        }
        if ($accountFilter !== null && !$this->knowsAccount($userId, $accountFilter)) {
            return null;
        }

        $holdingRows = PlaidInvestmentAccount::where('user_id', $userId)
            ->when($itemFilter !== null, fn ($q) => $q->where('plaid_item_id', $itemFilter))
            ->when($accountFilter !== null, fn ($q) => $q->where('plaid_account_id', $accountFilter))
            ->get()
            ->keyBy('plaid_account_id');
        $receiptRows = PlaidInvestmentReceipt::where('user_id', $userId)
            ->when($itemFilter !== null, fn ($q) => $q->where('plaid_item_id', $itemFilter))
            ->when($accountFilter !== null, fn ($q) => $q->where('plaid_account_id', $accountFilter))
            ->get()
            ->keyBy('plaid_account_id');
        $withData = $holdingRows->keys()->merge($receiptRows->keys())->unique()->values()->all();

        // The investment accounts, plus any account that already has stored data.
        $accounts = PlaidAccount::where('user_id', $userId)
            ->where(fn ($q) => $q
                ->where(fn ($open) => $open->where('type', 'investment')->whereNull('closed_at'))
                ->orWhereIn('id', $withData))
            ->when($itemFilter !== null, fn ($q) => $q->where('plaid_item_id', $itemFilter))
            ->when($accountFilter !== null, fn ($q) => $q->where('id', $accountFilter))
            ->get()
            ->keyBy('id');
        // Stored data whose account row has not reached this node (a peer).
        $orphans = collect($withData)->reject(fn ($id) => $accounts->has($id))->values();

        $items = PlaidItem::where('user_id', $userId)
            ->with(self::LINK_RELATIONS)
            ->withExists('secret')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $this->shareFromOwner($items, $userId);
        $byId = $items->keyBy('id');

        $securityIds = [];
        foreach ($holdingRows as $row) {
            foreach ($row->holdingList() as $holding) {
                if ($holding['security_id'] !== null) {
                    $securityIds[$holding['security_id']] = true;
                }
            }
        }
        $securities = $securityIds === []
            ? collect()
            : PlaidSecurity::where('user_id', $userId)->whereIn('id', array_keys($securityIds))->get()->keyBy('id');

        $rank = $items->pluck('id')->flip();
        $views = [];
        foreach ($accounts as $id => $account) {
            $views[] = $this->view((string) $id, (string) $account->plaid_item_id, $account, $byId, $holdingRows, $receiptRows, $securities);
        }
        foreach ($orphans as $id) {
            $itemId = (string) ($holdingRows->get($id)?->plaid_item_id ?? $receiptRows->get($id)?->plaid_item_id);
            $views[] = $this->view((string) $id, $itemId, null, $byId, $holdingRows, $receiptRows, $securities);
        }
        usort($views, fn (array $a, array $b) => [$rank[$a['item_id']] ?? PHP_INT_MAX, (string) $a['account']?->name, $a['id']]
            <=> [$rank[$b['item_id']] ?? PHP_INT_MAX, (string) $b['account']?->name, $b['id']]);

        $listedItems = array_flip(array_column($views, 'item_id'));
        $now = Carbon::now();
        $links = [];
        foreach ($items as $item) {
            if ($itemFilter !== null && $item->id !== $itemFilter) {
                continue;
            }
            if ($accountFilter !== null && !isset($listedItems[$item->id])) {
                continue;
            }

            $block = ItemResource::investmentView($item, $item->accounts, $now);
            if (!isset($listedItems[$item->id]) && $block['state'] === InvestmentStatus::STATE_NOT_APPLICABLE) {
                continue;
            }
            $links[] = ['item_id' => (string) $item->id, 'institution_name' => $item->institution_name] + $block;
        }

        return [
            'data'  => array_map(fn (array $view) => (new InvestmentAccountResource($view))->resolve($request), $views),
            'links' => $links,
        ];
    }

    /** @return array<string, mixed> */
    private function view(string $id, string $itemId, ?PlaidAccount $account, $items, $holdingRows, $receiptRows, $securities): array
    {
        return [
            'id'         => $id,
            'item_id'    => $itemId === '' ? null : $itemId,
            'account'    => $account,
            'item'       => $items->get($itemId),
            'holdings'   => $holdingRows->get($id),
            'receipt'    => $receiptRows->get($id),
            'securities' => $securities,
        ];
    }

    /** The owner's institutions, key fingerprint and keys refusals, each read once and set on every link. */
    private function shareFromOwner($items, string $userId): void
    {
        $institutions = PlaidInstitution::where('user_id', $userId)->get()->keyBy('institution_id');
        $items->each(fn (PlaidItem $item) => $item->setRelation(
            'institution',
            $item->institution_id === null ? null : $institutions->get($item->institution_id),
        ));

        $fingerprint = LinkAvailability::fingerprintOf(PlaidCredential::where('user_id', $userId)->first());
        ItemResource::shareKeyFingerprint($items, $fingerprint);
        ItemResource::shareKeysRefusal($items, $userId, $fingerprint);
    }

    /** Whether the id is one of the caller's accounts, or an account the caller has investment data for. */
    private function knowsAccount(string $userId, string $accountId): bool
    {
        return PlaidAccount::where('user_id', $userId)->where('id', $accountId)->exists()
            || PlaidInvestmentAccount::where('user_id', $userId)->where('plaid_account_id', $accountId)->exists()
            || PlaidInvestmentReceipt::where('user_id', $userId)->where('plaid_account_id', $accountId)->exists();
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
