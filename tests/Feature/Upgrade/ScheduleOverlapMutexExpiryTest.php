<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScheduleFixtureEvents;
use Tests\TestCase;

/**
 * A scheduler process killed while one of the package's commands runs leaves
 * that command's overlap mutex in the cache. Each event sets its own expiry
 * (minutes, recorded on Laravel 11 in schedule.json), so the mutex of a dead
 * run refuses the next run only until that expiry passes, and the command then
 * runs again; while the mutex is held, the next run is refused, so a live run
 * is never overlapped.
 *
 * Checked through the real Schedule events and the real mutex, as the
 * scheduler's own `schedule:run` consults them, on the two cache stores a
 * node keeps the scheduler's mutexes in: the database store (this suite's
 * default, its cache_locks table) and the file store.
 */
class ScheduleOverlapMutexExpiryTest extends TestCase
{
    use ScheduleFixtureEvents;

    /** The temporary directory the file store keeps its mutexes in, removed after the test. */
    private ?string $fileStorePath = null;

    protected function tearDown(): void
    {
        if ($this->fileStorePath !== null) {
            File::deleteDirectory($this->fileStorePath);
            $this->fileStorePath = null;
        }

        parent::tearDown();
    }

    #[Test]
    public function the_resolved_schedule_holds_exactly_the_recorded_package_events_in_order(): void
    {
        $recorded = array_map(fn (array $entry) => [
            'command_line' => $entry['command_line'],
            'expires_at' => $entry['expires_at'],
            'expression' => $entry['expression'],
            'mutex_name' => $entry['mutex_name'],
            'on_one_server' => $entry['on_one_server'],
            'run_in_background' => $entry['run_in_background'],
            'without_overlapping' => $entry['without_overlapping'],
        ], self::recordedEvents());

        $this->assertCount(7, $recorded, 'fixture sanity: schedule.json records the seven package events');
        $this->assertSame($recorded, $this->resolvedPlaidEvents(), 'the package schedules the events recorded on Laravel 11, each registered the same way');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function eventsOnNodeStores(): array
    {
        $sets = [];
        foreach (['database', 'file'] as $store) {
            foreach (self::recordedEvents() as $entry) {
                $sets["{$entry['command']} on the {$store} store"] = [$store, $entry['command']];
            }
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('eventsOnNodeStores')]
    public function a_mutex_left_by_a_killed_run_refuses_the_next_run_until_its_expiry_and_then_lets_it_run(string $store, string $command): void
    {
        $recorded = self::recordedEvent($command);
        $this->useCacheStore($store);
        $this->freezeSecond();

        $event = $this->resolvedEvent($recorded);
        $seconds = $recorded['expires_at'] * 60;
        $this->assertGreaterThan(0, $seconds, 'fixture sanity: the recorded expiry is positive');

        $this->assertTrue($event->filtersPass($this->app), 'an idle command is due');

        // A run starts and is killed: its mutex is never released.
        $this->assertTrue($event->mutex->create($event), 'the run takes the mutex');
        $this->assertMutexHeld($store, $recorded, Carbon::now()->getTimestamp() + $seconds);

        $this->assertFalse($event->filtersPass($this->app), 'while the mutex is held the next run is refused: a live run is not overlapped');

        $this->travel($seconds - 1)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'one second before the recorded expiry the next run is still refused');

        $this->travel(2)->seconds();
        $this->assertTrue($event->filtersPass($this->app), 'one second after the recorded expiry the dead run\'s mutex has lapsed and the command runs');

        $this->assertTrue($event->mutex->create($event), 'the next run takes the mutex');
        $this->assertFalse($event->filtersPass($this->app), 'and that live run is refused an overlap in turn');
    }

    /**
     * The mutex is held in the given store, under the store's own prefix and
     * the recorded mutex name.
     */
    private function assertMutexHeld(string $store, array $recorded, int $expiresAt): void
    {
        $key = self::mutexKey($recorded);

        if ($store === 'database') {
            $rows = DB::table('cache_locks')->get()->map(fn ($row) => [$row->key, (int) $row->expiration])->all();
            $this->assertSame([[$key, $expiresAt]], $rows, 'fixture sanity: the mutex is the one cache_locks row, under the store prefix and the recorded name, expiring after the recorded minutes');
        } else {
            $owner = Cache::store()->getStore()->get(self::fileStoreLockKey($key));
            $this->assertIsString($owner, 'fixture sanity: the mutex is held in the file store under the recorded name');
            $this->assertNotSame('', $owner);
            $this->assertNotEmpty(File::allFiles($this->fileStorePath), 'fixture sanity: the file store wrote it into its own directory');
        }
    }

    /**
     * The key a file store keeps a lock of the given name under. Laravel 11's
     * FileStore::lock() keeps it under the name itself; Laravel 13's puts
     * "file-store-lock:" in front of the name. Any other framework line fails
     * here, so its naming is looked at before this check is trusted.
     */
    private static function fileStoreLockKey(string $name): string
    {
        return match ((int) explode('.', Application::VERSION)[0]) {
            11 => $name,
            13 => 'file-store-lock:'.$name,
        };
    }

    /**
     * Makes the given store the default one, as a node's CACHE_STORE does:
     * the scheduler's mutex reads the default store each time it is asked.
     * The database store uses the cache and cache_locks tables the suite
     * declares.
     */
    private function useCacheStore(string $store): void
    {
        if ($store === 'file') {
            $this->fileStorePath = storage_path('framework/cache/schedule-mutex-'.bin2hex(random_bytes(8)));
            File::ensureDirectoryExists($this->fileStorePath);
            config()->set('cache.stores.file', [
                'driver' => 'file',
                'path' => $this->fileStorePath,
                'lock_path' => $this->fileStorePath,
            ]);
        }

        Cache::forgetDriver($store);
        config()->set('cache.default', $store);

        $this->assertInstanceOf(
            $store === 'database' ? DatabaseStore::class : FileStore::class,
            Cache::store()->getStore(),
            "fixture sanity: the {$store} store is the default",
        );
        if ($store === 'database') {
            $this->assertSame(0, DB::table('cache_locks')->count(), 'fixture sanity: no lock is held yet');
        }
    }
}
