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
    }

    #[Test]
    public function the_package_still_has_exactly_twelve_routes_all_behind_auth(): void
    {
        $routes = array_filter(
            iterator_to_array(Route::getRoutes()),
            fn ($route) => str_contains($route->uri(), 'plaid-integration')
        );

        $this->assertCount(12, $routes);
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
    }
}
