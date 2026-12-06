<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T024: the follow-up checks of a fetch from the bank (research R4,
 * guarantees G2 to G4, FR-002/003/022, quickstart section 7).
 *
 * Checks are requested only by `plaid:sync-items` through SyncDispatcher, at
 * +1/+3/+6/+10/+15 minutes from the instant Plaid accepted the request. Every
 * test drives the HTTP route, the sweep command and a real queue worker, and
 * counts billed calls at the Plaid transport.
 */
class BankFetchFollowUpTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions;

    private function syncState(): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
    }

    /** @return list<string> every statement run while $work executes */
    private function statementsDuring(callable $work): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $work();

        return $statements;
    }

    #[Test]
    public function checks_are_requested_at_one_three_six_ten_and_fifteen_minutes_from_acceptance_and_no_other_minute(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();
        $downloadsBefore = $this->callsTo('/transactions/sync');

        $queuedAt = $this->sweepMinutes(25);

        $this->assertSame([1, 3, 6, 10, 15], $queuedAt, 'a download is requested at exactly these minutes from acceptance');
        $this->assertSame($downloadsBefore + 5, $this->callsTo('/transactions/sync'), 'five checks, each one /transactions/sync download, no sixth');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'the only billed call is the one the owner asked for');
        $this->assertSame(0, $this->callsTo('/accounts/balance/get'));

        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('nothing_new', $row->outcome, 'nothing new at any of the five checks');
        $this->assertSame(5, (int) $row->checks_used);
        $this->assertNull($row->next_check_at);
        $this->assertNull($row->check_requested_at);
        $this->assertNotNull($row->ended_at);
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function every_check_download_is_pushed_by_a_sweep_run_and_never_by_the_request(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();

        Queue::fake();
        $this->acceptFetch();
        Queue::assertNotPushed(SyncPlaidItemJob::class);

        $this->sweepAt(0.5);
        Queue::assertNotPushed(SyncPlaidItemJob::class);

        $this->sweepAt(1);
        Queue::assertPushed(SyncPlaidItemJob::class, 1);

        // The first check never finishes under the fake queue: no second check starts over it.
        foreach ([2, 3, 4] as $minute) {
            $this->sweepAt($minute);
        }
        Queue::assertPushed(SyncPlaidItemJob::class, 1);
        $this->assertSame('following_up', $this->fetchRow()->state);
    }

    #[Test]
    public function running_the_download_alone_pushes_nothing_and_writes_no_fetch_row(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();

        $this->assertSame(1, $this->sweepAt(1), 'the sweep requested the first check');
        $this->assertNotNull($this->fetchRow(), 'premise: the fetch row exists');
        $before = (array) $this->fetchRow();

        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame(0, DB::table('jobs')->count(), 'the job never queues itself');
        $this->assertSame(1, DB::table('plaid_bank_fetches')->count(), 'no fetch row is written by the job');
        $this->assertSame($before, (array) $this->fetchRow(), 'the job leaves the fetch row byte for byte as the sweep wrote it');
    }

    #[Test]
    public function running_download_counts_as_the_check(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();

        // An owner's Refresh queued a download just before the first check is due.
        $this->travelTo($this->acceptedAt->copy()->addSeconds(30));
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))
            ->assertStatus(202)->assertJsonPath('queued', true);
        $this->assertSame(1, $this->queuedDownloads(), 'premise: one download is queued and not yet run');

        $this->assertSame(1, $this->sweepAt(1), 'the check is due, but the queued download is the only one: no second job');
        $row = $this->fetchRow();
        $this->assertSame(1, (int) $row->checks_used, 'the queued download uses the check');
        $this->assertNotNull($row->check_requested_at);

        $this->drainDownloads();
        $this->assertSame(0, $this->sweepAt(2), 'its finish satisfies the check; the next one is not due yet');
        $row = $this->fetchRow();
        $this->assertNull($row->check_requested_at, 'the finished download satisfied the outstanding check');
        $this->assertSame($this->acceptedAt->copy()->addMinutes(3)->toDateTimeString(), Carbon::parse($row->next_check_at)->toDateTimeString(), 'the next check is timed from acceptance');

        $this->assertSame(1, $this->sweepAt(3), 'the second check is requested at +3 minutes');
        $this->assertSame(2, (int) $this->fetchRow()->checks_used);
        $this->assertSame('following_up', $this->fetchRow()->state);
    }

    #[Test]
    public function a_slow_download_keeps_the_window_at_fifteen_minutes(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();

        $this->assertSame(1, $this->sweepAt(1), 'the first check is requested at +1');
        // The worker is slow: it only finishes the first check at +4, after the second check's offset (+3).
        $this->travelTo($this->acceptedAt->copy()->addMinutes(4));
        $this->drainDownloads();

        $queuedAt = $this->sweepMinutes(25, from: 4);

        $this->assertCount(4, $queuedAt, 'the other four checks still run');
        $this->assertSame([10, 15], array_slice($queuedAt, -2), 'the last two checks stay at +10 and +15 from acceptance, not from the slow finish');
        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('nothing_new', $row->outcome);
        $this->assertTrue(
            Carbon::parse($row->ended_at)->lessThanOrEqualTo($this->acceptedAt->copy()->addMinutes(16)->addSeconds(1)),
            'the window stays at fifteen minutes plus the sweep that notices it was over'
        );
    }

    #[Test]
    public function a_check_whose_download_fails_leaves_the_retry_timing_as_an_ordinary_failed_download_does(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads(firstPages: [PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500)]);
        $this->acceptFetch();

        $this->assertSame(1, $this->sweepAt(1));
        $runAt = Carbon::now();
        $this->drainDownloads();

        $state = $this->syncState();
        $ladder = array_values(config('plaid-integration.retry_ladder_minutes'));
        $this->assertSame('failed', $state->status, 'the failed check is an ordinary failed download');
        $this->assertSame(1, $state->retry_count);
        $this->assertSame($runAt->copy()->addMinutes($ladder[0])->toDateTimeString(), $state->next_retry_at?->toDateTimeString(), 'next_retry_at follows retry_ladder_minutes');
        $this->assertSame(0, DB::table('jobs')->count(), 'the job never queues itself');

        // The sweep's fetch step resolves the check; it never writes the retry columns.
        $this->sweepNow();
        $state = $this->syncState();
        $this->assertSame(1, $state->retry_count);
        $this->assertSame($runAt->copy()->addMinutes($ladder[0])->toDateTimeString(), $state->next_retry_at?->toDateTimeString(), 'the fetch never moves the retry schedule');

        $this->assertSame(1, $this->sweepAt(2), 'the retry that is due is queued once: the fetch does not queue a second download beside it');
    }

    #[Test]
    public function a_download_not_requested_by_the_fetch_that_started_after_acceptance_and_changes_a_row_ends_the_fetch_found_without_using_a_check(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads(firstPages: [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', name: 'Fixture Arrival')], nextCursor: 'cursor-arrival'),
        ]);
        $this->acceptFetch();
        $downloadsBefore = $this->callsTo('/transactions/sync');

        $this->travelTo($this->acceptedAt->copy()->addSeconds(30));
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(202);
        $this->drainDownloads();
        $this->assertContains('Fixture Arrival', $this->transactionNames(), 'premise: the Refresh download stored a new transaction');

        $this->assertSame(0, $this->sweepAt(1), 'the fetch is over: no check is requested');
        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('found', $row->outcome);
        $this->assertSame(0, (int) $row->checks_used, 'no check was used');
        $this->assertSame($downloadsBefore + 1, $this->callsTo('/transactions/sync'), 'only the Refresh download');
    }

    #[Test]
    public function download_started_before_acceptance_does_not_count(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());

        // An hourly download is running when the owner asks for the fetch: its
        // /transactions/sync transport callback sends the POST through the HTTP
        // kernel (so Plaid accepts the fetch while the download runs), then
        // answers a page that adds a transaction.
        $nested = null;
        $this->plaid->route('/transactions/sync', function () use (&$nested) {
            $this->travel(30)->seconds();
            $nested = $this->postFetch();
            $this->acceptedAt = Carbon::now();

            return PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', name: 'Fixture Hourly')], nextCursor: 'cursor-hourly');
        });
        $this->requestSync($this->itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertNotNull($nested, 'premise: the callback sent the request');
        $this->assertSame(202, $nested->status(), 'premise: Plaid accepted the fetch while the download ran');
        $this->assertSame(['Fixture Bakery', 'Fixture Coffee Shop', 'Fixture Hourly'], $this->transactionNames(), 'premise: the running download changed rows');

        $this->assertSame('following_up', $this->fetchRow()->state, 'a download that started before acceptance never ends the fetch found');
        $this->assertSame('in_progress', $this->bankFetchJson()['state']);

        $queuedAt = $this->sweepMinutes(25);
        $this->assertSame([1, 3, 6, 10, 15], $queuedAt, 'the checks run as usual');
        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('nothing_new', $row->outcome, 'a later check that changes nothing still ends nothing_new');
        $this->assertSame(1, count(array_keys($this->transactionNames(), 'Fixture Hourly', true)), 'the transaction is stored once');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    /**
     * Reconciliation (spec 142 T094): stored timestamps keep whole seconds, so a
     * download that started earlier in the same second as acceptance is stored
     * with the same second as accepted_at. It still started before Plaid
     * accepted the fetch (FR-003, R4 rule 2), so it must not end the fetch found.
     */
    #[Test]
    public function a_download_that_started_earlier_in_the_same_second_as_acceptance_does_not_count(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());

        $nested = null;
        $this->plaid->route('/transactions/sync', function () use (&$nested) {
            // The download started at a whole second; the owner's fetch is
            // accepted 600 ms later, inside the same second.
            $this->travel(600)->milliseconds();
            $nested = $this->postFetch();
            $this->acceptedAt = Carbon::now();

            return PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', name: 'Fixture Same Second')], nextCursor: 'cursor-same-second');
        });
        $this->requestSync($this->itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertNotNull($nested, 'premise: the callback sent the request');
        $this->assertSame(202, $nested->status(), 'premise: Plaid accepted the fetch while the download ran');
        $this->assertContains('Fixture Same Second', $this->transactionNames(), 'premise: the running download changed a row');
        $this->assertSame(
            $this->acceptedAt->copy()->startOfSecond()->toIso8601ZuluString(),
            Carbon::parse($this->syncState()->getRawOriginal('transactions_changed_at'))->toIso8601ZuluString(),
            'premise: the download is dated with the same stored second as the acceptance'
        );

        $this->sweepAt(0.5);

        $this->assertSame('following_up', $this->fetchRow()->state, 'a download that started before acceptance never ends the fetch found, even within the same second');
        $this->assertNull($this->fetchRow()->outcome);
    }

    /**
     * Reconciliation (spec 142 T094): SyncPlaidItemJob is ShouldBeUnique. When
     * its cache-held unique lock is still held as a check is requested (a
     * download that has stamped its finish but whose worker has not yet
     * released the lock, or a lock left by a rolled-back dispatch), the
     * dispatcher stamps the request and Laravel silently drops the job. The
     * fetch must still end within its window, with no billed call and no
     * download, and never show in progress past accepted_at + 20 minutes.
     */
    #[Test]
    public function a_check_whose_job_is_swallowed_by_a_held_unique_lock_still_ends_the_fetch_within_its_window(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();
        $syncsBefore = $this->callsTo('/transactions/sync');

        $held = \Illuminate\Support\Facades\Cache::lock(
            \Illuminate\Bus\UniqueLock::getKey(new SyncPlaidItemJob($this->itemId)),
            (int) config('plaid-integration.lock_seconds')
        );
        $this->assertTrue($held->get(), 'premise: the unique lock is taken');

        try {
            $this->assertSame(0, $this->sweepAt(1), 'the first check is requested but its job is dropped');
            $this->assertNotNull($this->fetchRow()->check_requested_at, 'premise: the check was counted');
            $this->assertSame(1, (int) $this->fetchRow()->checks_used);

            for ($minute = 2; $minute <= 25; $minute++) {
                $this->sweepAt($minute);
                $view = $this->bankFetchJson();
                if ($view['state'] === 'in_progress') {
                    $this->assertLessThanOrEqual(
                        $this->acceptedAt->copy()->addMinutes(20)->getTimestamp(),
                        Carbon::parse($view['in_progress_until'])->getTimestamp(),
                        "minute {$minute}: never in progress past the window and its margin"
                    );
                    $this->assertLessThan(20, $minute, "minute {$minute}: no longer in progress after the window and its margin");
                }
            }
        } finally {
            $held->forceRelease();
        }

        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('no_result', $row->outcome, 'ends without a confirmed result');
        $this->assertSame(
            $this->acceptedAt->copy()->addMinutes(20)->toIso8601ZuluString(),
            Carbon::parse($row->ended_at)->toIso8601ZuluString(),
            'stored by the first sweep at the deadline'
        );
        $this->assertSame(0, $this->queuedDownloads(), 'nothing was queued');
        $this->assertSame($syncsBefore, $this->callsTo('/transactions/sync'), 'no download ran');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'one billed call, never repeated');
    }

    #[Test]
    public function a_running_download_that_started_before_acceptance_satisfies_the_check_timing_but_not_found(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());

        // The download is still running when the first check is due: inside its
        // /transactions/sync callback, the owner asks for the fetch, the clock
        // moves to +1 minute and the sweep runs.
        $queuedBeforeSweep = $queuedDuringSweep = null;
        $this->plaid->route('/transactions/sync', function () use (&$queuedBeforeSweep, &$queuedDuringSweep) {
            $this->travel(30)->seconds();
            $this->postFetch()->assertStatus(202);
            $this->acceptedAt = Carbon::now();

            $this->travelTo($this->acceptedAt->copy()->addMinute());
            $queuedBeforeSweep = $this->queuedDownloads();
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $queuedDuringSweep = $this->queuedDownloads();

            $this->travelTo($this->acceptedAt->copy()->addSeconds(90));

            return PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', name: 'Fixture Slow')], nextCursor: 'cursor-slow');
        });
        $this->requestSync($this->itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame($queuedBeforeSweep, $queuedDuringSweep, 'the sweep queued no second download beside the running one');
        $row = $this->fetchRow();
        $this->assertSame(1, (int) $row->checks_used, 'the running download used the first check');
        $this->assertSame('following_up', $row->state, 'it started before acceptance, so its rows do not end the fetch found');
        $this->assertContains('Fixture Slow', $this->transactionNames(), 'premise: the download did change rows');

        $this->assertSame(0, $this->sweepAt(2));
        $row = $this->fetchRow();
        $this->assertNull($row->check_requested_at, 'its finish satisfied the check');
        $this->assertSame($this->acceptedAt->copy()->addMinutes(3)->toDateTimeString(), Carbon::parse($row->next_check_at)->toDateTimeString());
        $this->assertSame('following_up', $row->state);

        $queuedAt = $this->sweepMinutes(25, from: 3);
        $this->assertSame([3, 6, 10, 15], $queuedAt, 'the other four checks follow');
        $row = $this->fetchRow();
        $this->assertSame('nothing_new', $row->outcome);
        $this->assertSame(5, (int) $row->checks_used);
    }

    #[Test]
    public function the_sweep_stopped_shows_no_result_at_twenty_minutes_on_read_and_the_next_sweep_stores_it(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();

        $this->travelTo($this->acceptedAt->copy()->addMinutes(19)->addSeconds(59));
        $bankFetch = $this->bankFetchJson();
        $this->assertSame('in_progress', $bankFetch['state'], 'still inside the window plus margin');
        $this->assertSame($this->acceptedAt->copy()->addMinutes(20)->toDateTimeString(), Carbon::parse($bankFetch['in_progress_until'])->toDateTimeString());

        $this->travelTo($this->acceptedAt->copy()->addMinutes(20));
        $bankFetch = $this->bankFetchJson();
        $this->assertSame('ended', $bankFetch['state'], 'no sweep ran, and the read shows the fetch over');
        $this->assertSame('no_result', $bankFetch['outcome']);
        $this->assertNull($bankFetch['in_progress_until']);
        $this->assertSame('following_up', $this->fetchRow()->state, 'premise: no writer ran, so the stored row is unchanged');

        $this->sweepNow();
        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state, 'the next sweep stores it');
        $this->assertSame('no_result', $row->outcome);
        $this->assertNotNull($row->ended_at);
        $this->assertSame(0, $this->queuedDownloads(), 'a late sweep requests no check');
    }

    #[Test]
    public function a_requesting_row_older_than_the_call_timeout_plus_sixty_seconds_reads_as_no_result_and_the_sweep_stores_it(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $timeout = (int) config('plaid-integration.bank_fetch_http_timeout_seconds');
        $requestedAt = Carbon::now();
        DB::table('plaid_bank_fetches')->insert([
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $this->itemId,
            'user_id'       => $this->user->id,
            'state'         => 'requesting',
            'attempt_id'    => (string) Str::uuid(),
            'requested_at'  => $requestedAt->toDateTimeString(),
            'checks_used'   => 0,
            'created_at'    => $requestedAt->toDateTimeString(),
            'updated_at'    => $requestedAt->toDateTimeString(),
        ]);

        $this->travelTo($requestedAt->copy()->addSeconds($timeout + 59));
        $this->assertSame('in_progress', $this->bankFetchJson()['state'], 'the call may still be answering');

        $this->travelTo($requestedAt->copy()->addSeconds($timeout + 60));
        $bankFetch = $this->bankFetchJson();
        $this->assertSame('ended', $bankFetch['state']);
        $this->assertSame('no_result', $bankFetch['outcome'], 'a request whose process died reads as ended');
        $this->assertSame('requesting', $this->fetchRow()->state, 'premise: nothing stored it yet');

        $this->sweepNow();
        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('no_result', $row->outcome);
        $this->assertSame(0, $this->callsTo('/transactions/refresh'));
    }

    /** @return array<string, array{0: string}> */
    public static function linksThatStopTheFetch(): array
    {
        return [
            'needs_attention'  => ['needs_attention'],
            'disconnected'     => ['disconnected'],
            'removing'         => ['removing'],
            'keys_changed'     => ['keys_changed'],
            'secret_gone'      => ['secret_gone'],
        ];
    }

    #[DataProvider('linksThatStopTheFetch')]
    #[Test]
    public function a_link_that_stops_being_eligible_ends_the_fetch_stopped_and_no_further_check_is_requested(string $how): void
    {
        $this->setUpFetchLink();
        $failing = match ($how) {
            'needs_attention' => [PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED')],
            'disconnected'    => [PlaidResponses::error('INVALID_INPUT', 'INVALID_ACCESS_TOKEN')],
            default           => [],
        };
        $this->scriptQuietDownloads(firstPages: $failing);
        $this->acceptFetch();

        switch ($how) {
            case 'needs_attention':
            case 'disconnected':
                $this->assertSame(1, $this->sweepAt(1), 'the first check is requested');
                $this->drainDownloads();
                $this->assertSame($how, $this->itemJson()['status'], 'premise: the check download put the link in this state');
                break;
            case 'removing':
                $this->travelTo($this->acceptedAt->copy()->addSeconds(30));
                $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data=true'))->assertStatus(202);
                break;
            case 'keys_changed':
                $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
                    'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
                ])->assertOk();
                break;
            case 'secret_gone':
                PlaidItemSecret::where('plaid_item_id', $this->itemId)->forceDelete();
                break;
        }
        $downloads = $this->callsTo('/transactions/sync');

        for ($minute = 2; $minute <= 20; $minute++) {
            $this->assertSame(0, $this->sweepAt($minute), "no download is requested at +{$minute} min once the link cannot be synced");
        }

        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('stopped', $row->outcome);
        $this->assertSame($downloads, $this->callsTo('/transactions/sync'), 'no further download reached Plaid');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    #[Test]
    public function sweep_step_costs_one_query_when_idle(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet());
        $this->seedIdleFetchRow($this->itemId, 'idle');

        $one = $this->idleSweepStatements();

        foreach (['b', 'c', 'd', 'e'] as $key) {
            $id = $this->linkAndSync($this->user, $this->plaid, [PlaidResponses::transaction('tx-'.$key, 'acc-'.$key)], [PlaidResponses::account('acc-'.$key)],
                $this->linkRequestBody(institutionId: 'ins_'.$key, institutionName: 'Fixture Bank '.$key, accounts: [['id' => 'acc-'.$key, 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking']]),
                'item-'.$key);
            $this->seedIdleFetchRow($id, $key === 'b' ? 'ended' : 'idle');
        }
        $this->assertSame(5, DB::table('plaid_items')->count(), 'premise: five links');

        $five = $this->idleSweepStatements();

        $readsOf = fn (array $sql) => count(array_filter($sql, fn (string $s) => str_starts_with(strtolower(ltrim($s)), 'select') && str_contains($s, 'plaid_bank_fetches')));
        $this->assertSame(1, $readsOf($one), 'one statement reads plaid_bank_fetches per run with one link');
        $this->assertSame(1, $readsOf($five), 'one statement reads plaid_bank_fetches per run with five links');
        // The cache lock's own housekeeping (Laravel's database lock deletes
        // expired locks on a 2-in-100 lottery) is not the sweep's work and
        // varies from run to run, so it is left out of the comparison.
        $own = fn (array $sql) => array_values(array_filter($sql, fn (string $s) => !str_contains($s, 'cache_locks')));
        $this->assertSame(count($own($one)), count($own($five)), "the sweep's total statement count is the same for 1 and 5 idle links");
    }

    private function seedIdleFetchRow(string $itemId, string $state): void
    {
        $now = Carbon::now()->toDateTimeString();
        DB::table('plaid_bank_fetches')->insert([
            'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $this->user->id,
            'state' => $state, 'checks_used' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @return list<string> */
    private function idleSweepStatements(): array
    {
        $this->travelTo(Carbon::parse(self::T0)->addMinutes(5));

        return $this->statementsDuring(fn () => $this->assertSame(0, Artisan::call('plaid:sync-items')));
    }
}
