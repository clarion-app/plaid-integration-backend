<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\TestCase;

/**
 * FR-007, SC-002 on SQLite: an address shared by many transactions is fetched
 * once; the same bytes behind two addresses are stored once; a second dispatch
 * is dropped while a logo job is outstanding, and even with that guard gone
 * the claim keeps it to one fetch.
 */
class LogoDedupeTest extends TestCase
{
    use LogoJourneys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
    }

    #[Test]
    public function two_hundred_transactions_over_one_address_make_one_request(): void
    {
        $url = $this->cdn->url('/shared.png');
        $this->syncAddresses(array_fill(0, 200, $url));
        $this->assertSame(200, DB::table('plaid_transactions')->where('logo_url', $url)->count(), 'premise: 200 transactions, one address');

        $this->tendRepeatedly(5, 3);

        $this->assertSame(1, $this->cdn->requestCount('/shared.png'), 'one request, however often tend ran');
        $this->assertSame(1, DB::table('plaid_merchant_logos')->count());
        $this->assertLogoOutcome($url, 'stored', null, attempts: 1);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_thousand_transactions_over_twenty_addresses_make_exactly_twenty_requests(): void
    {
        $paths = [];
        for ($n = 0; $n < 20; $n++) {
            $paths[$n] = "/d{$n}.png";
            $this->cdn->script($paths[$n], ['mode' => 'png', 'color' => [$n * 10, 255 - $n * 10, 60]]);
        }
        $urls = [];
        for ($i = 0; $i < 1000; $i++) {
            $urls[] = $this->cdn->url($paths[$i % 20]);
        }
        $this->syncAddresses($urls);
        $this->assertSame(1000, DB::table('plaid_transactions')->whereNotNull('logo_url')->count(), 'premise: 1,000 transactions');

        $this->tendRepeatedly(30, 2);

        $this->assertSame(20, $this->cdn->requestCount(), 'exactly one request per address');
        foreach ($paths as $path) {
            $this->assertSame(1, $this->cdn->requestCount($path), $path);
        }
        $this->assertSame(20, DB::table('plaid_merchant_logos')->where('status', 'stored')->count(), 'all twenty are stored');
        $this->assertSame(0, DB::table('plaid_merchant_logos')->where('attempts', '>', 1)->count(), 'no address was attempted twice');
        $this->assertSame(20, DB::table('plaid_logo_images')->count());
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function two_addresses_serving_identical_bytes_share_one_stored_image(): void
    {
        $one = $this->cdn->url('/same-a.png');
        $two = $this->cdn->url('/same-b.png');
        $this->cdn->script('/same-a.png', ['mode' => 'png', 'color' => [1, 2, 3]]);
        $this->cdn->script('/same-b.png', ['mode' => 'png', 'color' => [1, 2, 3]]);
        $this->syncAddresses([$one, $two]);

        $this->tendRepeatedly(5, 1);

        $this->assertLogoOutcome($one, 'stored', null, attempts: 1);
        $this->assertLogoOutcome($two, 'stored', null, attempts: 1);
        $this->assertSame(1, DB::table('plaid_logo_images')->count(), 'the same bytes are stored once');
        $this->assertSame($this->rowOf($one)->image_id, $this->rowOf($two)->image_id, 'both addresses point at the one image');
        $this->assertSame(2, $this->cdn->requestCount(), 'each address was still fetched once');
    }

    #[Test]
    public function a_second_dispatch_is_dropped_while_a_job_is_outstanding_and_a_flushed_cache_still_gives_one_fetch(): void
    {
        $url = $this->cdn->url('/once.png');
        $this->syncAddresses([$url]);

        $this->travel(1)->minutes();
        $this->tend();
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'the first run queued one logo job');
        $this->tend();
        $this->tend();
        $this->assertSame(1, DB::table('jobs')->count(), 'ShouldBeUnique: nothing more while one is outstanding');

        // The uniqueness guard is gone; only the claim is left. ShouldBeUnique holds its lock in the
        // cache_locks table, which Cache::flush() does not touch on the database store the tests use.
        Cache::flush();
        DB::table('cache_locks')->delete();
        $this->tend();
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: without the guard a second job is queued');

        $this->workQueueOnce();
        $this->workQueueOnce();

        $this->assertSame(1, $this->cdn->requestCount('/once.png'), 'one fetch per claim: the second job found nothing to claim');
        $this->assertLogoOutcome($url, 'stored', null, attempts: 1);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNoFailedJobs();
    }
}
