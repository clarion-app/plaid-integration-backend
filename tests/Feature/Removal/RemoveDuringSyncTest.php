<?php

namespace Tests\Feature\Removal;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T074 — a removal that commits while a download is running wins (FR-025,
 * research R5; spec edge case "a download is running when the owner
 * removes the link").
 *
 * The download is the queued SyncPlaidItemJob on a real worker. Between its
 * pages, the scripted Plaid transport sends DELETE /items/{id} through the
 * HTTP kernel, so the removal commits after page 1 and before page 2's
 * transaction. SQLite ignores lockForUpdate, so this proves the order of
 * operations only; RemoveDuringSyncLockTest (real-db) proves the lock.
 *
 * Earlier state is real: link, first download (two transactions, one
 * account, cursor C0). The interrupted update is three pages:
 * - page 1: adds tx-p1 and renames tx-base-1 (committed before the removal);
 * - page 2 (fetched after the DELETE): adds tx-p2, renames tx-base-2,
 *   removes tx-p1 and re-sends tx-base-1 renamed again;
 * - page 3: adds tx-p3, last page (cursor C3);
 * and /accounts/get reports a new balance.
 */
class RemoveDuringSyncTest extends TestCase
{
    use LinksInstitutions;

    private const C0 = 'cursor-item-fixture-0001-1';

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-base-1', 'acc-1', name: 'Base One'),
            PlaidResponses::transaction('tx-base-2', 'acc-1', amount: 9.99, name: 'Base Two'),
        ], $this->accounts('110'));
        $this->assertSame(self::C0, $this->state()->cursor, 'premise: the first download stored its cursor');
    }

    private function accounts(string $current): array
    {
        return [PlaidResponses::account('acc-1', current: (float) $current)];
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
    }

    /** @return array<string, array{name: string, deleted: bool}> every stored row of the link, by Plaid id */
    private function rows(): array
    {
        $rows = [];
        foreach (PlaidTransaction::withTrashed()->orderBy('plaid_transaction_id')->get() as $tx) {
            $rows[$tx->plaid_transaction_id] = ['name' => $tx->name, 'deleted' => $tx->trashed()];
        }

        return $rows;
    }

    private function deleteLink(string $keepData): TestResponse
    {
        return $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$this->itemId.'?keep_data='.$keepData));
    }

    /**
     * Run the interrupted download. $duringPage2 runs inside the transport
     * after page 1 committed and before page 2 is returned.
     *
     * @return list<TestResponse> what $duringPage2 returned
     */
    private function runInterruptedSync(callable $duringPage2): array
    {
        $this->requestSync($this->itemId);

        $during = [];
        $this->plaid->route('/transactions/sync',
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-p1', 'acc-1', name: 'Page One New')],
                modified: [PlaidResponses::transaction('tx-base-1', 'acc-1', name: 'Base One Renamed On Page 1')],
                hasMore: true,
                nextCursor: 'cursor-p1',
            ),
            function () use (&$during, $duringPage2) {
                $during[] = $duringPage2();

                return PlaidResponses::syncPage(
                    added: [PlaidResponses::transaction('tx-p2', 'acc-1', name: 'Page Two New')],
                    modified: [
                        PlaidResponses::transaction('tx-base-2', 'acc-1', amount: 9.99, name: 'Base Two Renamed On Page 2'),
                        PlaidResponses::transaction('tx-base-1', 'acc-1', name: 'Base One Renamed On Page 2'),
                    ],
                    removed: ['tx-p1'],
                    hasMore: true,
                    nextCursor: 'cursor-p2',
                );
            },
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-p3', 'acc-1', name: 'Page Three New')],
                nextCursor: 'cursor-p3',
            ),
        );
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts('999')));

        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertCount(1, $during, 'premise: the removal ran between page 1 and page 2');

        return $during;
    }

    /** Nothing after the removal was written by the download. */
    private function assertNothingWrittenAfterRemoval(): void
    {
        $rows = $this->rows();
        $this->assertArrayNotHasKey('tx-p2', $rows, 'page 2 (after the removal) wrote nothing');
        $this->assertArrayNotHasKey('tx-p3', $rows, 'page 3 (after the removal) wrote nothing');
        $this->assertSame('Base Two', $rows['tx-base-2']['name'], 'page 2 changed no row');
        $this->assertSame('Base One Renamed On Page 1', $rows['tx-base-1']['name'], 'page 1 committed before the removal; page 2 did not overwrite it');
        $this->assertSame(self::C0, $this->state()->cursor, 'the cursor does not advance');
        $account = PlaidAccount::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('110.0000', $account->current_balance, '/accounts/get after the removal writes nothing');
    }

    private function runQueuedRemoval(): void
    {
        $commands = $this->queuedCommands();
        $this->assertCount(1, $commands, 'only the removal is queued; the download did not re-queue itself');
        $this->assertInstanceOf(RemovePlaidItemJob::class, $commands[0]);

        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_removal_deleting_the_data_between_pages_stops_every_later_write(): void
    {
        [$deleted] = $this->runInterruptedSync(fn () => $this->deleteLink('false'));

        $deleted->assertStatus(202);
        $this->assertSame('removing', $this->state()->status);
        $this->assertNothingWrittenAfterRemoval();
        $this->assertFalse($this->rows()['tx-p1']['deleted'], 'page 2 (after the removal) did not apply its removed entry');

        $this->runQueuedRemoval();

        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed(), 'final state: the link is deleted');
        $this->assertSame(0, PlaidAccount::where('plaid_item_id', $this->itemId)->count(), 'final state: its account is deleted');
        $this->assertSame([
            'tx-base-1' => ['name' => 'Base One Renamed On Page 1', 'deleted' => true],
            'tx-base-2' => ['name' => 'Base Two', 'deleted' => true],
            'tx-p1'     => ['name' => 'Page One New', 'deleted' => true],
        ], $this->rows(), 'final state: exactly the rows committed before the removal, all deleted');
        $this->assertSame(self::C0, $this->state()->cursor, 'the cursor never advanced');
        $this->assertSame([], $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'));

        // Nothing brings a row back later.
        foreach ([2, 90, 25 * 60] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->assertSame(0, DB::table('jobs')->count(), "nothing is queued {$minutes} minutes later");
        }
        $this->assertSame(0, PlaidTransaction::count(), 'no row is restored');
    }

    #[Test]
    public function a_removal_keeping_the_data_between_pages_keeps_exactly_the_rows_committed_before_it(): void
    {
        [$deleted] = $this->runInterruptedSync(fn () => $this->deleteLink('true'));

        $deleted->assertStatus(202);
        $this->assertNothingWrittenAfterRemoval();

        $this->runQueuedRemoval();

        $this->assertSame('disconnected', $this->state()->status);
        $this->assertSame([
            'tx-base-1' => ['name' => 'Base One Renamed On Page 1', 'deleted' => false],
            'tx-base-2' => ['name' => 'Base Two', 'deleted' => false],
            'tx-p1'     => ['name' => 'Page One New', 'deleted' => false],
        ], $this->rows(), 'kept: exactly the rows committed before the removal');
        $this->assertSame(self::C0, $this->state()->cursor);

        $listed = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $names = array_column($listed, 'name');
        sort($names);
        $this->assertSame(['Base One Renamed On Page 1', 'Base Two', 'Page One New'], $names);
        foreach ($listed as $row) {
            $this->assertTrue($row['account_disconnected'], "{$row['name']} is marked disconnected");
        }
    }

    /**
     * The removal job may finish while the download is still running (a
     * second worker): the download's later pages must not restore any row
     * the removal deleted. Here the removal's own job runs on a nested real
     * worker inside the transport, before page 2 is returned; page 2
     * re-sends rows that the removal has just soft-deleted.
     */
    #[Test]
    public function a_removal_that_finishes_while_the_download_runs_is_not_undone_by_later_pages(): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());

        $this->runInterruptedSync(function () {
            $response = $this->deleteLink('false');
            $response->assertStatus(202);
            $this->assertSame(1, DB::table('jobs')->whereNull('reserved_at')->count(), 'premise: the removal is queued beside the running download');

            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0,
                '--queue' => (string) config('plaid-integration.queue', 'default')]);
            $this->assertNoFailedJobs();
            $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed(), 'premise: the removal finished first');

            return $response;
        });

        $this->assertSame([
            'tx-base-1' => ['name' => 'Base One Renamed On Page 1', 'deleted' => true],
            'tx-base-2' => ['name' => 'Base Two', 'deleted' => true],
            'tx-p1'     => ['name' => 'Page One New', 'deleted' => true],
        ], $this->rows(), 'no row is restored or changed by the pages after the removal');
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed(), 'the link stays deleted');
        $this->assertSame(0, PlaidAccount::where('plaid_item_id', $this->itemId)->count(), 'the account stays deleted');
        $this->assertSame(self::C0, $this->state()->cursor, 'the cursor does not advance');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing is left queued');
    }
}
