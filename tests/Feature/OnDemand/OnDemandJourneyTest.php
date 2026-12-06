<?php

namespace Tests\Feature\OnDemand;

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
 * Spec 142 T085-T086: journeys that start from earlier state. A link, its
 * accounts and transactions are made the spec 137 way (POST /items and its
 * queued first download), then put in the state the migration leaves them in
 * (predateOnDemand()), and only then do the feature's routes, the sweep and the
 * queue act on them. Billed calls are counted at the Plaid transport.
 */
class OnDemandJourneyTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private function syncState(): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
    }

    #[Test]
    public function a_link_that_predates_the_feature_is_fetched_and_finds_the_new_transaction_once(): void
    {
        $this->setUpFetchLink();
        $this->predateOnDemand($this->itemId);
        $this->assertSame('idle', $this->bankFetchJson()['state'], 'premise: the old link reads as idle');
        $this->scriptQuietDownloads(firstPages: [
            PlaidResponses::syncPage(nextCursor: 'cursor-check-1'),
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', amount: 3.25, name: 'Fixture Arrival')], nextCursor: 'cursor-check-2'),
        ]);

        $this->acceptFetch();
        $this->assertSame(1, $this->sweepAt(1));
        $this->drainDownloads();
        $this->assertSame('in_progress', $this->bankFetchJson()['state'], 'nothing found at the first check');
        $this->assertSame(1, $this->sweepAt(3));
        $this->drainDownloads();
        $this->assertSame(0, $this->sweepAt(4));

        $fetch = $this->bankFetchJson();
        $this->assertSame('ended', $fetch['state']);
        $this->assertSame('found', $fetch['outcome']);
        $this->assertSame(1, count(array_keys($this->transactionNames(), 'Fixture Arrival', true)), 'listed once');
        $this->assertNotNull($this->syncState()->transactions_changed_at, 'the change was stamped on the old link');
        $this->assertSame([], array_filter($this->sweepMinutes(25, from: 5)));
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
        $this->assertSame(0, $this->callsTo(self::BALANCE_PATH));
    }

    #[Test]
    public function a_failed_link_with_a_pending_retry_keeps_its_retry_time_and_ladder_through_a_fetch(): void
    {
        $this->setUpFetchLink();
        $this->predateOnDemand($this->itemId);
        $err = fn () => PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500);
        $this->scriptQuietDownloads(firstPages: [$err(), $err()]);
        $ladder = array_values(config('plaid-integration.retry_ladder_minutes'));

        $this->requestSync($this->itemId); // clock moves one minute
        $failedAt = Carbon::now();
        $this->drainDownloads();
        $state = $this->syncState();
        $this->assertSame('failed', $state->status, 'premise: a real transient failure');
        $this->assertSame(1, $state->retry_count);
        $retryAt = $failedAt->copy()->addMinutes($ladder[0]);
        $this->assertSame($retryAt->toDateTimeString(), $state->next_retry_at->toDateTimeString(), 'premise: the retry is pending');

        $this->acceptFetch();
        $state = $this->syncState();
        $this->assertSame($retryAt->toDateTimeString(), $state->next_retry_at->toDateTimeString(), 'the fetch did not move the retry');
        $this->assertSame(1, $state->retry_count);

        // Before the retry is due the sweep queues nothing, fetch or no fetch.
        $this->travelTo($retryAt->copy()->subSeconds(10));
        $this->assertSame(0, $this->sweepNow(), 'no download before the retry is due');
        $this->assertSame($retryAt->toDateTimeString(), $this->syncState()->next_retry_at->toDateTimeString());

        // At the retry time exactly one download runs (the check and the retry are one).
        $this->travelTo($retryAt);
        $this->assertSame(1, $this->sweepNow(), 'the retry fires at the time it would have without the fetch, once');
        $secondFailureAt = Carbon::now();
        $this->drainDownloads();
        $state = $this->syncState();
        $this->assertSame('failed', $state->status, 'the retry failed again, as scripted');
        $this->assertSame(2, $state->retry_count, 'the ladder moved one step');
        $this->assertSame($secondFailureAt->copy()->addMinutes($ladder[1])->toDateTimeString(), $state->next_retry_at->toDateTimeString(), 'the next retry follows the ladder');

        // The ladder is not touched by the fetch's later checks: the next retry
        // is the next download, then the link recovers.
        $this->travelTo($state->next_retry_at->copy());
        $this->assertSame(1, $this->sweepNow());
        $this->drainDownloads();
        $this->assertSame('active', $this->syncState()->status);
        $this->assertNull($this->syncState()->next_retry_at);
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    #[Test]
    public function removing_a_predated_link_mid_fetch_stops_it_with_no_further_check(): void
    {
        $this->setUpFetchLink();
        $this->predateOnDemand($this->itemId);
        $this->scriptQuietDownloads();
        $this->acceptFetch();
        $this->assertSame(1, $this->sweepAt(1));
        $this->drainDownloads();
        $syncs = $this->callsTo('/transactions/sync');

        $this->travelTo($this->acceptedAt->copy()->addMinutes(2));
        $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data=true'))->assertStatus(202);
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame([], array_filter($this->sweepMinutes(30, from: 3)), 'no check after the removal');
        $this->assertSame('ended', $this->fetchRow()->state);
        $this->assertSame('stopped', $this->fetchRow()->outcome);
        $this->assertSame($syncs, $this->callsTo('/transactions/sync'));
        $this->assertSame('disconnected', $this->syncState()->status);
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    #[Test]
    public function a_predated_account_is_read_marked_kept_over_an_unchanged_cache_and_replaced_when_the_cache_moves(): void
    {
        $this->setUpBalanceLink();
        $this->predateOnDemand($this->itemId);
        $bridge = $this->enableRecordingBridge();
        $this->assertSame('cached', $this->sourceOf('acc-2'), 'premise: the old account reads as cached');
        $this->plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-quiet', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $cache = ['current' => 250.0, 'available' => 750.0];
        $this->plaid->routeAlways('/accounts/get', function () use (&$cache) {
            return PlaidResponses::accountsGet($this->balanceAccounts(cardCurrent: $cache['current'], cardAvailable: $cache['available']));
        });

        $this->readBalance('acc-2', 400.5, 599.5);
        $this->assertSame('realtime', $this->sourceOf('acc-2'));
        $this->assertSame('400.5000', $this->accountJson('acc-2')['current_balance']);
        $this->assertNotNull($this->accountRow('acc-2')->balance_realtime_at, 'the mark is set');
        $this->postBalance('acc-2')->assertStatus(409)->assertJsonPath('error', 'too_soon');

        // The hourly download, Plaid's cache unchanged: the reading stays, nothing is published.
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $before = $this->accountRow('acc-2');
        $bridge->reset();
        $this->assertSame(1, $this->sweepNow());
        $this->drainDownloads();
        $this->assertEquals($before, $this->accountRow('acc-2'), 'the account row is byte-identical');
        $this->assertSame('realtime', $this->sourceOf('acc-2'));
        $this->assertSame('400.5000', $this->accountJson('acc-2')['current_balance']);
        $this->assertSame([], array_filter($bridge->payloadsFor('plaid_accounts'), fn ($e) => ($e['tableData']['id'] ?? null) === $this->accountId('acc-2')), 'no publish');

        // The next hourly download, Plaid's cache moved: it replaces the reading and clears the mark.
        $cache = ['current' => 262.0, 'available' => 738.0];
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $this->assertSame(1, $this->sweepNow());
        $this->drainDownloads();
        $account = $this->accountJson('acc-2');
        $this->assertSame('262.0000', $account['current_balance']);
        $this->assertSame('738.0000', $account['available_balance']);
        $this->assertSame('cached', $account['balance_source']);
        $this->assertNull($account['balance_realtime_at']);

        // Read again, more than five minutes after the first reading.
        $this->readBalance('acc-2', 270.0, 730.0);
        $this->assertSame('realtime', $this->sourceOf('acc-2'));
        $this->assertSame('270.0000', $this->accountJson('acc-2')['current_balance']);
        $this->assertSame(2, $this->balanceCalls());
        $this->assertSame(0, $this->callsTo('/transactions/refresh'));
    }
}
