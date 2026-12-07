<?php

namespace Tests\RealDatabase;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The statements migration on the production engine.
 *
 * The harness has already migrated everything, so the test rolls back only
 * the statements migration inside its own throwaway database, writes data the
 * way the earlier migrations left it, migrates up again and compares. The
 * expected schema is written out here in full, not read back from the
 * migration.
 */
#[Group('real-db')]
class StatementMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_12_000001_add_statements.php';

    private const NEW_TABLES = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
    ];

    /** Spec 145's tables, which this migration leaves alone. */
    private const INVESTMENT_TABLES = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts',
        'plaid_investment_transactions', 'plaid_investment_checks', 'plaid_investment_owner_locks',
    ];

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_product_refusals', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_institutions',
    ];

    private const UUID = [['char', 'uuid'], null, 'NO', false, null];
    private const UUID_NULL = [['char', 'uuid'], null, 'YES', false, null];
    private const TS = [['timestamp'], null, 'YES', false, null];
    private const TS_REQUIRED = [['timestamp'], null, 'NO', false, null];
    private const DATE = [['date'], null, 'YES', false, null];

    private static function varchar(int $length, string $nullable = 'YES'): array
    {
        return [['varchar'], $length, $nullable, false, null];
    }

    /** @return array<string, array> */
    private static function statementColumns(): array
    {
        return [
            'id'                 => self::UUID,
            'user_id'            => self::UUID,
            'plaid_item_id'      => self::UUID,
            'plaid_account_id'   => self::UUID,
            'plaid_statement_id' => self::varchar(128, 'NO'),
            'period_year'        => [['smallint'], null, 'YES', true, null],
            'period_month'       => [['tinyint'], null, 'YES', true, null],
            'posted_on'          => self::DATE,
            'document_state'     => self::varchar(24, 'NO'),
            'document_bytes'     => [['bigint'], null, 'YES', true, null],
            'stored_at'          => self::TS,
            'created_at'         => self::TS,
            'updated_at'         => self::TS,
            'deleted_at'         => self::TS,
        ];
    }

    /** @return array<string, array> */
    private static function checkColumns(): array
    {
        return [
            'id'                        => self::UUID,
            'plaid_item_id'             => self::UUID,
            'state'                     => self::varchar(16, 'NO'),
            'attempt_id'                => self::UUID_NULL,
            'requested_at'              => self::TS,
            'progress_at'               => self::TS,
            'completed_at'              => self::TS,
            'first_listed_at'           => self::TS,
            'outcome'                   => self::varchar(16),
            'message'                   => self::varchar(255),
            'recent_requests'           => self::varchar(255),
            'refreshed_at'              => self::TS,
            'refresh_outcome'           => self::varchar(16),
            'refresh_unavailable_until' => self::TS,
            'download_attempt_id'       => self::UUID_NULL,
            'download_statement_id'     => self::UUID_NULL,
            'download_started_at'       => self::TS,
            'download_queued_at'        => self::TS,
            'storage_full_at'           => self::TS,
            'created_at'                => self::TS,
            'updated_at'                => self::TS,
        ];
    }

    /** @return array<string, array> */
    private static function downloadColumns(): array
    {
        return [
            'statement_id'     => self::UUID,
            'plaid_item_id'    => self::UUID,
            'attempt_id'       => self::UUID_NULL,
            'attempts'         => [['smallint'], null, 'NO', true, null],
            'first_attempt_at' => self::TS,
            'last_attempt_at'  => self::TS,
            'next_attempt_at'  => self::TS,
            'outcome'          => self::varchar(16),
            'message'          => self::varchar(255),
            'file_name'        => self::varchar(41),
            'file_bytes'       => [['bigint'], null, 'YES', true, null],
            'stored_at'        => self::TS,
            'created_at'       => self::TS,
            'updated_at'       => self::TS,
        ];
    }

    private const LOCK_COLUMNS = [
        'name'      => [['varchar'], 16, 'NO', false, null],
        'locked_at' => self::TS_REQUIRED,
    ];

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function migrateStatements(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackStatements(): int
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
    private function snapshot(string $table, array $without = [], string $order = 'id'): array
    {
        return array_map(
            fn ($row) => array_diff_key((array) $row, array_flip($without)),
            DB::select("SELECT * FROM `{$table}` ORDER BY {$order}")
        );
    }

    /** @return list<string> every column of a table with its type, in table order */
    private function describe(string $table): array
    {
        return array_map(
            fn ($row) => $row->COLUMN_NAME.' '.$row->COLUMN_TYPE.' '.$row->IS_NULLABLE.' '.var_export($row->COLUMN_DEFAULT, true),
            DB::select('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table])
        );
    }

    private function defaultOf(string $table, string $column): ?string
    {
        $row = $this->column($table, $column);
        $this->assertNotNull($row, "{$table}.{$column} must exist");

        return $row->COLUMN_DEFAULT === null ? null : trim((string) $row->COLUMN_DEFAULT, "'");
    }

    #[Test]
    public function the_migration_file_exists_and_the_institution_column_is_a_nullable_boolean_after_the_investments_one(): void
    {
        $this->assertReady();

        $this->assertFileExists($this->migrationFile(), 'the statements migration is part of the package');

        $supports = $this->column('plaid_institutions', 'supports_statements');
        $this->assertNotNull($supports, 'plaid_institutions.supports_statements must exist');
        $this->assertSame('tinyint(1)', strtolower((string) $supports->COLUMN_TYPE));
        $this->assertSame('YES', $supports->IS_NULLABLE, 'null means not known');
        $this->assertContains($supports->COLUMN_DEFAULT, [null, 'NULL'], 'no default: null reads as not known (MariaDB reports the literal NULL)');

        $order = array_map(fn ($row) => $row->COLUMN_NAME, DB::select('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', ['plaid_institutions']));
        $this->assertSame(array_search('supports_investments', $order, true) + 1, array_search('supports_statements', $order, true), 'it sits right after supports_investments');
    }

    #[Test]
    public function the_four_new_tables_have_exactly_the_expected_columns(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_statements', self::statementColumns());
        $this->assertColumns('plaid_statement_checks', self::checkColumns());
        $this->assertColumns('plaid_statement_downloads', self::downloadColumns());
        $this->assertColumns('plaid_statement_store_locks', self::LOCK_COLUMNS);
    }

    #[Test]
    public function the_new_columns_take_the_defaults_the_design_names(): void
    {
        $this->assertReady();

        $this->assertSame('waiting', $this->defaultOf('plaid_statements', 'document_state'));
        $this->assertSame('idle', $this->defaultOf('plaid_statement_checks', 'state'));
        $this->assertSame('0', $this->defaultOf('plaid_statement_downloads', 'attempts'));
        foreach (['period_year', 'period_month', 'posted_on', 'document_bytes', 'stored_at'] as $column) {
            $this->assertContains($this->column('plaid_statements', $column)->COLUMN_DEFAULT, [null, 'NULL'], "{$column} starts empty");
        }
        foreach (['completed_at', 'first_listed_at', 'refreshed_at', 'download_queued_at', 'storage_full_at', 'recent_requests', 'outcome'] as $column) {
            $this->assertContains($this->column('plaid_statement_checks', $column)->COLUMN_DEFAULT, [null, 'NULL'], "{$column} starts empty");
        }
    }

    #[Test]
    public function the_consent_memo_and_refusal_tables_are_not_changed_by_this_migration(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());

        $tables = ['plaid_product_refusals', 'plaid_action_memos', 'plaid_consent_steps', ...self::INVESTMENT_TABLES];
        $with = [];
        foreach ($tables as $table) {
            $with[$table] = $this->describe($table);
            $this->assertNotEmpty($with[$table], "premise: {$table} exists");
        }

        $this->assertSame(0, $this->rollBackStatements(), 'down() succeeds on the production engine');
        try {
            foreach ($tables as $table) {
                $this->assertSame($with[$table], $this->describe($table), "{$table} has the same columns without this migration");
            }
        } finally {
            if (!$this->hasTable('plaid_statements')) {
                $this->migrateStatements();
            }
        }
    }

    #[Test]
    public function no_unbridged_table_has_soft_deletes_and_the_statements_table_has_them(): void
    {
        $this->assertReady();

        foreach (['plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks'] as $table) {
            $this->assertTrue($this->hasTable($table), "{$table} exists");
            $this->assertFalse($this->hasColumn($table, 'deleted_at'), "{$table}: a soft-deleted row would keep its unique key and block every claim");
        }
        $this->assertTrue($this->hasColumn('plaid_statements', 'deleted_at'), 'plaid_statements is soft-deleted by removal');
    }

    #[Test]
    public function the_unique_keys_and_the_indexes_exist(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('plaid_statements', ['user_id', 'plaid_statement_id'], unique: true), 'unique(user_id, plaid_statement_id)');
        $this->assertTrue($this->hasIndex('plaid_statements', ['plaid_item_id'], unique: false), 'index(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_statements', ['user_id', 'plaid_account_id', 'period_year', 'period_month'], unique: false), 'index(user_id, plaid_account_id, period_year, period_month)');
        $this->assertTrue($this->hasIndex('plaid_statements', ['id'], unique: true), 'primary key on id');
        $this->assertTrue($this->hasIndex('plaid_statement_checks', ['plaid_item_id'], unique: true), 'checks unique(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_statement_downloads', ['statement_id'], unique: true), 'downloads primary key on statement_id');
        $this->assertTrue($this->hasIndex('plaid_statement_downloads', ['plaid_item_id', 'next_attempt_at'], unique: false), 'downloads index(plaid_item_id, next_attempt_at)');
        $this->assertTrue($this->hasIndex('plaid_statement_downloads', ['file_name'], unique: false), 'downloads index(file_name)');
        $this->assertTrue($this->hasIndex('plaid_statement_store_locks', ['name'], unique: true), 'store locks primary key on name');
    }

    #[Test]
    public function the_unique_keys_refuse_a_duplicate_and_the_rows_take_their_defaults(): void
    {
        $this->assertReady();
        foreach (self::NEW_TABLES as $table) {
            $this->assertTrue($this->hasTable($table), "{$table} exists");
        }

        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $accountId = (string) Str::uuid();

        DB::table('plaid_statement_checks')->insert(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId]);
        $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($check, 'premise: the check row was written');
        $this->assertSame('idle', $check->state);
        $this->assertNull($check->completed_at);
        $this->assertNull($check->download_queued_at);
        $this->assertSame(0, DB::table('plaid_statement_checks')->insertOrIgnore(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId]), 'a second check row for the link is ignored');

        $statement = [
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'plaid_item_id' => $itemId, 'plaid_account_id' => $accountId,
            'plaid_statement_id' => 'stmt_1',
        ];
        DB::table('plaid_statements')->insert($statement);
        $row = DB::table('plaid_statements')->where('plaid_statement_id', 'stmt_1')->first();
        $this->assertNotNull($row, 'premise: the statement row was written');
        $this->assertSame('waiting', $row->document_state);
        $this->assertNull($row->period_year);
        $this->assertNull($row->stored_at);
        $this->assertSame(0, DB::table('plaid_statements')->insertOrIgnore(['id' => (string) Str::uuid()] + $statement), 'one row per owner and Plaid statement');
        $this->assertSame(1, DB::table('plaid_statements')->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid()] + $statement), 'another owner may hold the same statement id');

        $download = ['statement_id' => $statement['id'], 'plaid_item_id' => $itemId];
        DB::table('plaid_statement_downloads')->insert($download);
        $this->assertSame(0, (int) DB::table('plaid_statement_downloads')->where('statement_id', $statement['id'])->value('attempts'));
        $this->assertSame(0, DB::table('plaid_statement_downloads')->insertOrIgnore($download), 'one download row per statement');

        DB::table('plaid_statement_store_locks')->insert(['name' => 'store', 'locked_at' => '2026-12-10 09:00:00']);
        $this->assertSame(0, DB::table('plaid_statement_store_locks')->insertOrIgnore(['name' => 'store', 'locked_at' => '2026-12-10 09:01:00']), 'one lock row per name');
        $this->assertSame(1, DB::table('plaid_statement_store_locks')->insertOrIgnore(['name' => 'queue', 'locked_at' => '2026-12-10 09:01:00']), 'the queue lock is its own row');
    }

    #[Test]
    public function strict_mariadb_refuses_a_statement_id_longer_than_its_column_so_the_parsers_skip_rule_is_the_only_path(): void
    {
        $this->assertReady();
        $this->assertTrue($this->hasTable('plaid_statements'), 'premise: the table exists');

        $row = fn (string $statementId) => [
            'id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'plaid_item_id' => (string) Str::uuid(),
            'plaid_account_id' => (string) Str::uuid(), 'plaid_statement_id' => $statementId,
        ];

        $this->assertTrue(DB::table('plaid_statements')->insert($row(str_repeat('s', 128))), 'the longest allowed id is stored');

        $refused = false;
        try {
            DB::table('plaid_statements')->insert($row(str_repeat('s', 129)));
        } catch (QueryException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'strict MariaDB refuses a 129-character plaid_statement_id');
    }

    #[Test]
    public function rolling_the_migration_back_and_up_leaves_every_earlier_row_byte_identical_with_the_new_column_null(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the statements migration is part of the package');

        $this->assertSame(0, $this->rollBackStatements(), 'down() succeeds on the production engine');
        try {
            foreach (self::NEW_TABLES as $table) {
                $this->assertFalse($this->hasTable($table), "down() drops {$table}");
            }
            $this->assertFalse($this->hasColumn('plaid_institutions', 'supports_statements'), 'down() drops supports_statements');
            foreach (self::INVESTMENT_TABLES as $table) {
                $this->assertTrue($this->hasTable($table), "down() leaves spec 145's {$table}");
            }
            $this->assertTrue($this->hasColumn('plaid_institutions', 'supports_investments'), 'the investments column stays');
            foreach (['plaid_items', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_institutions', 'plaid_product_refusals', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_consent_steps'] as $table) {
                $this->assertTrue($this->hasTable($table), "down() drops only what this migration made ({$table})");
            }
            $this->assertTrue($this->hasColumn('plaid_items', 'consented_products'), 'the consent column stays');

            $this->seedEarlierData();
            $tables = ['plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_product_refusals', 'plaid_institutions'];
            $before = [];
            foreach ($tables as $table) {
                $before[$table] = $this->snapshot($table);
                $this->assertNotEmpty($before[$table], "premise: {$table} holds an earlier row");
            }

            $this->assertSame(0, $this->migrateStatements(), 'the migration runs against data from the earlier migrations');

            $this->assertSame($before['plaid_institutions'], $this->snapshot('plaid_institutions', ['supports_statements']), 'plaid_institutions byte-identical');
            foreach (array_diff($tables, ['plaid_institutions']) as $table) {
                $this->assertSame($before[$table], $this->snapshot($table), "{$table} byte-identical");
            }
            $this->assertSame(1, (int) DB::table('plaid_institutions')->whereNull('supports_statements')->count(), 'every earlier institution reads not known');
            foreach (self::NEW_TABLES as $table) {
                $this->assertTrue($this->hasTable($table), "{$table} exists after the migration");
                $this->assertSame(0, (int) DB::table($table)->count(), "{$table} starts empty");
            }
        } finally {
            if (!$this->hasTable('plaid_statements')) {
                $this->migrateStatements();
            }
        }
    }

    private function seedEarlierData(): void
    {
        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $accountId = (string) Str::uuid();

        DB::statement(
            'INSERT INTO plaid_items (id, user_id, plaid_item_id, institution_id, institution_name, key_fingerprint, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$itemId, $userId, 'item-statement-mig', 'ins_statement_mig', 'Migration Bank', str_repeat('a', 64)]
        );
        DB::statement(
            'INSERT INTO plaid_item_secrets (id, plaid_item_id, user_id, access_token, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [(string) Str::uuid(), $itemId, $userId, 'ciphertext-not-a-token']
        );
        DB::statement(
            'INSERT INTO plaid_item_sync_states (id, plaid_item_id, user_id, status, update_status, last_success_at, sync_started_at, sync_finished_at, transactions_changed_at, retry_count, detail_backfill, created_at, updated_at) '
            ."VALUES (?, ?, ?, 'active', 'HISTORICAL_UPDATE_COMPLETE', '2026-12-09 09:00:00', '2026-12-09 08:59:00', '2026-12-09 09:00:00', '2026-12-09 09:00:00', 0, 'done', '2026-12-09 08:00:00', '2026-12-09 09:00:00')",
            [(string) Str::uuid(), $itemId, $userId]
        );

        DB::table('plaid_accounts')->insert([
            'id'                   => $accountId,
            'user_id'              => $userId,
            'plaid_item_id'        => $itemId,
            'plaid_account_id'     => 'acc-statement-mig',
            'name'                 => 'Migration checking',
            'type'                 => 'depository',
            'currency_code'        => 'USD',
            'currency_is_official' => true,
            'current_balance'      => '1234567890123.4500',
            'balance_updated_at'   => '2026-12-09 09:00:00',
            'created_at'           => '2026-12-09 09:00:00',
            'updated_at'           => '2026-12-09 09:00:00',
        ]);
        DB::table('plaid_transactions')->insert([
            'id'                   => (string) Str::uuid(),
            'user_id'              => $userId,
            'plaid_account_id'     => $accountId,
            'plaid_transaction_id' => 'txn-statement-mig-1',
            'date'                 => '2026-12-01',
            'name'                 => 'Migration purchase',
            'amount'               => '12.3400',
            'currency_is_official' => true,
            'pending'              => false,
            'payment_channel'      => 'online',
            'created_at'           => '2026-12-09 10:00:00',
            'updated_at'           => '2026-12-09 10:00:00',
        ]);
        DB::table('plaid_action_memos')->insert([
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $itemId,
            'user_id'       => $userId,
            'action'        => 'investments',
            'kind'          => 'plan',
            'message'       => 'Your Plaid account does not include investment details. Ask Plaid to enable it.',
            'answered_at'   => '2026-12-09 09:30:00',
            'retry_at'      => '2026-12-10 09:30:00',
            'created_at'    => '2026-12-09 09:30:00',
            'updated_at'    => '2026-12-09 09:30:00',
        ]);
        DB::table('plaid_product_refusals')->insert([
            'id'              => (string) Str::uuid(),
            'user_id'         => $userId,
            'key_fingerprint' => str_repeat('a', 64),
            'product'         => 'investments',
            'retry_at'        => '2026-12-11 09:00:00',
            'created_at'      => '2026-12-09 09:30:00',
            'updated_at'      => '2026-12-09 09:30:00',
        ]);
        DB::table('plaid_institutions')->insert([
            'id'                   => (string) Str::uuid(),
            'user_id'              => $userId,
            'institution_id'       => 'ins_statement_mig',
            'name'                 => 'Migration Bank',
            'website'              => 'https://bank.example.test',
            'oauth'                => false,
            'health'               => 'healthy',
            'health_checked_at'    => '2026-12-09 08:00:00',
            'supports_investments' => true,
            'created_at'           => '2026-12-09 08:00:00',
            'updated_at'           => '2026-12-09 08:00:00',
        ]);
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
        $actual = array_map(
            fn ($row) => $row->COLUMN_NAME,
            DB::select('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])
        );
        $this->assertEqualsCanonicalizing(array_keys($expected), $actual, "{$table} has exactly the expected columns");
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }

    /** @return array<string, array{unique: bool, columns: list<string>}> */
    private function indexes(string $table): array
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

        return $indexes;
    }

    /** @param list<string> $columns in index order */
    private function hasIndex(string $table, array $columns, bool $unique): bool
    {
        foreach ($this->indexes($table) as $index) {
            if ($index['columns'] === $columns && $index['unique'] === $unique) {
                return true;
            }
        }

        return false;
    }
}
