<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\LogoIds;
use ClarionApp\PlaidIntegration\Http\Requests\RecurringIndexRequest;
use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Http\Resources\RecurringLinkResource;
use ClarionApp\PlaidIntegration\Http\Resources\RecurringStreamResource;
use ClarionApp\PlaidIntegration\Http\Resources\TransactionResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\RecurringStatus;
use ClarionApp\PlaidIntegration\Sync\StreamMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET /recurring and GET /recurring/{id} (spec 143 contracts/api.md). They
 * read only the local database, so they work offline and never cause a Plaid
 * call. Every query is scoped to the caller; another user's stream is a 404.
 * Relations are loaded only on instances that are never saved.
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
        $userId = (string) $request->user()->id;
        $filters = $request->filters();

        $streams = PlaidRecurringStream::where('user_id', $userId);
        if (isset($filters['item_id'])) {
            $streams->where('plaid_item_id', $filters['item_id']);
        }
        if (isset($filters['account_id'])) {
            $streams->where('plaid_account_id', $filters['account_id']);
        }
        if (!$request->includeEnded()) {
            $streams->whereNull('ended_at');
        }
        $streams = $streams
            ->orderBy('direction') // "inflow" sorts before "outflow"
            ->orderByRaw('CASE WHEN ended_at IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN last_date IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('last_date')
            ->orderBy('description')
            ->orderBy('id')
            ->get();

        $links = $this->links($userId, $filters);

        // The streams' links: the listed ones, and a soft-deleted one if a stream outlived it.
        $items = $links->keyBy('id');
        $missing = $streams->pluck('plaid_item_id')->unique()->reject(fn ($id) => $items->has($id))->values()->all();
        if ($missing !== []) {
            foreach (PlaidItem::withTrashed()->where('user_id', $userId)->whereIn('id', $missing)->get() as $item) {
                $items->put($item->id, $item);
            }
        }
        $accounts = PlaidAccount::withTrashed()
            ->where('user_id', $userId)
            ->whereIn('id', $streams->pluck('plaid_account_id')->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $newest = (new StreamMembers())->newestFor($streams);
        $logoIds = (new LogoIds())->forTransactions(array_values($newest));
        foreach ($streams as $stream) {
            $stream->setRelation('item', $items->get($stream->plaid_item_id));
            $stream->setRelation('account', $accounts->get($stream->plaid_account_id));
            $member = $newest[$stream->id] ?? null;
            $stream->setAttribute('served_logo_id', $member === null ? null : ($logoIds[(string) $member->id] ?? null));
        }

        return response()->json([
            'data'  => RecurringStreamResource::collection($streams)->resolve($request),
            'links' => $this->linkViews($links, $userId, $request),
        ]);
    }

    /**
     * Show one of the owner's recurring payments with the transactions it groups, newest first
     *
     * @operationId plaidIntegration.recurring.show
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $userId = (string) $request->user()->id;

        $stream = PlaidRecurringStream::where('user_id', $userId)->where('id', $id)->first();
        if ($stream === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $item = PlaidItem::withTrashed()
            ->where('user_id', $userId)
            ->whereKey($stream->plaid_item_id)
            ->with($this->linkRelations())
            ->withExists('secret')
            ->first();
        $account = PlaidAccount::withTrashed()->where('user_id', $userId)->whereKey($stream->plaid_account_id)->first();

        $members = (new StreamMembers())->resolve($stream);
        $members->load(['account' => fn ($q) => $q->withTrashed()->with(['item' => fn ($i) => $i->withTrashed()->with('syncState')])]);
        $logoIds = (new LogoIds())->forTransactions($members);
        foreach ($members as $member) {
            $member->setAttribute('served_logo_id', $logoIds[(string) $member->id] ?? null);
        }

        // The stream's logo: the list's rule (its newest held member among its
        // last five ids, a pending id followed to its posted replacement), so
        // the detail and the list cannot disagree.
        $newest = (new StreamMembers())->newestAmong($stream, $members);
        $stream->setAttribute('served_logo_id', $newest === null ? null : ($logoIds[(string) $newest->id] ?? null));
        $stream->setRelation('item', $item);
        $stream->setRelation('account', $account);

        $data = (new RecurringStreamResource($stream))->resolve($request);
        $data['transactions'] = TransactionResource::collection($members)->resolve($request);
        $data['link'] = $item === null ? null : $this->linkViews(collect([$item]), $userId, $request)[0];

        return response()->json(['data' => $data]);
    }

    /** The relations a link's status reads, loaded once for the whole list. */
    private function linkRelations(): array
    {
        return [
            'syncState',
            'recurringCheck',
            'actionMemos' => fn ($q) => $q->where('action', OnDemandCatalog::ACTION_RECURRING_STREAMS),
        ];
    }

    /**
     * The caller's non-trashed links, eager-loaded, in creation order,
     * narrowed by item_id or by the link of account_id.
     *
     * @param array{item_id?: string, account_id?: string} $filters
     */
    private function links(string $userId, array $filters)
    {
        $query = PlaidItem::where('user_id', $userId)
            ->with($this->linkRelations())
            ->withExists('secret')
            ->orderBy('created_at')
            ->orderBy('id');

        if (isset($filters['item_id'])) {
            $query->where('id', $filters['item_id']);
        }
        if (isset($filters['account_id'])) {
            $accountId = $filters['account_id'];
            $itemIds = PlaidAccount::withTrashed()->where('user_id', $userId)->where('id', $accountId)->pluck('plaid_item_id')
                ->merge(PlaidRecurringStream::where('user_id', $userId)->where('plaid_account_id', $accountId)->pluck('plaid_item_id'))
                ->unique()
                ->values()
                ->all();
            $query->whereIn('id', $itemIds);
        }

        return $query->get();
    }

    /**
     * One RecurringLink per link; the owner's key fingerprint is read once.
     *
     * @return list<array>
     */
    private function linkViews($links, string $userId, Request $request): array
    {
        $fingerprint = LinkAvailability::fingerprintOf(PlaidCredential::where('user_id', $userId)->first());
        $now = Carbon::now();

        $out = [];
        foreach ($links as $item) {
            $view = RecurringStatus::view(
                $item,
                $item->syncState,
                $item->recurringCheck,
                $item->actionMemos->firstWhere('action', OnDemandCatalog::ACTION_RECURRING_STREAMS),
                ItemResource::hasSecret($item),
                LinkAvailability::keysChangedAgainst($item, $fingerprint),
                $now,
            );
            $out[] = (new RecurringLinkResource($view))->resolve($request);
        }

        return $out;
    }
}
