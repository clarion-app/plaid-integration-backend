<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The statements test helpers that select rows refuse to return nothing
 * quietly (the lesson of spec 144: a snapshot filtered by a column the table
 * lacks was empty both before and after, so every "unchanged" assertion on it
 * passed). Each helper names the part that selected nothing, and an explicit
 * `allowEmpty: true` is the only way to accept an empty part.
 */
class StatementTestSupportGuardTest extends TestCase
{
    use ChecksStatements;

    private User $user;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** Rows in every statements table for $itemId, the way a record step leaves them, and one stored file. */
    private function seedStatementRows(string $itemId, bool $withFile = true): void
    {
        $item = DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($item, 'premise: the link exists');
        $account = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('type', 'depository')->first();
        $this->assertNotNull($account, 'premise: the link has a checking account');
        $now = now();
        $statementId = (string) Str::uuid();
        $fileName = (string) Str::uuid().'.cps';

        DB::table('plaid_statements')->insert([
            'id' => $statementId, 'user_id' => $item->user_id, 'plaid_item_id' => $itemId, 'plaid_account_id' => $account->id,
            'plaid_statement_id' => 'stmt-guard-1', 'period_year' => 2026, 'period_month' => 3, 'posted_on' => '2026-04-01',
            'document_state' => 'stored', 'document_bytes' => 1000, 'stored_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_statement_downloads')->insert([
            'statement_id' => $statementId, 'plaid_item_id' => $itemId, 'attempts' => 1, 'outcome' => 'stored',
            'file_name' => $fileName, 'file_bytes' => 1100, 'stored_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('plaid_statement_checks')->insert([
            'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'state' => 'idle', 'outcome' => 'ok',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($withFile) {
            @mkdir((string) config('plaid-integration.statements_path'), 0700, true);
            file_put_contents(config('plaid-integration.statements_path').'/'.$fileName, str_repeat('x', 1100));
        }
        DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => 'statements,transactions']);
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
    public function a_link_with_statement_data_gives_a_snapshot_with_every_part_filled(): void
    {
        $withData = $this->linkWithStatementAccounts($this->user, $this->plaid);
        $this->seedStatementRows($withData);

        $snapshot = $this->statementSnapshot($withData);

        $this->assertSame(['statements', 'downloads', 'check', 'store'], array_keys($snapshot));
        foreach ($snapshot as $part => $rows) {
            $this->assertNotEmpty($rows, $part);
        }
        $this->assertSame(1100, array_values($snapshot['store'])[0], 'the listing carries each file\'s size');
    }

    #[Test]
    public function a_snapshot_of_a_link_with_no_data_fails_naming_the_part_and_passes_with_allow_empty(): void
    {
        $withData = $this->linkWithStatementAccounts($this->user, $this->plaid);
        $this->seedStatementRows($withData);
        $other = $this->linkBare('bare');

        $this->assertGuardFails(fn () => $this->statementSnapshot($other), 'the statements part selected nothing', 'a link without statement rows');
        $this->assertGuardFails(fn () => $this->statementSnapshot($other), $other, 'the failure names the link');

        $allowed = $this->statementSnapshot($other, allowEmpty: true);
        $this->assertSame([], $allowed['statements']);
        $this->assertSame([], $allowed['downloads']);
    }

    #[Test]
    public function a_link_with_stored_documents_and_an_empty_store_fails_naming_the_store_part(): void
    {
        $withData = $this->linkWithStatementAccounts($this->user, $this->plaid);
        $this->seedStatementRows($withData, withFile: false);

        $this->assertGuardFails(fn () => $this->statementSnapshot($withData), 'the store part selected nothing', 'a link whose stored files are not in the store');
    }

    #[Test]
    public function a_snapshot_pointed_at_an_id_that_is_not_a_link_fails_with_a_named_message(): void
    {
        $this->linkWithStatementAccounts($this->user, $this->plaid);

        $this->assertGuardFails(fn () => $this->statementSnapshot((string) Str::uuid()), 'does not exist', 'an id that is no link');
        $this->assertGuardFails(fn () => $this->statementSnapshot((string) Str::uuid(), allowEmpty: true), 'does not exist', 'an id that is no link, even with allowEmpty');
    }

    #[Test]
    public function the_link_snapshot_finds_the_bank_transactions_through_the_accounts_and_refuses_an_empty_part(): void
    {
        $withData = $this->linkWithStatementAccounts($this->user, $this->plaid);
        $snapshot = $this->linkSnapshot($withData);

        $this->assertCount(1, $snapshot['transactions'], 'the one downloaded transaction');
        $this->assertCount(6, $snapshot['accounts'], 'the six accounts');
        foreach (['sync_state', 'item', 'cursor', 'transactions', 'accounts', 'liabilities', 'investment_accounts', 'investment_receipts', 'investment_transactions', 'health'] as $key) {
            $this->assertArrayHasKey($key, $snapshot);
        }
        $this->assertArrayNotHasKey('consented_products', $snapshot['item']);

        DB::table('plaid_transactions')->delete();
        $this->assertGuardFails(fn () => $this->linkSnapshot($withData), 'transactions part selected nothing', 'a link whose transactions are gone');
        $this->assertSame([], $this->linkSnapshot($withData, allowEmpty: true)['transactions']);
        $this->assertGuardFails(fn () => $this->linkSnapshot((string) Str::uuid()), 'does not exist', 'an id that is no link');
    }

    #[Test]
    public function a_statement_snapshot_filtered_by_a_column_the_table_lacks_would_have_been_empty_where_the_guarded_one_is_not(): void
    {
        $withData = $this->linkWithStatementAccounts($this->user, $this->plaid);
        $this->seedStatementRows($withData);

        $this->assertGreaterThan(0, DB::table('plaid_statements')->count(), 'premise: the link has statement rows');
        // SQLite reads a double-quoted unknown column as a string literal: the wrong filter selects nothing, and would equal itself after any change.
        $wrongWay = DB::table('plaid_statements')->where('item_id', $withData)->get()->all();
        $this->assertSame([], $wrongWay, 'premise: the wrong column selects nothing');

        $this->assertNotEmpty($this->statementSnapshot($withData)['statements'], 'the guarded snapshot finds them');
    }

    #[Test]
    public function predate_statements_removes_every_row_of_a_link_with_data_and_refuses_a_link_without_any(): void
    {
        $withData = $this->linkWithStatementAccounts($this->user, $this->plaid);
        $this->seedStatementRows($withData);
        $now = now();
        DB::table('plaid_action_memos')->insert([
            'id' => (string) Str::uuid(), 'plaid_item_id' => $withData, 'user_id' => $this->user->id, 'action' => 'statements',
            'kind' => 'plan', 'message' => 'x', 'answered_at' => $now, 'retry_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $bare = $this->linkBare('bare');
        DB::table('plaid_items')->where('id', $bare)->update(['consented_products' => 'statements,transactions']);

        $this->assertGuardFails(fn () => $this->predateStatements($bare), 'had no statements state to remove', 'a link without statements state');
        $this->predateStatements($bare, allowEmpty: true);
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $bare)->value('consented_products'));

        $this->predateStatements($withData);

        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $withData)->value('consented_products'));
        foreach (['plaid_statements', 'plaid_statement_downloads', 'plaid_statement_checks'] as $table) {
            $this->assertSame(0, DB::table($table)->where('plaid_item_id', $withData)->count(), $table);
        }
        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $withData)->where('action', 'statements')->count());
        $this->assertSame([], $this->storeListing(), 'the store is empty');
        $this->assertNull(DB::table('plaid_institutions')->where('user_id', (string) $this->user->id)->value('supports_statements'));
    }

    #[Test]
    public function the_fixtures_carry_the_six_accounts_and_every_field_plaid_sends(): void
    {
        $accounts = PlaidResponses::statementAccounts()['body']['accounts'];
        $this->assertSame(['acc-checking', 'acc-savings', 'acc-card', 'acc-closed', 'acc-brokerage', 'acc-loan'], array_column($accounts, 'account_id'));

        $account = PlaidResponses::statementAccount('acc-checking', [PlaidResponses::statement('s-1', 3, 2026, '2026-04-01')]);
        foreach (['account_id', 'account_mask', 'account_name', 'account_official_name', 'account_subtype', 'account_type', 'statements'] as $key) {
            $this->assertArrayHasKey($key, $account, $key);
        }
        $this->assertStringContainsString('SENTINEL-FULL-NUMBER', $account['account_official_name']);
        $this->assertSame(['statement_id', 'month', 'year', 'date_posted'], array_keys($account['statements'][0]));

        $list = PlaidResponses::statementsList([$account])['body'];
        foreach (['item_id', 'institution_id', 'institution_name', 'accounts', 'request_id'] as $key) {
            $this->assertArrayHasKey($key, $list, $key);
        }

        $pdf = PlaidResponses::statementPdf(2048, 'marker-1');
        $this->assertSame(2048, strlen($pdf));
        $this->assertStringStartsWith('%PDF-1.7', $pdf);
        $this->assertStringContainsString('marker-1', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertSame($pdf, PlaidResponses::statementPdf(2048, 'marker-1'), 'deterministic');
    }

    /** A second link of its own, with one checking account and no statement data. */
    private function linkBare(string $key): string
    {
        $id = 'acc-'.$key.'-checking';
        $mask = $this->maskFor($key);
        $response = $this->postItem(
            $this->user,
            $this->plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [['id' => $id, 'mask' => $mask, 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-'.$key),
            'item-'.$key,
            $this->accessTokenFor($key),
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-'.$key, $id)], nextCursor: 'cursor-'.$key, updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account($id, name: 'Fixture checking', mask: $mask)]);

        return $itemId;
    }
}
