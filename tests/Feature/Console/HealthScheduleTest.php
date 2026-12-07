<?php

namespace Tests\Feature\Console;

use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Where the health command sits in the scheduler, and the settings the
 * package refuses to boot with.
 */
class HealthScheduleTest extends TestCase
{
    /** @return list<Event> */
    private function events(): array
    {
        return array_values($this->app->make(Schedule::class)->events());
    }

    private function indexOf(string $artisanName): ?int
    {
        foreach ($this->events() as $i => $event) {
            if (str_contains((string) $event->command, ' '.$artisanName)) {
                return $i;
            }
        }

        return null;
    }

    #[Test]
    public function the_health_command_runs_every_five_minutes_in_the_background_with_a_ten_minute_mutex(): void
    {
        $index = $this->indexOf('plaid:check-health');
        $this->assertNotNull($index, 'plaid:check-health is scheduled');

        $event = $this->events()[$index];
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'it never overlaps itself');
        $this->assertSame(10, $event->expiresAt, 'the mutex expires in ten minutes, not the 24-hour default');
        $this->assertTrue($event->runInBackground, 'a slow run cannot delay the other minute events');
    }

    #[Test]
    public function it_is_registered_after_the_sweep_and_the_sweep_is_unchanged(): void
    {
        $sweep = $this->indexOf('plaid:sync-items');
        $health = $this->indexOf('plaid:check-health');

        $this->assertNotNull($sweep);
        $this->assertNotNull($health);
        $this->assertGreaterThan($sweep, $health, 'the health command comes after the sweep');

        $event = $this->events()[$sweep];
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame((int) config('plaid-integration.sweep_mutex_minutes'), $event->expiresAt);
        $this->assertFalse($event->runInBackground, 'the sweep still runs in the foreground');
    }

    #[Test]
    public function the_logo_tend_command_runs_every_minute_in_the_foreground_with_an_explicit_five_minute_mutex_after_the_health_command(): void
    {
        $tend = $this->indexOf('plaid:tend-logos');
        $health = $this->indexOf('plaid:check-health');
        $sweep = $this->indexOf('plaid:sync-items');

        $this->assertNotNull($tend, 'plaid:tend-logos is scheduled');
        $this->assertNotNull($health);
        $this->assertNotNull($sweep);
        $this->assertGreaterThan($health, $tend, 'the logo command is registered after the health command');
        $this->assertGreaterThan($sweep, $tend);

        $event = $this->events()[$tend];
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'it never overlaps itself');
        $this->assertSame(5, $event->expiresAt, 'the mutex expires in logo_tend_mutex_minutes, not the 24-hour default');
        $this->assertSame((int) config('plaid-integration.logo_tend_mutex_minutes'), $event->expiresAt);
        $this->assertFalse($event->runInBackground, 'it makes no network call, so it runs in the foreground');
    }

    #[Test]
    public function the_sweep_and_the_health_command_are_unchanged_by_the_logo_command(): void
    {
        $sweep = $this->events()[$this->indexOf('plaid:sync-items')];
        $this->assertSame('* * * * *', $sweep->expression);
        $this->assertSame((int) config('plaid-integration.sweep_mutex_minutes'), $sweep->expiresAt);
        $this->assertFalse($sweep->runInBackground);

        $health = $this->events()[$this->indexOf('plaid:check-health')];
        $this->assertSame('*/5 * * * *', $health->expression);
        $this->assertSame(10, $health->expiresAt);
        $this->assertTrue($health->runInBackground);

        $tendEvents = array_filter($this->events(), fn (Event $e) => str_contains((string) $e->command, ' plaid:tend-logos'));
        $this->assertCount(1, $tendEvents, 'the logo command is scheduled exactly once');
    }

    #[Test]
    public function the_schedule_is_the_five_earlier_events_unchanged_plus_check_investments(): void
    {
        $seen = array_map(fn (Event $event) => [
            preg_replace("/^.*artisan'? /", '', (string) $event->command),
            $event->expression,
            $event->withoutOverlapping,
            $event->expiresAt,
            $event->runInBackground,
        ], $this->events());

        $this->assertSame([
            ['plaid:sync-items', '* * * * *', true, (int) config('plaid-integration.sweep_mutex_minutes'), false],
            ['plaid:check-health', '*/5 * * * *', true, 10, true],
            ['plaid:tend-logos', '* * * * *', true, (int) config('plaid-integration.logo_tend_mutex_minutes'), false],
            ['plaid:check-recurring', '*/5 * * * *', true, (int) config('plaid-integration.recurring_mutex_minutes'), true],
            ['plaid:check-liabilities', '*/5 * * * *', true, (int) config('plaid-integration.liabilities_mutex_minutes'), true],
            ['plaid:check-investments', '*/5 * * * *', true, (int) config('plaid-integration.investments_mutex_minutes'), true],
            ['plaid:check-statements', '* * * * *', true, (int) config('plaid-integration.statements_mutex_minutes'), true],
        ], $seen, 'the same five events, in the same order, with the same cron expressions and mutexes, then the investments command');
    }

    #[Test]
    public function the_statements_check_is_the_last_event_every_minute_in_the_background(): void
    {
        $events = $this->events();
        $index = $this->indexOf('plaid:check-statements');
        $this->assertNotNull($index, 'plaid:check-statements is scheduled');
        $this->assertSame(count($events) - 1, $index, 'and it is the last event');

        $event = $events[$index];
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'it never overlaps itself');
        $this->assertSame((int) config('plaid-integration.statements_mutex_minutes'), $event->expiresAt, 'with its own mutex');
        $this->assertSame(10, config('plaid-integration.statements_mutex_minutes'), 'premise: the default mutex is ten minutes');
        $this->assertTrue($event->runInBackground, 'in the background');

        $statementsEvents = array_filter($events, fn (Event $e) => str_contains((string) $e->command, ' plaid:check-statements'));
        $this->assertCount(1, $statementsEvents, 'scheduled exactly once');
    }

    #[Test]
    public function the_recurring_command_runs_every_five_minutes_in_the_background_with_its_own_mutex_after_the_logo_command(): void
    {
        $index = $this->indexOf('plaid:check-recurring');
        $this->assertNotNull($index, 'plaid:check-recurring is scheduled');

        $event = $this->events()[$index];
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'it never overlaps itself');
        $this->assertSame(10, config('plaid-integration.recurring_mutex_minutes'), 'premise: the default mutex is ten minutes');
        $this->assertSame((int) config('plaid-integration.recurring_mutex_minutes'), $event->expiresAt);
        $this->assertNotSame(1440, $event->expiresAt, 'not the 24-hour default');
        $this->assertTrue($event->runInBackground, 'a slow run cannot delay the other minute events');

        $this->assertGreaterThan($this->indexOf('plaid:tend-logos'), $index, 'registered after the logo command');

        $recurring = array_filter($this->events(), fn (Event $e) => str_contains((string) $e->command, ' plaid:check-recurring'));
        $this->assertCount(1, $recurring, 'the recurring command is scheduled exactly once');
    }

    #[Test]
    public function the_liabilities_command_runs_every_five_minutes_in_the_background_with_its_own_mutex_after_the_recurring_command(): void
    {
        $index = $this->indexOf('plaid:check-liabilities');
        $this->assertNotNull($index, 'plaid:check-liabilities is scheduled');

        $event = $this->events()[$index];
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'it never overlaps itself');
        $this->assertSame(10, config('plaid-integration.liabilities_mutex_minutes'), 'premise: the default mutex is ten minutes');
        $this->assertSame(10, $event->expiresAt);
        $this->assertNotSame(1440, $event->expiresAt, 'not the 24-hour default');
        $this->assertTrue($event->runInBackground, 'a slow run cannot delay the other minute events');

        $this->assertGreaterThan($this->indexOf('plaid:check-recurring'), $index, 'registered after the recurring command');

        $liabilities = array_filter($this->events(), fn (Event $e) => str_contains((string) $e->command, ' plaid:check-liabilities'));
        $this->assertCount(1, $liabilities, 'the liabilities command is scheduled exactly once');
    }

    #[Test]
    public function the_investments_command_runs_every_five_minutes_in_the_background_with_its_own_mutex_after_the_liabilities_command(): void
    {
        $index = $this->indexOf('plaid:check-investments');
        $this->assertNotNull($index, 'plaid:check-investments is scheduled');

        $event = $this->events()[$index];
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'it never overlaps itself');
        $this->assertSame(10, config('plaid-integration.investments_mutex_minutes'), 'premise: the default mutex is ten minutes');
        $this->assertSame((int) config('plaid-integration.investments_mutex_minutes'), $event->expiresAt);
        $this->assertNotSame(1440, $event->expiresAt, 'not the 24-hour default');
        $this->assertTrue($event->runInBackground, 'a slow run cannot delay the other minute events');

        $this->assertGreaterThan($this->indexOf('plaid:check-liabilities'), $index, 'registered after the liabilities command');

        $investments = array_filter($this->events(), fn (Event $e) => str_contains((string) $e->command, ' plaid:check-investments'));
        $this->assertCount(1, $investments, 'the investments command is scheduled exactly once');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badSettings(): array
    {
        return [
            'health_check_hours below twelve'          => ['health_check_hours', 6],
            'institution_check_hours below twenty-four' => ['institution_check_hours', 12],
            'health_run_seconds of five minutes'        => ['health_run_seconds', 300],
            'consent_awaiting_check_hours not above health_check_hours' => ['consent_awaiting_check_hours', 12],
        ];
    }

    #[DataProvider('badSettings')]
    #[Test]
    public function booting_with_a_setting_that_breaks_the_call_budget_throws_and_names_the_key(string $key, mixed $value): void
    {
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badLogoSettings(): array
    {
        return [
            'logo_fetch_seconds above ten'                    => ['logo_fetch_seconds', 11],
            'logo_fetch_seconds of zero'                      => ['logo_fetch_seconds', 0],
            'logo_connect_seconds above logo_fetch_seconds'   => ['logo_connect_seconds', 11],
            'logo_job_timeout not above fetch plus five'      => ['logo_job_timeout', 15],
            'logo_job_timeout of the installer worker timeout' => ['logo_job_timeout', 60],
            'logo_max_bytes above 262144'                     => ['logo_max_bytes', 262145],
            'logo_max_dimension above 1024'                   => ['logo_max_dimension', 1025],
            'logo_max_redirects above five'                   => ['logo_max_redirects', 6],
            'logo_max_attempts above five'                    => ['logo_max_attempts', 6],
            'logo_retry_hours below six'                      => ['logo_retry_hours', 5],
            'logo_storage_bytes above 200 MiB'                => ['logo_storage_bytes', 209715201],
            'logo_institution_reserve_bytes too large'        => ['logo_institution_reserve_bytes', 209453056],
            'logo_discovery_batch of zero'                    => ['logo_discovery_batch', 0],
            'logo_tombstone_days of zero'                     => ['logo_tombstone_days', 0],
        ];
    }

    #[DataProvider('badLogoSettings')]
    #[Test]
    public function booting_with_a_logo_setting_outside_its_bounds_throws_and_names_the_key(string $key, mixed $value): void
    {
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function badOnDemandSettings(): array
    {
        return [
            'bank_fetch_check_minutes empty'                  => ['bank_fetch_check_minutes', []],
            'bank_fetch_check_minutes with six entries'       => ['bank_fetch_check_minutes', [1, 1, 1, 1, 1, 1]],
            'bank_fetch_check_minutes with an entry of zero'  => ['bank_fetch_check_minutes', [1, 0, 3]],
            'bank_fetch_check_minutes summing to 31'          => ['bank_fetch_check_minutes', [10, 10, 11]],
            'bank_fetch_margin_minutes of zero'               => ['bank_fetch_margin_minutes', 0],
            'bank_fetch_min_interval_minutes below ladder plus margin' => ['bank_fetch_min_interval_minutes', 19],
            'bank_fetch_http_timeout_seconds of zero'         => ['bank_fetch_http_timeout_seconds', 0],
            'bank_fetch_http_timeout_seconds of 31'           => ['bank_fetch_http_timeout_seconds', 31],
            'balance_min_interval_minutes of zero'            => ['balance_min_interval_minutes', 0],
            'balance_progress_limit_seconds below timeouts plus 25' => ['balance_progress_limit_seconds', 89],
            'balance_http_timeout_seconds of 9'               => ['balance_http_timeout_seconds', 9],
            'on_demand_unavailable_hours of 23'               => ['on_demand_unavailable_hours', 23],
        ];
    }

    #[DataProvider('badOnDemandSettings')]
    #[Test]
    public function booting_with_an_on_demand_setting_outside_its_bounds_throws_and_names_the_key(string $key, mixed $value): void
    {
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    #[Test]
    public function the_on_demand_boundaries_themselves_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->assertSame(5, config('plaid-integration.bank_fetch_margin_minutes'), 'premise: the other on-demand keys exist at their defaults');

        // The edge of each guarded range is accepted; one step beyond is refused above.
        config([
            'plaid-integration.bank_fetch_check_minutes'            => [10, 10, 10],
            'plaid-integration.bank_fetch_min_interval_minutes'     => 35,
            'plaid-integration.bank_fetch_http_timeout_seconds'     => 30,
            'plaid-integration.balance_http_timeout_seconds'        => 10,
            'plaid-integration.balance_http_connect_timeout_seconds' => 5,
            'plaid-integration.balance_progress_limit_seconds'      => 40,
            'plaid-integration.on_demand_unavailable_hours'         => 24,
        ]);

        $provider->boot();

        $this->addToAssertionCount(1);
        $this->assertSame([10, 10, 10], config('plaid-integration.bank_fetch_check_minutes'), 'premise: the override reached the guard');
    }

    /** @return array<string, array{0: string, 1: mixed, 2?: array<string, mixed>}> key, bad value, other settings to set first */
    public static function badRecurringSettings(): array
    {
        return [
            'recurring_min_interval_minutes of 59'              => ['recurring_min_interval_minutes', 59],
            'recurring_daily_check_hours of 0'                  => ['recurring_daily_check_hours', 0],
            'recurring_daily_check_hours of 25'                 => ['recurring_daily_check_hours', 25],
            'recurring_daily_check_hours below the interval'    => ['recurring_daily_check_hours', 2, ['recurring_min_interval_minutes' => 180]],
            'recurring_unavailable_hours of 23'                 => ['recurring_unavailable_hours', 23],
            'recurring_calls_per_run of 0'                      => ['recurring_calls_per_run', 0],
            'recurring_run_seconds of 300'                      => ['recurring_run_seconds', 300],
            'recurring_mutex_minutes of 0'                      => ['recurring_mutex_minutes', 0],
            'recurring_http_timeout_seconds of 0'               => ['recurring_http_timeout_seconds', 0],
            'recurring_http_timeout_seconds of 61'              => ['recurring_http_timeout_seconds', 61],
            'recurring_http_connect_timeout_seconds of 0'       => ['recurring_http_connect_timeout_seconds', 0],
            'recurring_http_connect_timeout_seconds above the timeout' => ['recurring_http_connect_timeout_seconds', 31, ['recurring_http_timeout_seconds' => 30]],
        ];
    }

    #[DataProvider('badRecurringSettings')]
    #[Test]
    public function booting_with_a_recurring_setting_outside_its_bounds_throws_and_names_the_key(string $key, mixed $value, array $others = []): void
    {
        $this->assertSame(60, config('plaid-integration.recurring_min_interval_minutes'), 'premise: the recurring settings exist at their defaults');
        foreach ($others as $other => $otherValue) {
            config(['plaid-integration.'.$other => $otherValue]);
        }
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    #[Test]
    public function the_recurring_boundaries_themselves_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertSame(60, config('plaid-integration.recurring_min_interval_minutes'), 'premise: the recurring settings exist at their defaults');

        // The low edge of each guarded range is accepted; one step below is refused above.
        config([
            'plaid-integration.recurring_min_interval_minutes'         => 60,
            'plaid-integration.recurring_daily_check_hours'           => 1,
            'plaid-integration.recurring_unavailable_hours'           => 24,
            'plaid-integration.recurring_calls_per_run'               => 1,
            'plaid-integration.recurring_run_seconds'                 => 299,
            'plaid-integration.recurring_mutex_minutes'               => 1,
            'plaid-integration.recurring_http_timeout_seconds'        => 1,
            'plaid-integration.recurring_http_connect_timeout_seconds' => 1,
        ]);
        $provider->boot();

        // The high edge, and the daily check equal to the interval in hours.
        config([
            'plaid-integration.recurring_min_interval_minutes'         => 120,
            'plaid-integration.recurring_daily_check_hours'           => 2,
            'plaid-integration.recurring_http_timeout_seconds'        => 60,
            'plaid-integration.recurring_http_connect_timeout_seconds' => 60,
        ]);
        $provider->boot();
        config([
            'plaid-integration.recurring_min_interval_minutes'         => 1440,
            'plaid-integration.recurring_daily_check_hours'           => 24,
        ]);
        $provider->boot();

        $this->addToAssertionCount(1);
        $this->assertSame(1440, config('plaid-integration.recurring_min_interval_minutes'), 'premise: the override reached the guard');
    }

    #[Test]
    public function the_defaults_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $provider->boot();

        $this->assertSame(12, config('plaid-integration.health_check_hours'));
        $this->assertSame(24, config('plaid-integration.institution_check_hours'));
        $this->assertSame(45, config('plaid-integration.health_run_seconds'));
        $this->assertSame(13, config('plaid-integration.consent_awaiting_check_hours'));

        // Spec 141 (data-model §6): the logo settings and their defaults.
        $this->assertSame(config('plaid-integration.queue'), config('plaid-integration.logo_queue'));
        $this->assertSame(10, config('plaid-integration.logo_fetch_seconds'));
        $this->assertSame(5, config('plaid-integration.logo_connect_seconds'));
        $this->assertSame(30, config('plaid-integration.logo_job_timeout'));
        $this->assertSame(262144, config('plaid-integration.logo_max_bytes'));
        $this->assertSame(1024, config('plaid-integration.logo_max_dimension'));
        $this->assertSame(3, config('plaid-integration.logo_max_redirects'));
        $this->assertSame(5, config('plaid-integration.logo_max_attempts'));
        $this->assertSame(6, config('plaid-integration.logo_retry_hours'));
        $this->assertSame(209715200, config('plaid-integration.logo_storage_bytes'));
        $this->assertSame(16777216, config('plaid-integration.logo_institution_reserve_bytes'));
        $this->assertSame(500, config('plaid-integration.logo_discovery_batch'));
        $this->assertSame(90, config('plaid-integration.logo_tombstone_days'));
        $this->assertSame(5, config('plaid-integration.logo_tend_mutex_minutes'));

        // Spec 142 (data-model §Config): the on-demand settings and their defaults.
        $this->assertSame([1, 2, 3, 4, 5], config('plaid-integration.bank_fetch_check_minutes'));
        $this->assertSame(5, config('plaid-integration.bank_fetch_margin_minutes'));
        $this->assertSame(30, config('plaid-integration.bank_fetch_min_interval_minutes'));
        $this->assertSame(10, config('plaid-integration.bank_fetch_http_timeout_seconds'));
        $this->assertSame(5, config('plaid-integration.bank_fetch_http_connect_timeout_seconds'));
        $this->assertSame(5, config('plaid-integration.balance_min_interval_minutes'));
        $this->assertSame(120, config('plaid-integration.balance_progress_limit_seconds'));
        $this->assertSame(60, config('plaid-integration.balance_http_timeout_seconds'));
        $this->assertSame(5, config('plaid-integration.balance_http_connect_timeout_seconds'));
        $this->assertSame(24, config('plaid-integration.on_demand_unavailable_hours'));
        $this->assertSame(
            (string) env('PLAID_BALANCE_QUEUE', env('PLAID_QUEUE', 'default')),
            config('plaid-integration.balance_queue'),
            'PLAID_BALANCE_QUEUE, then PLAID_QUEUE, then default'
        );

        // Spec 143 (data-model §Configuration): the recurring settings and their defaults.
        $this->assertSame(60, config('plaid-integration.recurring_min_interval_minutes'));
        $this->assertSame(24, config('plaid-integration.recurring_daily_check_hours'));
        $this->assertSame(24, config('plaid-integration.recurring_unavailable_hours'));
        $this->assertSame(10, config('plaid-integration.recurring_calls_per_run'));
        $this->assertSame(45, config('plaid-integration.recurring_run_seconds'));
        $this->assertSame(10, config('plaid-integration.recurring_mutex_minutes'));
        $this->assertSame(30, config('plaid-integration.recurring_http_timeout_seconds'));
        $this->assertSame(10, config('plaid-integration.recurring_http_connect_timeout_seconds'));

        // The liability settings and their defaults.
        $this->assertSame(24, config('plaid-integration.liabilities_check_hours'));
        $this->assertSame(60, config('plaid-integration.liabilities_min_interval_minutes'));
        $this->assertSame(4, config('plaid-integration.liabilities_max_requests_per_day'));
        $this->assertSame(24, config('plaid-integration.liabilities_plan_unavailable_hours'));
        $this->assertSame(7, config('plaid-integration.liabilities_institution_unavailable_days'));
        $this->assertSame(10, config('plaid-integration.liabilities_calls_per_run'));
        $this->assertSame(45, config('plaid-integration.liabilities_run_seconds'));
        $this->assertSame(10, config('plaid-integration.liabilities_mutex_minutes'));
        $this->assertSame(30, config('plaid-integration.liabilities_http_timeout_seconds'));
        $this->assertSame(10, config('plaid-integration.liabilities_http_connect_timeout_seconds'));
        $this->assertSame(240, config('plaid-integration.consent_step_window_minutes'));
        $this->assertSame(30, config('plaid-integration.consent_confirm_busy_seconds'));
        $this->assertTrue(config('plaid-integration.liabilities_on_new_links'), 'a PHP boolean, true until the person check on billing says otherwise');
    }

    /** @return array<string, array{0: string, 1: mixed, 2?: array<string, mixed>}> key, bad value, other settings to set first */
    public static function badLiabilitySettings(): array
    {
        return [
            'liabilities_check_hours of 23'                      => ['liabilities_check_hours', 23],
            'liabilities_min_interval_minutes of 59'             => ['liabilities_min_interval_minutes', 59],
            'liabilities_max_requests_per_day of 0'              => ['liabilities_max_requests_per_day', 0],
            'liabilities_max_requests_per_day of 5'              => ['liabilities_max_requests_per_day', 5],
            'liabilities_plan_unavailable_hours of 23'           => ['liabilities_plan_unavailable_hours', 23],
            'liabilities_institution_unavailable_days of 6'      => ['liabilities_institution_unavailable_days', 6],
            'liabilities_calls_per_run of 0'                     => ['liabilities_calls_per_run', 0],
            'liabilities_run_seconds of 300'                     => ['liabilities_run_seconds', 300],
            'liabilities_mutex_minutes of 0'                     => ['liabilities_mutex_minutes', 0],
            'liabilities_http_timeout_seconds of 0'              => ['liabilities_http_timeout_seconds', 0],
            'liabilities_http_timeout_seconds of 61'             => ['liabilities_http_timeout_seconds', 61],
            'liabilities_http_connect_timeout_seconds of 0'      => ['liabilities_http_connect_timeout_seconds', 0],
            'liabilities_http_connect_timeout_seconds above the timeout' => ['liabilities_http_connect_timeout_seconds', 31, ['liabilities_http_timeout_seconds' => 30]],
            'consent_step_window_minutes of 0'                   => ['consent_step_window_minutes', 0],
            'consent_step_window_minutes of 241'                 => ['consent_step_window_minutes', 241],
            'consent_confirm_busy_seconds below the health timeouts plus five' => ['consent_confirm_busy_seconds', 19, ['health_http_timeout_seconds' => 10, 'health_http_connect_timeout_seconds' => 5]],
            'liabilities_on_new_links as the string true'        => ['liabilities_on_new_links', 'true'],
            'liabilities_on_new_links as the integer 1'          => ['liabilities_on_new_links', 1],
            'liabilities_on_new_links as null'                   => ['liabilities_on_new_links', null],
        ];
    }

    #[DataProvider('badLiabilitySettings')]
    #[Test]
    public function booting_with_a_liability_setting_outside_its_bounds_throws_and_names_the_key(string $key, mixed $value, array $others = []): void
    {
        $this->assertSame(24, config('plaid-integration.liabilities_check_hours'), 'premise: the liability settings exist at their defaults');
        foreach ($others as $other => $otherValue) {
            config(['plaid-integration.'.$other => $otherValue]);
        }
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    #[Test]
    public function the_liability_boundaries_themselves_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertSame(24, config('plaid-integration.liabilities_check_hours'), 'premise: the liability settings exist at their defaults');

        // The low edge of each guarded range is accepted; one step beyond is refused above.
        config([
            'plaid-integration.liabilities_check_hours'                  => 24,
            'plaid-integration.liabilities_min_interval_minutes'         => 60,
            'plaid-integration.liabilities_max_requests_per_day'         => 1,
            'plaid-integration.liabilities_plan_unavailable_hours'       => 24,
            'plaid-integration.liabilities_institution_unavailable_days' => 7,
            'plaid-integration.liabilities_calls_per_run'                => 1,
            'plaid-integration.liabilities_run_seconds'                  => 299,
            'plaid-integration.liabilities_mutex_minutes'                => 1,
            'plaid-integration.liabilities_http_timeout_seconds'         => 1,
            'plaid-integration.liabilities_http_connect_timeout_seconds' => 1,
            'plaid-integration.consent_step_window_minutes'              => 1,
            'plaid-integration.consent_confirm_busy_seconds'             => 20,
        ]);
        $provider->boot();

        // The high edge.
        config([
            'plaid-integration.liabilities_max_requests_per_day'         => 4,
            'plaid-integration.liabilities_http_timeout_seconds'         => 60,
            'plaid-integration.liabilities_http_connect_timeout_seconds' => 60,
            'plaid-integration.consent_step_window_minutes'              => 240,
        ]);
        $provider->boot();

        $this->addToAssertionCount(1);
        $this->assertSame(60, config('plaid-integration.liabilities_http_connect_timeout_seconds'), 'premise: the override reached the guard');
    }

    #[Test]
    public function both_boolean_values_of_the_new_link_switch_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertTrue(config('plaid-integration.liabilities_on_new_links'), 'premise: the key exists');

        foreach ([true, false] as $value) {
            config(['plaid-integration.liabilities_on_new_links' => $value]);
            $provider->boot();
            $this->assertSame($value, config('plaid-integration.liabilities_on_new_links'), 'the override reached the guard');
        }

        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{0: string, 1: mixed, 2?: array<string, mixed>}> key, bad value, other settings to set first */
    public static function badInvestmentSettings(): array
    {
        return [
            'investments_check_hours of 23'                       => ['investments_check_hours', 23],
            'investments_min_interval_minutes of 59'              => ['investments_min_interval_minutes', 59],
            'investments_max_requests_per_day of 0'               => ['investments_max_requests_per_day', 0],
            'investments_max_requests_per_day of 5'               => ['investments_max_requests_per_day', 5],
            'investments_plan_unavailable_hours of 23'            => ['investments_plan_unavailable_hours', 23],
            'investments_institution_unavailable_days of 6'       => ['investments_institution_unavailable_days', 6],
            'investments_history_months of 0'                     => ['investments_history_months', 0],
            'investments_history_months of 25'                    => ['investments_history_months', 25],
            'investments_read_overlap_days of 6'                  => ['investments_read_overlap_days', 6],
            'investments_history_settle_days of 0'                => ['investments_history_settle_days', 0],
            'investments_full_read_days of 29'                    => ['investments_full_read_days', 29],
            'investments_page_size of 0'                          => ['investments_page_size', 0],
            'investments_page_size of 501'                        => ['investments_page_size', 501],
            'investments_pages_per_check of 0'                    => ['investments_pages_per_check', 0],
            'investments_calls_per_run of 1'                      => ['investments_calls_per_run', 1],
            'investments_run_seconds of 0'                        => ['investments_run_seconds', 0],
            'investments_run_seconds of 281'                      => ['investments_run_seconds', 281],
            'investments_mutex_minutes below the run and timeouts' => ['investments_mutex_minutes', 6, ['investments_run_seconds' => 240, 'investments_transactions_timeout_seconds' => 150, 'investments_http_connect_timeout_seconds' => 10]],
            'investments_mutex_minutes of 0'                      => ['investments_mutex_minutes', 0],
            'investments_holdings_timeout_seconds of 0'           => ['investments_holdings_timeout_seconds', 0],
            'investments_holdings_timeout_seconds of 61'          => ['investments_holdings_timeout_seconds', 61],
            'investments_transactions_timeout_seconds of 29'      => ['investments_transactions_timeout_seconds', 29],
            'investments_transactions_timeout_seconds of 301'     => ['investments_transactions_timeout_seconds', 301],
            'investments_http_connect_timeout_seconds of 0'       => ['investments_http_connect_timeout_seconds', 0],
            'investments_http_connect_timeout_seconds above the smaller timeout' => ['investments_http_connect_timeout_seconds', 31, ['investments_holdings_timeout_seconds' => 30, 'investments_transactions_timeout_seconds' => 150]],
            'investments_on_new_links as the string true'         => ['investments_on_new_links', 'true'],
            'investments_on_new_links as the integer 1'           => ['investments_on_new_links', 1],
            'investments_on_new_links as null'                    => ['investments_on_new_links', null],
        ];
    }

    #[DataProvider('badInvestmentSettings')]
    #[Test]
    public function booting_with_an_investment_setting_outside_its_bounds_throws_and_names_the_key(string $key, mixed $value, array $others = []): void
    {
        $this->assertSame(24, config('plaid-integration.investments_check_hours'), 'premise: the investment settings exist at their defaults');
        foreach ($others as $other => $otherValue) {
            config(['plaid-integration.'.$other => $otherValue]);
        }
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    #[Test]
    public function the_investment_settings_exist_at_their_defaults(): void
    {
        $expected = [
            'investments_check_hours'                  => 24,
            'investments_min_interval_minutes'         => 60,
            'investments_max_requests_per_day'         => 4,
            'investments_plan_unavailable_hours'       => 24,
            'investments_institution_unavailable_days' => 7,
            'investments_history_months'               => 24,
            'investments_read_overlap_days'            => 30,
            'investments_history_settle_days'          => 7,
            'investments_full_read_days'               => 30,
            'investments_page_size'                    => 500,
            'investments_pages_per_check'              => 20,
            'investments_calls_per_run'                => 30,
            'investments_run_seconds'                  => 240,
            'investments_mutex_minutes'                => 10,
            'investments_holdings_timeout_seconds'     => 30,
            'investments_transactions_timeout_seconds' => 150,
            'investments_http_connect_timeout_seconds' => 10,
        ];
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, config('plaid-integration'), "{$key} is a configuration key");
            $this->assertSame($value, config('plaid-integration.'.$key), $key);
        }
    }

    #[Test]
    public function the_investment_boundaries_themselves_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertSame(24, config('plaid-integration.investments_check_hours'), 'premise: the investment settings exist at their defaults');

        // The low edge of each guarded range is accepted; one step beyond is refused above.
        config([
            'plaid-integration.investments_check_hours'                  => 24,
            'plaid-integration.investments_min_interval_minutes'         => 60,
            'plaid-integration.investments_max_requests_per_day'         => 1,
            'plaid-integration.investments_plan_unavailable_hours'       => 24,
            'plaid-integration.investments_institution_unavailable_days' => 7,
            'plaid-integration.investments_history_months'               => 1,
            'plaid-integration.investments_read_overlap_days'            => 7,
            'plaid-integration.investments_history_settle_days'          => 1,
            'plaid-integration.investments_full_read_days'               => 30,
            'plaid-integration.investments_page_size'                    => 1,
            'plaid-integration.investments_pages_per_check'              => 1,
            'plaid-integration.investments_calls_per_run'                => 2,
            'plaid-integration.investments_run_seconds'                  => 1,
            'plaid-integration.investments_holdings_timeout_seconds'     => 1,
            'plaid-integration.investments_transactions_timeout_seconds' => 30,
            'plaid-integration.investments_http_connect_timeout_seconds' => 1,
            'plaid-integration.investments_mutex_minutes'                => 1,
        ]);
        $provider->boot();

        // The high edge; the mutex must cover (240 + 300 + 60) / 60 = 10 minutes.
        config([
            'plaid-integration.investments_max_requests_per_day'         => 4,
            'plaid-integration.investments_history_months'               => 24,
            'plaid-integration.investments_page_size'                    => 500,
            'plaid-integration.investments_run_seconds'                  => 280,
            'plaid-integration.investments_holdings_timeout_seconds'     => 60,
            'plaid-integration.investments_transactions_timeout_seconds' => 300,
            'plaid-integration.investments_http_connect_timeout_seconds' => 60,
            'plaid-integration.investments_mutex_minutes'                => 11,
        ]);
        $provider->boot();

        $this->addToAssertionCount(1);
        $this->assertSame(60, config('plaid-integration.investments_http_connect_timeout_seconds'), 'premise: the override reached the guard');
    }

    #[Test]
    public function both_boolean_values_of_the_investments_switch_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertSame(24, config('plaid-integration.investments_check_hours'), 'premise: the investment settings exist');

        foreach ([true, false] as $value) {
            config(['plaid-integration.investments_on_new_links' => $value]);
            $provider->boot();
            $this->assertSame($value, config('plaid-integration.investments_on_new_links'), 'the override reached the guard');
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_shipped_investments_switch_is_on(): void
    {
        // The suite starts with the switch off, so the shipped default is read from the file itself.
        $shipped = require dirname(__DIR__, 3).'/config/plaid-integration.php';

        $this->assertIsArray($shipped);
        $this->assertArrayHasKey('investments_on_new_links', $shipped, 'the key ships in the package configuration');
        $this->assertTrue($shipped['investments_on_new_links'], 'a PHP boolean, on from deployment');
        $this->assertFalse(config('plaid-integration.investments_on_new_links'), 'premise: the suite baseline is off');
    }

    #[Test]
    public function the_package_still_has_exactly_twenty_routes_all_behind_auth(): void
    {
        $routes = array_filter(
            iterator_to_array(Route::getRoutes()),
            fn ($route) => str_contains($route->uri(), 'plaid-integration')
        );

        $this->assertCount(20, $routes);
        $uris = array_map(fn ($route) => $route->uri(), array_values($routes));
        foreach (['investments', 'investments/transactions', 'statements', 'statements/{statement}/document'] as $suffix) {
            $matching = array_filter($uris, fn (string $uri) => str_ends_with($uri, '/plaid-integration/'.$suffix));
            $this->assertCount(1, $matching, "the route GET {$suffix} is the one new route of its name");
        }
        foreach ($routes as $route) {
            $this->assertContains('auth:api', $route->gatherMiddleware(), $route->uri().' requires auth:api');
        }

        $logos = array_values(array_filter($routes, fn ($route) => str_ends_with($route->uri(), '/logos/{id}')));
        $this->assertCount(1, $logos, 'the one logo route');
        $middleware = $logos[0]->gatherMiddleware();
        $answersJson = array_search(\ClarionApp\PlaidIntegration\Http\Middleware\AnswersJson::class, $middleware, true);
        $auth = array_search('auth:api', $middleware, true);
        $this->assertNotFalse($answersJson, 'the logo route answers JSON to an unauthenticated request');
        $this->assertNotFalse($auth);
        $this->assertLessThan($auth, $answersJson, 'AnswersJson runs before auth:api (research R10)');

        $documents = array_values(array_filter($routes, fn ($route) => str_ends_with($route->uri(), '/statements/{statement}/document')));
        $this->assertCount(1, $documents, 'the one statement document route');
        $middleware = $documents[0]->gatherMiddleware();
        $answersJson = array_search(\ClarionApp\PlaidIntegration\Http\Middleware\AnswersJson::class, $middleware, true);
        $auth = array_search('auth:api', $middleware, true);
        $this->assertNotFalse($answersJson, 'the document route answers JSON to an unauthenticated request');
        $this->assertNotFalse($auth);
        $this->assertLessThan($auth, $answersJson, 'AnswersJson runs before auth:api');
    }

    // ---- Statements boot guards ----

    /** @return array<string, array{0: string, 1: mixed, 2?: array<string, mixed>}> key, bad value, other settings to set first */
    public static function badStatementSettings(): array
    {
        return [
            'statements_history_months of 0'                       => ['statements_history_months', 0],
            'statements_history_months of 25'                      => ['statements_history_months', 25],
            'statements_check_hours of 23'                         => ['statements_check_hours', 23],
            'statements_min_interval_minutes of 59'                => ['statements_min_interval_minutes', 59],
            'statements_max_requests_per_day of 0'                 => ['statements_max_requests_per_day', 0],
            'statements_max_requests_per_day of 5'                 => ['statements_max_requests_per_day', 5],
            'statements_plan_unavailable_hours of 23'              => ['statements_plan_unavailable_hours', 23],
            'statements_institution_unavailable_days of 6'         => ['statements_institution_unavailable_days', 6],
            'statements_refresh_after_days of 19'                  => ['statements_refresh_after_days', 19],
            'statements_refresh_after_days of 61'                  => ['statements_refresh_after_days', 61],
            'statements_refresh_window_days of 30'                 => ['statements_refresh_window_days', 30],
            'statements_refresh_window_days of 731'                => ['statements_refresh_window_days', 731],
            'statements_refresh_unavailable_days of 6'             => ['statements_refresh_unavailable_days', 6],
            'statements_calls_per_run of 1'                        => ['statements_calls_per_run', 1],
            'statements_run_seconds of 0'                          => ['statements_run_seconds', 0],
            'statements_run_seconds of 51'                         => ['statements_run_seconds', 51],
            'statements_mutex_minutes of 1'                        => ['statements_mutex_minutes', 1],
            'statements_list_timeout_seconds of 0'                 => ['statements_list_timeout_seconds', 0],
            'statements_list_timeout_seconds of 61'                => ['statements_list_timeout_seconds', 61],
            'statements_refresh_timeout_seconds of 0'              => ['statements_refresh_timeout_seconds', 0],
            'statements_refresh_timeout_seconds of 61'             => ['statements_refresh_timeout_seconds', 61],
            'statements_download_timeout_seconds of 9'             => ['statements_download_timeout_seconds', 9],
            'statements_download_timeout_seconds of 241'           => ['statements_download_timeout_seconds', 241],
            'statements_http_connect_timeout_seconds of 0'         => ['statements_http_connect_timeout_seconds', 0],
            'statements_http_connect_timeout_seconds above the smallest timeout' => ['statements_http_connect_timeout_seconds', 31, ['statements_list_timeout_seconds' => 30, 'statements_refresh_timeout_seconds' => 40]],
            'statements_download_job_timeout equal to download + connect + 10' => ['statements_download_job_timeout', 110, ['statements_download_timeout_seconds' => 90, 'statements_http_connect_timeout_seconds' => 10]],
            'statements_download_job_timeout of 109'               => ['statements_download_job_timeout', 109],
            'statements_queue as the empty string'                 => ['statements_queue', ''],
            'statements_max_document_bytes of 1048575'             => ['statements_max_document_bytes', 1048575],
            'statements_max_document_bytes of 104857601'           => ['statements_max_document_bytes', 104857601],
            'statements_storage_bytes below the document cap'      => ['statements_storage_bytes', 26214399, ['statements_max_document_bytes' => 26214400]],
            'statements_path relative'                             => ['statements_path', 'storage/statements'],
            'statements_path inside the public directory'          => ['statements_path', '__PUBLIC__/statements'],
            'statements_path inside storage/app/public'            => ['statements_path', '__STORAGE_PUBLIC__/statements'],
            'statements_download_retry_minutes of 59'              => ['statements_download_retry_minutes', 59],
            'statements_download_early_attempts of 0'              => ['statements_download_early_attempts', 0],
            'statements_download_early_attempts of 4'              => ['statements_download_early_attempts', 4],
            'statements_download_late_days of 6'                   => ['statements_download_late_days', 6],
            'statements_orphan_minutes below the job timeout plus five' => ['statements_orphan_minutes', 6, ['statements_download_job_timeout' => 120]],
            'statements_on_new_links as the string true'           => ['statements_on_new_links', 'true'],
            'statements_on_new_links as the integer 1'             => ['statements_on_new_links', 1],
            'statements_on_new_links as null'                      => ['statements_on_new_links', null],
            'statements_verify_content_hash as the string true'    => ['statements_verify_content_hash', 'true'],
            'statements_verify_content_hash as the integer 1'      => ['statements_verify_content_hash', 1],
            'statements_verify_content_hash as null'               => ['statements_verify_content_hash', null],
        ];
    }

    #[DataProvider('badStatementSettings')]
    #[Test]
    public function booting_with_a_statements_setting_outside_its_bounds_throws_and_names_the_key(string $key, mixed $value, array $others = []): void
    {
        $this->assertSame(24, config('plaid-integration.statements_check_hours'), 'premise: the statements settings exist at their defaults');
        foreach ($others as $other => $otherValue) {
            config(['plaid-integration.'.$other => $otherValue]);
        }
        $value = match ($value) {
            '__PUBLIC__/statements'         => public_path('statements'),
            '__STORAGE_PUBLIC__/statements' => storage_path('app/public/statements'),
            default                         => $value,
        };
        config(['plaid-integration.'.$key => $value]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($key);

        $provider->boot();
    }

    #[Test]
    public function the_statements_settings_exist_at_their_defaults(): void
    {
        $expected = [
            'statements_verify_content_hash'           => true,
            'statements_history_months'                => 24,
            'statements_check_hours'                   => 24,
            'statements_min_interval_minutes'          => 60,
            'statements_max_requests_per_day'          => 4,
            'statements_plan_unavailable_hours'        => 24,
            'statements_institution_unavailable_days'  => 7,
            'statements_refresh_after_days'            => 25,
            'statements_refresh_window_days'           => 62,
            'statements_refresh_unavailable_days'      => 7,
            'statements_calls_per_run'                 => 20,
            'statements_run_seconds'                   => 45,
            'statements_mutex_minutes'                 => 10,
            'statements_list_timeout_seconds'          => 30,
            'statements_refresh_timeout_seconds'       => 30,
            'statements_download_timeout_seconds'      => 90,
            'statements_http_connect_timeout_seconds'  => 10,
            'statements_download_job_timeout'          => 120,
            'statements_queue'                         => 'default',
            'statements_max_document_bytes'            => 26214400,
            'statements_storage_bytes'                 => 5368709120,
            'statements_download_retry_minutes'        => 60,
            'statements_download_early_attempts'       => 3,
            'statements_download_late_days'            => 7,
            'statements_orphan_minutes'                => 30,
        ];
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, config('plaid-integration'), "{$key} is a configuration key");
            $this->assertSame($value, config('plaid-integration.'.$key), $key);
        }
    }

    #[Test]
    public function the_statement_boundaries_themselves_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertSame(24, config('plaid-integration.statements_check_hours'), 'premise: the statements settings exist at their defaults');

        // The low edge of each guarded range is accepted; one step beyond is refused above.
        config([
            'plaid-integration.statements_history_months'               => 1,
            'plaid-integration.statements_check_hours'                  => 24,
            'plaid-integration.statements_min_interval_minutes'         => 60,
            'plaid-integration.statements_max_requests_per_day'         => 1,
            'plaid-integration.statements_plan_unavailable_hours'       => 24,
            'plaid-integration.statements_institution_unavailable_days' => 7,
            'plaid-integration.statements_refresh_after_days'           => 20,
            'plaid-integration.statements_refresh_window_days'          => 31,
            'plaid-integration.statements_refresh_unavailable_days'     => 7,
            'plaid-integration.statements_calls_per_run'                => 2,
            'plaid-integration.statements_run_seconds'                  => 1,
            'plaid-integration.statements_mutex_minutes'                => 2,
            'plaid-integration.statements_list_timeout_seconds'         => 1,
            'plaid-integration.statements_refresh_timeout_seconds'      => 1,
            'plaid-integration.statements_download_timeout_seconds'     => 10,
            'plaid-integration.statements_http_connect_timeout_seconds' => 1,
            'plaid-integration.statements_download_job_timeout'         => 22,
            'plaid-integration.statements_queue'                        => 'q',
            'plaid-integration.statements_max_document_bytes'           => 1048576,
            'plaid-integration.statements_storage_bytes'                => 1048576,
            'plaid-integration.statements_download_retry_minutes'       => 60,
            'plaid-integration.statements_download_early_attempts'      => 1,
            'plaid-integration.statements_download_late_days'           => 7,
            'plaid-integration.statements_orphan_minutes'               => 6,
        ]);
        $provider->boot();

        // The high edge.
        config([
            'plaid-integration.statements_history_months'               => 24,
            'plaid-integration.statements_max_requests_per_day'         => 4,
            'plaid-integration.statements_refresh_after_days'           => 60,
            'plaid-integration.statements_refresh_window_days'          => 730,
            'plaid-integration.statements_run_seconds'                  => 50,
            'plaid-integration.statements_list_timeout_seconds'         => 60,
            'plaid-integration.statements_refresh_timeout_seconds'      => 60,
            'plaid-integration.statements_download_timeout_seconds'     => 240,
            'plaid-integration.statements_http_connect_timeout_seconds' => 60,
            'plaid-integration.statements_download_job_timeout'         => 311,
            'plaid-integration.statements_max_document_bytes'           => 104857600,
            'plaid-integration.statements_storage_bytes'                => 104857600,
            'plaid-integration.statements_download_early_attempts'      => 3,
            'plaid-integration.statements_orphan_minutes'               => 11,
        ]);
        $provider->boot();

        $this->addToAssertionCount(1);
        $this->assertSame(60, config('plaid-integration.statements_http_connect_timeout_seconds'), 'premise: the override reached the guard');
    }

    #[Test]
    public function both_boolean_values_of_the_statements_switches_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertSame(24, config('plaid-integration.statements_check_hours'), 'premise: the statements settings exist');

        foreach (['statements_on_new_links', 'statements_verify_content_hash'] as $key) {
            foreach ([true, false] as $value) {
                config(['plaid-integration.'.$key => $value]);
                $provider->boot();
                $this->assertSame($value, config('plaid-integration.'.$key), "{$key}: the override reached the guard");
            }
        }

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_shipped_statements_switch_is_on(): void
    {
        // The suite starts with the switch off, so the shipped default is read from the file itself.
        $shipped = require dirname(__DIR__, 3).'/config/plaid-integration.php';

        $this->assertIsArray($shipped);
        $this->assertArrayHasKey('statements_on_new_links', $shipped, 'the key ships in the package configuration');
        $this->assertTrue($shipped['statements_on_new_links'], 'a PHP boolean, on from deployment');
        $this->assertFalse(config('plaid-integration.statements_on_new_links'), 'premise: the suite baseline is off');
    }

    #[Test]
    public function the_shipped_hash_check_is_on(): void
    {
        $shipped = require dirname(__DIR__, 3).'/config/plaid-integration.php';

        $this->assertIsArray($shipped);
        $this->assertArrayHasKey('statements_verify_content_hash', $shipped, 'the key ships in the package configuration');
        $this->assertTrue($shipped['statements_verify_content_hash'], 'a PHP boolean, on from deployment');
    }

    #[Test]
    public function the_shipped_statements_path_is_storage_app_plaid_statements(): void
    {
        $shipped = require dirname(__DIR__, 3).'/config/plaid-integration.php';

        $this->assertIsArray($shipped);
        $this->assertArrayHasKey('statements_path', $shipped, 'the key ships in the package configuration');
        $this->assertSame(storage_path('app/plaid-statements'), $shipped['statements_path']);
        $this->assertNotSame($shipped['statements_path'], config('plaid-integration.statements_path'), 'premise: each test has its own temporary directory');
    }
}
