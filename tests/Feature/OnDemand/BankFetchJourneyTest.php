<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T025: the fetch from the bank, start to finish, over a link made
 * through POST /items and its queued first download (quickstart section 3,
 * G3, G5, G21, SC-001, user story 1 scenarios 1 to 3 and 7).
 */
class BankFetchJourneyTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions;

    private function assertOneBilledCall(): void
    {
        $this->assertSame(1, $this->callsTo('/transactions/refresh'), '/transactions/refresh is called exactly once');
        $this->assertSame(0, $this->callsTo('/accounts/balance/get'), 'no real-time balance call');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function a_fetch_finds_the_transaction_the_bank_added_and_lists_it_once(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads(firstPages: [
            PlaidResponses::syncPage(nextCursor: 'cursor-check-1'),
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-1', amount: 3.25, name: 'Fixture Arrival')], nextCursor: 'cursor-check-2'),
        ]);

        $response = $this->acceptFetch();
        $this->assertFalse($response->json('data.syncing'), 'a fetch in progress is not a download (FR-005)');
        $this->assertSame('in_progress', $response->json('data.bank_fetch.state'));
        $this->assertSame(0, $this->queuedDownloads(), 'the request itself queued no download');

        $this->assertSame(1, $this->sweepAt(1), 'the sweep at +1 minute requests a download');
        $this->drainDownloads();
        $this->assertSame(['Fixture Bakery', 'Fixture Coffee Shop'], $this->transactionNames(), 'nothing changed at the first check');
        $this->assertSame('in_progress', $this->bankFetchJson()['state']);

        $this->assertSame(0, $this->sweepAt(2), 'no check at +2');
        $this->assertSame(1, $this->sweepAt(3), 'the second check at +3 minutes');
        $this->drainDownloads();
        $this->assertContains('Fixture Arrival', $this->transactionNames(), 'the scripted page added one transaction');

        $this->assertSame(0, $this->sweepAt(4), 'the fetch is over: no third check');
        $bankFetch = $this->bankFetchJson();
        $this->assertSame('ended', $bankFetch['state']);
        $this->assertSame('found', $bankFetch['outcome']);
        $this->assertNotNull($bankFetch['ended_at']);
        $this->assertNull($bankFetch['in_progress_until']);
        $this->assertSame('found', $this->fetchRow()->outcome);
        $this->assertNotNull($this->fetchRow()->ended_at);

        $this->assertSame(1, count(array_keys($this->transactionNames(), 'Fixture Arrival', true)), 'the new transaction is listed exactly once');
        $this->assertSame([], array_filter($this->sweepMinutes(25, from: 5)), 'no later check is requested');
        $this->assertOneBilledCall();
    }

    #[Test]
    public function nothing_new_at_any_check_ends_nothing_new_with_no_sixth_download_and_no_changed_stamp(): void
    {
        $this->setUpFetchLink();
        // Every check replays what is already stored: a replayed page changes no row.
        $replay = fn () => PlaidResponses::syncPage(added: [
            PlaidResponses::transaction('tx-1', 'acc-1'),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: 7.5, name: 'Fixture Bakery'),
        ], nextCursor: 'cursor-replay');
        $this->plaid->route('/transactions/sync');
        $this->plaid->routeAlways('/transactions/sync', $replay);
        $this->plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]));
        $this->acceptFetch();
        $downloads = $this->callsTo('/transactions/sync');

        $queuedAt = $this->sweepMinutes(30);

        $this->assertSame([1, 3, 6, 10, 15], $queuedAt);
        $this->assertSame($downloads + 5, $this->callsTo('/transactions/sync'), 'exactly five downloads, never a sixth');
        $bankFetch = $this->bankFetchJson();
        $this->assertSame('ended', $bankFetch['state']);
        $this->assertSame('nothing_new', $bankFetch['outcome']);
        $this->assertSame(['Fixture Bakery', 'Fixture Coffee Shop'], $this->transactionNames(), 'every transaction is still stored once');

        $stamp = DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('transactions_changed_at');
        $firstDownloadStart = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole()->sync_started_at;
        $this->assertTrue(
            $stamp === null || Carbon::parse($stamp)->lessThanOrEqualTo(Carbon::parse(self::T0)->addSecond()),
            'a replayed page sets no transactions_changed_at after the first download ('.var_export($stamp, true).', first start '.$firstDownloadStart.')'
        );
        $this->assertOneBilledCall();
    }

    #[Test]
    public function refresh_during_fetch_queues_a_download_and_the_checks_continue(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();

        $this->travelTo($this->acceptedAt->copy()->addSeconds(20));
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))
            ->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->drainDownloads();

        $queuedAt = $this->sweepMinutes(25);

        $this->assertSame([1, 3, 6, 10, 15], $queuedAt, 'the checks continue exactly as without the Refresh');
        $this->assertSame('nothing_new', $this->fetchRow()->outcome);
        $this->assertOneBilledCall();
    }

    #[Test]
    public function refresh_during_fetch_while_a_download_is_queued_answers_already_syncing_and_adds_no_second_job(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();

        $this->travelTo($this->acceptedAt->copy()->addSeconds(20));
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(202)->assertJsonPath('queued', true);
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))
            ->assertStatus(202)->assertExactJson(['queued' => false, 'reason' => 'already_syncing']);
        $this->assertSame(1, $this->queuedDownloads());
        $this->assertSame('in_progress', $this->bankFetchJson()['state'], 'the Refresh does not end the fetch');

        $this->assertSame(1, $this->sweepAt(1), 'a check due while that download is queued adds no second job');
        $this->drainDownloads();

        $this->assertSame([3, 6, 10, 15], $this->sweepMinutes(25, from: 2), 'the other checks still run');
        $this->assertSame('nothing_new', $this->fetchRow()->outcome);
        $this->assertOneBilledCall();
    }

    #[Test]
    public function a_download_already_running_when_a_check_is_due_adds_no_second_job(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
        $this->acceptFetch();
        $this->travelTo($this->acceptedAt->copy()->addSeconds(40));
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(202);

        $this->assertSame(1, $this->sweepAt(1));
        $this->assertSame(1, DB::table('jobs')->count(), 'still the one queued download');
        $this->assertOneBilledCall();
    }

    #[Test]
    public function a_modified_and_a_removed_transaction_across_checks_leave_one_copy_with_the_newest_values_and_the_removal_only_because_plaid_reported_it(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads(firstPages: [
            // Check 1 replays both transactions: Plaid does not mention a removal, so none is applied.
            PlaidResponses::syncPage(added: [
                PlaidResponses::transaction('tx-1', 'acc-1'),
                PlaidResponses::transaction('tx-2', 'acc-1', amount: 7.5, name: 'Fixture Bakery'),
            ], nextCursor: 'cursor-replay'),
            // Check 2: one modified, one removed.
            PlaidResponses::syncPage(
                modified: [PlaidResponses::transaction('tx-1', 'acc-1', amount: 51.0, name: 'Fixture Coffee Renamed')],
                removed: ['tx-2'],
                nextCursor: 'cursor-changes',
            ),
        ]);
        $this->acceptFetch();

        $this->assertSame(1, $this->sweepAt(1));
        $this->drainDownloads();
        $this->assertSame(['Fixture Bakery', 'Fixture Coffee Shop'], $this->transactionNames(), 'after check 1: both stored once, nothing removed because Plaid did not report it');

        $this->assertSame(1, $this->sweepAt(2 + 1));
        $this->drainDownloads();
        $this->sweepAt(4);

        $this->assertSame(['Fixture Coffee Renamed'], $this->transactionNames(), 'one copy with the newest values, and the removal Plaid reported is applied');
        $listed = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $this->assertCount(1, $listed);
        $this->assertSame('51.0000', $listed[0]['amount']);
        $this->assertSame('found', $this->fetchRow()->outcome, 'rows changed after acceptance: found');
        $this->assertOneBilledCall();
    }
}
