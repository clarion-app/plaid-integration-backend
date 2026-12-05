<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Logos\MerchantLogoClaims;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\TestCase;

/**
 * contracts/logo-pipeline.md §Guarantees: a killed job cannot retry-storm.
 *
 * A dead worker is simulated by taking the real claim (the real
 * MerchantLogoClaims, never a double) and then dropping the queued job, so
 * nothing ever reports back. Everything after that runs through the command
 * and the queue.
 */
class LogoInterruptedJobTest extends TestCase
{
    use LogoJourneys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
    }

    /** Claim the next candidate the way a job starts, then let the "worker" die. Returns the claim token. */
    private function claimAndDie(): string
    {
        DB::table('jobs')->delete(); // the queued job is dropped with its worker
        $claims = $this->app->make(MerchantLogoClaims::class);

        $row = $claims->nextCandidate();
        $this->assertNotNull($row, 'a claimable, referenced candidate exists');
        $token = $claims->claim($row);
        $this->assertNotNull($token, 'the claim succeeded');

        return $token;
    }

    #[Test]
    public function a_claimed_row_is_unclaimable_for_six_hours_and_claimable_after(): void
    {
        $url = $this->cdn->url('/dead.png');
        $this->syncAddresses([$url]);
        $this->travel(1)->minutes();
        $this->tend();

        $this->claimAndDie();
        $row = $this->rowOf($url);
        $this->assertSame(1, (int) $row->attempts, 'the claim counts');
        $this->assertSame(Carbon::now()->addHours(6)->getTimestamp(), Carbon::parse($row->next_attempt_at)->getTimestamp(), 'and moves the next attempt six hours on');

        $this->runLogoWork(5 * 60, 30); // five hours: not claimable, nothing fetched
        $this->assertSame(0, $this->cdn->requestCount(), 'no retry storm after a killed job');
        $this->assertLogoOutcome($url, 'pending', null, attempts: 1);

        $this->runLogoWork(61 + 30, 30); // past the sixth hour
        $this->assertSame(1, $this->cdn->requestCount('/dead.png'), 'claimable again after six hours');
        $this->assertLogoOutcome($url, 'stored', null, attempts: 2);
    }

    #[Test]
    public function a_killed_fifth_attempt_is_closed_out_by_tend_as_unavailable_gave_up(): void
    {
        $url = $this->cdn->url('/dead.png');
        $this->syncAddresses([$url]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->travel($attempt === 1 ? 1 : 6 * 60 + 1)->minutes();
            $this->tend();
            $this->claimAndDie();
            $this->assertSame($attempt, (int) $this->rowOf($url)->attempts);
        }

        $this->travel(30)->minutes();
        $this->tend();
        $this->assertLogoOutcome($url, 'pending', null, attempts: 5, message: 'not due yet: left alone');

        $this->travel(6 * 60)->minutes();
        $this->tend();
        $this->assertLogoOutcome($url, 'unavailable', 'gave_up', attempts: 5);
        $this->assertSame(0, $this->cdn->requestCount(), 'a killed attempt never fetched anything');
        $this->assertSame([], $this->queuedJobNames(), 'a given-up row is not dispatched again');
    }

    #[Test]
    public function given_up_keeps_other_codes(): void
    {
        $past = now()->subHour()->toDateTimeString();
        $urls = [
            'unavailable' => 'https://logos.stand-in.test/unavailable.png',
            'refused'     => 'https://logos.stand-in.test/refused.png',
            'retrying'    => 'https://logos.stand-in.test/retrying.png',
            'pending'     => 'https://logos.stand-in.test/pending.png',
        ];
        $this->merchantRow($urls['unavailable'], ['status' => 'unavailable', 'failure' => 'timeout', 'attempts' => 5, 'next_attempt_at' => $past, 'last_attempt_at' => $past]);
        $this->merchantRow($urls['refused'], ['status' => 'refused', 'failure' => 'not_found', 'http_status' => 404, 'attempts' => 5, 'next_attempt_at' => $past, 'last_attempt_at' => $past]);
        $this->merchantRow($urls['retrying'], ['status' => 'retrying', 'failure' => 'timeout', 'attempts' => 5, 'next_attempt_at' => $past, 'last_attempt_at' => $past]);
        $this->merchantRow($urls['pending'], ['status' => 'pending', 'attempts' => 5, 'next_attempt_at' => $past, 'last_attempt_at' => $past]);
        foreach ($urls as $url) {
            $this->peerTransaction($this->user->id, $url);
        }

        $this->assertSame(0, $this->tend());

        $this->assertLogoOutcome($urls['unavailable'], 'unavailable', 'timeout', attempts: 5, message: 'unavailable keeps its code');
        $this->assertLogoOutcome($urls['refused'], 'refused', 'not_found', attempts: 5, httpStatus: 404, message: 'refused keeps its code');
        $this->assertLogoOutcome($urls['retrying'], 'unavailable', 'gave_up', attempts: 5, message: 'a retrying row at the cap is closed out');
        $this->assertLogoOutcome($urls['pending'], 'unavailable', 'gave_up', attempts: 5, message: 'a pending row at the cap is closed out');
    }

    #[Test]
    public function stale_job_cannot_overwrite(): void
    {
        $url = $this->cdn->url('/stale.png');
        $this->syncAddresses([$url]);
        $foreign = (string) Str::uuid();

        // While the job is "on the network", another claim takes the row over.
        $this->logoResolver->beforeAnswering(function (string $host) use ($foreign) {
            DB::table('plaid_merchant_logos')->update(['claim_token' => $foreign]);
        });

        $this->travel(1)->minutes();
        $this->tend();
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'tend queued the logo job');
        $this->workQueueOnce();

        $this->assertSame(1, $this->cdn->requestCount('/stale.png'), 'premise: the job did fetch and vet the picture');
        $row = $this->rowOf($url);
        $this->assertSame($foreign, $row->claim_token, 'the stale job did not write its result');
        $this->assertNotSame('stored', $row->status);
        $this->assertNull($row->image_id);
        $this->assertSame(0, DB::table('plaid_logo_images')->count(), 'and stored no picture');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function stale_job_cannot_record_a_failure_over_another_claim(): void
    {
        $url = $this->cdn->url('/stale-fail.png');
        $this->cdn->script('/stale-fail.png', ['mode' => 'status', 'status' => 429]);
        $this->syncAddresses([$url]);
        $foreign = (string) Str::uuid();

        $this->logoResolver->beforeAnswering(function (string $host) use ($foreign) {
            DB::table('plaid_merchant_logos')->update(['claim_token' => $foreign]);
        });

        $this->travel(1)->minutes();
        $this->tend();
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'tend queued the logo job');
        $this->workQueueOnce();

        $this->assertSame(1, $this->cdn->requestCount('/stale-fail.png'), 'premise: the job did fetch and got its failure');
        $row = $this->rowOf($url);
        $this->assertSame($foreign, $row->claim_token, 'the stale job did not write its failure');
        $this->assertSame('pending', $row->status, 'the other claim\'s row is untouched');
        $this->assertNull($row->failure);
        $this->assertNull($row->http_status);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function an_unexpected_throwable_is_recorded_as_interrupted_and_never_reaches_failed_jobs(): void
    {
        $url = $this->cdn->url('/boom.png');
        $this->syncAddresses([$url]);
        $this->logoResolver->throwing();

        $this->travel(1)->minutes();
        $this->tend();
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'tend queued the logo job');
        $this->workQueueOnce();

        $this->assertLogoOutcome($url, 'retrying', 'interrupted', attempts: 1);
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count(), 'the job is finished, not released for another go');
    }
}
