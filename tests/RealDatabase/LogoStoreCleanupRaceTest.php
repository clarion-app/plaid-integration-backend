<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Jobs\FetchMerchantLogoJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\StoresLogoBytes;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\RunsLogoJobs;

/**
 * FR-016, research R7 on the production engine: the store transaction and the
 * orphan-image cleanup serialise on the image row lock, so a `stored` row
 * never points at a missing image, and an image cleanup deleted first is
 * written again from the bytes in memory.
 *
 * Orphan pictures are made the real way: an address is fetched and stored by
 * the job, then disappears; a second address that serves the same bytes then
 * arrives. Only `plaid:tend-logos` and queue workers run: both orders are
 * tested one after the other, and then raced in forked processes.
 *
 * Red/green record (tasks.md T052): red against the empty Phase 3 cleanUp()
 * on the premise that cleanup deletes orphan pictures (the decoys); the
 * "stored row never dangles" invariant itself holds there and is the guard for
 * T053.
 */
#[Group('real-db')]
class LogoStoreCleanupRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, RunsLogoJobs, StoresLogoBytes;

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

    /**
     * Store a picture for an address through the job, then make the address
     * vanish: its row and its live transaction go, the picture stays, orphaned.
     *
     * @return object the orphaned image row
     */
    private function orphanPicture(string $userId, string $path, array $color): object
    {
        $this->cdn->script($path, ['mode' => 'png', 'color' => $color]);
        $url = $this->cdn->url($path);
        $txId = $this->peerTransaction($userId, $url);
        $this->tendAndWork();
        $row = $this->logoRow($url);
        $this->assertSame('stored', $row?->status, "premise: {$path} was stored by the job");

        DB::table('plaid_merchant_logos')->where('url', $url)->delete();
        DB::table('plaid_transactions')->where('id', $txId)->update(['deleted_at' => now()->toDateTimeString()]);
        $image = DB::table('plaid_logo_images')->where('id', $row->image_id)->first();
        $this->assertNotNull($image, 'premise: the orphaned picture exists');

        return $image;
    }

    /** @return int stored rows whose image does not exist */
    private function danglingRows(): int
    {
        return DB::table('plaid_merchant_logos as m')
            ->where('m.status', 'stored')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('plaid_logo_images as i')->whereColumn('i.id', 'm.image_id'))
            ->count();
    }

    #[Test]
    public function cleanup_first_then_store_writes_the_picture_again_from_memory(): void
    {
        $this->assertReady();
        $this->startCdn();
        $userId = (string) Str::uuid();
        $orphan = $this->orphanPicture($userId, '/one-a.png', [20, 60, 200]);

        $this->cdn->script('/one-b.png', ['mode' => 'png', 'color' => [20, 60, 200]]);
        $url = $this->cdn->url('/one-b.png');
        $this->peerTransaction($userId, $url);

        Artisan::call('plaid:tend-logos'); // cleanup runs before the job is queued
        $this->assertSame(0, DB::table('plaid_logo_images')->where('id', $orphan->id)->count(), 'cleanup deleted the orphaned picture first');
        $this->assertSame(1, DB::table('jobs')->count(), 'the same run queued the fetch');
        $this->workOnce();

        $row = $this->logoRow($url);
        $this->assertSame('stored', $row?->status);
        $image = DB::table('plaid_logo_images')->where('id', $row->image_id)->first();
        $this->assertNotNull($image, 'the stored row points at an existing picture');
        $this->assertSame($orphan->content_sha256, $image->content_sha256, 'the same content');
        $this->assertNotSame($orphan->id, $image->id, 'it was written again, not found');
        $this->assertSame((int) $orphan->byte_size, strlen((string) $image->data), 'the bytes were written from memory');
        $this->assertSame(0, $this->danglingRows());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function store_first_then_cleanup_keeps_the_picture_the_row_now_uses(): void
    {
        $this->assertReady();
        $this->startCdn();
        $userId = (string) Str::uuid();
        $orphan = $this->orphanPicture($userId, '/two-a.png', [200, 60, 20]);
        $decoy = $this->imageRow(2000); // a picture nothing uses

        $this->cdn->script('/two-b.png', ['mode' => 'png', 'color' => [200, 60, 20]]);
        $url = $this->cdn->url('/two-b.png');
        $this->peerTransaction($userId, $url);
        $this->merchantRow($url);
        FetchMerchantLogoJob::dispatch(); // the job runs before any cleanup
        $this->workOnce();

        $row = $this->logoRow($url);
        $this->assertSame('stored', $row?->status);
        $this->assertSame($orphan->id, $row->image_id, 'the picture was found and shared, not written twice');

        Artisan::call('plaid:tend-logos');

        $this->assertSame(1, DB::table('plaid_logo_images')->where('id', $orphan->id)->count(), 'the picture the row now uses survives cleanup');
        $this->assertSame(0, DB::table('plaid_logo_images')->where('id', $decoy)->count(), 'an unused picture does not');
        $this->assertSame(0, $this->danglingRows());
    }

    #[Test]
    public function forked_stores_and_cleanups_never_leave_a_stored_row_without_its_picture(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }
        $this->startCdn();
        $userId = (string) Str::uuid();
        $rounds = 12;
        $decoys = [];

        for ($n = 0; $n < $rounds; $n++) {
            $color = [($n * 19) % 250, 255 - ($n * 13) % 250, 40 + $n * 5];
            $this->orphanPicture($userId, "/r{$n}-a.png", $color);
            $decoys[] = $this->imageRow(500 + $n);
            $this->cdn->script("/r{$n}-b.png", ['mode' => 'png', 'color' => $color, 'delay' => 0.3]);
            $url = $this->cdn->url("/r{$n}-b.png");
            $this->peerTransaction($userId, $url);

            $dir = $this->tempDir('plaid-logo-race');
            try {
                $head = ($n % 4) * 0.12; // the cleaner starts before, during or after the fetch
                $pids = [
                    'store' => $this->forkChild($dir, 'store', function () use ($dir) {
                        self::awaitGo($dir, 'store');
                        Artisan::call('plaid:tend-logos');
                        for ($i = 0; $i < 3 && DB::table('jobs')->count() > 0; $i++) {
                            $this->workOnce();
                        }

                        return true;
                    }),
                    'clean' => $this->forkChild($dir, 'clean', function () use ($dir, $head) {
                        self::awaitGo($dir, 'clean');
                        usleep((int) ($head * 1_000_000));
                        for ($i = 0; $i < 4; $i++) {
                            Artisan::call('plaid:tend-logos');
                            usleep(100_000);
                        }

                        return true;
                    }),
                ];
                $this->releaseWhenReady($dir, ['store', 'clean']);
                $this->waitForChildren($pids);
                foreach (['store', 'clean'] as $role) {
                    $result = $this->childResult($dir, $role);
                    $this->assertIsArray($result, "round {$n}: {$role} finished");
                    $this->assertTrue($result['ok'], "round {$n} {$role}: ".($result['error'] ?? ''));
                }
            } finally {
                $this->removeDir($dir);
            }

            $this->assertSame(0, $this->danglingRows(), "round {$n}: no stored row points at a missing picture");
            $row = $this->logoRow($url);
            $this->assertSame('stored', $row?->status, "round {$n}: the address was stored");
            $this->assertNotNull(DB::table('plaid_logo_images')->where('id', $row->image_id)->first(), "round {$n}: its picture exists");
        }

        $this->assertSame(0, DB::table('plaid_logo_images')->whereIn('id', $decoys)->count(), 'cleanup removed every unused picture');
        $this->assertSame($rounds, DB::table('plaid_logo_images')->count(), 'one picture per stored address, nothing else left');
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}
