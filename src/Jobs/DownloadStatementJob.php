<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use ClarionApp\PlaidIntegration\Sync\StatementDocumentWriter;
use ClarionApp\PlaidIntegration\Sync\StatementDownloadClaim;
use ClarionApp\PlaidIntegration\Sync\StatementDownloadClaims;
use ClarionApp\PlaidIntegration\Sync\StatementDownloadOutcome;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Downloads one statement document of one link. Queued only by
 * SyncDispatcher::requestStatementDownload(), at most one on the node at a
 * time; it chooses and claims its own document, so the payload holds the link
 * id only. It records every outcome on its rows, never rethrows (so
 * failed_jobs stays empty) and dispatches nothing.
 */
class DownloadStatementJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public $timeout;

    public $failOnTimeout = false;

    public $uniqueFor;

    /** When the dispatcher queued this job (Unix seconds). */
    public int $queuedAt;

    public function __construct(public readonly string $itemId)
    {
        $this->timeout = (int) config('plaid-integration.statements_download_job_timeout', 120);
        $this->uniqueFor = $this->timeout + 60;
        $this->onQueue((string) config('plaid-integration.statements_queue', 'default'));
        $this->queuedAt = Carbon::now()->getTimestamp();
    }

    public function uniqueId(): string
    {
        return 'plaid-statement:'.$this->itemId;
    }

    public function handle(
        StatementDownloadClaims $claims,
        StatementDocumentWriter $writer,
        PlaidClientFactory $factory,
        StatementStore $store,
    ): void {
        // A job that waited past its timeout may have been replaced by the
        // next request, which treats a queued job as pending for longer. It
        // does nothing, so two never run side by side.
        if (Carbon::now()->getTimestamp() - $this->queuedAt > (int) $this->timeout) {
            return;
        }

        try {
            $claim = $claims->claim($this->itemId, Carbon::now());
        } catch (Throwable $e) {
            Log::warning('plaid-integration: statement download of item '.$this->itemId.' not claimed: '.get_class($e));

            return;
        }
        if ($claim === null) {
            return;
        }

        $outcome = $this->download($claim, $factory, $store);

        try {
            $writer->record($claim, $outcome, Carbon::now());
        } catch (Throwable $e) {
            Log::warning('plaid-integration: statement download of item '.$this->itemId.' not recorded: '.get_class($e));
        }
    }

    /** The transfer, outside any transaction. Never throws. */
    private function download(StatementDownloadClaim $claim, PlaidClientFactory $factory, StatementStore $store): StatementDownloadOutcome
    {
        $sink = $store->sink($claim->attemptId, $claim->statementId);

        try {
            $hash = $factory->forStatementDownload($claim->credential)
                ->downloadStatement($claim->accessToken(), $claim->plaidStatementId, $sink);
        } catch (PlaidError $e) {
            $sink->abort();
            Log::warning('plaid-integration: statement download of item '.$this->itemId.' failed: '.$e->errorCode);

            return StatementDownloadOutcome::error($e);
        } catch (Throwable $e) {
            $sink->abort();
            Log::warning('plaid-integration: statement download of item '.$this->itemId.' failed: '.get_class($e));

            return StatementDownloadOutcome::error(new PlaidError(errorCode: PlaidError::CODE_UNKNOWN));
        }

        $verdict = $sink->verdict();
        if ($verdict === 'too_large' || $verdict === 'not_pdf') {
            return StatementDownloadOutcome::refused($verdict);
        }
        $result = $sink->result();
        if ($verdict !== null || $result === null) {
            $sink->abort();

            return StatementDownloadOutcome::failed($verdict ?? 'no_answer');
        }

        if ($hash !== null && config('plaid-integration.statements_verify_content_hash', true)
            && strcasecmp($hash, $result['sha256']) !== 0) {
            $sink->abort();

            return StatementDownloadOutcome::failed('hash_mismatch');
        }

        return StatementDownloadOutcome::accepted($result['plaintextBytes'], $result['fileBytes']);
    }
}
