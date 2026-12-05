<?php

namespace ClarionApp\PlaidIntegration;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\PlaidIntegration\Assistant\AssistantOffering;
use ClarionApp\PlaidIntegration\Console\CheckPlaidHealthCommand;
use ClarionApp\PlaidIntegration\Console\SyncPlaidItemsCommand;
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
    }

    public function boot(): void
    {
        parent::boot();

        $this->assertLockOutlivesJob();
        $this->assertHealthSettings();

        $this->publishes([
            __DIR__.'/../config/plaid-integration.php' => config_path('plaid-integration.php'),
        ], 'clarion-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPlaidItemsCommand::class, CheckPlaidHealthCommand::class]);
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
}
