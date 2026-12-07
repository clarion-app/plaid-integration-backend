<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentCheck;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentReceipt;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brings stored investment data in line with Plaid's answers. The Plaid call
 * is already over when anything here runs; nothing makes an HTTP call.
 *
 * Every record transaction takes its locks in one order: the link's sync
 * state, the check row (both locking reads of rows that exist), then the
 * owner lock (one upsert), and only then plain reads. Securities, holdings
 * rows, receipts and memos are read plainly, never with a locking read, so a
 * row that does not exist yet takes no gap lock. Rows are saved only from
 * instances that never load a relation (the bridge publishes toArray()).
 *
 * A record transaction makes at most ROWS_PER_RECORD bridged saves.
 */
final class InvestmentWriter
{
    /** The most bridged saves one record transaction makes. */
    public const ROWS_PER_RECORD = 100;

    /** Incomplete reads in a row after which the next one is accepted. */
    public const ACCEPT_AFTER = 3;

    private bool $linkErrored = false;

    public function __construct(private readonly InvestmentOwnerLock $ownerLock, private readonly SecurityWrites $securities)
    {
    }

    /**
     * @param array<string, mixed>|null $answer Plaid's decoded body; null with no error counts as a malformed answer
     */
    public function recordHoldings(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): HoldingsResult
    {
        $now = $now->copy()->startOfSecond();
        $this->linkErrored = false;

        // The owner is needed to parse; the check row carries it. The fence is
        // checked again under the locks of every transaction below.
        $userId = PlaidInvestmentCheck::where('plaid_item_id', $itemId)->value('user_id');
        if (!is_string($userId)) {
            return new HoldingsResult(false);
        }

        $parsed = ($error === null && $answer !== null) ? InvestmentAnswer::holdings($answer, $userId) : null;

        // Securities first, in transactions of their own only when they would
        // push the final transaction past the bound.
        $covered = $parsed === null ? 0 : count($parsed['covered']);
        $work = $parsed === null ? [] : $this->securityWork($parsed);
        if (count($work) + 2 * $covered > self::ROWS_PER_RECORD) {
            // The final transaction still lists every security a holding refers
            // to, restore-only: one that a removal of another link of the owner
            // deleted between these transactions (nothing referred to it yet)
            // is brought back with the holdings that refer to it. It saves
            // only such a row, so only that race goes past the bound.
            $restore = [];
            foreach ($parsed['holdings'] as $list) {
                foreach ($list as $holding) {
                    $id = $holding['security_id'] ?? null;
                    if (is_string($id)) {
                        $restore[$id] = null;
                    }
                }
            }
            foreach (array_chunk($work, self::ROWS_PER_RECORD, true) as $chunk) {
                $fresh = DB::transaction(function () use ($itemId, $attemptId, $userId, $chunk, $now) {
                    $locked = $this->begin($itemId, $attemptId);
                    if ($locked === null) {
                        return false;
                    }
                    $this->ownerLock->acquire($userId, $now);
                    $this->securities->apply($userId, $chunk, $now);
                    $locked['check']->forceFill(['progress_at' => $now])->save();

                    return true;
                });
                if (!$fresh) {
                    return new HoldingsResult(false);
                }
            }
            $work = $restore;
        }

        $result = DB::transaction(fn () => $this->writeHoldings($itemId, $attemptId, $userId, $parsed, $work, $error, $now));
        if ($result === null) {
            return new HoldingsResult(false);
        }

        // After the commit; a stale record returned null and announces nothing.
        InvestmentBroadcast::send($userId, $itemId);
        if ($this->linkErrored) {
            $fresh = PlaidItem::find($itemId);
            if ($fresh !== null) {
                ItemStatusBroadcast::send($fresh);
            }
        }

        return new HoldingsResult($result);
    }

    /**
     * Records one page of investment transactions. The rows go in record
     * transactions of at most ROWS_PER_RECORD bridged saves, each fenced by
     * the attempt; only the last one applies the page rules and moves the
     * offset, so a run that dies in between re-reads the page and finds the
     * rows it already wrote unchanged.
     *
     * @param bool         $first  whether this is the first page this run asked for
     * @param list<string> $before Plaid ids the command already read in this window during this run
     */
    public function recordPage(string $itemId, string $attemptId, bool $first, array $before, ?array $answer, ?PlaidError $error, Carbon $now): PageResult
    {
        $now = $now->copy()->startOfSecond();
        $this->linkErrored = false;

        $userId = PlaidInvestmentCheck::where('plaid_item_id', $itemId)->value('user_id');
        if (!is_string($userId)) {
            return new PageResult(true);
        }

        $parsed = ($error === null && $answer !== null) ? InvestmentAnswer::transactions($answer, $userId) : null;
        if ($parsed === null) {
            return $this->recordPageFailure($itemId, $attemptId, $userId, $error, $now);
        }

        [$ids, $repeated] = $this->pageIds($answer, $parsed, $userId, $before);

        $chunks = $this->pageChunks($parsed);
        $last = count($chunks) - 1;
        $outcome = 'next';
        foreach ($chunks as $index => $chunk) {
            $rules = $index === $last ? ['parsed' => $parsed, 'first' => $first, 'repeated' => $repeated] : null;
            $outcome = DB::transaction(fn () => $this->writePageChunk($itemId, $attemptId, $userId, $chunk, $rules, $now));
            if ($outcome === 'stale') {
                return new PageResult(true);
            }
            if ($outcome === 'stopped') {
                InvestmentBroadcast::send($userId, $itemId);

                return new PageResult(true);
            }
        }

        return new PageResult(false, $outcome === 'next' ? null : $outcome, $ids);
    }

    /**
     * The page's record transactions: the securities the answer describes
     * first, then the rows, at most ROWS_PER_RECORD units each. Every row's
     * security is in the row's own chunk, described or, when it was
     * described in an earlier chunk or not at all, as a restore-only unit, so
     * a security a removal of another link of the owner deleted between two
     * record transactions (it was referred to by nothing yet) is restored by
     * the transaction that writes the row referring to it. A restore-only
     * unit counts towards the bound; it saves only a soft-deleted row.
     *
     * @return list<list<array{0: string, 1: string, 2: ?array<string, mixed>}>>
     */
    private function pageChunks(array $parsed): array
    {
        $chunks = [];
        $chunk = [];
        $inChunk = [];
        $room = function (int $units) use (&$chunks, &$chunk, &$inChunk): void {
            if (count($chunk) + $units > self::ROWS_PER_RECORD) {
                $chunks[] = $chunk;
                $chunk = [];
                $inChunk = [];
            }
        };

        foreach ($parsed['securities'] as $security) {
            $room(1);
            $chunk[] = ['security', $security['id'], $security];
            $inChunk[$security['id']] = true;
        }
        foreach ($parsed['rows'] as $row) {
            $securityId = $row['security_id'];
            $room(1);
            if ($securityId !== null && !isset($inChunk[$securityId])) {
                $room(2);
                $chunk[] = ['security', $securityId, null];
                $inChunk[$securityId] = true;
            }
            $chunk[] = ['row', $row['id'], $row];
        }
        $chunks[] = $chunk;

        return $chunks;
    }

    /**
     * The Plaid ids of the page's readable entries, and whether any of them
     * repeats inside the page or was read earlier in this window during this run.
     *
     * @param list<string> $before
     *
     * @return array{0: list<string>, 1: bool}
     */
    private function pageIds(array $answer, array $parsed, string $userId, array $before): array
    {
        $known = array_flip($before);
        $page = [];
        $repeated = false;
        foreach ((array) ($answer['investment_transactions'] ?? []) as $entry) {
            $id = is_array($entry) ? ($entry['investment_transaction_id'] ?? null) : null;
            if (!is_string($id) || !isset($parsed['rows'][DeterministicId::investmentTransaction($userId, $id)])) {
                continue;
            }
            if (isset($page[$id]) || isset($known[$id])) {
                $repeated = true;
            }
            $page[$id] = true;
        }

        return [array_map('strval', array_keys($page)), $repeated];
    }

    /**
     * One record transaction of a page: fenced, owner lock first, then plain
     * reads and the saves. $rules is given only for the page's last one.
     *
     * @param list<array{0: string, 1: string, 2: ?array<string, mixed>}> $chunk
     * @param array{parsed: array, first: bool, repeated: bool}|null $rules
     *
     * @return string `stale`, `stopped`, `next`, `complete`, `accepted` or `shifted`
     */
    private function writePageChunk(string $itemId, string $attemptId, string $userId, array $chunk, ?array $rules, Carbon $now): string
    {
        $locked = $this->begin($itemId, $attemptId);
        if ($locked === null) {
            return 'stale';
        }
        ['state' => $state, 'check' => $check] = $locked;

        $this->ownerLock->acquire($userId, $now);

        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return 'stopped';
        }

        $securities = [];
        $rows = [];
        foreach ($chunk as [$kind, $id, $data]) {
            if ($kind === 'security') {
                $securities[$id] = $data;
            } else {
                $rows[$id] = $data;
            }
        }
        $this->securities->apply($userId, $securities, $now);
        $this->applyTransactions($item, $userId, $rows);
        $check->progress_at = $now;

        $how = 'next';
        if ($rules !== null) {
            $how = $this->applyPageRules($check, $rules['parsed'], $rules['first'], $rules['repeated']);
        }
        $check->save();

        return $how;
    }

    /**
     * The page rules, on the locked check row. Plaid's raw entry count moves
     * the offset and the seen count, whatever was skipped.
     */
    private function applyPageRules(PlaidInvestmentCheck $check, array $parsed, bool $first, bool $repeated): string
    {
        $total = $parsed['total'];
        $n = $parsed['raw_count'];
        $shift = $repeated;

        if ($first) {
            if ($check->window_total !== null && $total < $check->window_total) {
                $shift = true;
            } else {
                $check->window_total = $total;
            }
        } elseif ($total !== $check->window_total) {
            $shift = true;
        }

        if (!$shift) {
            $check->seen_count = (int) $check->seen_count + $n;
            $check->next_offset = (int) $check->next_offset + $n;
            if ($check->next_offset < $check->window_total && $n > 0) {
                return 'next';
            }
            if ($check->seen_count === $check->window_total) {
                return 'complete';
            }
        }

        // A shift, or a read that ended short of its total.
        $check->transactions_outcome = 'shifted';
        $check->next_offset = 0;
        $check->seen_count = 0;
        $check->window_total = null;
        $check->incomplete_reads = min(255, (int) $check->incomplete_reads + 1);

        return $check->incomplete_reads >= self::ACCEPT_AFTER ? 'accepted' : 'shifted';
    }

    /**
     * Each readable transaction of an account Clarion holds, created, changed
     * or restored through the model and saved only when it differs.
     *
     * @param array<string, array<string, mixed>> $rows keyed by id
     */
    private function applyTransactions(PlaidItem $item, string $userId, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $accounts = PlaidAccount::where('plaid_item_id', (string) $item->id)->get()
            ->filter(fn (PlaidAccount $account) => InvestmentAccounts::isInvestmentAccount($account))
            ->keyBy('plaid_account_id');
        $existing = PlaidInvestmentTransaction::withTrashed()->where('user_id', $userId)->whereIn('id', array_keys($rows))->get()->keyBy('id');

        foreach ($rows as $id => $data) {
            $account = $accounts->get($data['account_id']);
            if ($account === null) {
                continue;
            }

            $model = $existing->get($id);
            if ($model === null) {
                $model = new PlaidInvestmentTransaction();
                $model->id = $id;
            }
            ChangeWriter::assign($model, [
                'user_id'                         => $userId,
                'plaid_item_id'                   => (string) $item->id,
                'plaid_account_id'                => (string) $account->id,
                'plaid_investment_transaction_id' => $data['plaid_investment_transaction_id'],
                'security_id'                     => $data['security_id'],
                'date'                            => $data['date'],
                'type'                            => $data['type'],
                'subtype'                         => $data['subtype'],
                'name'                            => $data['name'],
                'quantity'                        => $data['quantity'],
                'price'                           => $data['price'],
                'amount'                          => $data['amount'],
                'fees'                            => $data['fees'],
                'currency_code'                   => $data['currency_code'],
                'currency_is_official'            => $data['currency_is_official'],
            ], ['quantity' => 10, 'price' => 10, 'amount' => 6, 'fees' => 6]);
            if ($model->trashed()) {
                $model->deleted_at = null;
            }
            ChangeWriter::saveIfChanged($model);
        }
    }

    /** A page call failed or came back malformed: record it as the transactions part; the resume point stays. */
    private function recordPageFailure(string $itemId, string $attemptId, string $userId, ?PlaidError $error, Carbon $now): PageResult
    {
        $recorded = DB::transaction(function () use ($itemId, $attemptId, $userId, $error, $now) {
            $locked = $this->begin($itemId, $attemptId);
            if ($locked === null) {
                return false;
            }
            ['state' => $state, 'check' => $check] = $locked;

            $this->ownerLock->acquire($userId, $now);

            $item = PlaidItem::withTrashed()->find($itemId);
            if ($state === null || TransactionSyncer::isStopped($state) || $item === null
                || $item->trashed() || $item->disconnected_at !== null) {
                $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

                return true;
            }

            $memo = PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', OnDemandCatalog::ACTION_INVESTMENTS)->first();
            if ($error === null) {
                // A malformed answer is not Plaid's error: the plain sentence, as the holdings part gives.
                $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENT_TRANSACTIONS], PlaidError::CODE_SERVER, $now, false, 'transactions');
            } else {
                $this->failure($item, $state, $check, $memo, $error, $now, 'transactions');
            }

            return true;
        });
        if (!$recorded) {
            return new PageResult(true);
        }

        InvestmentBroadcast::send($userId, $itemId);
        if ($this->linkErrored) {
            $fresh = PlaidItem::find($itemId);
            if ($fresh !== null) {
                ItemStatusBroadcast::send($fresh);
            }
        }

        return new PageResult(true);
    }

    /**
     * Ends a read: `complete`, `accepted` (an incomplete read taken after
     * three in a row), `shifted` or `capped`. One fenced transaction; the
     * check is idle afterwards in every case.
     */
    public function finishRead(string $itemId, string $attemptId, string $how, Carbon $now): void
    {
        $now = $now->copy()->startOfSecond();

        $userId = PlaidInvestmentCheck::where('plaid_item_id', $itemId)->value('user_id');
        if (!is_string($userId)) {
            return;
        }

        $done = DB::transaction(function () use ($itemId, $attemptId, $userId, $how, $now) {
            $locked = $this->begin($itemId, $attemptId);
            if ($locked === null) {
                return false;
            }
            $check = $locked['check'];

            $this->ownerLock->acquire($userId, $now);

            if ($how === 'complete' || $how === 'accepted') {
                $this->completeRead($check, $itemId, $userId, $how === 'accepted', $now);
            } else {
                $check->forceFill([
                    'state'                => 'idle',
                    'transactions_outcome' => $how === 'capped' ? 'capped' : 'shifted',
                    'outcome'              => $check->holdings_outcome === 'not_ready' ? 'not_ready' : 'partial',
                    'progress_at'          => $now,
                ])->save();
            }

            return true;
        });

        if ($done) {
            InvestmentBroadcast::send($userId, $itemId);
        }
    }

    /** The window was read through its end: it counts as read up to there. */
    private function completeRead(PlaidInvestmentCheck $check, string $itemId, string $userId, bool $accepted, Carbon $now): void
    {
        $full = (bool) $check->window_full;
        $firstComplete = $check->first_complete_at ?? $now;
        $columns = [
            'complete_through'  => $check->window_end?->toDateString() ?? $now->copy()->setTimezone('UTC')->toDateString(),
            'window_start'      => null,
            'window_end'        => null,
            'window_full'       => false,
            'next_offset'       => 0,
            'window_total'      => null,
            'seen_count'        => 0,
            'first_complete_at' => $firstComplete,
        ];

        if ($accepted) {
            $columns['gap_noted_at'] = $now;
        } else {
            $columns['incomplete_reads'] = 0;
        }
        if ($full) {
            $columns['last_full_read_at'] = $now;
            if (!$accepted) {
                $columns['gap_noted_at'] = null;
                $settleAt = $firstComplete->getTimestamp() + (int) config('plaid-integration.investments_history_settle_days', 7) * 86400;
                if ($check->history_settled_at === null && $now->getTimestamp() >= $settleAt) {
                    $columns['history_settled_at'] = $now;
                }
            }
        }

        $this->stampTransactionReceipts($itemId, $userId, $now);

        $columns += ['state' => 'idle', 'transactions_outcome' => 'ok', 'progress_at' => $now];
        if ($check->holdings_outcome === 'ok') {
            $columns += ['outcome' => 'ok', 'failed_part' => null, 'completed_at' => $now];
        } elseif ($check->holdings_outcome === 'not_ready') {
            $columns += ['outcome' => 'not_ready'];
        } else {
            $columns += ['outcome' => 'partial', 'failed_part' => 'holdings'];
        }
        $check->forceFill($columns)->save();
    }

    /** Every covered investment account's receipt gets the time the transactions were read, created when missing. */
    private function stampTransactionReceipts(string $itemId, string $userId, Carbon $now): void
    {
        $accounts = PlaidAccount::where('plaid_item_id', $itemId)->get()
            ->filter(fn (PlaidAccount $account) => InvestmentAccounts::isInvestmentAccount($account));
        if ($accounts->isEmpty()) {
            return;
        }

        $ids = [];
        foreach ($accounts as $account) {
            $ids[(string) $account->id] = DeterministicId::investmentReceipt($userId, (string) $account->plaid_account_id);
        }
        $rows = PlaidInvestmentReceipt::withTrashed()->where('user_id', $userId)->whereIn('id', array_values($ids))->get()->keyBy('id');

        foreach ($accounts as $account) {
            $id = $ids[(string) $account->id];
            $receipt = $rows->get($id);
            if ($receipt === null) {
                $receipt = new PlaidInvestmentReceipt();
                $receipt->id = $id;
            }
            ChangeWriter::assign($receipt, [
                'user_id'                  => $userId,
                'plaid_item_id'            => $itemId,
                'plaid_account_id'         => (string) $account->id,
                'transactions_received_at' => $now,
            ]);
            if ($receipt->trashed()) {
                $receipt->deleted_at = null;
            }
            $receipt->save();
        }
    }

    /**
     * The sync state and the check row, locked in that order; null for a
     * stale attempt (another claim, or no check in progress).
     *
     * @return array{state: ?PlaidItemSyncState, check: PlaidInvestmentCheck}|null
     */
    private function begin(string $itemId, string $attemptId): ?array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $check = PlaidInvestmentCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        if ($check === null || $check->attempt_id !== $attemptId || $check->state !== 'requesting') {
            return null;
        }

        return ['state' => $state, 'check' => $check];
    }

    /**
     * The securities to write: every one the answer describes, and every one
     * a kept holding refers to that it does not describe (so a soft-deleted
     * one is restored).
     *
     * @return array<string, ?array<string, mixed>>
     */
    private function securityWork(array $parsed): array
    {
        $work = [];
        foreach ($parsed['securities'] as $security) {
            $work[$security['id']] = $security;
        }
        foreach ($parsed['holdings'] as $list) {
            foreach ($list as $holding) {
                $id = $holding['security_id'] ?? null;
                if (is_string($id) && !array_key_exists($id, $work)) {
                    $work[$id] = null;
                }
            }
        }

        return $work;
    }

    /**
     * @param array<string, ?array<string, mixed>> $work
     *
     * @return bool|null whether the check goes on to transactions; null for a stale record
     */
    private function writeHoldings(string $itemId, string $attemptId, string $userId, ?array $parsed, array $work, ?PlaidError $error, Carbon $now): ?bool
    {
        // 1. Sync state, then the check row; a stale attempt writes nothing.
        $locked = $this->begin($itemId, $attemptId);
        if ($locked === null) {
            return null;
        }
        ['state' => $state, 'check' => $check] = $locked;

        // 2. The owner lock, before the first plain read.
        $this->ownerLock->acquire($userId, $now);

        // 3. The link is going or gone: nothing else is written.
        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return false;
        }

        $memo = PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', OnDemandCatalog::ACTION_INVESTMENTS)->first();

        if ($error !== null) {
            return $this->failure($item, $state, $check, $memo, $error, $now);
        }
        if ($parsed === null) {
            $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS], PlaidError::CODE_SERVER, $now, true);

            return true;
        }

        // 4. Success.
        $this->securities->apply($userId, $work, $now);
        $this->applyHoldings($item, $parsed, $now);

        // The check goes on to the transactions: it stays `requesting` and
        // the finish of that read gives the outcome and the completion time.
        $check->forceFill([
            'holdings_outcome' => 'ok',
            'failed_part'      => null,
            'message'          => null,
            'last_error_code'  => null,
            'progress_at'      => $now,
        ])->save();
        $this->forgetMemo($memo);

        return true;
    }

    /**
     * A call failed: classify it for its part. Stored data is never touched;
     * the memo is written last. Returns whether the check goes on to read
     * transactions, which only a holdings answer that is not final says yes to.
     */
    private function failure(PlaidItem $item, PlaidItemSyncState $state, PlaidInvestmentCheck $check, ?PlaidActionMemo $memo, PlaidError $error, Carbon $now, string $part = 'holdings'): bool
    {
        $holdingsPart = $part === 'holdings';
        $class = OnDemandCatalog::classify($error, $holdingsPart ? OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS : OnDemandCatalog::ACTION_INVESTMENT_TRANSACTIONS);
        $code = $error->errorCode;

        switch ($class['kind']) {
            case OnDemandCatalog::KIND_NO_ACCOUNTS:
                // Nothing to report is an answer: as a success with no rows.
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'no_accounts',
                    'message'         => null,
                    'last_error_code' => null,
                    'completed_at'    => $now,
                    'progress_at'     => $now,
                    'window_start'    => null,
                    'window_end'      => null,
                    'window_total'    => null,
                    'next_offset'     => 0,
                    'seen_count'      => 0,
                    'window_full'     => false,
                ])->save();
                $this->forgetMemo($memo);

                return false;
            case OnDemandCatalog::KIND_UNAVAILABLE:
                $check->forceFill([
                    'state'           => 'idle',
                    'outcome'         => 'unavailable',
                    'message'         => $class['message'],
                    'last_error_code' => $code,
                    'progress_at'     => $now,
                ])->save();
                $claimedAt = $check->requested_at ?? $now;
                $hours = OnDemandCatalog::productMemoHours(OnDemandCatalog::ACTION_INVESTMENTS, (string) $class['reason']);
                ActionMemos::remember(
                    $item,
                    (string) $item->user_id,
                    OnDemandCatalog::ACTION_INVESTMENTS,
                    $class,
                    $code,
                    $now,
                    $claimedAt->copy()->startOfSecond()->addHours($hours)->addSecond(),
                );

                return false;
            case OnDemandCatalog::KIND_LINK:
                app(LinkErrorRecorder::class)->apply($state, $error, $class['outcome']);
                $state->save();
                $check->forceFill([
                    'state'                => 'idle',
                    'outcome'              => 'link_error',
                    'holdings_outcome'     => $holdingsPart ? 'failed' : $check->holdings_outcome,
                    'transactions_outcome' => $holdingsPart ? 'skipped' : 'failed',
                    'message'              => $class['message'],
                    'last_error_code'      => $code,
                    'progress_at'          => $now,
                ])->save();
                $this->linkErrored = true;

                return false;
            case OnDemandCatalog::KIND_NOT_READY:
                $check->forceFill([
                    'state'                => $holdingsPart ? 'requesting' : 'idle',
                    'outcome'              => 'not_ready',
                    'holdings_outcome'     => $holdingsPart ? 'not_ready' : $check->holdings_outcome,
                    'transactions_outcome' => $holdingsPart ? $check->transactions_outcome : 'not_ready',
                    'failed_part'          => null,
                    'message'              => $class['message'],
                    'last_error_code'      => $code,
                    'progress_at'          => $now,
                ])->save();

                return $holdingsPart;
            default: // keys, temporary
                $proceed = $holdingsPart && $class['kind'] === OnDemandCatalog::KIND_TEMPORARY;
                $this->fail($check, (string) $class['message'], $code, $now, $proceed, $part);

                return $proceed;
        }
    }

    /** A holdings failure that leaves stored data as it was. */
    private function fail(PlaidInvestmentCheck $check, string $message, string $code, Carbon $now, bool $proceed = false, string $part = 'holdings'): void
    {
        if ($part === 'holdings') {
            $columns = ['holdings_outcome' => 'failed', 'failed_part' => 'holdings'];
        } else {
            $holdingsDown = in_array($check->holdings_outcome, ['failed', 'not_ready'], true);
            $columns = ['transactions_outcome' => 'failed', 'failed_part' => $holdingsDown ? 'both' : 'transactions'];
        }

        $check->forceFill($columns + [
            'state'            => $proceed ? 'requesting' : 'idle',
            'outcome'          => 'failed',
            'message'          => $message,
            'last_error_code'  => $code,
            'progress_at'      => $now,
        ])->save();
    }

    /**
     * Every covered account's whole holdings set, saved only when it changed,
     * and its receipt, always. Uncovered accounts are untouched and nothing
     * is deleted.
     *
     * @param array{covered: list<string>, encoded: array<string, array{json: string, count: int, truncated: bool}>} $parsed
     */
    private function applyHoldings(PlaidItem $item, array $parsed, Carbon $now): void
    {
        $userId = (string) $item->user_id;

        $accounts = PlaidAccount::where('plaid_item_id', (string) $item->id)
            ->whereIn('plaid_account_id', $parsed['covered'])
            ->get()
            ->filter(fn (PlaidAccount $account) => InvestmentAccounts::isInvestmentAccount($account));
        if ($accounts->isEmpty()) {
            return;
        }

        $holdingIds = [];
        $receiptIds = [];
        foreach ($accounts as $account) {
            $holdingIds[(string) $account->id] = DeterministicId::investmentAccount($userId, (string) $account->plaid_account_id);
            $receiptIds[(string) $account->id] = DeterministicId::investmentReceipt($userId, (string) $account->plaid_account_id);
        }
        $holdingRows = PlaidInvestmentAccount::withTrashed()->where('user_id', $userId)->whereIn('id', array_values($holdingIds))->get()->keyBy('id');
        $receiptRows = PlaidInvestmentReceipt::withTrashed()->where('user_id', $userId)->whereIn('id', array_values($receiptIds))->get()->keyBy('id');

        foreach ($accounts as $account) {
            $encoded = $parsed['encoded'][(string) $account->plaid_account_id];

            $id = $holdingIds[(string) $account->id];
            $row = $holdingRows->get($id);
            if ($row === null) {
                $row = new PlaidInvestmentAccount();
                $row->id = $id;
            }
            ChangeWriter::assign($row, [
                'user_id'            => $userId,
                'plaid_item_id'      => (string) $item->id,
                'plaid_account_id'   => (string) $account->id,
                'holdings'           => $encoded['json'],
                'holdings_count'     => $encoded['count'],
                'holdings_truncated' => $encoded['truncated'],
            ]);
            if ($row->trashed()) {
                $row->deleted_at = null;
            }
            ChangeWriter::saveIfChanged($row);

            $receiptId = $receiptIds[(string) $account->id];
            $receipt = $receiptRows->get($receiptId);
            if ($receipt === null) {
                $receipt = new PlaidInvestmentReceipt();
                $receipt->id = $receiptId;
            }
            ChangeWriter::assign($receipt, [
                'user_id'              => $userId,
                'plaid_item_id'        => (string) $item->id,
                'plaid_account_id'     => (string) $account->id,
                'holdings_received_at' => $now,
            ]);
            if ($receipt->trashed()) {
                $receipt->deleted_at = null;
            }
            $receipt->save();
        }
    }

    /** A delete only when the plain read found a memo (no statement otherwise). */
    private function forgetMemo(?PlaidActionMemo $memo): void
    {
        if ($memo !== null) {
            ActionMemos::forget((string) $memo->plaid_item_id, OnDemandCatalog::ACTION_INVESTMENTS);
        }
    }
}
