<?php

namespace ClarionApp\PlaidIntegration;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\PlaidIntegration\Assistant\AssistantOffering;
use ClarionApp\PlaidIntegration\Console\CheckPlaidHealthCommand;
use ClarionApp\PlaidIntegration\Console\SyncPlaidItemsCommand;
use ClarionApp\PlaidIntegration\Console\TendPlaidLogosCommand;
use ClarionApp\PlaidIntegration\Logos\HostResolver;
use ClarionApp\PlaidIntegration\Logos\LogoHttp;
use ClarionApp\PlaidIntegration\Logos\SystemHostResolver;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use Illuminate\Console\Scheduling\Schedule;
use Dedoc\Scramble\Scramble;
use RuntimeException;

class PlaidIntegrationServiceProvider extends ClarionPackageServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/plaid-integration.php', 'plaid-integration');

        $this->app->singleton(PlaidClientFactory::class);
        $this->app->bind(HostResolver::class, SystemHostResolver::class);
        $this->app->bind(LogoHttp::class, LogoHttp::class);
    }

    public function boot(): void
    {
        parent::boot();

        $this->assertLockOutlivesJob();
        $this->assertHealthSettings();
        $this->assertLogoSettings();

        $this->publishes([
            __DIR__.'/../config/plaid-integration.php' => config_path('plaid-integration.php'),
        ], 'clarion-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPlaidItemsCommand::class, CheckPlaidHealthCommand::class, TendPlaidLogosCommand::class]);
        }

        $this->scheduleSweep();
        $this->offerToAssistant();

        if(!$this->app->routesAreCached())
        {
            require __DIR__.'/../routes/api.php';
        }
    }

    /**
     * Hide every Plaid operation except the four the assistant may use, and
     * refuse the sensitive ones at execution. The transformer is registered
     * once per application: the check reads the live config, never a static.
     */
    private function offerToAssistant(): void
    {
        if (class_exists(Scramble::class)) {
            $config = Scramble::configure();
            $registered = false;

            foreach ($config->documentTransformers->all() as $transformer) {
                if ($transformer instanceof AssistantOffering) {
                    $registered = true;
                    break;
                }
            }

            if (! $registered) {
                $config->withDocumentTransformers(new AssistantOffering());
            }
        }

        config(['llm-client.api_denylist' => array_values(array_unique(array_merge(
            config('llm-client.api_denylist', []),
            AssistantOffering::DENYLIST_PATTERNS,
        )))]);
    }

    /**
     * The every-minute sweep (research R2, R5). The mutex expiry is explicit
     * minutes, never the 24-hour default (MISTAKES L-3). The callback only
     * registers the event: no query, no Plaid call, nothing queued.
     */
    private function scheduleSweep(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command(SyncPlaidItemsCommand::class)
                ->everyMinute()
                ->withoutOverlapping((int) config('plaid-integration.sweep_mutex_minutes', 5));

            $schedule->command(CheckPlaidHealthCommand::class)
                ->everyFiveMinutes()
                ->withoutOverlapping((int) config('plaid-integration.health_mutex_minutes', 10))
                ->runInBackground();

            $schedule->command(TendPlaidLogosCommand::class)
                ->everyMinute()
                ->withoutOverlapping((int) config('plaid-integration.logo_tend_mutex_minutes', 5));
        });
    }

    /**
     * The sync lock must outlive the job (research R5): otherwise a slow run
     * loses its lock before it finishes and a second run starts on the same
     * cursor.
     */
    private function assertLockOutlivesJob(): void
    {
        $lockSeconds = (int) config('plaid-integration.lock_seconds');
        $jobTimeout = (int) config('plaid-integration.job_timeout');

        if ($lockSeconds <= $jobTimeout) {
            throw new RuntimeException(sprintf(
                'plaid-integration.lock_seconds (%d) must exceed plaid-integration.job_timeout (%d). '
                .'A slow sync would lose its lock before it finishes.',
                $lockSeconds,
                $jobTimeout,
            ));
        }
    }

    /**
     * The health settings must keep the cadence inside the call budget and
     * the repair window inside one check interval; a value outside them would
     * quietly break both.
     */
    private function assertHealthSettings(): void
    {
        $checkHours = (int) config('plaid-integration.health_check_hours', 12);
        $awaitingHours = (int) config('plaid-integration.consent_awaiting_check_hours', 13);

        $problem = match (true) {
            $checkHours < 12 => ['health_check_hours', 'at least 12'],
            (int) config('plaid-integration.institution_check_hours', 24) < 24 => ['institution_check_hours', 'at least 24'],
            (int) config('plaid-integration.health_run_seconds', 45) >= 300 => ['health_run_seconds', 'under 300 (the run repeats every five minutes)'],
            $awaitingHours <= $checkHours => ['consent_awaiting_check_hours', 'more than health_check_hours'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuntimeException(sprintf('plaid-integration.%s must be %s.', $problem[0], $problem[1]));
        }
    }

    /**
     * The logo limits keep every download inside the spec's bounds (FR-009 to
     * FR-011, FR-016); a value outside them would quietly break them.
     */
    private function assertLogoSettings(): void
    {
        $fetch = (int) config('plaid-integration.logo_fetch_seconds');
        $storage = (int) config('plaid-integration.logo_storage_bytes');
        $maxBytes = (int) config('plaid-integration.logo_max_bytes');

        $problem = match (true) {
            $fetch < 1 || $fetch > 10 => ['logo_fetch_seconds', 'from 1 to 10'],
            (int) config('plaid-integration.logo_connect_seconds') < 1
                || (int) config('plaid-integration.logo_connect_seconds') > $fetch => ['logo_connect_seconds', 'from 1 to logo_fetch_seconds'],
            (int) config('plaid-integration.logo_job_timeout') <= $fetch + 5
                || (int) config('plaid-integration.logo_job_timeout') >= 60 => ['logo_job_timeout', 'above logo_fetch_seconds + 5 and under 60 (the worker timeout)'],
            $maxBytes < 1 || $maxBytes > 262144 => ['logo_max_bytes', 'from 1 to 262144'],
            (int) config('plaid-integration.logo_max_dimension') < 1
                || (int) config('plaid-integration.logo_max_dimension') > 1024 => ['logo_max_dimension', 'from 1 to 1024'],
            (int) config('plaid-integration.logo_max_redirects') < 0
                || (int) config('plaid-integration.logo_max_redirects') > 5 => ['logo_max_redirects', 'from 0 to 5'],
            (int) config('plaid-integration.logo_max_attempts') < 1
                || (int) config('plaid-integration.logo_max_attempts') > 5 => ['logo_max_attempts', 'from 1 to 5'],
            (int) config('plaid-integration.logo_retry_hours') < 6 => ['logo_retry_hours', 'at least 6'],
            $storage < 1 || $storage > 209715200 => ['logo_storage_bytes', 'from 1 to 209715200'],
            (int) config('plaid-integration.logo_institution_reserve_bytes') < 0
                || (int) config('plaid-integration.logo_institution_reserve_bytes') >= $storage - $maxBytes => ['logo_institution_reserve_bytes', 'under logo_storage_bytes - logo_max_bytes'],
            (int) config('plaid-integration.logo_discovery_batch') < 1 => ['logo_discovery_batch', 'at least 1'],
            (int) config('plaid-integration.logo_tombstone_days') < 1 => ['logo_tombstone_days', 'at least 1'],
            (int) config('plaid-integration.logo_tend_mutex_minutes') < 1 => ['logo_tend_mutex_minutes', 'at least 1'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuntimeException(sprintf('plaid-integration.%s must be %s.', $problem[0], $problem[1]));
        }
    }
}
