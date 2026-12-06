<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Events\PlaidAccountChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T077 (G15, R11 "Removal", QS section 8, edge case "Link removed or
 * needing attention during a fetch or reading"): a removal, or a download that
 * leaves the link needing the owner, wins over a fetch or a reading in
 * progress. The checks stop, a late reading is discarded, no account comes
 * back from a removal, and the link's status follows the existing rules.
 * Removal runs as the owner does it (DELETE /items/{id}) and as the real
 * RemovePlaidItemJob on a worker.
 */
class OnDemandRemovalTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private function deleteLink(bool $keepData): TestResponse
    {
        return $this->actingAs($this->user, 'api')
            ->deleteJson($this->api('/items/'.$this->itemId.'?keep_data='.($keepData ? 'true' : 'false')));
    }

    private function syncState(): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
    }

    /** Let the real worker run the queued removal, with Plaid answering the revoke. */
    private function runRemoval(): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function removing_the_link_during_a_fetch_stops_the_checks_and_the_fetch_shows_stopped(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();
        $this->assertSame(1, $this->sweepAt(1), 'premise: the first check ran');
        $this->drainDownloads();
        $this->assertSame('in_progress', $this->bankFetchJson()['state'], 'premise: the fetch is still going');
        $syncsBefore = $this->callsTo('/transactions/sync');

        $this->travelTo($this->acceptedAt->copy()->addMinutes(2));
        $this->deleteLink(keepData: true)->assertStatus(202);
        $shown = $this->bankFetchJson();
        $this->assertSame('ended', $shown['state'], 'the removal ends what the owner sees at once');
        $this->assertSame('stopped', $shown['outcome']);

        // Before the next check is due: the sweep itself ends the stored fetch (R11), the dispatcher is not what notices.
        $this->assertSame(0, $this->sweepAt(2.5), 'no check is requested for a link being removed');
        $this->assertSame('ended', $this->fetchRow()->state, 'the sweep ended the stored fetch');
        $this->assertSame('stopped', $this->fetchRow()->outcome);
        $this->assertSame(0, $this->sweepAt(3), 'and the due check is not requested either');
        $this->assertSame('ended', $this->fetchRow()->state, 'the sweep ended the stored fetch');
        $this->assertSame('stopped', $this->fetchRow()->outcome);

        $this->runRemoval();
        $this->assertSame('disconnected', $this->syncState()->status, 'the removal went on as it does today');
        $this->assertSame([], array_filter($this->sweepMinutes(30, from: 4)), 'no check is ever requested afterwards');
        $this->assertSame($syncsBefore, $this->callsTo('/transactions/sync'), 'no download after the removal');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
        $this->assertSame('stopped', $this->bankFetchJson()['outcome']);
    }

    #[Test]
    public function removing_during_the_refresh_call_is_stopped(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $removal = null;
        $this->plaid->route('/transactions/refresh', function () use (&$removal) {
            $removal = $this->deleteLink(keepData: true);

            return PlaidResponses::transactionsRefresh();
        });

        $response = $this->postFetch();
        $this->acceptedAt = \Illuminate\Support\Carbon::now(); // the sweep helpers count minutes from the request

        $this->assertNotNull($removal, 'premise: the removal was sent while Plaid was being asked');
        $this->assertSame(202, $removal->status(), 'premise: the removal was accepted');
        $response->assertStatus(200)
            ->assertJsonPath('data.bank_fetch.state', 'ended')
            ->assertJsonPath('data.bank_fetch.outcome', 'stopped');
        $row = $this->fetchRow();
        $this->assertSame('ended', $row->state);
        $this->assertSame('stopped', $row->outcome);
        $this->assertNull($row->accepted_at, 'the request was not accepted for follow-up');
        $this->assertNull($row->next_check_at);
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));

        $this->assertSame([], $this->sweepMinutes(20), 'no check is ever requested by the sweep');
        $this->assertSame('removing', $this->syncState()->status, 'premise: the removal waits for its worker');
        $this->runRemoval();
        $this->assertSame('disconnected', $this->syncState()->status, 'the removal proceeds as today');
        $this->assertSame('stopped', $this->fetchRow()->outcome);
    }

    #[Test]
    public function a_download_that_needs_the_owner_during_a_fetch_stops_it_and_the_link_follows_the_existing_rules(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();
        $this->plaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));

        $this->assertSame(1, $this->sweepAt(1), 'the first check is requested');
        $this->drainDownloads();
        $syncs = $this->callsTo('/transactions/sync');

        $item = $this->itemJson();
        $this->assertSame('needs_attention', $item['status'], 'the download put the link in the state a download does');
        $this->assertSame('ITEM_LOGIN_REQUIRED', $item['attention_reason']);
        $this->assertSame('ended', $item['bank_fetch']['state']);
        $this->assertSame('stopped', $item['bank_fetch']['outcome']);

        // Before the next check is due, so only the sweep's own look at the link can end the stored fetch.
        $this->assertSame(0, $this->sweepAt(2));
        $this->assertSame('ended', $this->fetchRow()->state, 'the sweep ended the stored fetch');
        $this->assertSame('stopped', $this->fetchRow()->outcome);
        $this->assertSame(0, $this->sweepAt(3));
        $this->assertSame([], $this->sweepMinutes(25, from: 4), 'no more checks');
        $this->assertSame($syncs, $this->callsTo('/transactions/sync'));
        $this->assertSame('stopped', $this->fetchRow()->outcome);
        $this->assertSame('ITEM_LOGIN_REQUIRED', $this->syncState()->attention_reason);
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    #[Test]
    public function removing_the_link_after_a_reading_was_queued_makes_no_call_and_brings_no_account_back(): void
    {
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts();
        $before = (array) $this->accountRow('acc-2');
        $this->scriptReading('acc-2', 400.5, 599.5);
        $this->requestReading('acc-2');

        $this->deleteLink(keepData: false)->assertStatus(202);
        $this->runReadingJob();

        $this->assertSame(0, $this->balanceCalls(), 'the job found the link being removed and asked nobody');
        $this->assertSame('ended', $this->readingRow()->state);
        $this->assertSame('stopped', $this->readingRow()->outcome);
        $this->runRemoval();
        $this->assertNotNull($this->accountRow('acc-2')->deleted_at, 'the account stays removed');
        $this->assertNotNull($this->accountRow('acc-1')->deleted_at);
        $after = (array) $this->accountRow('acc-2');
        $this->assertSame($before['current_balance'], $after['current_balance']);
        $this->assertSame($before['available_balance'], $after['available_balance']);
        $this->assertNull($after['balance_realtime_at']);
        $this->assertSame('stopped', $this->readingRow()->outcome);
        $this->assertNoBalanceInAccountBroadcasts($recorder);
    }

    #[Test]
    public function removing_the_link_while_plaid_is_answering_a_reading_discards_the_result(): void
    {
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts();
        $before = (array) $this->accountRow('acc-2');
        $removal = null;
        $this->plaid->route(self::BALANCE_PATH, function () use (&$removal) {
            $removal = $this->deleteLink(keepData: false);

            return PlaidResponses::balanceGet([PlaidResponses::account('acc-2', current: 400.5, available: 599.5)]);
        });
        $this->requestReading('acc-2');
        $this->travel(5)->seconds();

        $this->runReadingJob();

        $this->assertNotNull($removal, 'premise: the removal was sent during the call');
        $this->assertSame(202, $removal->status());
        $this->assertSame(1, $this->balanceCalls(), 'premise: the call had been made');
        $this->assertSame('stopped', $this->readingRow()->outcome, 'the late result is discarded');
        $after = (array) $this->accountRow('acc-2');
        $this->assertSame($before['current_balance'], $after['current_balance'], 'Plaid\'s figure was not written');
        $this->assertSame($before['available_balance'], $after['available_balance']);
        $this->assertNull($after['balance_realtime_at']);

        $this->runRemoval();
        $this->assertNotNull($this->accountRow('acc-2')->deleted_at, 'the removal still removed the account');
        $this->assertNull($this->accountRow('acc-2')->balance_realtime_at);
        $this->assertNoBalanceInAccountBroadcasts($recorder);
    }

    /**
     * Reconciliation (spec 142 T094): with readings on their own queue
     * (PLAID_BALANCE_QUEUE, quickstart P8) the removal can finish before the
     * queued reading runs. The link is then soft-deleted with its accounts. The
     * reading still ends `stopped` with no call, its end is still announced
     * (the Account resource must not need a live link), nothing is logged as a
     * failed broadcast, and asking again is refused as account_unavailable.
     */
    #[Test]
    public function a_reading_that_runs_after_the_removal_finished_ends_stopped_and_is_still_announced(): void
    {
        config(['plaid-integration.balance_queue' => 'plaid-balance']);
        $this->setUpBalanceLink();
        $recorder = $this->recordBroadcasts();
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message;
        });
        $this->scriptReading('acc-2', 400.5, 599.5);
        $this->requestReading('acc-2');

        $this->deleteLink(keepData: false)->assertStatus(202);
        $this->runRemoval();
        $this->assertNotNull(DB::table('plaid_items')->where('id', $this->itemId)->value('deleted_at'), 'premise: the removal finished first');
        $eventsBefore = count($this->accountEvents($recorder));

        $this->travel(5)->seconds();
        \Illuminate\Support\Facades\Artisan::call('queue:work', [
            'connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'plaid-balance',
        ]);
        $this->assertNoFailedJobs();

        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the reading job ran');
        $this->assertSame(0, $this->balanceCalls(), 'no call for a removed link');
        $this->assertSame('stopped', $this->readingRow()->outcome);
        $this->assertSame([], array_values(array_filter($logged, fn ($m) => str_contains((string) $m, 'broadcast failed'))), 'no broadcast failed');
        $ended = array_slice($this->accountEvents($recorder), $eventsBefore);
        $this->assertNotSame([], $ended, 'the stopped reading is announced');
        $last = end($ended);
        $this->assertSame($this->accountId('acc-2'), $last['id']);
        $this->assertSame('ended', $last['realtime_balance']['state']);
        $this->assertSame('stopped', $last['realtime_balance']['outcome']);
        $this->assertFalse($last['realtime_balance']['offered']);
        $this->assertSame('cached', $last['balance_source']);

        $this->travel(10)->minutes();
        $this->postBalance('acc-2')->assertStatus(409)->assertJsonPath('error', 'account_unavailable');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing queued');
        $this->assertSame(0, $this->balanceCalls());
    }

    /** No PlaidAccountChanged after the removal carries a reading or its figures. */
    private function assertNoBalanceInAccountBroadcasts(\Tests\Support\RecordingBroadcaster $recorder): void
    {
        foreach ($recorder->payloadsFor(PlaidAccountChanged::class) as $payload) {
            $this->assertNotSame('realtime', $payload['balance_source'] ?? null, 'no account was announced as read in real time');
            $this->assertNotSame('400.5000', $payload['current_balance'] ?? null, 'Plaid\'s late figure was never announced');
            $this->assertNotSame('ok', $payload['realtime_balance']['outcome'] ?? null);
        }
    }
}
