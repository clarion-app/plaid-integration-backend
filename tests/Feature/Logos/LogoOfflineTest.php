<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Support\LogoStandInServer;
use Tests\TestCase;

/**
 * Spec Edge Cases "Node offline", FR-010, SC-005, contracts/logo-pipeline.md
 * §Offline, research R2. With the stand-in stopped every connection is
 * refused for real (the client's real failure path), so every outcome is
 * `unreachable`. Rows are made with explicit, ordered ids so the claim order
 * (never attempted first, then next attempt, then id) is the one the test
 * needs. Everything runs through `plaid:tend-logos` and the queue.
 *
 * Red against the Phase 3 stubs, and still red after T042-T046 until T046a.
 */
class LogoOfflineTest extends TestCase
{
    use LogoJourneys;

    /** @var list<string> */
    private array $urls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney(['gone.stand-in.test' => []]);
    }

    /** @param list<string> $hosts one row per entry, in claim order */
    private function rows(array $hosts): void
    {
        foreach ($hosts as $i => $host) {
            $url = "https://{$host}/logo-{$i}.png";
            $this->urls[] = $url;
            $this->merchantRow($url);
            $this->peerTransaction($this->user->id, $url);
        }
    }

    private function step(int $minutes = 1): void
    {
        $this->runLogoWork($minutes, $minutes);
    }

    private function attemptsSum(): int
    {
        return (int) DB::table('plaid_merchant_logos')->sum('attempts');
    }

    private function threeHosts(int $rows): array
    {
        $hosts = [LogoStandInServer::HOST, LogoStandInServer::REDIRECT_HOST, 'other.stand-in.test'];

        return array_map(fn (int $i) => $hosts[$i % 3], range(0, $rows - 1));
    }

    #[Test]
    public function the_first_two_unreachable_results_are_counted_the_third_is_refunded_and_tend_pauses_for_fifteen_minutes(): void
    {
        $this->rows($this->threeHosts(6));
        $this->cdn->stop();

        $this->step();
        $this->assertLogoOutcome($this->urls[0], 'retrying', 'unreachable', attempts: 1, message: 'first unreachable');
        $this->step();
        $this->assertLogoOutcome($this->urls[1], 'retrying', 'unreachable', attempts: 1, message: 'second unreachable');

        $this->step();
        $refunded = $this->rowOf($this->urls[2]);
        $this->assertSame('pending', $refunded->status, 'the refund of the only attempt leaves the row pending');
        $this->assertSame(0, (int) $refunded->attempts, 'refunded: attempts back down by one');
        $this->assertSame('unreachable', $refunded->failure);
        $this->assertSame(Carbon::now()->addHours(6)->getTimestamp(), Carbon::parse($refunded->next_attempt_at)->getTimestamp(), 'next_attempt_at stays as the claim set it');

        $lookups = count($this->logoResolver->lookups);
        for ($minute = 1; $minute <= 14; $minute++) {
            $this->step();
            $this->assertSame(0, DB::table('jobs')->count(), "paused: nothing queued {$minute} minute(s) after the refund");
        }
        $this->assertSame($lookups, count($this->logoResolver->lookups), 'no fetch was attempted during the pause');

        $this->travel(1)->minutes();
        $this->tend();
        if (DB::table('jobs')->count() === 0) {
            $this->travel(1)->minutes();
            $this->tend();
        }
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'dispatching resumes within 16 minutes of the refund');
        $this->workQueueOnce();
        $this->assertGreaterThan($lookups, count($this->logoResolver->lookups), 'and the attempt was made');
        $this->assertLogoOutcome($this->urls[3], 'pending', 'unreachable', attempts: 0, message: 'refunded again');
    }

    #[Test]
    public function over_three_days_offline_no_row_gives_up_and_none_has_more_than_two_counted_attempts(): void
    {
        // 24 rows: each row is claimable only every 6 hours (next_attempt_at stays as the claim set it,
        // contracts/logo-pipeline.md §Offline), so 12 rows allow at most 12 x 12 = 144 attempts in three days
        // and 6 rows only 72. 24 rows can reach the one-per-15-minutes pace the test pins.
        $this->rows($this->threeHosts(24));
        $this->cdn->stop();

        for ($step = 0; $step < 3 * 24 * 12; $step++) { // five-minute steps
            $this->step(5);
            $this->assertSame(0, DB::table('plaid_merchant_logos')->where('status', 'unavailable')->count(), 'no row reached unavailable (step '.$step.')');
            $this->assertLessThanOrEqual(2, (int) DB::table('plaid_merchant_logos')->max('attempts'), 'no row has more than 2 counted attempts (step '.$step.')');
        }

        foreach ($this->urls as $url) {
            $this->assertContains($this->rowOf($url)->status, ['pending', 'retrying'], $url);
            $this->assertSame('unreachable', $this->rowOf($url)->failure, 'every row was attempted, and each time found the node offline');
        }
        $lookups = count($this->logoResolver->lookups);
        $this->assertGreaterThan(150, $lookups, 'the node kept trying: about one attempt every fifteen minutes');
        $this->assertLessThanOrEqual(3 * 24 * 4 + 6, $lookups, 'and never more than one attempt in fifteen minutes while offline');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_stored_result_resets_the_streak_so_the_next_unreachable_is_counted_again(): void
    {
        $this->rows($this->threeHosts(8));
        $this->cdn->stop();

        $this->step();
        $this->step();
        $this->step(); // the third is refunded: pause
        $this->assertSame(2, $this->attemptsSum(), 'two counted attempts, one refunded');

        $this->cdn->restart();
        $this->step(16); // past the pause: the next row is fetched and stored
        $this->assertSame('stored', $this->rowOf($this->urls[3])->status, 'a stored result');
        $this->assertSame(3, $this->attemptsSum(), 'the stored row counts its attempt');

        $this->cdn->stop();
        foreach ([1, 1, 0] as $n => $expectedDelta) {
            $before = $this->attemptsSum();
            $this->step();
            $this->assertSame($before + $expectedDelta, $this->attemptsSum(), 'unreachable #'.($n + 1).' after the stored result: '.($expectedDelta ? 'counted' : 'refunded'));
        }
    }

    #[Test]
    public function unreachable_alternating_with_not_found_on_another_host_never_refunds(): void
    {
        // gone.stand-in.test never resolves (unreachable); the stand-in answers 404 for the other.
        $this->cdn->scriptDefault(['mode' => 'status', 'status' => 404]);
        $this->rows(['gone.stand-in.test', LogoStandInServer::HOST, 'gone.stand-in.test', LogoStandInServer::HOST, 'gone.stand-in.test', LogoStandInServer::HOST, 'gone.stand-in.test', LogoStandInServer::HOST]);

        $this->step(1);
        $this->runLogoWork(7);

        foreach ($this->urls as $i => $url) {
            if ($i % 2 === 0) {
                $this->assertLogoOutcome($url, 'retrying', 'unreachable', attempts: 1, message: "unreachable #{$i}: counted, never refunded");
            } else {
                $this->assertLogoOutcome($url, 'refused', 'not_found', attempts: 1, httpStatus: 404, message: "not found #{$i}");
            }
        }
    }

    #[Test]
    public function with_the_cache_flushed_mid_streak_counting_is_plain_and_never_exceeds_five(): void
    {
        $this->rows($this->threeHosts(3));
        $this->cdn->stop();

        for ($hour = 1; $hour <= 40; $hour++) {
            Cache::flush(); // the streak and the pause are lost before every run
            $this->step(60);
            $this->assertLessThanOrEqual(5, (int) DB::table('plaid_merchant_logos')->max('attempts'), "never more than five (hour {$hour})");
            if ($hour === 3) {
                foreach ($this->urls as $url) {
                    $this->assertLogoOutcome($url, 'retrying', 'unreachable', attempts: 1, message: 'without the streak even the third is counted');
                }
            }
        }

        foreach ($this->urls as $url) {
            $this->assertLogoOutcome($url, 'unavailable', 'unreachable', attempts: 5);
        }
    }
}
