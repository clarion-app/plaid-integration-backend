<?php

namespace Tests\Support;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

/**
 * The package's scheduled events as recorded on Laravel 11 in
 * tests/Fixtures/upgrade/schedule.json, and the same events as the resolved
 * Schedule holds them now, so an event that is missing, added, reordered or
 * registered differently shows up as a difference.
 *
 * Mutexes are looked up under the default cache store's own prefix, never a
 * prefix written here: the harness's default prefix differs between
 * framework lines.
 */
trait ScheduleFixtureEvents
{
    /** @return list<array<string, mixed>> the recorded events, in registration order */
    private static function recordedEvents(): array
    {
        return UpgradeFixtures::load('schedule.json')['events'];
    }

    /** @return array<string, mixed> the recorded event of the given artisan command */
    private static function recordedEvent(string $command): array
    {
        foreach (self::recordedEvents() as $entry) {
            if ($entry['command'] === $command) {
                return $entry;
            }
        }

        throw new \RuntimeException("{$command} is not in schedule.json");
    }

    /**
     * The package's events on the resolved Schedule, in registration order,
     * described with the fields schedule.json records.
     *
     * @return list<array<string, mixed>>
     */
    private function resolvedPlaidEvents(): array
    {
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $line = Event::normalizeCommand((string) $event->command);
            if (!str_starts_with($line, 'php artisan plaid:')) {
                continue;
            }
            $events[] = [
                'command_line' => $line,
                'expires_at' => $event->expiresAt,
                'expression' => $event->expression,
                'mutex_name' => $event->mutexName(),
                'on_one_server' => $event->onOneServer,
                'run_in_background' => $event->runInBackground,
                'without_overlapping' => $event->withoutOverlapping,
            ];
        }

        return $events;
    }

    /** The resolved Schedule's event running the recorded command line. */
    private function resolvedEvent(array $recorded): Event
    {
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (Event::normalizeCommand((string) $event->command) === $recorded['command_line']) {
                return $event;
            }
        }

        $this->fail("{$recorded['command']} is not on the schedule");
    }

    /** The key the default store keeps the event's mutex under. */
    private static function mutexKey(array $recorded): string
    {
        return Cache::store()->getPrefix().$recorded['mutex_name'];
    }
}
