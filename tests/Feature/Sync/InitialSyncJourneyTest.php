<?php

namespace Tests\Feature\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T030 — the first download, driven end to end: POST /items queues the job,
 * a real `queue:work --once` runs it, and the `plaid:sync-items` sweep picks
 * up readiness polls (research R2, R5; FR-002, FR-007, FR-008, SC-001).
 * The job never queues itself.
 */
class InitialSyncJourneyTest extends TestCase
{
    use LinksInstitutions;

    private const T0 = '2026-12-04 10:00:00';

    private function linkedItem(): array
    {
        $this->travelTo(Carbon::parse(self::T0));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->postItem($user, $plaid)->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();

        return [$user, $plaid, $item];
    }

    private function state(PlaidItem $item): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $item->id)->sole();
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
    }

    private function notReadyPage(): array
    {
        return PlaidResponses::syncPage(nextCursor: '', updateStatus: 'NOT_READY');
    }

    #[Test]
    public function a_not_ready_first_run_keeps_the_cursor_null_and_leaves_the_next_poll_to_the_sweep(): void
    {
        [, $plaid, $item] = $this->linkedItem();

        $this->runQueuedSync($plaid, [$this->notReadyPage()]);

        $state = $this->state($item);
        $this->assertNull($state->cursor, 'NOT_READY never stores a cursor');
        $this->assertSame('syncing_history', $state->status);
        $this->assertNotNull($state->next_retry_at, 'the next readiness poll is written as next_retry_at');
        $this->assertSame(
            Carbon::parse(self::T0)->addMinutes(config('plaid-integration.readiness_poll_minutes')[0])->toDateTimeString(),
            $state->next_retry_at->toDateTimeString()
        );
        $this->assertNotNull($state->readiness_deadline, 'the readiness window is recorded');
        $this->assertTrue($state->readiness_deadline->greaterThan($state->next_retry_at));
        $this->assertSame(0, DB::table('jobs')->count(), 'the job queues nothing itself (R2, finding H1)');

        // The sweep before next_retry_at queues nothing.
        $this->travel(30)->seconds();
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'not due yet');

        // After it, exactly one job.
        $this->travel(31)->seconds();
        $this->sweep();
        $this->assertCount(1, $this->queuedJobPayloads(), 'the sweep requests the readiness poll');
        $this->sweep();
        $this->assertCount(1, $this->queuedJobPayloads(), 'a second sweep in the same minute adds nothing');
    }

    #[Test]
    public function the_journey_from_not_ready_to_history_complete(): void
    {
        [$user, $plaid, $item] = $this->linkedItem();

        // (a) NOT_READY.
        $this->runQueuedSync($plaid, [$this->notReadyPage()]);
        $this->travel(61)->seconds();
        $this->sweep();

        // (b) INITIAL_UPDATE_COMPLETE over two pages. The pages' own
        // `accounts` arrays carry balances that must be ignored (R5).
        $ignored = [PlaidResponses::account('acc-1', current: 999.99, available: 999.99)];
        $page1 = PlaidResponses::syncPage(
            added: [
                PlaidResponses::transaction('tx-1', 'acc-1', amount: 42.15, date: '2026-12-01', name: 'Fixture Coffee Shop',
                    merchantName: 'Fixture Coffee', authorizedDate: '2026-11-30', pendingTransactionId: 'tx-pending-0'),
                PlaidResponses::transaction('tx-2', 'acc-1', amount: -1234.5, date: '2026-11-28', name: 'Payroll Deposit',
                    merchantName: null, categoryPrimary: 'INCOME', categoryDetailed: 'INCOME_WAGES'),
            ],
            accounts: $ignored,
            hasMore: true,
            nextCursor: 'cursor-page-1',
            updateStatus: 'INITIAL_UPDATE_COMPLETE',
        );
        $page2 = PlaidResponses::syncPage(
            added: [
                PlaidResponses::transaction('tx-3', 'acc-2', amount: 19.99, date: '2026-11-27', name: 'Fixture Bookshop',
                    pending: true, isoCurrencyCode: null, unofficialCurrencyCode: 'BTC', categoryPrimary: null, categoryDetailed: null),
            ],
            accounts: [PlaidResponses::account('acc-2', current: 1.0, available: 1.0)],
            hasMore: false,
            nextCursor: 'cursor-page-2',
            updateStatus: 'INITIAL_UPDATE_COMPLETE',
        );
        $accounts = [
            PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '0000', type: 'depository', subtype: 'checking', current: 110.0, available: 100.0),
            PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card', current: 25.5, available: null),
            // No transaction in any sync page: listed by /accounts/get only.
            PlaidResponses::account('acc-3', name: 'Fixture Savings', mask: '7777', type: 'depository', subtype: 'savings', current: 5000.0, available: 5000.0,
                isoCurrencyCode: null, unofficialCurrencyCode: 'XAU', officialName: 'Fixture Official Savings'),
        ];

        $this->travel(5)->seconds();
        $runB = Carbon::now()->toDateTimeString();
        $before = $plaid->requestCount();
        $this->runQueuedSync($plaid, [$page1, $page2], $accounts);

        $calls = array_slice($plaid->requests(), $before);
        $this->assertSame(['/transactions/sync', '/transactions/sync', '/accounts/get'], array_column($calls, 'path'),
            'two sync pages, then exactly one /accounts/get after the loop (R5)');
        $this->assertArrayNotHasKey('cursor', $calls[0]['body'], 'the NOT_READY run left no cursor to send');
        $this->assertSame('cursor-page-1', $calls[1]['body']['cursor']);

        // Transactions, every FR-008 field, ids from DeterministicId.
        $this->assertSame(3, PlaidTransaction::count());
        $tx1 = PlaidTransaction::findOrFail(DeterministicId::transaction($user->id, 'tx-1'));
        $this->assertSame($user->id, $tx1->user_id);
        $this->assertSame(DeterministicId::account($user->id, 'acc-1'), $tx1->plaid_account_id);
        $this->assertSame('tx-1', $tx1->plaid_transaction_id);
        $this->assertSame('tx-pending-0', $tx1->pending_transaction_id);
        $this->assertSame('2026-12-01', $tx1->date);
        $this->assertSame('2026-11-30', $tx1->authorized_date);
        $this->assertSame('Fixture Coffee Shop', $tx1->name);
        $this->assertSame('Fixture Coffee', $tx1->merchant_name);
        $this->assertSame('42.1500', $tx1->amount);
        $this->assertSame('USD', $tx1->currency_code);
        $this->assertTrue($tx1->currency_is_official);
        $this->assertSame('FOOD_AND_DRINK', $tx1->category_primary);
        $this->assertSame('FOOD_AND_DRINK_COFFEE', $tx1->category_detailed);
        $this->assertFalse($tx1->pending);

        $tx2 = PlaidTransaction::findOrFail(DeterministicId::transaction($user->id, 'tx-2'));
        $this->assertSame('-1234.5000', $tx2->amount, 'money in keeps its sign, as an exact decimal string');
        $this->assertNull($tx2->merchant_name);
        $this->assertNull($tx2->authorized_date);

        $tx3 = PlaidTransaction::findOrFail(DeterministicId::transaction($user->id, 'tx-3'));
        $this->assertSame(DeterministicId::account($user->id, 'acc-2'), $tx3->plaid_account_id);
        $this->assertSame('19.9900', $tx3->amount);
        $this->assertSame('BTC', $tx3->currency_code);
        $this->assertFalse($tx3->currency_is_official, 'an unofficial currency code is stored as such (R4)');
        $this->assertTrue($tx3->pending);
        $this->assertNull($tx3->category_primary);
        $this->assertNull($tx3->category_detailed);

        $state = $this->state($item);
        $this->assertSame('cursor-page-2', $state->cursor, 'the cursor is the last page\'s next_cursor');
        $this->assertSame($runB, $state->last_success_at?->toDateTimeString());
        $this->assertSame('syncing_history', $state->status, 'INITIAL_UPDATE_COMPLETE is not yet history complete');
        $this->assertSame('INITIAL_UPDATE_COMPLETE', $state->update_status);
        $this->assertSame(0, DB::table('jobs')->count(), 'the job queues nothing itself');

        // (b2) Every account /accounts/get lists, with its balances from there.
        $this->assertSame(3, PlaidAccount::count());
        $acc1 = PlaidAccount::findOrFail(DeterministicId::account($user->id, 'acc-1'));
        $this->assertSame($item->id, $acc1->plaid_item_id);
        $this->assertSame('acc-1', $acc1->plaid_account_id);
        $this->assertSame('Fixture Checking', $acc1->name);
        $this->assertSame('0000', $acc1->mask);
        $this->assertSame('depository', $acc1->type);
        $this->assertSame('checking', $acc1->subtype);
        $this->assertSame('USD', $acc1->currency_code);
        $this->assertTrue($acc1->currency_is_official);
        $this->assertSame('110.0000', $acc1->current_balance, 'balances come from /accounts/get, not the sync page');
        $this->assertSame('100.0000', $acc1->available_balance);
        $this->assertSame($runB, $acc1->balance_updated_at?->toDateTimeString());
        $this->assertNull($acc1->closed_at);

        $acc2 = PlaidAccount::findOrFail(DeterministicId::account($user->id, 'acc-2'));
        $this->assertSame('25.5000', $acc2->current_balance);
        $this->assertNull($acc2->available_balance);

        $acc3 = PlaidAccount::findOrFail(DeterministicId::account($user->id, 'acc-3'));
        $this->assertSame('5000.0000', $acc3->current_balance, 'an account with no transactions still gets its balance');
        $this->assertSame('XAU', $acc3->currency_code);
        $this->assertFalse($acc3->currency_is_official);
        $this->assertSame('Fixture Official Savings', $acc3->official_name);
        $this->assertNotNull($acc3->balance_updated_at);

        // (c) The next interval-based run: HISTORICAL_UPDATE_COMPLETE, with
        // the same balances, so balance_updated_at does not move (finding M2).
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $this->sweep();
        $this->assertCount(1, $this->queuedJobPayloads(), 'the link is due after sync_interval_hours');
        $before = $plaid->requestCount();
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-3', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $accounts);

        $calls = array_slice($plaid->requests(), $before);
        $this->assertSame('cursor-page-2', $calls[0]['body']['cursor'], 'the stored cursor is sent');
        $state = $this->state($item);
        $this->assertSame('active', $state->status, 'HISTORICAL_UPDATE_COMPLETE makes the link active');
        $this->assertSame('cursor-3', $state->cursor);
        foreach (['acc-1', 'acc-2', 'acc-3'] as $plaidAccountId) {
            $this->assertSame(
                $runB,
                PlaidAccount::findOrFail(DeterministicId::account($user->id, $plaidAccountId))->balance_updated_at?->toDateTimeString(),
                "{$plaidAccountId}: unchanged balances leave balance_updated_at alone"
            );
        }

        // A changed balance moves balance_updated_at for that account only.
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $this->sweep();
        $runD = Carbon::now()->toDateTimeString();
        $changed = $accounts;
        $changed[0] = PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '0000', type: 'depository', subtype: 'checking', current: 120.0, available: 100.0);
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(nextCursor: 'cursor-4', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $changed);

        $acc1 = PlaidAccount::findOrFail(DeterministicId::account($user->id, 'acc-1'));
        $this->assertSame('120.0000', $acc1->current_balance);
        $this->assertSame($runD, $acc1->balance_updated_at?->toDateTimeString(), 'a changed balance moves balance_updated_at');
        $this->assertSame($runB, PlaidAccount::findOrFail(DeterministicId::account($user->id, 'acc-2'))->balance_updated_at?->toDateTimeString());
    }

    #[Test]
    public function the_readiness_deadline_passing_while_not_ready_fails_the_link_and_polling_stops(): void
    {
        [, $plaid, $item] = $this->linkedItem();

        $runs = 0;
        $failedAt = null;
        while ($runs < 20) {
            $this->runQueuedSync($plaid, [$this->notReadyPage()]);
            $runs++;
            $state = $this->state($item);

            if ($state->status !== 'syncing_history') {
                $failedAt = Carbon::now();
                break;
            }

            $this->assertTrue(Carbon::now()->lessThan($state->readiness_deadline), 'the link fails only once the deadline has passed');
            $this->assertNotNull($state->next_retry_at, 'inside the window another poll is scheduled');
            $this->travelTo($state->next_retry_at->copy()->addSecond());
            $this->sweep();
            $this->assertCount(1, $this->queuedJobPayloads(), 'the sweep requests each readiness poll');
        }

        $this->assertNotNull($failedAt, 'the link must leave syncing_history once the readiness deadline passes');
        $state = $this->state($item);
        $this->assertSame('failed', $state->status);
        $this->assertFalse($failedAt->lessThan($state->readiness_deadline), 'it failed at or after the deadline');
        $this->assertGreaterThan(1, $runs, 'polling went on inside the window');
        $this->assertNull($state->cursor);
        $this->assertNull($state->next_retry_at, 'no further readiness poll is scheduled');
        $this->assertIsString($state->last_error_message);
        $this->assertNotSame('', trim($state->last_error_message), 'a plain message is stored');
        $this->assertLessThanOrEqual(255, mb_strlen($state->last_error_message));
        foreach ([self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, 'NOT_READY'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $state->last_error_message, 'the message is plain language');
        }

        // No further polling: the sweep a minute and ten minutes later queues nothing.
        $this->travel(1)->minutes();
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count());
        $this->travel(10)->minutes();
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'readiness polling has stopped');
    }
}
