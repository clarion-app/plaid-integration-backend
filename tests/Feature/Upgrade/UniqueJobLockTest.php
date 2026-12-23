<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\PlaidIntegration\Jobs\DownloadStatementJob;
use ClarionApp\PlaidIntegration\Jobs\FetchMerchantLogoJob;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The four queued jobs that refuse a twin while one is queued: their unique
 * lock on the database cache store (this suite's default, its cache_locks
 * table), the key it is kept under, how long it lasts, and when it is let go.
 *
 * - A second dispatch with the same unique id while the first is queued
 *   queues nothing.
 * - Once a worker has run the first, the lock is gone and a new dispatch
 *   queues.
 * - A worker killed after taking the job leaves the lock behind; it lapses
 *   after the job's uniqueFor, and a dispatch queues again.
 *
 * Every job is dispatched and worked the way the package does it (the real
 * dispatcher, `queue:work --once`). The ids given name no link, so each job
 * finds nothing to do and ends normally.
 */
class UniqueJobLockTest extends TestCase
{
    private const LINK = '9b8f3c2e-0d4a-4f61-8e57-3a1c9d2b7e10';
    private const OTHER_LINK = '1e7a5d93-6c2b-4b08-9f14-5d8e2a6c3b47';

    /** @return array<string, array{0: class-string}> */
    public static function uniqueJobs(): array
    {
        return [
            'SyncPlaidItemJob' => [SyncPlaidItemJob::class],
            'RemovePlaidItemJob' => [RemovePlaidItemJob::class],
            'FetchMerchantLogoJob' => [FetchMerchantLogoJob::class],
            'DownloadStatementJob' => [DownloadStatementJob::class],
        ];
    }

    /** @return array<string, array{0: class-string}> the jobs whose lock belongs to one link */
    public static function perLinkJobs(): array
    {
        $jobs = self::uniqueJobs();
        unset($jobs['FetchMerchantLogoJob']);

        return $jobs;
    }

    private function makeJob(string $class, string $link = self::LINK): object
    {
        return $class === FetchMerchantLogoJob::class ? new FetchMerchantLogoJob() : new $class($link);
    }

    private function dispatchJob(string $class, string $link = self::LINK): void
    {
        dispatch($this->makeJob($class, $link));
    }

    /** The unique id each job is decided to lock on. */
    private function expectedUniqueId(string $class, string $link = self::LINK): string
    {
        return match ($class) {
            SyncPlaidItemJob::class, RemovePlaidItemJob::class => $link,
            DownloadStatementJob::class => 'plaid-statement:'.$link,
            FetchMerchantLogoJob::class => 'plaid-logo-fetch',
        };
    }

    /** How long each job's lock is decided to last, in seconds. */
    private function expectedUniqueFor(string $class): int
    {
        return match ($class) {
            SyncPlaidItemJob::class, RemovePlaidItemJob::class => (int) config('plaid-integration.lock_seconds'),
            DownloadStatementJob::class => (int) config('plaid-integration.statements_download_job_timeout') + 60,
            FetchMerchantLogoJob::class => 120,
        };
    }

    /** The cache_locks key: the store's own prefix, then the framework's unique-job name, pinned exactly. */
    private function expectedLockKey(string $class, string $link = self::LINK): string
    {
        return Cache::store()->getPrefix().'laravel_unique_job:'.$class.':'.$this->expectedUniqueId($class, $link);
    }

    /** @return list<array{0: string, 1: int}> every held lock, key and expiration, by key */
    private function locks(): array
    {
        return DB::table('cache_locks')->orderBy('key')->get()
            ->map(fn ($row) => [(string) $row->key, (int) $row->expiration])
            ->all();
    }

    /** @return list<string> the display names of the jobs on the database queue */
    private function queuedNames(): array
    {
        return array_map(fn (array $payload) => $payload['displayName'], $this->queuedJobPayloads());
    }

    private function workOnce(string $class): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) $this->makeJob($class)->queue,
        ]);
    }

    private function assertPremises(): void
    {
        $this->assertInstanceOf(DatabaseStore::class, Cache::store()->getStore(), 'fixture sanity: the database store is the default');
        $this->assertSame([], $this->locks(), 'fixture sanity: no lock is held yet');
        $this->assertSame([], $this->queuedNames(), 'fixture sanity: nothing is queued yet');
    }

    #[Test]
    #[DataProvider('uniqueJobs')]
    public function a_twin_is_refused_while_the_first_is_queued_and_after_the_worker_runs_it_a_new_dispatch_queues(string $class): void
    {
        $this->assertPremises();
        $this->freezeSecond();

        $this->dispatchJob($class);
        $this->assertSame([$class], $this->queuedNames(), 'the first dispatch queues the job');
        $this->assertSame(
            [[$this->expectedLockKey($class), Carbon::now()->getTimestamp() + $this->expectedUniqueFor($class)]],
            $this->locks(),
            'the lock is kept under the store prefix and the unique-job key, for the job\'s uniqueFor',
        );

        $this->dispatchJob($class);
        $this->assertSame([$class], $this->queuedNames(), 'a second dispatch with the same unique id while the first is queued queues nothing');

        $this->workOnce($class);
        $this->assertSame([], $this->queuedNames(), 'the worker ran the job');
        $this->assertNoFailedJobs();
        $this->assertSame([], $this->locks(), 'the finished job let its lock go');

        $this->dispatchJob($class);
        $this->assertSame([$class], $this->queuedNames(), 'a new dispatch queues once the first has run');
    }

    #[Test]
    #[DataProvider('uniqueJobs')]
    public function the_lock_of_a_job_a_killed_worker_took_lapses_after_the_jobs_unique_for(string $class): void
    {
        $this->assertPremises();
        $this->freezeSecond();
        $uniqueFor = $this->expectedUniqueFor($class);
        $this->assertGreaterThan(1, $uniqueFor);

        $this->dispatchJob($class);

        // A worker takes the job and is killed: the job never finishes.
        $taken = Queue::connection('database')->pop((string) $this->makeJob($class)->queue);
        $this->assertNotNull($taken, 'fixture sanity: the worker took the job');
        $this->assertNotNull(DB::table('jobs')->value('reserved_at'), 'fixture sanity: the job is reserved, never finished');
        $this->assertSame([$this->expectedLockKey($class)], array_column($this->locks(), 0), 'the lock is still held');

        $this->travel($uniqueFor - 1)->seconds();
        $this->dispatchJob($class);
        $this->assertSame([$class], $this->queuedNames(), 'one second before uniqueFor runs out the left lock still refuses a twin');

        $this->travel(2)->seconds();
        $this->dispatchJob($class);
        $this->assertSame([$class, $class], $this->queuedNames(), 'once uniqueFor has passed the left lock has lapsed and a dispatch queues again');
        $this->assertSame(
            [[$this->expectedLockKey($class), Carbon::now()->getTimestamp() + $uniqueFor]],
            $this->locks(),
            'the new dispatch holds the lock afresh, under the same key',
        );
    }

    #[Test]
    #[DataProvider('perLinkJobs')]
    public function another_links_job_has_its_own_lock(string $class): void
    {
        $this->assertPremises();
        $this->freezeSecond();

        $this->dispatchJob($class, self::LINK);
        $this->dispatchJob($class, self::OTHER_LINK);

        $this->assertSame([$class, $class], $this->queuedNames(), 'a job for another link is not refused by the first link\'s lock');
        $keys = [$this->expectedLockKey($class, self::LINK), $this->expectedLockKey($class, self::OTHER_LINK)];
        sort($keys);
        $this->assertSame($keys, array_column($this->locks(), 0), 'each link\'s job holds its own lock');
    }
}
