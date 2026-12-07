<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Statements\StatementAnswer;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brings stored statements in line with Plaid's list. The Plaid call is
 * already over when anything here runs; nothing makes an HTTP call and nothing
 * queues a job.
 *
 * Every record transaction takes its locks in one order: the link's sync
 * state, then the check row (both locking reads of rows that exist), and only
 * then plain reads. Statements and memos are read plainly, never with a
 * locking read, so a row that does not exist yet takes no gap lock. Rows are
 * saved only from instances that never load a relation (the bridge publishes
 * toArray()). Nothing is ever deleted.
 *
 * A record transaction makes at most ROWS_PER_RECORD bridged saves, and only
 * the last transaction of a list writes the check row's outcome, so a run
 * that dies between transactions leaves a check that is still owed and finds
 * the rows it already wrote unchanged.
 */
final class StatementCheckWriter
{
    /** The most bridged saves one record transaction makes. */
    public const ROWS_PER_RECORD = 100;

    private bool $linkErrored = false;

    /**
     * Records a list answer, or the failure of the call that should have
     * brought it.
     *
     * @param array<string, mixed>|null $answer Plaid's decoded body; null with no error counts as a malformed answer
     *
     * @return bool whether this record created or restored a statement that waits for its document; false for a stale attempt
     */
    public function recordList(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): bool
    {
        $now = $now->copy()->startOfSecond();
        $this->linkErrored = false;

        $userId = PlaidItem::withTrashed()->where('id', $itemId)->value('user_id');
        if (!is_string($userId)) {
            return false;
        }

        $parsed = ($error === null && $answer !== null) ? StatementAnswer::parse($answer) : null;

        if ($parsed === null) {
            $changed = DB::transaction(fn () => $this->writeFailure($itemId, $attemptId, $error, $now));
            if ($changed === null) {
                return false;
            }
            if ($changed) {
                StatementBroadcast::send($userId, $itemId);
            }
            if ($this->linkErrored) {
                $fresh = PlaidItem::find($itemId);
                if ($fresh !== null) {
                    ItemStatusBroadcast::send($fresh);
                }
            }

            return false;
        }

        // The entries in Plaid's order, once each by statement id.
        $entries = [];
        foreach ($parsed as $plaidAccountId => $statements) {
            foreach ($statements as $statement) {
                $entries[$statement['plaid_statement_id']] ??= [$plaidAccountId, $statement];
            }
        }
        $chunks = $entries === [] ? [[]] : array_chunk(array_values($entries), self::ROWS_PER_RECORD);

        $changed = false;
        $created = false;
        $last = count($chunks) - 1;
        foreach ($chunks as $index => $chunk) {
            $result = DB::transaction(fn () => $this->writeChunk($itemId, $attemptId, $userId, $chunk, $index === $last, $now));
            if ($result === null) {
                // A stale attempt writes nothing more; what it already wrote stays.
                if ($changed) {
                    StatementBroadcast::send($userId, $itemId);
                }

                return $created;
            }
            $changed = $changed || $result['changed'];
            $created = $created || $result['created'];
        }

        // After the last commit.
        if ($changed) {
            StatementBroadcast::send($userId, $itemId);
        }

        return $created;
    }

    /**
     * The run's budget ended between the claim and the call: the claim is
     * released, its request time kept so the window still counts it.
     */
    public function stop(string $itemId, string $attemptId, Carbon $now): void
    {
        $now = $now->copy()->startOfSecond();
        $userId = PlaidItem::withTrashed()->where('id', $itemId)->value('user_id');

        $changed = DB::transaction(function () use ($itemId, $attemptId, $now) {
            $locked = $this->begin($itemId, $attemptId);
            if ($locked === null) {
                return null;
            }
            $check = $locked['check'];
            // Only what the screen shows counts as a change: the check's outcome and the refresh sentence.
            $before = [$check->outcome, $check->message];
            $check->forceFill([
                'state'       => 'idle',
                'outcome'     => 'stopped',
                'progress_at' => $now,
            ])->save();

            return $before !== ['stopped', $check->message];
        });

        if ($changed === true && is_string($userId)) {
            StatementBroadcast::send($userId, $itemId);
        }
    }

    /**
     * Records the result of a refresh call, fenced by the attempt of the claim
     * that made it. The time of the call is kept whatever the answer, so a
     * failed refresh is not asked again before 24 hours are over. A refusal of
     * the plan or the institution holds only the refresh off; the memo is
     * never touched. A link error pauses the link and ends the check as one.
     *
     * @param array<string, mixed>|null $answer
     */
    public function recordRefresh(string $itemId, string $attemptId, ?array $answer, ?PlaidError $error, Carbon $now): void
    {
        $now = $now->copy()->startOfSecond();
        $this->linkErrored = false;
        $userId = PlaidItem::withTrashed()->where('id', $itemId)->value('user_id');
        if (!is_string($userId)) {
            return;
        }

        $changed = DB::transaction(function () use ($itemId, $attemptId, $error, $answer, $now) {
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($check === null || $check->attempt_id !== $attemptId) {
                return null;
            }
            $item = PlaidItem::withTrashed()->find($itemId);
            if ($state === null || TransactionSyncer::isStopped($state) || $item === null
                || $item->trashed() || $item->disconnected_at !== null) {
                return false;
            }

            // Only what the screen shows counts as a change: the check's outcome and the refresh sentence.
            $before = [$check->outcome, $check->message, $check->refresh_unavailable_until?->getTimestamp()];
            $outcome = 'ok';
            $until = null;
            if ($error !== null) {
                $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_STATEMENTS_REFRESH);
                if ($class['kind'] === OnDemandCatalog::KIND_UNAVAILABLE) {
                    $outcome = 'unavailable';
                    $until = $now->copy()->addDays(max(1, (int) config('plaid-integration.statements_refresh_unavailable_days', 7)));
                } elseif ($class['kind'] === OnDemandCatalog::KIND_LINK) {
                    $outcome = 'link_error';
                    app(LinkErrorRecorder::class)->apply($state, $error, $class['outcome']);
                    $state->save();
                    $this->linkErrored = true;
                } else {
                    $outcome = 'failed';
                }
            } elseif ($answer === null) {
                $outcome = 'failed';
            }

            $fill = [
                'refreshed_at'              => $now,
                'refresh_outcome'           => $outcome,
                'refresh_unavailable_until' => $until,
            ];
            if ($outcome === 'link_error') {
                $fill['outcome'] = 'link_error';
                $fill['message'] = $class['message'];
            }
            $check->forceFill($fill)->save();

            return $before !== [$check->outcome, $check->message, $check->refresh_unavailable_until?->getTimestamp()];
        });

        if ($changed === true) {
            StatementBroadcast::send($userId, $itemId);
        }
        if ($this->linkErrored) {
            $fresh = PlaidItem::find($itemId);
            if ($fresh !== null) {
                ItemStatusBroadcast::send($fresh);
            }
        }
    }

    /**
     * One record transaction: the sync state and the check row locked in
     * that order, then the statements of this chunk. Returns null for a stale
     * attempt.
     *
     * @param list<array{0: string, 1: array{plaid_statement_id: string, period_year: ?int, period_month: ?int, posted_on: ?string}}> $chunk
     *
     * @return array{changed: bool, created: bool}|null
     */
    private function writeChunk(string $itemId, string $attemptId, string $userId, array $chunk, bool $final, Carbon $now): ?array
    {
        $locked = $this->begin($itemId, $attemptId);
        if ($locked === null) {
            return null;
        }
        ['state' => $state, 'check' => $check] = $locked;

        // The link is going or gone: nothing else is written.
        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return null;
        }

        $held = [];
        foreach (PlaidAccount::where('plaid_item_id', $itemId)->get() as $account) {
            if (StatementAccounts::isHeldAccount($account)) {
                $held[(string) $account->plaid_account_id] = (string) $account->id;
            }
        }

        $ids = array_map(fn (array $entry) => $entry[1]['plaid_statement_id'], $chunk);
        // No locking read: the sync-state lock held here already serialises
        // every writer of this link's statements.
        $existing = $ids === [] ? collect() : PlaidStatement::withTrashed()
            ->where('user_id', $userId)
            ->whereIn('plaid_statement_id', $ids)
            ->get()
            ->keyBy('plaid_statement_id');

        $changed = false;
        $created = false;
        foreach ($chunk as [$plaidAccountId, $entry]) {
            $accountId = $held[$plaidAccountId] ?? null;
            if ($accountId === null) {
                continue;
            }

            $row = $existing->get($entry['plaid_statement_id']);
            $period = [
                'period_year'  => $entry['period_year'],
                'period_month' => $entry['period_month'],
                'posted_on'    => $entry['posted_on'],
            ];

            if ($row === null) {
                $row = new PlaidStatement();
                $row->id = DeterministicId::statement($userId, $entry['plaid_statement_id']);
                ChangeWriter::assign($row, $period + [
                    'user_id'            => $userId,
                    'plaid_item_id'      => $itemId,
                    'plaid_account_id'   => $accountId,
                    'plaid_statement_id' => $entry['plaid_statement_id'],
                    'document_state'     => 'waiting',
                ]);
                $row->save();
                $changed = $created = true;
            } elseif ($row->trashed()) {
                // Brought back by this link: one save reassigns it and returns it to waiting.
                ChangeWriter::assign($row, $period + [
                    'plaid_item_id'    => $itemId,
                    'plaid_account_id' => $accountId,
                    'document_state'   => 'waiting',
                    'document_bytes'   => null,
                    'stored_at'        => null,
                ]);
                $row->deleted_at = null;
                $row->save();
                $changed = $created = true;
            } elseif ((string) $row->plaid_item_id !== $itemId) {
                // Another link of the owner already holds this statement: skipped, the rest is recorded.
                continue;
            } else {
                ChangeWriter::assign($row, $period);
                $changed = ChangeWriter::saveIfChanged($row) || $changed;
            }
        }

        if (!$final) {
            $check->forceFill(['progress_at' => $now])->save();

            return ['changed' => $changed, 'created' => $created];
        }

        $memo = PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', OnDemandCatalog::ACTION_STATEMENTS)->first();
        $outcomeChanged = $check->outcome !== 'ok' || $check->message !== null;

        $check->forceFill([
            'state'           => 'idle',
            'outcome'         => 'ok',
            'message'         => null,
            'completed_at'    => $now,
            'first_listed_at' => $check->first_listed_at ?? $now,
            'progress_at'     => $now,
        ])->save();

        if ($memo !== null) {
            ActionMemos::forget($itemId, OnDemandCatalog::ACTION_STATEMENTS);
        }

        return [
            'changed' => $changed || $memo !== null || $outcomeChanged,
            'created' => $created,
        ];
    }

    /**
     * A failed call, or an answer that is not a list: classified, the stored
     * statements untouched, the memo written last. Returns whether the link's
     * status changed, or null for a stale attempt.
     */
    private function writeFailure(string $itemId, string $attemptId, ?PlaidError $error, Carbon $now): ?bool
    {
        $locked = $this->begin($itemId, $attemptId);
        if ($locked === null) {
            return null;
        }
        ['state' => $state, 'check' => $check] = $locked;

        $item = PlaidItem::withTrashed()->find($itemId);
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null) {
            $check->forceFill(['state' => 'idle', 'outcome' => 'stopped'])->save();

            return false;
        }

        $before = [$check->outcome, $check->message];

        if ($error === null) {
            $this->fail($check, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS_LIST], $now);

            return $before !== [$check->outcome, $check->message];
        }

        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_STATEMENTS_LIST);
        $code = $error->errorCode;
        $memoWritten = false;

        switch ($class['kind']) {
            case OnDemandCatalog::KIND_UNAVAILABLE:
                $check->forceFill([
                    'state'       => 'idle',
                    'outcome'     => 'unavailable',
                    'message'     => $class['message'],
                    'progress_at' => $now,
                ])->save();
                $claimedAt = $check->requested_at ?? $now;
                $hours = OnDemandCatalog::productMemoHours(OnDemandCatalog::ACTION_STATEMENTS, (string) $class['reason']);
                // Last in the record step.
                ActionMemos::remember(
                    $item,
                    (string) $item->user_id,
                    OnDemandCatalog::ACTION_STATEMENTS,
                    $class,
                    $code,
                    $now,
                    $claimedAt->copy()->startOfSecond()->addHours($hours)->addSecond(),
                );
                $memoWritten = true;
                break;
            case OnDemandCatalog::KIND_LINK:
                app(LinkErrorRecorder::class)->apply($state, $error, $class['outcome']);
                $state->save();
                $check->forceFill([
                    'state'       => 'idle',
                    'outcome'     => 'link_error',
                    'message'     => $class['message'],
                    'progress_at' => $now,
                ])->save();
                $this->linkErrored = true;
                break;
            case OnDemandCatalog::KIND_NOT_READY:
                $check->forceFill([
                    'state'       => 'idle',
                    'outcome'     => 'not_ready',
                    'message'     => $class['message'],
                    'progress_at' => $now,
                ])->save();
                break;
            default: // keys, temporary
                $this->fail($check, (string) $class['message'], $now);
        }

        return $memoWritten || $before !== [$check->outcome, $check->message];
    }

    /** A failure that leaves stored data as it was: retried at the next allowed claim. */
    private function fail(PlaidStatementCheck $check, string $message, Carbon $now): void
    {
        $check->forceFill([
            'state'       => 'idle',
            'outcome'     => 'failed',
            'message'     => $message,
            'progress_at' => $now,
        ])->save();
    }

    /**
     * The sync state and the check row, locked in that order; null for a
     * stale attempt (another claim, or no check in progress).
     *
     * @return array{state: ?PlaidItemSyncState, check: PlaidStatementCheck}|null
     */
    private function begin(string $itemId, string $attemptId): ?array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        if ($check === null || $check->attempt_id !== $attemptId || $check->state !== 'requesting') {
            return null;
        }

        return ['state' => $state, 'check' => $check];
    }
}
