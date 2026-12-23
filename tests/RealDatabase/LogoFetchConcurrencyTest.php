<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Jobs\FetchMerchantLogoJob;
use Illuminate\Bus\UniqueLock;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\RunsLogoJobs;

/**
 * FR-007, SC-002, QS §2 on the production engine: 1,000 transactions over 20
 * addresses and four forked, real workers (each looping `plaid:tend-logos`
 * and `queue:work --once`) against a stand-in that sleeps two seconds per
 * answer give exactly 20 requests. The cache is per process, so
 * ShouldBeUnique cannot be what keeps the fetches to one: only the claim can.
 *
 * Children reconnect on their own connections, keep the inherited PDO handles
 * alive and end with SIGKILL (see MakesHealthLinks).
 */
#[Group('real-db')]
class LogoFetchConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, RunsLogoJobs;

    protected array $seedTables = ['plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos', 'jobs', 'failed_jobs'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->configureLogoQueue($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createLogoQueueTables();
    }

    #[Test]
    public function four_real_workers_over_twenty_addresses_make_exactly_twenty_requests(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $cdn = $this->startCdn();
        $cdn->scriptDefault(['mode' => 'png', 'delay' => 2]);
        $paths = [];
        for ($n = 0; $n < 20; $n++) {
            $paths[$n] = "/c{$n}.png";
            $cdn->script($paths[$n], ['mode' => 'png', 'delay' => 2, 'color' => [$n * 10, 255 - $n * 10, 90]]);
        }

        $userId = (string) Str::uuid();
        for ($i = 0; $i < 1000; $i++) {
            $this->peerTransaction($userId, $cdn->url($paths[$i % 20]));
        }
        $this->assertSame(1000, DB::table('plaid_transactions')->count(), 'premise: 1,000 transactions, 20 addresses');

        $dir = $this->tempDir('plaid-logo-claim');
        try {
            $pids = [];
            $roles = ['w1', 'w2', 'w3', 'w4'];
            foreach ($roles as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);
                    self::releaseOwnLockAfterEveryLogoJob();

                    $deadline = microtime(true) + 60;
                    $runs = 0;
                    while (microtime(true) < $deadline) {
                        Artisan::call('plaid:tend-logos');
                        if (DB::table('jobs')->count() > 0) {
                            $this->workOnce();
                        }
                        $runs++;
                        $stored = DB::table('plaid_merchant_logos')->where('status', 'stored')->count();
                        if ($stored === 20) {
                            break;
                        }
                        usleep(50_000);
                    }

                    return $runs;
                });
            }
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);

            foreach ($roles as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            }
        } finally {
            $this->removeDir($dir);
        }

        $this->assertSame(20, $cdn->requestCount(), 'exactly one request per address, whatever the workers did');
        foreach ($paths as $path) {
            $this->assertSame(1, $cdn->requestCount($path), $path);
        }
        $this->assertSame(20, DB::table('plaid_merchant_logos')->count(), 'one row per address');
        $this->assertSame(20, DB::table('plaid_merchant_logos')->where('status', 'stored')->count(), 'all twenty stored');
        $this->assertSame(0, DB::table('plaid_merchant_logos')->where('attempts', '>', 1)->count(), 'no row was attempted twice');
        $this->assertSame(20, DB::table('plaid_logo_images')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'no logo job failed');
    }

    /**
     * In a worker: let this worker's own unique lock go whenever it has run a
     * logo job, whichever worker queued it.
     *
     * Each worker's cache is its own, so the unique lock a dispatch takes
     * lives only in the worker that dispatched. Laravel 11 let go of the
     * running worker's lock after every logo job (a forced release of the
     * job's key in the running process). Laravel 13 lets go only of the lock
     * the job itself took, by its owner, and that lock sits in the other
     * worker's cache when the job came from there. A worker whose job another
     * worker ran could then queue nothing until the job's uniqueFor ran out,
     * longer than this test's run, and the workers stalled short of twenty
     * fetches whenever every one of them had lost a job that way. On a node
     * the workers share one cache and the owner's release frees the lock, so
     * this only puts back what a per-process cache loses on 13. The claim is
     * still the only thing that keeps the fetches to one per address.
     */
    private static function releaseOwnLockAfterEveryLogoJob(): void
    {
        Event::listen([JobProcessed::class, JobFailed::class], function (JobProcessed|JobFailed $event): void {
            if ($event->job->resolveName() === FetchMerchantLogoJob::class) {
                (new UniqueLock(Cache::store()))->release(new FetchMerchantLogoJob());
            }
        });
    }
}
