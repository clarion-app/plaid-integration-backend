<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\TestCase;

/**
 * FR-009: one deadline covers connection and transfer of a whole fetch, redirect
 * chain included. The deadline is set short (logo_fetch_seconds) so the test
 * is fast; every assertion is against the configured value, never a literal.
 */
class LogoTimeoutTest extends TestCase
{
    use LogoJourneys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
        config(['plaid-integration.logo_fetch_seconds' => 2, 'plaid-integration.logo_connect_seconds' => 1]);
    }

    /** Tend, then time the one worker that runs the queued logo job (seconds). */
    private function timedJob(): float
    {
        $this->travel(1)->minutes();
        $this->tend();
        $this->assertSame(1, DB::table('jobs')->count(), 'tend queued the logo job');

        $start = microtime(true);
        $this->workQueueOnce();

        return microtime(true) - $start;
    }

    #[Test]
    public function a_server_that_never_answers_ends_as_a_timeout_within_the_deadline(): void
    {
        $this->cdn->script('/never', ['mode' => 'sleep_past_timeout', 'seconds' => 8]);
        $this->syncAddresses([$this->cdn->url('/never')]);

        $elapsed = $this->timedJob();

        $this->assertLessThanOrEqual((int) config('plaid-integration.logo_fetch_seconds') + 1, $elapsed, 'the job ended within the deadline plus a second');
        $this->assertLogoOutcome($this->cdn->url('/never'), 'retrying', 'timeout', attempts: 1);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_server_that_trickles_a_byte_a_second_ends_as_a_timeout_within_the_deadline(): void
    {
        $this->cdn->script('/trickle', ['mode' => 'trickle']);
        $this->syncAddresses([$this->cdn->url('/trickle')]);

        $elapsed = $this->timedJob();

        $this->assertLessThanOrEqual((int) config('plaid-integration.logo_fetch_seconds') + 1, $elapsed, 'a slow body does not extend the deadline');
        $this->assertLogoOutcome($this->cdn->url('/trickle'), 'retrying', 'timeout', attempts: 1);
    }

    #[Test]
    public function the_deadline_covers_the_whole_redirect_chain(): void
    {
        config(['plaid-integration.logo_fetch_seconds' => 3]);

        // Hop one answers after 2 s; hop two would take 8 s. A deadline restarted per hop
        // would end at 2 + 3 = 5 s; one deadline for the chain ends at 3 s.
        $this->cdn->script('/hop1', ['mode' => 'redirect', 'location' => 'https://redirect.stand-in.test/hop2', 'delay' => 2]);
        $this->cdn->script('/hop2', ['mode' => 'sleep_past_timeout', 'seconds' => 8]);
        $this->syncAddresses([$this->cdn->url('/hop1')]);

        $elapsed = $this->timedJob();

        $this->assertLessThanOrEqual((int) config('plaid-integration.logo_fetch_seconds') + 1, $elapsed, 'one deadline for the chain');
        $this->assertLogoOutcome($this->cdn->url('/hop1'), 'retrying', 'timeout', attempts: 1);
        $this->assertSame(['/hop1', '/hop2'], $this->cdn->paths());
    }
}
