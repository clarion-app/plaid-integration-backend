<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Jobs\ReadRealtimeBalanceJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T045: a reading never shows in progress past two minutes, a late
 * answer is discarded, and a job that cannot start in time makes no call
 * (research R5, G14, FR-011, quickstart section 7, user story 2 scenario 5).
 * The limits come from the defaults: progress limit 120 s, start window 45 s
 * (120 - 60 - 5 - 10), job timeout 75 s (60 + 15).
 */
class BalanceProgressLimitTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private Carbon $requestedAt;

    private function request(bool $script = true): void
    {
        $this->setUpBalanceLink();
        if ($script) {
            $this->scriptReading('acc-2', 400.5, 599.5);
        }
        $this->requestReading('acc-2');
        $this->requestedAt = Carbon::now();
    }

    private function assertBalanceUntouched(string $why): void
    {
        $account = $this->accountJson('acc-2');
        $this->assertSame('250.0000', $account['current_balance'], $why);
        $this->assertSame('750.0000', $account['available_balance'], $why);
        $this->assertSame('cached', $this->sourceOf('acc-2'), $why);
        $this->assertNull($account['balance_realtime_at'], $why);
    }

    #[Test]
    public function a_job_that_starts_46_seconds_after_the_request_makes_no_call_and_ends_expired(): void
    {
        $this->request();
        $this->travelTo($this->requestedAt->copy()->addSeconds(46));

        $this->runReadingJob();

        $this->assertSame(0, $this->balanceCalls(), 'no billed call');
        $row = $this->readingRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('expired', $row->outcome);
        $this->assertNull($row->started_at, 'it never started');
        $this->assertBalanceUntouched('nothing is written');
        $this->assertSame('expired', $this->accountJson('acc-2')['realtime_balance']['outcome']);
    }

    #[Test]
    public function a_job_that_starts_44_seconds_after_the_request_makes_the_call(): void
    {
        $this->request();
        $this->travelTo($this->requestedAt->copy()->addSeconds(44));

        $this->runReadingJob();

        $this->assertSame(1, $this->balanceCalls());
        $this->assertSame('ok', $this->readingRow()->outcome);
        $this->assertSame('400.5000', $this->accountJson('acc-2')['current_balance']);
    }

    #[Test]
    public function a_result_recorded_after_120_seconds_is_discarded_and_the_reading_reads_expired(): void
    {
        $this->request(script: false);
        // The call starts inside the window, and Plaid's answer arrives at +121 s.
        $this->plaid->route(self::BALANCE_PATH, function (RequestInterface $request) {
            $this->travelTo($this->requestedAt->copy()->addSeconds(121));

            return PlaidResponses::balanceGet([PlaidResponses::account('acc-2', current: 400.5, available: 599.5)]);
        });
        $this->travelTo($this->requestedAt->copy()->addSeconds(10));

        $this->runReadingJob();

        $this->assertSame(1, $this->balanceCalls(), 'premise: the call was made');
        $this->assertBalanceUntouched('the late answer is discarded');
        $reading = $this->accountJson('acc-2')['realtime_balance'];
        $this->assertSame('ended', $reading['state']);
        $this->assertSame('expired', $reading['outcome']);
        $this->assertSame(self::EXPIRED_BALANCE, $reading['message']);
        $this->assertSame('expired', $this->readingRow()->outcome, 'and the stored row says so');
    }

    #[Test]
    public function in_progress_turns_to_expired_at_120_seconds_on_read_with_no_writer_running(): void
    {
        $this->request();
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: the job is queued and no worker ever runs');

        $this->travelTo($this->requestedAt->copy()->addSeconds(119));
        $reading = $this->accountJson('acc-2')['realtime_balance'];
        $this->assertSame('in_progress', $reading['state'], 'still within the limit at 119 s');
        $this->assertTrue(Carbon::parse($reading['in_progress_until'])->equalTo($this->requestedAt->copy()->addSeconds(120)), 'in_progress_until = requested_at + 120 s');

        $this->travelTo($this->requestedAt->copy()->addSeconds(120));
        $reading = $this->accountJson('acc-2')['realtime_balance'];
        $this->assertSame('ended', $reading['state']);
        $this->assertSame('expired', $reading['outcome']);
        $this->assertSame(self::EXPIRED_BALANCE, $reading['message']);
        $this->assertNull($reading['in_progress_until']);
        $this->assertTrue(Carbon::parse($reading['ended_at'])->equalTo($this->requestedAt->copy()->addSeconds(120)), 'it ended at the limit');
        $this->assertBalanceUntouched('nothing was written by the display');
    }

    #[Test]
    public function a_duplicated_job_payload_run_twice_makes_one_call(): void
    {
        $this->request();
        $row = DB::table('jobs')->first();
        $copy = (array) $row;
        unset($copy['id']);
        DB::table('jobs')->insert($copy);
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: the same payload is queued twice');
        $this->travel(5)->seconds();

        $this->runReadingJob();
        $this->runReadingJob();

        $this->assertSame(1, $this->balanceCalls(), 'the second finds state != queued and leaves');
        $this->assertSame('ok', $this->readingRow()->outcome);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    #[Test]
    public function a_link_set_to_removing_before_the_job_starts_ends_stopped_with_no_call(): void
    {
        $this->request();
        PlaidItemSyncState::where('plaid_item_id', $this->itemId)->update(['status' => PlaidItemSyncState::STATUS_REMOVING]);
        $this->travel(5)->seconds();

        $this->runReadingJob();

        $this->assertSame(0, $this->balanceCalls());
        $row = $this->readingRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('stopped', $row->outcome);
        $this->assertBalanceUntouched('nothing is written');
    }

    #[Test]
    public function the_job_is_bounded_never_retried_and_runs_on_the_balance_queue(): void
    {
        config(['plaid-integration.balance_queue' => 'balance-readings']);
        $this->request();

        $job = $this->queuedReading();
        $this->assertInstanceOf(ReadRealtimeBalanceJob::class, $job, 'premise: a reading job is queued');
        $this->assertTrue(property_exists($job, 'timeout'), 'the job declares a $timeout');
        $this->assertSame((int) config('plaid-integration.balance_http_timeout_seconds') + 15, $job->timeout, '$timeout = the balance HTTP timeout + 15');
        $this->assertSame(1, $job->tries);
        $this->assertFalse(property_exists($job, 'backoff'), 'no backoff');
        $this->assertFalse(method_exists($job, 'backoff'), 'no backoff');
        $this->assertFalse(method_exists($job, 'retryUntil'), 'no retryUntil');
        $this->assertSame('balance-readings', DB::table('jobs')->value('queue'), 'it is queued on balance_queue');
        $this->assertSame('balance-readings', $job->queue);
    }
}
