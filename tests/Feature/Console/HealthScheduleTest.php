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

    #[Test]
    public function the_defaults_boot(): void
    {
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);

        $provider->boot();

        $this->assertSame(12, config('plaid-integration.health_check_hours'));
        $this->assertSame(24, config('plaid-integration.institution_check_hours'));
        $this->assertSame(45, config('plaid-integration.health_run_seconds'));
        $this->assertSame(13, config('plaid-integration.consent_awaiting_check_hours'));
    }

    #[Test]
    public function the_package_still_has_exactly_eleven_routes_all_behind_auth(): void
    {
        $routes = array_filter(
            iterator_to_array(Route::getRoutes()),
            fn ($route) => str_contains($route->uri(), 'plaid-integration')
        );

        $this->assertCount(11, $routes);
        foreach ($routes as $route) {
            $this->assertContains('auth:api', $route->gatherMiddleware(), $route->uri().' requires auth:api');
        }
    }
}
