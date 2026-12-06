<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The investment test helpers that select rows refuse to return nothing
 * quietly (the lesson of spec 144: a snapshot filtered by a column the table
 * lacks was empty both before and after, so every "unchanged" assertion on it
 * passed). Each helper names the part that selected nothing, and an explicit
 * `allowEmpty: true` is the only way to accept an empty part.
 */
class TestSupportGuardTest extends TestCase
{
    use ChecksInvestments;

    private User $user;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** Rows in every investment table for $itemId, the way a record step leaves them. */
    private function seedInvestmentRows(string $itemId): void
    {
        $item = DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, 'premise: the link exists');
        $now = now();
        $account = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('type', 'investment')->first();
        $this->assertNotNull($account, 'premise: the link has an investment account');

        DB::table('plaid_securities')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $item->user_id, 'plaid_security_id' => 'sec-guard-1', 'name' => 'Guard Fund',
            'ticker_symbol' => 'GRD', 'type' => 'etf', 'currency_code' => 'USD', 'currency_is_official' => true,
            'described_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_investment_accounts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $item->user_id, 'plaid_item_id' => $itemId, 'plaid_account_id' => $account->id,
            'holdings' => '[]', 'holdings_count' => 0, 'holdings_truncated' => false, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_investment_receipts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $item->user_id, 'plaid_item_id' => $itemId, 'plaid_account_id' => $account->id,
            'holdings_received_at' => $now, 'transactions_received_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_investment_transactions')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $item->user_id, 'plaid_item_id' => $itemId, 'plaid_account_id' => $account->id,
            'plaid_investment_transaction_id' => 'itx-guard-1', 'security_id' => null, 'date' => '2026-12-01', 'currency_is_official' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_investment_checks')->insert([
            'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $item->user_id, 'state' => 'idle',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_investment_owner_locks')->insert(['user_id' => $item->user_id, 'locked_at' => $now]);
        DB::table('plaid_action_memos')->insert([
            'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $item->user_id, 'action' => 'investments',
            'kind' => 'plan', 'message' => 'x', 'answered_at' => $now, 'retry_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => 'investments,transactions']);
    }

    private function assertGuardFails(callable $call, string $messagePart, string $label): void
    {
        try {
            $call();
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage(), $label.': the failure names what selected nothing');

            return;
        }
        $this->fail($label.': the helper returned instead of failing');
    }

    #[Test]
    public function a_link_with_investment_data_gives_a_snapshot_with_every_part_filled(): void
    {
        $withData = $this->linkWithInvestmentAccounts($this->user, $this->plaid);
        $this->seedInvestmentRows($withData);

        $snapshot = $this->investmentSnapshot($withData);

        $this->assertSame(['accounts', 'receipts', 'transactions', 'securities'], array_keys($snapshot));
        foreach ($snapshot as $part => $rows) {
            $this->assertNotEmpty($rows, $part);
        }
        $this->assertSame('[]', $snapshot['accounts'][0]['holdings'], 'the raw holdings string is in the snapshot');
    }

    #[Test]
    public function a_snapshot_of_a_link_with_no_data_fails_naming_the_part_and_passes_with_allow_empty(): void
    {
        $withData = $this->linkWithInvestmentAccounts($this->user, $this->plaid);
        $this->seedInvestmentRows($withData);
        $other = $this->linkInvestmentsLink($this->user, $this->plaid, 'bare');

        $this->assertGuardFails(fn () => $this->investmentSnapshot($other), 'the accounts part selected nothing', 'a link without investment rows');
        $this->assertGuardFails(fn () => $this->investmentSnapshot($other), $other, 'the failure names the link');

        $allowed = $this->investmentSnapshot($other, allowEmpty: true);
        $this->assertSame([], $allowed['accounts']);
        $this->assertSame([], $allowed['receipts']);
        $this->assertSame([], $allowed['transactions']);
    }

    #[Test]
    public function a_snapshot_pointed_at_an_id_that_is_not_a_link_fails_with_a_named_message(): void
    {
        $this->linkWithInvestmentAccounts($this->user, $this->plaid);

        $this->assertGuardFails(fn () => $this->investmentSnapshot((string) Str::uuid()), 'does not exist', 'an id that is no link');
        $this->assertGuardFails(fn () => $this->investmentSnapshot((string) Str::uuid(), allowEmpty: true), 'does not exist', 'an id that is no link, even with allowEmpty');
    }

    #[Test]
    public function the_link_snapshot_finds_the_bank_transactions_through_the_accounts_and_refuses_an_empty_part(): void
    {
        $withData = $this->linkWithInvestmentAccounts($this->user, $this->plaid);
        $snapshot = $this->linkSnapshot($withData);

        $this->assertCount(1, $snapshot['transactions'], 'the one downloaded transaction');
        $this->assertSame(DB::table('plaid_transactions')->count(), count($snapshot['transactions']));
        $this->assertNotEmpty($snapshot['accounts']);
        $this->assertNotEmpty($snapshot['sync_state']);
        foreach (['sync_state', 'item', 'cursor', 'transactions', 'accounts', 'liabilities', 'health'] as $key) {
            $this->assertArrayHasKey($key, $snapshot);
        }
        $this->assertArrayNotHasKey('consented_products', $snapshot['item']);
        $this->assertArrayNotHasKey('updated_at', $snapshot['item']);

        DB::table('plaid_transactions')->delete();
        $this->assertGuardFails(fn () => $this->linkSnapshot($withData), 'transactions part selected nothing', 'a link whose transactions are gone');
        $this->assertSame([], $this->linkSnapshot($withData, allowEmpty: true)['transactions']);

        $this->assertGuardFails(fn () => $this->linkSnapshot((string) Str::uuid()), 'does not exist', 'an id that is no link');
    }

    #[Test]
    public function a_snapshot_written_the_spec_144_way_would_have_been_empty_where_the_guarded_one_is_not(): void
    {
        $withData = $this->linkWithInvestmentAccounts($this->user, $this->plaid);

        $this->assertFalse(Schema::hasColumn('plaid_transactions', 'plaid_item_id'), 'premise: a bank transaction has no item column');
        $this->assertGreaterThan(0, DB::table('plaid_transactions')->count(), 'premise: the link has transactions');

        // The 144 snapshot filtered the table by the link id in an account column.
        $wrongWay = DB::table('plaid_transactions')->where('plaid_account_id', $withData)->get()->all();
        $this->assertSame([], $wrongWay, 'premise: the wrong filter selects nothing, and would equal itself after any change');

        $this->assertNotEmpty($this->linkSnapshot($withData)['transactions'], 'the guarded snapshot finds them');
    }

    #[Test]
    public function predate_investments_removes_every_row_of_a_link_with_data_and_refuses_a_link_without_any(): void
    {
        $withData = $this->linkWithInvestmentAccounts($this->user, $this->plaid);
        $this->seedInvestmentRows($withData);
        $bare = $this->linkInvestmentsLink($this->user, $this->plaid, 'bare');
        DB::table('plaid_items')->where('id', $bare)->update(['consented_products' => 'investments,transactions']);
        $userId = (string) $this->user->id;

        // A link with no investment rows has no state to predate: the one change it can make is the record.
        $this->assertGuardFails(fn () => $this->predateInvestments($bare), 'had no investment state to remove', 'a link without investment state');
        $this->predateInvestments($bare, allowEmpty: true);
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $bare)->value('consented_products'));

        $this->predateInvestments($withData);

        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $withData)->value('consented_products'));
        foreach (['plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions', 'plaid_investment_checks'] as $table) {
            $this->assertSame(0, DB::table($table)->where('plaid_item_id', $withData)->count(), $table);
        }
        $this->assertSame(0, DB::table('plaid_investment_owner_locks')->where('user_id', $userId)->count());
        $this->assertSame(0, DB::table('plaid_securities')->where('user_id', $userId)->count());
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $withData)->where('action', 'investments')->count());
        $this->assertNull(DB::table('plaid_institutions')->where('user_id', $userId)->value('supports_investments'));
    }

    #[Test]
    public function the_fixtures_carry_the_five_accounts_and_every_licensed_field(): void
    {
        $accounts = PlaidResponses::investmentAccounts()['body']['accounts'];
        $this->assertSame(['acc-brokerage', 'acc-401k', 'acc-crypto', 'acc-checking', 'acc-card'], array_column($accounts, 'account_id'));
        $this->assertSame('BTC', $accounts[2]['balances']['unofficial_currency_code']);

        $security = PlaidResponses::investmentSecurity('sec-1');
        foreach (['isin', 'cusip', 'sedol', 'institution_security_id', 'proxy_security_id', 'figi', 'cfi_code', 'market_identifier_code', 'sector', 'industry', 'option_contract', 'fixed_income', 'close_price', 'update_datetime', 'subtype', 'is_cash_equivalent'] as $key) {
            $this->assertArrayHasKey($key, $security, $key);
        }
        $holding = PlaidResponses::investmentHolding('acc-brokerage', 'sec-1');
        foreach (['tax_lots', 'vested_quantity', 'vested_value', 'institution_price_datetime'] as $key) {
            $this->assertArrayHasKey($key, $holding, $key);
        }
        $this->assertArrayHasKey('security_id', PlaidResponses::investmentHolding('acc-brokerage', null));
        $this->assertNull(PlaidResponses::investmentHolding('acc-brokerage', null)['security_id']);
        $transaction = PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-1', '2026-12-01');
        foreach (['transaction_datetime', 'cancel_transaction_id'] as $key) {
            $this->assertArrayHasKey($key, $transaction, $key);
        }
    }
}
