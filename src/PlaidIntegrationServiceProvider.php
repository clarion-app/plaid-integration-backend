<?php

namespace ClarionApp\PlaidIntegration;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\PlaidIntegration\Assistant\AssistantOffering;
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

        $this->publishes([
            __DIR__.'/../config/plaid-integration.php' => config_path('plaid-integration.php'),
        ], 'clarion-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPlaidItemsCommand::class]);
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
}
