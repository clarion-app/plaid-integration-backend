<?php

namespace ClarionApp\PlaidIntegration;

use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\PlaidIntegration\Assistant\AssistantOffering;
use ClarionApp\PlaidIntegration\Console\CheckInvestmentsCommand;
use ClarionApp\PlaidIntegration\Console\CheckLiabilitiesCommand;
use ClarionApp\PlaidIntegration\Console\CheckPlaidHealthCommand;
use ClarionApp\PlaidIntegration\Console\CheckRecurringStreamsCommand;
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
        $this->assertOnDemandSettings();
        $this->assertRecurringSettings();
        $this->assertLiabilitySettings();
        $this->assertInvestmentSettings();

        $this->publishes([
            __DIR__.'/../config/plaid-integration.php' => config_path('plaid-integration.php'),
        ], 'clarion-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPlaidItemsCommand::class, CheckPlaidHealthCommand::class, TendPlaidLogosCommand::class, CheckRecurringStreamsCommand::class, CheckLiabilitiesCommand::class, CheckInvestmentsCommand::class]);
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

            $schedule->command(CheckRecurringStreamsCommand::class)
                ->everyFiveMinutes()
                ->withoutOverlapping((int) config('plaid-integration.recurring_mutex_minutes', 10))
                ->runInBackground();

            $schedule->command(CheckLiabilitiesCommand::class)
                ->everyFiveMinutes()
                ->withoutOverlapping((int) config('plaid-integration.liabilities_mutex_minutes', 10))
                ->runInBackground();

            $schedule->command(CheckInvestmentsCommand::class)
                ->everyFiveMinutes()
                ->withoutOverlapping((int) config('plaid-integration.investments_mutex_minutes', 10))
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

    /**
     * The on-demand settings keep a fetch from overlapping the next one and a
     * reading inside its progress limit (spec 142 data-model §Config); a value
     * outside them would quietly break both.
     */
    private function assertOnDemandSettings(): void
    {
        $ladder = array_values((array) config('plaid-integration.bank_fetch_check_minutes', [1, 2, 3, 4, 5]));
        $ladderTotal = (int) array_sum(array_map('intval', $ladder));
        $margin = (int) config('plaid-integration.bank_fetch_margin_minutes', 5);
        $fetchTimeout = (int) config('plaid-integration.bank_fetch_http_timeout_seconds', 10);
        $balanceTimeout = (int) config('plaid-integration.balance_http_timeout_seconds', 60);
        $balanceConnect = (int) config('plaid-integration.balance_http_connect_timeout_seconds', 5);

        $problem = match (true) {
            count($ladder) < 1 || count($ladder) > 5
                || min(array_map('intval', $ladder ?: [0])) < 1
                || $ladderTotal > 30 => ['bank_fetch_check_minutes', '1 to 5 entries, each at least 1, adding up to at most 30'],
            $margin < 1 => ['bank_fetch_margin_minutes', 'at least 1'],
            (int) config('plaid-integration.bank_fetch_min_interval_minutes', 30) < $ladderTotal + $margin => ['bank_fetch_min_interval_minutes', 'at least the sum of bank_fetch_check_minutes plus bank_fetch_margin_minutes'],
            $fetchTimeout < 1 || $fetchTimeout > 30 => ['bank_fetch_http_timeout_seconds', 'from 1 to 30'],
            (int) config('plaid-integration.balance_min_interval_minutes', 5) < 1 => ['balance_min_interval_minutes', 'at least 1'],
            $balanceTimeout < 10 => ['balance_http_timeout_seconds', 'at least 10'],
            (int) config('plaid-integration.balance_progress_limit_seconds', 120) < $balanceTimeout + $balanceConnect + 25 => ['balance_progress_limit_seconds', 'at least balance_http_timeout_seconds + balance_http_connect_timeout_seconds + 25'],
            (int) config('plaid-integration.on_demand_unavailable_hours', 24) < 24 => ['on_demand_unavailable_hours', 'at least 24'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuntimeException(sprintf('plaid-integration.%s must be %s.', $problem[0], $problem[1]));
        }
    }

    /**
     * The recurring settings keep the request rate inside the hourly and
     * daily ceilings and the unavailable memo at 24 hours or more (spec 143
     * data-model §Configuration); a value outside them would quietly break
     * the cost ceiling.
     */
    private function assertRecurringSettings(): void
    {
        $interval = (int) config('plaid-integration.recurring_min_interval_minutes', 60);
        $daily = (int) config('plaid-integration.recurring_daily_check_hours', 24);
        $timeout = (int) config('plaid-integration.recurring_http_timeout_seconds', 30);
        $connect = (int) config('plaid-integration.recurring_http_connect_timeout_seconds', 10);

        $problem = match (true) {
            $interval < 60 => ['recurring_min_interval_minutes', 'at least 60'],
            $daily < 1 || $daily > 24 || $daily * 60 < $interval => ['recurring_daily_check_hours', 'from 1 to 24 and not less than recurring_min_interval_minutes'],
            (int) config('plaid-integration.recurring_unavailable_hours', 24) < 24 => ['recurring_unavailable_hours', 'at least 24'],
            (int) config('plaid-integration.recurring_calls_per_run', 10) < 1 => ['recurring_calls_per_run', 'at least 1'],
            (int) config('plaid-integration.recurring_run_seconds', 45) >= 300 => ['recurring_run_seconds', 'under 300 (the run repeats every five minutes)'],
            (int) config('plaid-integration.recurring_mutex_minutes', 10) < 1 => ['recurring_mutex_minutes', 'at least 1'],
            $timeout < 1 || $timeout > 60 => ['recurring_http_timeout_seconds', 'from 1 to 60'],
            $connect < 1 || $connect > $timeout => ['recurring_http_connect_timeout_seconds', 'from 1 to recurring_http_timeout_seconds'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuntimeException(sprintf('plaid-integration.%s must be %s.', $problem[0], $problem[1]));
        }
    }

    /**
     * The liability settings keep the request rate inside the hourly and
     * daily ceilings, the unavailable memos at their minimum periods and the
     * consent step inside one Link token's life; a value outside them would
     * quietly break the cost ceiling.
     */
    private function assertLiabilitySettings(): void
    {
        $timeout = (int) config('plaid-integration.liabilities_http_timeout_seconds', 30);
        $connect = (int) config('plaid-integration.liabilities_http_connect_timeout_seconds', 10);
        $window = (int) config('plaid-integration.consent_step_window_minutes', 240);
        $perDay = (int) config('plaid-integration.liabilities_max_requests_per_day', 4);
        $busyFloor = (int) config('plaid-integration.health_http_timeout_seconds', 10)
            + (int) config('plaid-integration.health_http_connect_timeout_seconds', 5) + 5;

        $problem = match (true) {
            (int) config('plaid-integration.liabilities_check_hours', 24) < 24 => ['liabilities_check_hours', 'at least 24'],
            (int) config('plaid-integration.liabilities_min_interval_minutes', 60) < 60 => ['liabilities_min_interval_minutes', 'at least 60'],
            $perDay < 1 || $perDay > 4 => ['liabilities_max_requests_per_day', 'from 1 to 4'],
            (int) config('plaid-integration.liabilities_plan_unavailable_hours', 24) < 24 => ['liabilities_plan_unavailable_hours', 'at least 24'],
            (int) config('plaid-integration.liabilities_institution_unavailable_days', 7) < 7 => ['liabilities_institution_unavailable_days', 'at least 7'],
            (int) config('plaid-integration.liabilities_calls_per_run', 10) < 1 => ['liabilities_calls_per_run', 'at least 1'],
            (int) config('plaid-integration.liabilities_run_seconds', 45) >= 300 => ['liabilities_run_seconds', 'under 300 (the run repeats every five minutes)'],
            (int) config('plaid-integration.liabilities_mutex_minutes', 10) < 1 => ['liabilities_mutex_minutes', 'at least 1'],
            $timeout < 1 || $timeout > 60 => ['liabilities_http_timeout_seconds', 'from 1 to 60'],
            $connect < 1 || $connect > $timeout => ['liabilities_http_connect_timeout_seconds', 'from 1 to liabilities_http_timeout_seconds'],
            $window < 1 || $window > 240 => ['consent_step_window_minutes', 'from 1 to 240'],
            (int) config('plaid-integration.consent_confirm_busy_seconds', 30) < $busyFloor => ['consent_confirm_busy_seconds', 'at least health_http_timeout_seconds + health_http_connect_timeout_seconds + 5'],
            !is_bool(config('plaid-integration.liabilities_on_new_links')) => ['liabilities_on_new_links', 'true or false'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuntimeException(sprintf('plaid-integration.%s must be %s.', $problem[0], $problem[1]));
        }
    }

    /**
     * The investment settings keep the request rate inside the hourly and
     * daily ceilings, the unavailable memos at their minimum periods, the
     * history reads inside what Plaid keeps and the run inside its mutex; a
     * value outside them would quietly break the cost ceiling.
     */
    private function assertInvestmentSettings(): void
    {
        $holdingsTimeout = (int) config('plaid-integration.investments_holdings_timeout_seconds', 30);
        $transactionsTimeout = (int) config('plaid-integration.investments_transactions_timeout_seconds', 150);
        $connect = (int) config('plaid-integration.investments_http_connect_timeout_seconds', 10);
        $perDay = (int) config('plaid-integration.investments_max_requests_per_day', 4);
        $months = (int) config('plaid-integration.investments_history_months', 24);
        $pageSize = (int) config('plaid-integration.investments_page_size', 500);
        $runSeconds = (int) config('plaid-integration.investments_run_seconds', 240);
        $mutexFloor = (int) ceil(($runSeconds + $transactionsTimeout + $connect) / 60);

        $problem = match (true) {
            (int) config('plaid-integration.investments_check_hours', 24) < 24 => ['investments_check_hours', 'at least 24'],
            (int) config('plaid-integration.investments_min_interval_minutes', 60) < 60 => ['investments_min_interval_minutes', 'at least 60'],
            $perDay < 1 || $perDay > 4 => ['investments_max_requests_per_day', 'from 1 to 4'],
            (int) config('plaid-integration.investments_plan_unavailable_hours', 24) < 24 => ['investments_plan_unavailable_hours', 'at least 24'],
            (int) config('plaid-integration.investments_institution_unavailable_days', 7) < 7 => ['investments_institution_unavailable_days', 'at least 7'],
            $months < 1 || $months > 24 => ['investments_history_months', 'from 1 to 24'],
            (int) config('plaid-integration.investments_read_overlap_days', 30) < 7 => ['investments_read_overlap_days', 'at least 7'],
            (int) config('plaid-integration.investments_history_settle_days', 7) < 1 => ['investments_history_settle_days', 'at least 1'],
            (int) config('plaid-integration.investments_full_read_days', 30) < 30 => ['investments_full_read_days', 'at least 30'],
            $pageSize < 1 || $pageSize > 500 => ['investments_page_size', 'from 1 to 500'],
            (int) config('plaid-integration.investments_pages_per_check', 20) < 1 => ['investments_pages_per_check', 'at least 1'],
            (int) config('plaid-integration.investments_calls_per_run', 30) < 2 => ['investments_calls_per_run', 'at least 2'],
            $runSeconds < 1 || $runSeconds > 280 => ['investments_run_seconds', 'from 1 to 280'],
            $holdingsTimeout < 1 || $holdingsTimeout > 60 => ['investments_holdings_timeout_seconds', 'from 1 to 60'],
            $transactionsTimeout < 30 || $transactionsTimeout > 300 => ['investments_transactions_timeout_seconds', 'from 30 to 300'],
            $connect < 1 || $connect > min($holdingsTimeout, $transactionsTimeout) => ['investments_http_connect_timeout_seconds', 'from 1 to the smaller of the two investments timeouts'],
            (int) config('plaid-integration.investments_mutex_minutes', 10) < max(1, $mutexFloor) => ['investments_mutex_minutes', "at least {$mutexFloor} (the run, the transactions timeout and the connect timeout)"],
            !is_bool(config('plaid-integration.investments_on_new_links')) => ['investments_on_new_links', 'true or false'],
            default => null,
        };

        if ($problem !== null) {
            throw new RuntimeException(sprintf('plaid-integration.%s must be %s.', $problem[0], $problem[1]));
        }
    }
}
