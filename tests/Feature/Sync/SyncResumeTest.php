<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T046 — a download that is interrupted, restarted or replayed ends in
 * exactly the institution's state (research R5; FR-009, FR-011, SC-002,
 * SC-004). Every run goes through SyncDispatcher and a real queue worker.
 */
class SyncResumeTest extends TestCase
{
    use LinksInstitutions;

    /** The cursor linkAndSync() stores for item-fixture-0001. */
    private const C0 = 'cursor-item-fixture-0001-1';

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1'), PlaidResponses::account('acc-2', mask: '4444')];
    }

    /** @return array{0: User, 1: ScriptedPlaidTransport, 2: string} */
    private function linked(array $transactions, string $plaidItemId = 'item-fixture-0001', ?ScriptedPlaidTransport $plaid = null, string $institutionId = 'ins_fixture_1'): array
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid ??= $this->scriptPlaidRoutes();
        $itemId = $this->linkAndSync($user, $plaid, $transactions, $this->accounts(),
            $this->linkRequestBody(institutionId: $institutionId), $plaidItemId);

        return [$user, $plaid, $itemId];
    }

    private function state(string $itemId): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $itemId)->sole();
    }

    /** @return list<?string> the cursor each /transactions/sync request since $from carried */
    private function sentCursors(ScriptedPlaidTransport $plaid, int $from): array
    {
        return array_map(
            fn (array $r) => $r['body']['cursor'] ?? null,
            array_values(array_filter(array_slice($plaid->requests(), $from), fn (array $r) => $r['path'] === '/transactions/sync'))
        );
    }

    /** A user's transactions as the institution sees them: Plaid id → fields, soft deletes included. */
    private function snapshot(User $user): array
    {
        $rows = PlaidTransaction::withTrashed()->where('user_id', $user->id)->orderBy('plaid_transaction_id')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->plaid_transaction_id] = [
                'amount'  => $row->amount,
                'name'    => $row->name,
                'pending' => $row->pending,
                'live'    => !$row->trashed(),
            ];
        }

        return $out;
    }

    /** Every row's updated_at and deleted_at across the bridged tables. */
    private function stamps(): array
    {
        $out = [];
        foreach ([PlaidItem::class, PlaidAccount::class, PlaidTransaction::class] as $model) {
            foreach ($model::withTrashed()->get() as $row) {
                $out[$model.':'.$row->id] = [(string) $row->updated_at, (string) $row->deleted_at];
            }
        }
        ksort($out);

        return $out;
    }

    #[Test]
    public function a_mutation_during_pagination_restarts_from_the_updates_first_cursor_without_duplicates(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        [$user, $plaid, $itemId] = $this->linked([PlaidResponses::transaction('tx-0', 'acc-1')]);
        $this->assertSame(self::C0, $this->state($itemId)->cursor, 'premise');

        $page1 = PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-a', 'acc-1', amount: 5.0)], hasMore: true, nextCursor: 'cursor-1');
        $mutation = PlaidResponses::error('TRANSACTIONS_ERROR', 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION');
        $page1Again = PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-a', 'acc-1', amount: 5.0)], hasMore: true, nextCursor: 'cursor-1');
        $page2 = PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-b', 'acc-2', amount: 6.0)], nextCursor: 'cursor-2');

        $before = $plaid->requestCount();
        $this->syncAgain($itemId, $plaid, [$page1, $mutation, $page1Again, $page2], $this->accounts());

        $this->assertSame([self::C0, 'cursor-1', self::C0, 'cursor-1'], $this->sentCursors($plaid, $before),
            'after the mutation error the loop restarts from the cursor that began the update (R5)');
        $this->assertSame(['tx-0', 'tx-a', 'tx-b'], array_keys($this->snapshot($user)));
        $this->assertSame(3, PlaidTransaction::where('user_id', $user->id)->count(), 'no duplicate rows');
        $this->assertSame(0, $plaid->remainingFor('/transactions/sync'), 'every scripted page was asked for');

        $state = $this->state($itemId);
        $this->assertSame('cursor-2', $state->cursor);
        $this->assertSame('active', $state->status, 'a restarted update is a success, not a failure');
        $this->assertNull($state->last_error_code);
        $this->assertSame(0, DB::table('jobs')->count(), 'the restart happens inside the run; the job queues nothing');
    }

    #[Test]
    public function a_crash_between_pages_keeps_the_cursor_and_the_next_run_replays_to_the_same_end_state(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $page1 = PlaidResponses::syncPage(
            added: [PlaidResponses::transaction('tx-a', 'acc-1', amount: 5.0)],
            modified: [PlaidResponses::transaction('tx-0', 'acc-1', amount: 43.0, name: 'Fixture Coffee Shop (corrected)')],
            hasMore: true,
            nextCursor: 'cursor-1',
        );
        $page2 = PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-b', 'acc-2', amount: 6.0)], nextCursor: 'cursor-2');

        // The interrupted link.
        [$user, $plaid, $itemId] = $this->linked([PlaidResponses::transaction('tx-0', 'acc-1')]);
        $this->requestSync($itemId);
        $before = $plaid->requestCount();
        $plaid->route('/transactions/sync', $page1, new RuntimeException('simulated worker crash between pages'));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));
        $this->workQueueOnce();

        $this->assertSame(1, DB::table('failed_jobs')->count(), 'premise: the run crashed');
        $this->assertSame(self::C0, $this->state($itemId)->cursor, 'the stored cursor is unchanged by a partial update');
        $this->assertSame([self::C0, 'cursor-1'], $this->sentCursors($plaid, $before));
        $this->assertTrue($this->snapshot($user)['tx-a']['live'] ?? false, 'premise: page 1 was applied before the crash');
        DB::table('failed_jobs')->delete(); // seen; later runs must not fail

        // The next run replays page 1, then page 2.
        $before = $plaid->requestCount();
        $this->syncAgain($itemId, $plaid, [$page1, $page2], $this->accounts());
        $this->assertSame([self::C0, 'cursor-1'], $this->sentCursors($plaid, $before), 'the next run starts again from the stored cursor');
        $this->assertSame('cursor-2', $this->state($itemId)->cursor);

        // The same update, uninterrupted, for another user.
        [$other, , $otherItemId] = $this->linked([PlaidResponses::transaction('tx-0', 'acc-1')], 'item-fixture-0002', $plaid, 'ins_fixture_2');
        $this->syncAgain($otherItemId, $plaid, [$page1, $page2], $this->accounts());

        $this->assertSame($this->snapshot($other), $this->snapshot($user), 'the end state equals the uninterrupted run\'s');
        $this->assertSame($this->state($otherItemId)->cursor, $this->state($itemId)->cursor);
        $this->assertSame(3, PlaidTransaction::where('user_id', $user->id)->count(), 'no duplicate after the replay');
    }

    #[Test]
    public function the_same_full_update_applied_twice_changes_nothing_and_publishes_nothing(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $bridge = $this->enableRecordingBridge();
        [$user, $plaid, $itemId] = $this->linked([
            PlaidResponses::transaction('tx-0', 'acc-1'),
            PlaidResponses::transaction('tx-r', 'acc-1', name: 'Fixture Reversed Charge'),
        ]);

        $update = [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-a', 'acc-1', amount: 5.0)],
                modified: [PlaidResponses::transaction('tx-0', 'acc-1', amount: 43.0)],
                hasMore: true,
                nextCursor: 'cursor-1',
            ),
            PlaidResponses::syncPage(removed: ['tx-r'], nextCursor: 'cursor-2'),
        ];

        $this->syncAgain($itemId, $plaid, $update, $this->accounts());
        $applied = $this->snapshot($user);
        $this->assertFalse($applied['tx-r']['live'], 'premise: the update removed tx-r');
        $this->assertSame('43.0000', $applied['tx-0']['amount']);
        $this->assertTrue($applied['tx-a']['live']);
        $this->assertNotSame([], $bridge->published, 'premise: the first application published its changes');

        $stamps = $this->stamps();
        $this->travel(2)->hours();
        $bridge->reset();

        $this->syncAgain($itemId, $plaid, $update, $this->accounts());

        $this->assertSame($applied, $this->snapshot($user));
        $this->assertSame($stamps, $this->stamps(), 'no updated_at or deleted_at moves on a replay');

        // A replay converges on the same rows anywhere (R3): each row's id is
        // a function of the user and Plaid's transaction id, never a random
        // one that another node, or a replay after a reinstall, could not
        // reproduce (mutation row M3).
        foreach (PlaidTransaction::withTrashed()->where('user_id', $user->id)->get() as $row) {
            $this->assertSame(DeterministicId::transaction($user->id, $row->plaid_transaction_id), $row->id,
                "{$row->plaid_transaction_id}: the id is DeterministicId of (user, Plaid id)");
        }
        $this->assertSame([], $bridge->streams(), 'a replayed update publishes zero payloads (SC-004)');
    }

    #[Test]
    public function a_page_that_fails_half_applied_persists_nothing_from_that_page(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        [$user, $plaid, $itemId] = $this->linked([PlaidResponses::transaction('tx-0', 'acc-1')]);

        $armed = true;
        $saves = 0;
        PlaidTransaction::saving(function () use (&$armed, &$saves) {
            if ($armed && ++$saves === 3) {
                throw new RuntimeException('simulated failure on the third row');
            }
        });

        $page = PlaidResponses::syncPage(added: [
            PlaidResponses::transaction('tx-a', 'acc-1', amount: 1.0),
            PlaidResponses::transaction('tx-b', 'acc-1', amount: 2.0),
            PlaidResponses::transaction('tx-c', 'acc-1', amount: 3.0),
            PlaidResponses::transaction('tx-d', 'acc-1', amount: 4.0),
        ], nextCursor: 'cursor-1');

        $this->requestSync($itemId);
        $plaid->route('/transactions/sync', $page);
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));
        $this->workQueueOnce();

        $this->assertSame(3, $saves, 'premise: the listener threw on the third row');
        $this->assertSame(1, DB::table('failed_jobs')->count(), 'premise: the run failed');
        $this->assertSame(['tx-0'], array_keys($this->snapshot($user)), 'nothing from the failed page persists');
        $this->assertSame(self::C0, $this->state($itemId)->cursor);
        DB::table('failed_jobs')->delete(); // seen; later runs must not fail

        // Without the fault the same page applies in full.
        $armed = false;
        $this->syncAgain($itemId, $plaid, [$page], $this->accounts());
        $this->assertSame(['tx-0', 'tx-a', 'tx-b', 'tx-c', 'tx-d'], array_keys($this->snapshot($user)));
    }
}
