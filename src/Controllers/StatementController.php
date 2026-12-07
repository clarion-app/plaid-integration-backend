<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\Requests\StatementIndexRequest;
use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Http\Resources\StatementAccountResource;
use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Models\PlaidStatementDownload;
use ClarionApp\PlaidIntegration\Statements\StatementFileName;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\StatementAccounts;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * GET /statements and the document route. They read only the local
 * database, so they work offline and never cause a Plaid call. Every query is
 * scoped to the caller; another user's link or account is a 404 with the body
 * of an unknown id. Relations are loaded only on instances that are never
 * saved.
 */
class StatementController
{
    /** The relations a link's statements status reads, loaded once for the whole list. */
    private const LINK_RELATIONS = ['syncState', 'accounts', 'statementCheck', 'actionMemos', 'consentSteps'];

    /**
     * List the owner's bank statements per link and account, newest first, with the state of each document and a status for each link
     *
     * @operationId plaidIntegration.statements.list
     */
    public function index(StatementIndexRequest $request): JsonResponse
    {
        $userId = (string) $request->user()->id;
        $filters = $request->filters();
        $itemFilter = $filters['item_id'] ?? null;
        $accountFilter = $filters['account_id'] ?? null;

        if ($itemFilter !== null && !PlaidItem::where('user_id', $userId)->where('id', $itemFilter)->exists()) {
            return $this->notFound();
        }
        if ($accountFilter !== null && !$this->knowsAccount($userId, $accountFilter)) {
            return $this->notFound();
        }

        $statements = PlaidStatement::where('user_id', $userId)
            ->when($itemFilter !== null, fn ($q) => $q->where('plaid_item_id', $itemFilter))
            ->when($accountFilter !== null, fn ($q) => $q->where('plaid_account_id', $accountFilter))
            ->get();
        $downloads = $statements->isEmpty()
            ? collect()
            : PlaidStatementDownload::whereIn('plaid_item_id', $statements->pluck('plaid_item_id')->unique()->values()->all())
                ->whereIn('outcome', ['stored', 'retrying'])
                ->get()
                ->keyBy('statement_id');
        $byAccount = $statements->groupBy('plaid_account_id');

        $items = PlaidItem::where('user_id', $userId)
            ->with(self::LINK_RELATIONS)
            ->withExists('secret')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $this->shareFromOwner($items, $userId);
        $byId = $items->keyBy('id');
        $rank = $items->pluck('id')->flip();

        // The statement accounts of the caller's links, plus any account that has a statement.
        $accounts = PlaidAccount::where('user_id', $userId)
            ->where(fn ($q) => $q
                ->where('type', StatementAccounts::TYPE)
                ->orWhereIn('id', $byAccount->keys()->all()))
            ->when($itemFilter !== null, fn ($q) => $q->where('plaid_item_id', $itemFilter))
            ->when($accountFilter !== null, fn ($q) => $q->where('id', $accountFilter))
            ->get()
            ->filter(fn (PlaidAccount $account) => $byId->has((string) $account->plaid_item_id) || $byAccount->has((string) $account->id))
            ->keyBy('id');
        // Statements whose account row has not reached this node (a peer).
        $orphans = $byAccount->keys()->reject(fn ($id) => $accounts->has($id))->values();

        $views = [];
        foreach ($accounts as $id => $account) {
            $views[] = $this->view((string) $id, (string) $account->plaid_item_id, $account, $byAccount->get($id, collect()), $byId, $downloads, $request);
        }
        foreach ($orphans as $id) {
            $rows = $byAccount->get($id);
            $views[] = $this->view((string) $id, (string) $rows->first()->plaid_item_id, null, $rows, $byId, $downloads, $request);
        }
        usort($views, fn (array $a, array $b) => [$rank[$a['item_id']] ?? PHP_INT_MAX, (string) $a['name'], $a['id']]
            <=> [$rank[$b['item_id']] ?? PHP_INT_MAX, (string) $b['name'], $b['id']]);

        $listedItems = array_flip(array_filter(array_column($views, 'item_id')));
        $now = Carbon::now();
        $links = [];
        foreach ($items as $item) {
            if ($itemFilter !== null && $item->id !== $itemFilter) {
                continue;
            }
            if ($accountFilter !== null && !isset($listedItems[$item->id])) {
                continue;
            }

            $block = ItemResource::statementView($item, $item->accounts, $now);
            if (!isset($listedItems[$item->id]) && $block['state'] === StatementStatus::STATE_NOT_APPLICABLE) {
                continue;
            }
            $links[] = [
                'item_id'          => (string) $item->id,
                'institution_name' => $item->institution_name,
                'status'           => $block,
            ];
        }

        return response()->json([
            'links'    => $links,
            'accounts' => array_map(
                fn (array $view) => (new StatementAccountResource([
                    'id'         => $view['id'],
                    'item_id'    => $view['item_id'],
                    'account'    => $view['account'],
                    'statements' => $view['statements'],
                ]))->resolve($request),
                $views
            ),
        ]);
    }

    /**
     * Open or download one statement's document
     *
     * @operationId plaidIntegration.statements.document
     */
    public function document(Request $request, StatementStore $store, string $statement): JsonResponse|StreamedResponse
    {
        // The owner's own, not trashed: asked first, before the store is touched.
        $row = PlaidStatement::where('id', $statement)
            ->where('user_id', (string) $request->user()->id)
            ->whereNull('deleted_at')
            ->first();
        if ($row === null) {
            return $this->notFound();
        }

        $download = PlaidStatementDownload::where('statement_id', $row->id)->where('outcome', 'stored')->first();
        $fileName = $download?->file_name;
        if ($download === null || !is_string($fileName) || $fileName === '') {
            return response()->json(['error' => $row->document_state === 'stored' ? 'not_on_this_node' : 'not_stored'], 404);
        }

        // Decrypted once to check every chunk, before a byte is sent.
        if (!$store->verify($fileName, (string) $row->id)) {
            Log::warning('plaid-integration: statement document cannot be read', ['statement_id' => $row->id]);

            return response()->json(['error' => 'document_unreadable'], 500);
        }

        // The institution row when the health check has made one, else the name the link was made with.
        $item = PlaidItem::withTrashed()->find($row->plaid_item_id);
        $institution = $item?->institutionRecord();
        if ($institution === null && is_string($item?->institution_name) && $item->institution_name !== '') {
            $institution = (new PlaidInstitution())->forceFill(['name' => $item->institution_name]);
        }
        $name = StatementFileName::for($row, PlaidAccount::find($row->plaid_account_id), $institution);
        $attachment = $request->query('download') === '1';
        $id = (string) $row->id;

        return new StreamedResponse(function () use ($store, $fileName, $id): void {
            try {
                foreach ($store->stream($fileName, $id, true) as $piece) {
                    echo $piece;
                }
            } catch (Throwable) {
                Log::warning('plaid-integration: statement document stream failed', ['statement_id' => $id]);
            }
        }, 200, [
            'Content-Type'                 => 'application/pdf',
            'Content-Length'               => (string) (int) $row->document_bytes,
            'Content-Disposition'          => StatementFileName::contentDisposition($name, $attachment),
            'Accept-Ranges'                => 'none',
            'X-Content-Type-Options'       => 'nosniff',
            'Cache-Control'                => 'private, no-store',
            'Pragma'                       => 'no-cache',
            'Referrer-Policy'              => 'no-referrer',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy'      => "default-src 'none'; frame-ancestors 'none'",
        ]);
    }

    /**
     * @param \Illuminate\Support\Collection<int, PlaidStatement> $rows
     *
     * @return array{id: string, item_id: ?string, name: ?string, account: ?PlaidAccount, statements: list<array>}
     */
    private function view(string $id, string $itemId, ?PlaidAccount $account, $rows, $items, $downloads, StatementIndexRequest $request): array
    {
        $sorted = $rows->all();
        usort($sorted, function (PlaidStatement $a, PlaidStatement $b) {
            // Newest period first, an unknown one last; then the later posted date, an unknown one last.
            return [-($a->period_year ?? -1), -($a->period_month ?? -1), $a->posted_on === null ? 1 : 0, $this->negated($a->posted_on), (string) $a->plaid_statement_id]
                <=> [-($b->period_year ?? -1), -($b->period_month ?? -1), $b->posted_on === null ? 1 : 0, $this->negated($b->posted_on), (string) $b->plaid_statement_id];
        });

        return [
            'id'         => $id,
            'item_id'    => $itemId === '' ? null : $itemId,
            'name'       => $account?->name,
            'account'    => $account,
            'statements' => array_map(
                fn (PlaidStatement $row) => (new StatementResource([
                    'row'      => $row,
                    'download' => $downloads->get($row->id),
                    'item'     => $items->get((string) $row->plaid_item_id),
                ]))->resolve($request),
                $sorted
            ),
        ];
    }

    /** A sort key that puts the later date first under an ascending comparison. */
    private function negated(mixed $date): int
    {
        return $date === null ? 0 : -((int) str_replace('-', '', substr((string) $date, 0, 10)));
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
        ItemResource::shareStatementsStored($items, $userId);
    }

    /** Whether the id is one of the caller's accounts, or an account the caller has a statement for. */
    private function knowsAccount(string $userId, string $accountId): bool
    {
        return PlaidAccount::where('user_id', $userId)->where('id', $accountId)->exists()
            || PlaidStatement::where('user_id', $userId)->where('plaid_account_id', $accountId)->exists();
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found'], 404);
    }
}
