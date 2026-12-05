<?php

namespace ClarionApp\PlaidIntegration\Jobs;

use ClarionApp\PlaidIntegration\Logos\Fetched;
use ClarionApp\PlaidIntegration\Logos\ImageVetter;
use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use ClarionApp\PlaidIntegration\Logos\LogoFetcher;
use ClarionApp\PlaidIntegration\Logos\LogoStore;
use ClarionApp\PlaidIntegration\Logos\MerchantLogoClaims;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches one merchant logo address (contracts/logo-pipeline.md §Job). It
 * chooses and claims its own candidate, so a payload never carries an address.
 * It records every outcome on the row, never rethrows (so failed_jobs stays
 * empty), and dispatches and broadcasts nothing.
 */
class FetchMerchantLogoJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public $timeout;

    public $failOnTimeout = false;

    public $uniqueFor = 120;

    /** When tend queued this job (Unix seconds); carries no address. */
    public int $queuedAt;

    public function __construct()
    {
        $this->timeout = (int) config('plaid-integration.logo_job_timeout', 30);
        $this->onQueue((string) config('plaid-integration.logo_queue', 'default'));
        $this->queuedAt = Carbon::now()->getTimestamp();
    }

    public function uniqueId(): string
    {
        return 'plaid-logo-fetch';
    }

    public function handle(MerchantLogoClaims $claims, LogoFetcher $fetcher, ImageVetter $vetter, LogoStore $store): void
    {
        // The unique lock lasts uniqueFor, not until the job runs. A job that
        // waited so long that its lock could lapse before it finishes may have
        // a twin queued behind it, and a download behind both would wait for
        // two fetches (FR-006). It does nothing; the next tend queues afresh.
        if (Carbon::now()->getTimestamp() - $this->queuedAt > $this->uniqueFor - (int) $this->timeout) {
            return;
        }

        $row = $claims->nextCandidate();
        if ($row === null) {
            return;
        }
        $token = $claims->claim($row);
        if ($token === null) {
            return;
        }

        try {
            $result = $fetcher->fetch($row->url);
            if ($result instanceof Fetched) {
                $result = $vetter->vet($result->bytes);
            }
            if (!$result instanceof LogoFailure) {
                $result = $store->storeForClaim($row->id, $token, $result);
            }
        } catch (Throwable $e) {
            Log::warning('plaid-integration: logo fetch interrupted: row '.$row->id.' '.get_class($e));
            $result = LogoFailure::interrupted();
        }

        try {
            if ($result instanceof LogoFailure) {
                $claims->failed($row->id, $token, $result);
            } elseif ($result === true) {
                $claims->succeeded();
            }
        } catch (Throwable $e) {
            Log::warning('plaid-integration: logo result not recorded: row '.$row->id.' '.get_class($e));
        }
    }
}
