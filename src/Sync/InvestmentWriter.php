<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentCheck;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentReceipt;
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
            $work = [];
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
            $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS], PlaidError::CODE_SERVER, $now);

            return true;
        }

        // 4. Success.
        $this->securities->apply($userId, $work, $now);
        $this->applyHoldings($item, $parsed, $now);

        $check->forceFill([
            'state'            => 'idle',
            'outcome'          => 'ok',
            'holdings_outcome' => 'ok',
            'failed_part'      => null,
            'message'          => null,
            'last_error_code'  => null,
            'completed_at'     => $now,
            'progress_at'      => $now,
        ])->save();
        $this->forgetMemo($memo);

        return true;
    }

    /** The holdings call failed: classify it for the holdings part. Stored holdings are never touched; the memo is written last. */
    private function failure(PlaidItem $item, PlaidItemSyncState $state, PlaidInvestmentCheck $check, ?PlaidActionMemo $memo, PlaidError $error, Carbon $now): bool
    {
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS);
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
                    'holdings_outcome'     => 'failed',
                    'transactions_outcome' => 'skipped',
                    'message'              => $class['message'],
                    'last_error_code'      => $code,
                    'progress_at'          => $now,
                ])->save();
                $this->linkErrored = true;

                return false;
            case OnDemandCatalog::KIND_NOT_READY:
                $check->forceFill([
                    'state'            => 'idle',
                    'outcome'          => 'not_ready',
                    'holdings_outcome' => 'not_ready',
                    'failed_part'      => null,
                    'message'          => $class['message'],
                    'last_error_code'  => $code,
                    'progress_at'      => $now,
                ])->save();

                return true;
            default: // keys, temporary
                $proceed = $class['kind'] === OnDemandCatalog::KIND_TEMPORARY;
                $this->fail($check, (string) $class['message'], $code, $now);

                return $proceed;
        }
    }

    /** A holdings failure that leaves stored data as it was. */
    private function fail(PlaidInvestmentCheck $check, string $message, string $code, Carbon $now): void
    {
        $check->forceFill([
            'state'            => 'idle',
            'outcome'          => 'failed',
            'holdings_outcome' => 'failed',
            'failed_part'      => 'holdings',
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
