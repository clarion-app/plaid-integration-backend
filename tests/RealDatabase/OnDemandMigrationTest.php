<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The on-demand migration on the production engine (FR-029, research R13,
 * quickstart §11; data-model §Changed tables, §New tables).
 *
 * The harness has already migrated everything, so the test rolls back only
 * the on-demand migration inside its own throwaway database, writes data the
 * way specs 137 to 141 left it, migrates up again and compares. The expected
 * schema is a literal copy of the data model, not read back from the
 * migration.
 */
#[Group('real-db')]
class OnDemandMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_08_000001_add_on_demand_refresh.php';

    private const NEW_TABLES = ['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos'];

    protected array $seedTables = ['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos'];

    /** column => [DATA_TYPE(s), CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, 'unsigned'?, COLUMN_TYPE prefix or null] */
    private const BANK_FETCH_COLUMNS = [
        'id'                 => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_item_id'      => [['char', 'uuid'], null, 'NO', false, null],
        'user_id'            => [['char', 'uuid'], null, 'NO', false, null],
        'state'              => [['varchar'], 16, 'NO', false, null],
        'attempt_id'         => [['char', 'uuid'], null, 'YES', false, null],
        'requested_at'       => [['timestamp'], null, 'YES', false, null],
        'accepted_at'        => [['timestamp'], null, 'YES', false, null],
        'checks_used'        => [['tinyint'], null, 'NO', true, null],
        'next_check_at'      => [['timestamp'], null, 'YES', false, null],
        'check_requested_at' => [['timestamp'], null, 'YES', false, null],
        'ended_at'           => [['timestamp'], null, 'YES', false, null],
        'outcome'            => [['varchar'], 24, 'YES', false, null],
        'message'            => [['varchar'], 255, 'YES', false, null],
        'last_error_code'    => [['varchar'], 64, 'YES', false, null],
        'created_at'         => [['timestamp'], null, 'YES', false, null],
        'updated_at'         => [['timestamp'], null, 'YES', false, null],
    ];

    private const BALANCE_READ_COLUMNS = [
        'id'                 => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_account_id'   => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_item_id'      => [['char', 'uuid'], null, 'NO', false, null],
        'user_id'            => [['char', 'uuid'], null, 'NO', false, null],
        'state'              => [['varchar'], 16, 'NO', false, null],
        'attempt_id'         => [['char', 'uuid'], null, 'YES', false, null],
        'requested_at'       => [['timestamp'], null, 'YES', false, null],
        'started_at'         => [['timestamp'], null, 'YES', false, null],
        'ended_at'           => [['timestamp'], null, 'YES', false, null],
        'outcome'            => [['varchar'], 24, 'YES', false, null],
        'message'            => [['varchar'], 255, 'YES', false, null],
        'last_error_code'    => [['varchar'], 64, 'YES', false, null],
        'baseline_current'   => [['decimal'], null, 'YES', false, 'decimal(19,4)'],
        'baseline_available' => [['decimal'], null, 'YES', false, 'decimal(19,4)'],
        'created_at'         => [['timestamp'], null, 'YES', false, null],
        'updated_at'         => [['timestamp'], null, 'YES', false, null],
    ];

    private const ACTION_MEMO_COLUMNS = [
        'id'              => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_item_id'   => [['char', 'uuid'], null, 'NO', false, null],
        'user_id'         => [['char', 'uuid'], null, 'NO', false, null],
        'action'          => [['varchar'], 24, 'NO', false, null],
        'kind'            => [['varchar'], 16, 'NO', false, null],
        'message'         => [['varchar'], 255, 'NO', false, null],
        'answered_at'     => [['timestamp'], null, 'NO', false, null],
        'retry_at'        => [['timestamp'], null, 'NO', false, null],
        'last_error_code' => [['varchar'], 64, 'YES', false, null],
        'created_at'      => [['timestamp'], null, 'YES', false, null],
        'updated_at'      => [['timestamp'], null, 'YES', false, null],
    ];

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function migrateOnDemand(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackOnDemand(): int
    {
        return Artisan::call('migrate:rollback', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function hasTable(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->column($table, $column) !== null;
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(string $table, array $without = []): array
    {
        return array_map(
            fn ($row) => array_diff_key((array) $row, array_flip($without)),
            DB::select("SELECT * FROM `{$table}` ORDER BY id")
        );
    }

    #[Test]
    public function the_migration_exists_and_the_two_changed_tables_have_their_new_nullable_columns(): void
    {
        $this->assertReady();

        $this->assertFileExists($this->migrationFile(), 'the on-demand migration is part of the package');
        foreach ([['plaid_accounts', 'balance_realtime_at'], ['plaid_item_sync_states', 'transactions_changed_at']] as [$table, $name]) {
            $column = $this->column($table, $name);
            $this->assertNotNull($column, "{$table}.{$name} must exist");
            $this->assertSame('timestamp', strtolower((string) $column->DATA_TYPE), "{$table}.{$name} type");
            $this->assertSame('YES', $column->IS_NULLABLE, "{$table}.{$name} is nullable");
            $this->assertNull($column->COLUMN_DEFAULT === 'NULL' ? null : $column->COLUMN_DEFAULT, "{$table}.{$name} has no default instant");
        }
    }

    #[Test]
    public function the_three_new_tables_have_the_data_model_columns_and_defaults(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_bank_fetches', self::BANK_FETCH_COLUMNS);
        $this->assertColumns('plaid_balance_reads', self::BALANCE_READ_COLUMNS);
        $this->assertColumns('plaid_action_memos', self::ACTION_MEMO_COLUMNS);

        foreach (['plaid_bank_fetches', 'plaid_balance_reads'] as $table) {
            $this->assertSame('idle', trim((string) $this->column($table, 'state')->COLUMN_DEFAULT, "'"), "{$table}.state defaults to idle");
            $this->assertNull($this->column($table, 'deleted_at'), "{$table} has no soft delete");
        }
        $this->assertSame('0', (string) $this->column('plaid_bank_fetches', 'checks_used')->COLUMN_DEFAULT, 'checks_used defaults to 0');
        $this->assertNull($this->column('plaid_action_memos', 'deleted_at'), 'plaid_action_memos has no soft delete');
    }

    #[Test]
    public function the_unique_keys_and_the_sweep_index_exist(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('plaid_bank_fetches', ['plaid_item_id'], unique: true), 'unique(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_bank_fetches', ['state', 'next_check_at'], unique: false), 'index(state, next_check_at)');
        $this->assertTrue($this->hasIndex('plaid_balance_reads', ['plaid_account_id'], unique: true), 'unique(plaid_account_id)');
        $this->assertTrue($this->hasIndex('plaid_balance_reads', ['plaid_item_id'], unique: false), 'index(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_action_memos', ['plaid_item_id', 'action'], unique: true), 'unique(plaid_item_id, action)');
    }

    #[Test]
    public function rolling_the_migration_back_and_up_leaves_every_earlier_row_byte_identical_with_the_new_columns_null(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the on-demand migration is part of the package');

        $this->assertSame(0, $this->rollBackOnDemand(), 'down() succeeds on the production engine');
        try {
            foreach (self::NEW_TABLES as $table) {
                $this->assertFalse($this->hasTable($table), "down() drops {$table}");
            }
            $this->assertFalse($this->hasColumn('plaid_accounts', 'balance_realtime_at'), 'down() drops balance_realtime_at');
            $this->assertFalse($this->hasColumn('plaid_item_sync_states', 'transactions_changed_at'), 'down() drops transactions_changed_at');
            foreach (['plaid_items', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions', 'plaid_institutions', 'plaid_merchant_logos'] as $table) {
                $this->assertTrue($this->hasTable($table), "down() drops only what this migration made ({$table})");
            }
            $this->assertTrue($this->hasColumn('plaid_accounts', 'credit_limit'), 'the spec 139 column stays');
            $this->assertTrue($this->hasColumn('plaid_item_sync_states', 'detail_backfill'), 'the spec 139 column stays');

            $this->seedEarlierData();
            $before = [
                'plaid_items'            => $this->snapshot('plaid_items'),
                'plaid_item_secrets'     => $this->snapshot('plaid_item_secrets'),
                'plaid_item_sync_states' => $this->snapshot('plaid_item_sync_states'),
                'plaid_accounts'         => $this->snapshot('plaid_accounts'),
                'plaid_transactions'     => $this->snapshot('plaid_transactions'),
            ];
            $this->assertCount(2, $before['plaid_accounts'], 'premise: earlier accounts exist');
            $this->assertCount(3, $before['plaid_transactions'], 'premise: earlier transactions exist');
            $this->assertNotNull($before['plaid_accounts'][0]['current_balance'] ?? $before['plaid_accounts'][1]['current_balance'], 'premise: balances exist');

            $this->assertSame(0, $this->migrateOnDemand(), 'the migration runs against data from specs 137 to 141');

            $this->assertSame($before['plaid_items'], $this->snapshot('plaid_items'), 'plaid_items byte-identical');
            $this->assertSame($before['plaid_item_secrets'], $this->snapshot('plaid_item_secrets'), 'plaid_item_secrets byte-identical');
            $this->assertSame($before['plaid_transactions'], $this->snapshot('plaid_transactions'), 'plaid_transactions byte-identical');
            $this->assertSame($before['plaid_accounts'], $this->snapshot('plaid_accounts', ['balance_realtime_at']), 'plaid_accounts byte-identical');
            $this->assertSame($before['plaid_item_sync_states'], $this->snapshot('plaid_item_sync_states', ['transactions_changed_at']), 'plaid_item_sync_states byte-identical');

            $this->assertSame(0, (int) DB::table('plaid_accounts')->whereNotNull('balance_realtime_at')->count(), 'every earlier account reads as cached');
            $this->assertSame(0, (int) DB::table('plaid_item_sync_states')->whereNotNull('transactions_changed_at')->count(), 'no earlier link has a changed instant');
            foreach (self::NEW_TABLES as $table) {
                $this->assertTrue($this->hasTable($table), "{$table} exists after the migration");
                $this->assertSame(0, (int) DB::table($table)->count(), "{$table} starts empty (no billed call has been made)");
            }
        } finally {
            if (!$this->hasTable('plaid_bank_fetches')) {
                $this->migrateOnDemand();
            }
        }
    }

    private function seedEarlierData(): void
    {
        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $accountIds = [(string) Str::uuid(), (string) Str::uuid()];

        DB::statement(
            'INSERT INTO plaid_items (id, user_id, plaid_item_id, institution_id, institution_name, key_fingerprint, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$itemId, $userId, 'item-ondemand-mig', 'ins_ondemand_mig', 'Migration Bank', str_repeat('a', 64)]
        );
        DB::statement(
            'INSERT INTO plaid_item_secrets (id, plaid_item_id, user_id, access_token, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [(string) Str::uuid(), $itemId, $userId, 'ciphertext-not-a-token']
        );
        DB::statement(
            'INSERT INTO plaid_item_sync_states (id, plaid_item_id, user_id, status, update_status, last_success_at, sync_started_at, sync_finished_at, retry_count, detail_backfill, created_at, updated_at) '
            ."VALUES (?, ?, ?, 'active', 'HISTORICAL_UPDATE_COMPLETE', '2026-12-05 09:00:00', '2026-12-05 08:59:00', '2026-12-05 09:00:00', 0, 'done', '2026-12-05 08:00:00', '2026-12-05 09:00:00')",
            [(string) Str::uuid(), $itemId, $userId]
        );

        foreach ($accountIds as $i => $accountId) {
            DB::table('plaid_accounts')->insert([
                'id'                   => $accountId,
                'user_id'              => $userId,
                'plaid_item_id'        => $itemId,
                'plaid_account_id'     => 'acc-ondemand-'.$i,
                'name'                 => 'Migration account '.$i,
                'type'                 => 'depository',
                'currency_code'        => 'USD',
                'currency_is_official' => true,
                'current_balance'      => $i === 0 ? '1234567890123.4500' : '-17.2500',
                'available_balance'    => $i === 0 ? '1200.0000' : null,
                'credit_limit'         => $i === 0 ? null : '5000.0000',
                'balance_updated_at'   => '2026-12-05 09:00:00',
                'created_at'           => '2026-12-05 09:00:00',
                'updated_at'           => '2026-12-05 09:00:00',
            ]);
        }

        foreach ([0, 1, 2] as $i) {
            DB::table('plaid_transactions')->insert([
                'id'                   => (string) Str::uuid(),
                'user_id'              => $userId,
                'plaid_account_id'     => $accountIds[$i % 2],
                'plaid_transaction_id' => 'txn-ondemand-mig-'.$i,
                'date'                 => '2026-12-0'.($i + 1),
                'name'                 => 'Migration purchase '.$i,
                'amount'               => '12.3400',
                'currency_is_official' => true,
                'pending'              => false,
                'payment_channel'      => 'online',
                'created_at'           => '2026-12-05 10:00:00',
                'updated_at'           => '2026-12-05 10:00:00',
            ]);
        }
    }

    /** @param array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool, 4: string|null}> $expected */
    private function assertColumns(string $table, array $expected): void
    {
        $this->assertTrue($this->hasTable($table), "{$table} must exist");

        foreach ($expected as $name => [$types, $length, $nullable, $unsigned, $columnType]) {
            $column = $this->column($table, $name);
            $this->assertNotNull($column, "{$table}.{$name} must exist");

            $this->assertContains(strtolower((string) $column->DATA_TYPE), $types, "{$table}.{$name} data type");
            $this->assertSame($nullable, $column->IS_NULLABLE, "{$table}.{$name} nullability");
            if ($length !== null) {
                $this->assertSame($length, (int) $column->CHARACTER_MAXIMUM_LENGTH, "{$table}.{$name} length");
            }
            if ($unsigned) {
                $this->assertStringContainsString('unsigned', strtolower((string) $column->COLUMN_TYPE), "{$table}.{$name} is unsigned");
            }
            if ($columnType !== null) {
                $this->assertSame($columnType, strtolower((string) $column->COLUMN_TYPE), "{$table}.{$name} column type");
            }
        }
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }

    /** @param list<string> $columns in index order */
    private function hasIndex(string $table, array $columns, bool $unique): bool
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );

        $indexes = [];
        foreach ($rows as $row) {
            $indexes[$row->INDEX_NAME]['unique'] = (int) $row->NON_UNIQUE === 0;
            $indexes[$row->INDEX_NAME]['columns'][] = $row->COLUMN_NAME;
        }

        foreach ($indexes as $index) {
            if ($index['columns'] === $columns && $index['unique'] === $unique) {
                return true;
            }
        }

        return false;
    }
}
