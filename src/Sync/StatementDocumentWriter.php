<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Models\PlaidStatementDownload;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use ClarionApp\PlaidIntegration\Statements\StatementStoreLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records how one document download ended. The Plaid call and the transfer
 * are over when anything here runs; nothing makes an HTTP call and nothing
 * queues a job.
 *
 * One short transaction: the link's sync state, then its check row, then the
 * download row (all three exist, the claim made them), then, only for a
 * document that is to be kept, the store lock by one upsert before the first
 * plain read. The attempt id fences the whole step: a claim that lapsed and
 * was taken over writes nothing. After the commit the file is deleted unless
 * it is now a stored document, and the broadcasts go out, each in its own
 * try/catch.
 */
final class StatementDocumentWriter
{
    private bool $linkErrored = false;

    public function __construct(private readonly StatementStore $store, private readonly StatementStoreLock $lock)
    {
    }

    public function record(StatementDownloadClaim $claim, StatementDownloadOutcome $outcome, Carbon $now): void
    {
        $now = $now->copy()->startOfSecond();
        $this->linkErrored = false;
        $userId = (string) $claim->item->user_id;
        $itemId = (string) $claim->item->id;

        // An exception leaves the file to the orphan sweep: whether the commit
        // happened is then unknown, and a stored document must never be unlinked.
        $result = DB::transaction(fn () => $this->write($claim, $outcome, $now));

        // After the commit: only a stored document keeps its file.
        if ($result !== 'stored') {
            $this->store->delete([$claim->fileName()]);
        }

        if ($result === 'stale') {
            return;
        }

        StatementBroadcast::send($userId, $itemId);
        if ($this->linkErrored) {
            try {
                $fresh = PlaidItem::find($itemId);
                if ($fresh !== null) {
                    ItemStatusBroadcast::send($fresh);
                }
            } catch (Throwable $e) {
                Log::warning('plaid-integration: link status broadcast failed: '.get_class($e));
            }
        }
    }

    /** @return string stale | gone | stored | refused | retrying | storage_full */
    private function write(StatementDownloadClaim $claim, StatementDownloadOutcome $outcome, Carbon $now): string
    {
        $itemId = (string) $claim->item->id;

        // 1. Lock order: sync state, check row, download row.
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
        $download = PlaidStatementDownload::where('statement_id', $claim->statementId)->lockForUpdate()->first();

        // 2. The fence.
        if ($check === null || $download === null
            || $check->download_attempt_id !== $claim->attemptId
            || $download->attempt_id !== $claim->attemptId) {
            return 'stale';
        }

        // 3. The store lock, before any plain read, for a document to keep.
        if ($outcome->kind === StatementDownloadOutcome::ACCEPTED) {
            $this->lock->acquire($now);
        }

        // 4. Plain reads.
        $item = PlaidItem::withTrashed()->find($itemId);
        $statement = PlaidStatement::withTrashed()->find($claim->statementId);

        $clear = [
            'download_attempt_id'   => null,
            'download_statement_id' => null,
            'download_started_at'   => null,
        ];

        // 5. Gone: the link or the statement was removed while the file was coming.
        if ($state === null || TransactionSyncer::isStopped($state) || $item === null
            || $item->trashed() || $item->disconnected_at !== null
            || $statement === null || $statement->trashed()) {
            $check->forceFill($clear)->save();

            return 'gone';
        }

        // 6. By outcome.
        switch ($outcome->kind) {
            case StatementDownloadOutcome::ACCEPTED:
                $used = (int) DB::table('plaid_statement_downloads')->where('outcome', 'stored')->sum('file_bytes');
                if ($used + (int) $outcome->fileBytes > StatementDownloadClaims::storageBound()) {
                    return $this->storageFull($check, $download, $clear, $now);
                }

                $download->forceFill([
                    'outcome'         => 'stored',
                    'message'         => null,
                    'file_name'       => $claim->fileName(),
                    'file_bytes'      => (int) $outcome->fileBytes,
                    'stored_at'       => $now,
                    'next_attempt_at' => null,
                ])->save();
                ChangeWriter::assign($statement, [
                    'document_state' => 'stored',
                    'document_bytes' => (int) $outcome->plaintextBytes,
                    'stored_at'      => $now,
                ]);
                $statement->save();
                $check->forceFill($clear + ['storage_full_at' => null])->save();

                return 'stored';

            case StatementDownloadOutcome::REFUSED:
                $tooLarge = $outcome->verdict === 'too_large';
                $download->forceFill([
                    'outcome'         => 'refused',
                    'message'         => $tooLarge ? StatementResource::TOO_LARGE_MESSAGE : StatementResource::NOT_PDF_MESSAGE,
                    'next_attempt_at' => null,
                ])->save();
                ChangeWriter::assign($statement, ['document_state' => $tooLarge ? 'refused_too_large' : 'refused_not_pdf']);
                $statement->save();
                $check->forceFill($clear)->save();

                return 'refused';

            case StatementDownloadOutcome::ERROR:
                return $this->error($claim, $outcome, $state, $item, $check, $download, $clear, $now);

            default: // a temporary failure of Clarion's own
                $this->retryLater($download, OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_STATEMENT_DOWNLOAD], $now);
                $check->forceFill($clear)->save();

                return 'retrying';
        }
    }

    private function error(
        StatementDownloadClaim $claim,
        StatementDownloadOutcome $outcome,
        PlaidItemSyncState $state,
        PlaidItem $item,
        PlaidStatementCheck $check,
        PlaidStatementDownload $download,
        array $clear,
        Carbon $now,
    ): string {
        $error = $outcome->error;
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_STATEMENT_DOWNLOAD);

        switch ($class['kind']) {
            case OnDemandCatalog::KIND_LINK:
                app(LinkErrorRecorder::class)->apply($state, $error, $class['outcome']);
                $state->save();
                $this->linkErrored = true;
                // Outside the ladder: the link needs the owner before the next claim.
                $download->forceFill([
                    'outcome'         => 'retrying',
                    'message'         => $class['message'],
                    'attempts'        => max(0, (int) $download->attempts - 1),
                    'next_attempt_at' => $now->copy()->addMinutes($this->retryMinutes()),
                ])->save();
                $check->forceFill($clear)->save();

                return 'retrying';

            case OnDemandCatalog::KIND_UNAVAILABLE:
                $claimedAt = $check->download_started_at ?? $now;
                $retryAt = $claimedAt->copy()->startOfSecond()
                    ->addHours(OnDemandCatalog::productMemoHours(OnDemandCatalog::ACTION_STATEMENTS, (string) $class['reason']))
                    ->addSecond();
                $download->forceFill([
                    'outcome'         => 'retrying',
                    'message'         => $class['message'],
                    'next_attempt_at' => $retryAt,
                ])->save();
                $check->forceFill($clear)->save();
                // The memo is written last in a record step.
                ActionMemos::remember($item, (string) $item->user_id, OnDemandCatalog::ACTION_STATEMENTS, $class, $error->errorCode, $now, $retryAt);

                return 'retrying';

            default: // keys, not ready, temporary
                $this->retryLater($download, (string) $class['message'], $now);
                $check->forceFill($clear)->save();

                return 'retrying';
        }
    }

    /** No room for the file under the lock: waiting for room is not an attempt. */
    private function storageFull(PlaidStatementCheck $check, PlaidStatementDownload $download, array $clear, Carbon $now): string
    {
        $download->forceFill([
            'outcome'         => 'storage_full',
            'message'         => null,
            'attempts'        => max(0, (int) $download->attempts - 1),
            'next_attempt_at' => $now->copy()->addMinutes($this->retryMinutes()),
        ])->save();
        $check->forceFill($clear + ['storage_full_at' => $check->storage_full_at ?? $now])->save();

        return 'storage_full';
    }

    /** An hour later while the attempts are early, then a week. */
    private function retryLater(PlaidStatementDownload $download, string $message, Carbon $now): void
    {
        $early = (int) $download->attempts < (int) config('plaid-integration.statements_download_early_attempts', 3);
        $next = $early
            ? $now->copy()->addMinutes($this->retryMinutes())
            : $now->copy()->addDays((int) config('plaid-integration.statements_download_late_days', 7));

        $download->forceFill([
            'outcome'         => 'retrying',
            'message'         => mb_substr($message, 0, 255),
            'next_attempt_at' => $next,
        ])->save();
    }

    private function retryMinutes(): int
    {
        return (int) config('plaid-integration.statements_download_retry_minutes', 60);
    }
}
