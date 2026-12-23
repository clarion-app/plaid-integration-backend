<?php

namespace Tests\RealDatabase;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ScheduleFixtureEvents;

/**
 * The overlap mutex of each of the package's scheduled commands, left by a
 * scheduler process killed while the command ran, refuses the next run on
 * MariaDB's cache_locks table (the store a node with CACHE_STORE=database
 * keeps it in) until the expiry recorded on Laravel 11 in schedule.json
 * passes, and then lets the command run; while it is held the next run is
 * refused. Whether it has lapsed is decided by the engine comparing the lock
 * row's expiration with the time asked.
 *
 * Checked through the real Schedule events and the real mutex, as the
 * scheduler's own `schedule:run` consults them.
 */
#[Group('real-db')]
class ScheduleOverlapMutexExpiryRealDbTest extends RealDatabaseTestCase
{
    use ScheduleFixtureEvents;

    protected array $seedTables = ['cache', 'cache_locks'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'database');
        $app['config']->set('cache.stores.database', [
            'driver'          => 'database',
            'connection'      => null,
            'table'           => 'cache',
            'lock_connection' => null,
            'lock_table'      => 'cache_locks',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->spec === null || $this->skippedClass) {
            return;
        }

        // The tables the framework's cache migration creates.
        if (!Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }
        if (!Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }
        DB::table('cache')->delete();
        DB::table('cache_locks')->delete();
    }

    /** @return array<string, array{0: string}> */
    public static function recordedCommands(): array
    {
        $sets = [];
        foreach (self::recordedEvents() as $entry) {
            $sets[$entry['command']] = [$entry['command']];
        }

        return $sets;
    }

    #[Test]
    #[DataProvider('recordedCommands')]
    public function a_mutex_left_by_a_killed_run_on_cache_locks_refuses_the_next_run_until_its_expiry_and_then_lets_it_run(string $command): void
    {
        $this->assertReady();

        Cache::forgetDriver('database');
        $this->assertInstanceOf(DatabaseStore::class, Cache::store()->getStore(), 'fixture sanity: the database store is the default');
        $this->assertSame('mysql', Cache::store()->getStore()->getConnection()->getDriverName(), 'fixture sanity: the store is on the real engine');
        $this->assertSame(0, DB::table('cache_locks')->count(), 'fixture sanity: no lock is held yet');

        $recorded = self::recordedEvent($command);
        $this->freezeSecond();

        $event = $this->resolvedEvent($recorded);
        $seconds = $recorded['expires_at'] * 60;
        $this->assertGreaterThan(0, $seconds, 'fixture sanity: the recorded expiry is positive');

        $this->assertTrue($event->filtersPass($this->app), 'an idle command is due');

        // A run starts and is killed: its mutex is never released.
        $this->assertTrue($event->mutex->create($event), 'the run takes the mutex');
        $rows = DB::table('cache_locks')->get()->map(fn ($row) => [$row->key, (int) $row->expiration])->all();
        $this->assertSame(
            [[self::mutexKey($recorded), Carbon::now()->getTimestamp() + $seconds]],
            $rows,
            'fixture sanity: the mutex is the one cache_locks row, under the store prefix and the recorded name, expiring after the recorded minutes',
        );

        $this->assertFalse($event->filtersPass($this->app), 'while the mutex is held the next run is refused: a live run is not overlapped');

        $this->travel($seconds - 1)->seconds();
        $this->assertFalse($event->filtersPass($this->app), 'one second before the recorded expiry the next run is still refused');

        $this->travel(2)->seconds();
        $this->assertTrue($event->filtersPass($this->app), 'one second after the recorded expiry the dead run\'s mutex has lapsed and the command runs');

        $this->assertTrue($event->mutex->create($event), 'the next run takes the mutex');
        $this->assertFalse($event->filtersPass($this->app), 'and that live run is refused an overlap in turn');
    }
}
