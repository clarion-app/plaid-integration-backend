<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T045 — later downloads add, update and remove exactly as the institution
 * did (research R4, R5; data-model.md sync rules; FR-009, FR-010, FR-011,
 * FR-034). Every run is requested through SyncDispatcher and run by a real
 * queue worker; only Plaid's HTTP answers are scripted.
 */
class IncrementalSyncTest extends TestCase
{
    use LinksInstitutions;

    private User $user;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-04 10:00:00');
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function accounts(): array
    {
        return [
            PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '0000'),
            PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card'),
        ];
    }

    private function link(array $transactions, ?array $accounts = null): string
    {
        return $this->linkAndSync($this->user, $this->plaid, $transactions, $accounts ?? $this->accounts());
    }

    private function tx(string $plaidId): ?PlaidTransaction
    {
        return PlaidTransaction::withTrashed()->find(DeterministicId::transaction($this->user->id, $plaidId));
    }

    /** @return list<string> the Plaid ids of the live (not soft-deleted) rows, sorted */
    private function livePlaidIds(): array
    {
        return PlaidTransaction::where('user_id', $this->user->id)->orderBy('plaid_transaction_id')
            ->pluck('plaid_transaction_id')->all();
    }

    /** @return list<string> the Plaid ids GET /transactions returns, sorted */
    private function listedPlaidIds(): array
    {
        $rows = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $byId = PlaidTransaction::withTrashed()->pluck('plaid_transaction_id', 'id')->all();
        $ids = array_map(fn (array $row) => $byId[$row['id']] ?? 'unknown:'.$row['id'], $rows);
        sort($ids);

        return $ids;
    }

    #[Test]
    public function a_modified_transaction_is_updated_in_place(): void
    {
        $itemId = $this->link([PlaidResponses::transaction('tx-1', 'acc-1', amount: 42.15, name: 'Fixture Coffee Shop')]);
        $id = DeterministicId::transaction($this->user->id, 'tx-1');

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(
                modified: [PlaidResponses::transaction('tx-1', 'acc-1', amount: 45.5, name: 'Fixture Coffee Shop (tip added)')],
                nextCursor: 'cursor-2',
            ),
        ], $this->accounts());

        $this->assertSame(1, PlaidTransaction::withTrashed()->where('user_id', $this->user->id)->count(), 'one row, never a second');
        $row = $this->tx('tx-1');
        $this->assertSame($id, $row->id, 'the same id');
        $this->assertSame('45.5000', $row->amount);
        $this->assertSame('Fixture Coffee Shop (tip added)', $row->name);
        $this->assertFalse($row->trashed());
    }

    #[Test]
    public function a_removed_transaction_is_soft_deleted_and_removing_one_already_gone_does_nothing(): void
    {
        $itemId = $this->link([
            PlaidResponses::transaction('tx-1', 'acc-1'),
            PlaidResponses::transaction('tx-2', 'acc-1', name: 'Fixture Bakery'),
        ]);

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(removed: ['tx-1', 'tx-never-stored'], nextCursor: 'cursor-2'),
        ], $this->accounts());

        $removed = $this->tx('tx-1');
        $this->assertNotNull($removed, 'the row is kept, soft-deleted');
        $this->assertTrue($removed->trashed(), 'a removed transaction is soft-deleted (FR-010)');
        $this->assertSame(['tx-2'], $this->livePlaidIds());
        $this->assertSame(['tx-2'], $this->listedPlaidIds(), 'GET /transactions no longer lists it');
        $this->assertNull($this->tx('tx-never-stored'), 'removing an unknown id creates nothing');
        $this->assertSame(2, PlaidTransaction::withTrashed()->count());

        // Removing it again (the next update repeats it) changes nothing.
        $deletedAt = $removed->deleted_at->toDateTimeString();
        $updatedAt = $removed->updated_at->toDateTimeString();
        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(removed: ['tx-1'], nextCursor: 'cursor-3'),
        ], $this->accounts());

        $again = $this->tx('tx-1');
        $this->assertTrue($again->trashed());
        $this->assertSame($deletedAt, $again->deleted_at->toDateTimeString(), 'removing a row already gone does nothing');
        $this->assertSame($updatedAt, $again->updated_at->toDateTimeString());
        $this->assertSame(['tx-2'], $this->livePlaidIds());
    }

    #[Test]
    public function pending_to_posted_on_different_pages_leaves_exactly_the_posted_row(): void
    {
        $itemId = $this->link([PlaidResponses::transaction('tx-pending', 'acc-1', amount: 12.0, pending: true)]);

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(removed: ['tx-pending'], hasMore: true, nextCursor: 'cursor-2a'),
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-posted', 'acc-1', amount: 12.0, pending: false, pendingTransactionId: 'tx-pending')],
                nextCursor: 'cursor-2b',
            ),
        ], $this->accounts());

        $this->assertSame(['tx-posted'], $this->livePlaidIds(), 'one live row: the posted one (FR-010)');
        $this->assertSame(['tx-posted'], $this->listedPlaidIds());
        $posted = $this->tx('tx-posted');
        $this->assertFalse($posted->pending);
        $this->assertSame('tx-pending', $posted->pending_transaction_id);
        $this->assertTrue($this->tx('tx-pending')->trashed());
    }

    #[Test]
    public function pending_to_posted_with_the_posted_row_first_also_leaves_one_row(): void
    {
        $itemId = $this->link([PlaidResponses::transaction('tx-pending', 'acc-1', amount: 12.0, pending: true)]);

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-posted', 'acc-1', amount: 12.0, pending: false, pendingTransactionId: 'tx-pending')],
                hasMore: true,
                nextCursor: 'cursor-2a',
            ),
            PlaidResponses::syncPage(removed: ['tx-pending'], nextCursor: 'cursor-2b'),
        ], $this->accounts());

        $this->assertSame(['tx-posted'], $this->livePlaidIds(), 'the order of the pages does not matter (R4)');
    }

    #[Test]
    public function pending_to_posted_without_a_pending_transaction_id_still_leaves_one_row(): void
    {
        $itemId = $this->link([PlaidResponses::transaction('tx-pending', 'acc-1', amount: 12.0, pending: true)]);

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(removed: ['tx-pending'], hasMore: true, nextCursor: 'cursor-2a'),
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-posted', 'acc-1', amount: 12.0, pending: false, pendingTransactionId: null)],
                nextCursor: 'cursor-2b',
            ),
        ], $this->accounts());

        $this->assertSame(['tx-posted'], $this->livePlaidIds(), 'some institutions send pending_transaction_id = null (R4)');
        $this->assertSame(['tx-posted'], $this->listedPlaidIds());
        $this->assertNull($this->tx('tx-posted')->pending_transaction_id);
    }

    #[Test]
    public function a_transaction_added_again_after_removal_restores_the_same_row(): void
    {
        $itemId = $this->link([PlaidResponses::transaction('tx-1', 'acc-1', amount: 42.15)]);
        $id = DeterministicId::transaction($this->user->id, 'tx-1');

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(removed: ['tx-1'], nextCursor: 'cursor-2'),
        ], $this->accounts());
        $this->assertTrue($this->tx('tx-1')->trashed(), 'premise: removed');

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1', amount: 43.0)], nextCursor: 'cursor-3'),
        ], $this->accounts());

        $row = $this->tx('tx-1');
        $this->assertSame($id, $row->id, 'the same id');
        $this->assertFalse($row->trashed(), 'the soft-deleted row is restored');
        $this->assertSame('43.0000', $row->amount);
        $this->assertSame(1, PlaidTransaction::withTrashed()->count(), 'restored, not duplicated');
        $this->assertSame(['tx-1'], $this->listedPlaidIds());
    }

    #[Test]
    public function a_different_currency_on_one_row_is_stored_and_returned_per_row(): void
    {
        $itemId = $this->link([PlaidResponses::transaction('tx-usd', 'acc-1', amount: 10.0)]);

        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(added: [
                PlaidResponses::transaction('tx-eur', 'acc-1', amount: 7.5, name: 'Fixture Paris Cafe', isoCurrencyCode: 'EUR'),
            ], nextCursor: 'cursor-2'),
        ], $this->accounts());

        $this->assertSame('EUR', $this->tx('tx-eur')->currency_code);
        $this->assertSame('USD', $this->tx('tx-usd')->currency_code);

        $rows = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
        $currencies = array_column($rows, 'currency_code', 'id');
        $this->assertSame('EUR', $currencies[DeterministicId::transaction($this->user->id, 'tx-eur')]);
        $this->assertSame('USD', $currencies[DeterministicId::transaction($this->user->id, 'tx-usd')]);
        $this->assertSame('7.5000', array_column($rows, 'amount', 'id')[DeterministicId::transaction($this->user->id, 'tx-eur')]);
    }

    #[Test]
    public function an_account_missing_from_accounts_get_is_closed_keeps_its_history_and_reopens_when_it_returns(): void
    {
        $all = [
            PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '0000'),
            PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card'),
            // Never in any sync page, but listed by /accounts/get.
            PlaidResponses::account('acc-3', name: 'Fixture Savings', mask: '7777', subtype: 'savings'),
        ];
        $itemId = $this->link([
            PlaidResponses::transaction('tx-1', 'acc-1'),
            PlaidResponses::transaction('tx-2', 'acc-2', name: 'Fixture Card Purchase'),
        ], $all);

        $account = fn (string $plaidId) => PlaidAccount::findOrFail(DeterministicId::account($this->user->id, $plaidId));
        foreach (['acc-1', 'acc-2', 'acc-3'] as $plaidId) {
            $this->assertNull($account($plaidId)->closed_at, "premise: {$plaidId} open");
        }

        // /accounts/get no longer lists acc-2.
        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(modified: [PlaidResponses::transaction('tx-1', 'acc-1')], nextCursor: 'cursor-2'),
        ], [$all[0], $all[2]]);

        $this->assertNotNull($account('acc-2')->closed_at, 'an account missing from /accounts/get is closed (R5)');
        $this->assertNull($account('acc-1')->closed_at);
        $this->assertNull($account('acc-3')->closed_at, 'an account absent from every sync page but listed by /accounts/get is not closed');
        $this->assertSame(['tx-1', 'tx-2'], $this->listedPlaidIds(), 'the closed account\'s history stays listed');

        $items = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0.accounts');
        $closed = array_column($items, 'closed', 'id');
        $this->assertTrue($closed[DeterministicId::account($this->user->id, 'acc-2')]);
        $this->assertFalse($closed[DeterministicId::account($this->user->id, 'acc-3')]);

        // It reappears.
        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-3'),
        ], $all);

        $this->assertNull($account('acc-2')->closed_at, 'closed_at is cleared when the account reappears');
        $this->assertNull($account('acc-3')->closed_at);
    }
}
