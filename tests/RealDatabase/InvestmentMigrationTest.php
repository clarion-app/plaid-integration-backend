<?php

namespace Tests\RealDatabase;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The investments migration on the production engine.
 *
 * The harness has already migrated everything, so the test rolls back only
 * the investments migration inside its own throwaway database, writes data
 * the way the earlier migrations left it, migrates up again and compares. The
 * expected schema is written out here in full, not read back from the
 * migration.
 */
#[Group('real-db')]
class InvestmentMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_11_000001_add_investments.php';

    private const NEW_TABLES = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts',
        'plaid_investment_transactions', 'plaid_investment_checks', 'plaid_investment_owner_locks',
    ];

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts',
        'plaid_investment_transactions', 'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_product_refusals', 'plaid_action_memos', 'plaid_institutions',
    ];

    private const UUID = [['char', 'uuid'], null, 'NO', false, null];
    private const UUID_NULL = [['char', 'uuid'], null, 'YES', false, null];
    private const TS = [['timestamp'], null, 'YES', false, null];
    private const TS_REQUIRED = [['timestamp'], null, 'NO', false, null];
    private const DATE = [['date'], null, 'YES', false, null];
    private const BOOL = [['tinyint'], null, 'NO', false, 'tinyint(1)'];
    private const UINT = [['int'], null, 'NO', true, null];
    private const UINT_NULL = [['int'], null, 'YES', true, null];

    private static function varchar(int $length, string $nullable = 'YES'): array
    {
        return [['varchar'], $length, $nullable, false, null];
    }

    private static function decimal(int $precision, int $scale): array
    {
        return [['decimal'], null, 'YES', false, "decimal({$precision},{$scale})"];
    }

    /** @return array<string, array> */
    private static function securityColumns(): array
    {
        return [
            'id'                   => self::UUID,
            'user_id'              => self::UUID,
            'plaid_security_id'    => self::varchar(64, 'NO'),
            'name'                 => self::varchar(255),
            'ticker_symbol'        => self::varchar(32),
            'type'                 => self::varchar(32),
            'currency_code'        => self::varchar(16),
            'currency_is_official' => self::BOOL,
            'described_at'         => self::TS_REQUIRED,
            'created_at'           => self::TS,
            'updated_at'           => self::TS,
            'deleted_at'           => self::TS,
        ];
    }

    /** @return array<string, array> */
    private static function accountColumns(): array
    {
        return [
            'id'                 => self::UUID,
            'user_id'            => self::UUID,
            'plaid_item_id'      => self::UUID,
            'plaid_account_id'   => self::UUID,
            'holdings'           => [['mediumtext'], null, 'NO', false, null],
            'holdings_count'     => self::UINT,
            'holdings_truncated' => self::BOOL,
            'created_at'         => self::TS,
            'updated_at'         => self::TS,
            'deleted_at'         => self::TS,
        ];
    }

    /** @return array<string, array> */
    private static function receiptColumns(): array
    {
        return [
            'id'                       => self::UUID,
            'user_id'                  => self::UUID,
            'plaid_item_id'            => self::UUID,
            'plaid_account_id'         => self::UUID,
            'holdings_received_at'     => self::TS,
            'transactions_received_at' => self::TS,
            'created_at'               => self::TS,
            'updated_at'               => self::TS,
            'deleted_at'               => self::TS,
        ];
    }

    /** @return array<string, array> */
    private static function transactionColumns(): array
    {
        return [
            'id'                              => self::UUID,
            'user_id'                         => self::UUID,
            'plaid_item_id'                   => self::UUID,
            'plaid_account_id'                => self::UUID,
            'plaid_investment_transaction_id' => self::varchar(64, 'NO'),
            'security_id'                     => self::UUID_NULL,
            'date'                            => [['date'], null, 'NO', false, null],
            'type'                            => self::varchar(16),
            'subtype'                         => self::varchar(48),
            'name'                            => self::varchar(255),
            'quantity'                        => self::decimal(32, 10),
            'price'                           => self::decimal(28, 10),
            'amount'                          => self::decimal(24, 6),
            'fees'                            => self::decimal(24, 6),
            'currency_code'                   => self::varchar(16),
            'currency_is_official'            => self::BOOL,
            'created_at'                      => self::TS,
            'updated_at'                      => self::TS,
            'deleted_at'                      => self::TS,
        ];
    }

    /** @return array<string, array> */
    private static function checkColumns(): array
    {
        return [
            'id'                   => self::UUID,
            'plaid_item_id'        => self::UUID,
            'user_id'              => self::UUID,
            'state'                => self::varchar(16, 'NO'),
            'attempt_id'           => self::UUID_NULL,
            'requested_at'         => self::TS,
            'progress_at'          => self::TS,
            'recent_requests'      => self::varchar(64, 'NO'),
            'completed_at'         => self::TS,
            'outcome'              => self::varchar(24),
            'holdings_outcome'     => self::varchar(16),
            'transactions_outcome' => self::varchar(16),
            'failed_part'          => self::varchar(16),
            'message'              => self::varchar(255),
            'last_error_code'      => self::varchar(64),
            'complete_through'     => self::DATE,
            'window_start'         => self::DATE,
            'window_end'           => self::DATE,
            'window_full'          => self::BOOL,
            'next_offset'          => self::UINT,
            'window_total'         => self::UINT_NULL,
            'seen_count'           => self::UINT,
            'incomplete_reads'     => [['tinyint'], null, 'NO', true, null],
            'gap_noted_at'         => self::TS,
            'first_complete_at'    => self::TS,
            'last_full_read_at'    => self::TS,
            'history_settled_at'   => self::TS,
            'created_at'           => self::TS,
            'updated_at'           => self::TS,
        ];
    }

    private const LOCK_COLUMNS = [
        'user_id'   => self::UUID,
        'locked_at' => self::TS_REQUIRED,
    ];

    /** spec 144's column list for the refusals table, which this feature leaves alone */
    private const REFUSAL_COLUMNS = [
        'id'              => self::UUID,
        'user_id'         => self::UUID,
        'key_fingerprint' => [['varchar'], 64, 'NO', false, null],
        'product'         => [['varchar'], 32, 'NO', false, null],
        'retry_at'        => self::TS_REQUIRED,
        'last_error_code' => [['varchar'], 64, 'YES', false, null],
        'created_at'      => self::TS,
        'updated_at'      => self::TS,
    ];

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function migrateInvestments(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackInvestments(): int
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

    private function defaultOf(string $table, string $column): ?string
    {
        $row = $this->column($table, $column);
        $this->assertNotNull($row, "{$table}.{$column} must exist");

        return $row->COLUMN_DEFAULT === null ? null : trim((string) $row->COLUMN_DEFAULT, "'");
    }

    #[Test]
    public function the_migration_file_exists_and_the_institution_column_is_a_nullable_boolean(): void
    {
        $this->assertReady();

        $this->assertFileExists($this->migrationFile(), 'the investments migration is part of the package');

        $supports = $this->column('plaid_institutions', 'supports_investments');
        $this->assertNotNull($supports, 'plaid_institutions.supports_investments must exist');
        $this->assertSame('tinyint(1)', strtolower((string) $supports->COLUMN_TYPE));
        $this->assertSame('YES', $supports->IS_NULLABLE, 'null means not known');
        $this->assertContains($supports->COLUMN_DEFAULT, [null, 'NULL'], 'no default: null reads as not known (MariaDB reports the literal NULL)');
    }

    #[Test]
    public function the_six_new_tables_have_exactly_the_expected_columns(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_securities', self::securityColumns());
        $this->assertColumns('plaid_investment_accounts', self::accountColumns());
        $this->assertColumns('plaid_investment_receipts', self::receiptColumns());
        $this->assertColumns('plaid_investment_transactions', self::transactionColumns());
        $this->assertColumns('plaid_investment_checks', self::checkColumns());
        $this->assertColumns('plaid_investment_owner_locks', self::LOCK_COLUMNS);
    }

    #[Test]
    public function the_new_columns_take_the_defaults_the_design_names(): void
    {
        $this->assertReady();

        $this->assertSame('[]', $this->defaultOf('plaid_investment_accounts', 'holdings'));
        $this->assertSame('0', $this->defaultOf('plaid_investment_accounts', 'holdings_count'));
        $this->assertSame('0', $this->defaultOf('plaid_investment_accounts', 'holdings_truncated'));

        $this->assertSame('idle', $this->defaultOf('plaid_investment_checks', 'state'));
        $this->assertSame('', $this->defaultOf('plaid_investment_checks', 'recent_requests'));
        foreach (['window_full', 'next_offset', 'seen_count', 'incomplete_reads'] as $column) {
            $this->assertSame('0', $this->defaultOf('plaid_investment_checks', $column), "{$column} defaults to 0");
        }
        foreach (['window_total', 'gap_noted_at', 'first_complete_at', 'last_full_read_at', 'history_settled_at', 'complete_through', 'window_start', 'window_end'] as $column) {
            $this->assertContains($this->column('plaid_investment_checks', $column)->COLUMN_DEFAULT, [null, 'NULL'], "{$column} starts empty");
        }
    }

    #[Test]
    public function the_refusals_table_has_exactly_spec_144_columns_and_no_new_ones(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_product_refusals', self::REFUSAL_COLUMNS);
    }

    #[Test]
    public function no_unbridged_table_has_soft_deletes(): void
    {
        $this->assertReady();

        foreach (['plaid_investment_checks', 'plaid_investment_owner_locks'] as $table) {
            $this->assertTrue($this->hasTable($table), "{$table} exists");
            $this->assertFalse($this->hasColumn($table, 'deleted_at'), "{$table}: a soft-deleted row would keep its unique key and block every claim");
        }
        foreach (['plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions'] as $table) {
            $this->assertTrue($this->hasColumn($table, 'deleted_at'), "{$table} is soft-deleted by removal");
        }
    }

    #[Test]
    public function the_unique_keys_and_the_indexes_exist(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('plaid_securities', ['user_id', 'plaid_security_id'], unique: true), 'unique(user_id, plaid_security_id)');
        $this->assertTrue($this->hasIndex('plaid_securities', ['user_id'], unique: false), 'index(user_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_accounts', ['user_id', 'plaid_account_id'], unique: true), 'accounts unique(user_id, plaid_account_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_accounts', ['user_id', 'plaid_item_id'], unique: false), 'accounts index(user_id, plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_receipts', ['user_id', 'plaid_account_id'], unique: true), 'receipts unique(user_id, plaid_account_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_receipts', ['user_id', 'plaid_item_id'], unique: false), 'receipts index(user_id, plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_transactions', ['user_id', 'plaid_investment_transaction_id'], unique: true), 'transactions unique');
        $this->assertTrue($this->hasIndex('plaid_investment_transactions', ['user_id', 'plaid_account_id', 'date'], unique: false), 'transactions index(user_id, plaid_account_id, date)');
        $this->assertTrue($this->hasIndex('plaid_investment_transactions', ['plaid_item_id'], unique: false), 'transactions index(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_checks', ['plaid_item_id'], unique: true), 'checks unique(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_investment_owner_locks', ['user_id'], unique: true), 'locks primary key on user_id');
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

        DB::table('plaid_investment_checks')->insert(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId]);
        $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($check, 'premise: the check row was written');
        $this->assertSame('idle', $check->state);
        $this->assertSame('', $check->recent_requests);
        $this->assertSame(0, (int) $check->window_full);
        $this->assertSame(0, (int) $check->incomplete_reads);
        $this->assertNull($check->gap_noted_at);
        $this->assertNull($check->history_settled_at);
        $this->assertSame(0, DB::table('plaid_investment_checks')->insertOrIgnore(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId]), 'a second check row for the link is ignored');

        $account = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'plaid_item_id' => $itemId, 'plaid_account_id' => $accountId];
        DB::table('plaid_investment_accounts')->insert($account);
        $row = DB::table('plaid_investment_accounts')->where('plaid_account_id', $accountId)->first();
        $this->assertNotNull($row, 'premise: the account row was written');
        $this->assertSame('[]', $row->holdings);
        $this->assertSame(0, (int) $row->holdings_count);
        $this->assertSame(0, DB::table('plaid_investment_accounts')->insertOrIgnore(['id' => (string) Str::uuid()] + $account), 'one row per user and account');
        $this->assertSame(1, DB::table('plaid_investment_accounts')->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid()] + $account), 'another user may hold the same account id');

        $receipt = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'plaid_item_id' => $itemId, 'plaid_account_id' => $accountId];
        DB::table('plaid_investment_receipts')->insert($receipt);
        $this->assertSame(0, DB::table('plaid_investment_receipts')->insertOrIgnore(['id' => (string) Str::uuid()] + $receipt), 'one receipt per user and account');

        $security = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'plaid_security_id' => 'sec_1', 'currency_is_official' => 1, 'described_at' => '2026-12-10 09:00:00'];
        DB::table('plaid_securities')->insert($security);
        $this->assertSame(0, DB::table('plaid_securities')->insertOrIgnore(['id' => (string) Str::uuid()] + $security), 'one row per owner and security');
        $this->assertSame(1, DB::table('plaid_securities')->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid()] + $security), 'another owner may describe the same security');

        $transaction = [
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'plaid_item_id' => $itemId, 'plaid_account_id' => $accountId,
            'plaid_investment_transaction_id' => 'itx_1', 'date' => '2026-12-01', 'currency_is_official' => 1,
        ];
        DB::table('plaid_investment_transactions')->insert($transaction);
        $this->assertSame(0, DB::table('plaid_investment_transactions')->insertOrIgnore(['id' => (string) Str::uuid()] + $transaction), 'one row per user and Plaid transaction');

        DB::table('plaid_investment_owner_locks')->insert(['user_id' => $userId, 'locked_at' => '2026-12-10 09:00:00']);
        $this->assertSame(0, DB::table('plaid_investment_owner_locks')->insertOrIgnore(['user_id' => $userId, 'locked_at' => '2026-12-10 09:01:00']), 'one lock row per owner');
    }

    #[Test]
    public function strict_mariadb_refuses_a_security_id_longer_than_its_column(): void
    {
        $this->assertReady();
        $this->assertTrue($this->hasTable('plaid_securities'), 'premise: the table exists');

        $row = fn (string $securityId) => [
            'id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'plaid_security_id' => $securityId,
            'currency_is_official' => 1, 'described_at' => '2026-12-10 09:00:00',
        ];

        $this->assertTrue(DB::table('plaid_securities')->insert($row(str_repeat('s', 64))), 'the longest allowed id is stored');

        $refused = false;
        try {
            DB::table('plaid_securities')->insert($row(str_repeat('s', 65)));
        } catch (QueryException) {
            $refused = true;
        }
        $this->assertTrue($refused, 'strict MariaDB refuses a 65-character plaid_security_id');
    }

    #[Test]
    public function rolling_the_migration_back_and_up_leaves_every_earlier_row_byte_identical_with_the_new_column_at_its_default(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the investments migration is part of the package');

        $this->assertSame(0, $this->rollBackInvestments(), 'down() succeeds on the production engine');
        try {
            foreach (self::NEW_TABLES as $table) {
                $this->assertFalse($this->hasTable($table), "down() drops {$table}");
            }
            $this->assertFalse($this->hasColumn('plaid_institutions', 'supports_investments'), 'down() drops supports_investments');
            foreach (['plaid_items', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_institutions', 'plaid_product_refusals', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_consent_steps'] as $table) {
                $this->assertTrue($this->hasTable($table), "down() drops only what this migration made ({$table})");
            }
            $this->assertTrue($this->hasColumn('plaid_institutions', 'supports_liabilities'), 'the liabilities column stays');
            $this->assertTrue($this->hasColumn('plaid_items', 'consented_products'), 'the consent column stays');

            $this->seedEarlierData();
            $tables = ['plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_product_refusals', 'plaid_institutions'];
            $before = [];
            foreach ($tables as $table) {
                $before[$table] = $this->snapshot($table);
                $this->assertNotEmpty($before[$table], "premise: {$table} holds an earlier row");
            }

            $this->assertSame(0, $this->migrateInvestments(), 'the migration runs against data from the earlier migrations');

            $this->assertSame($before['plaid_institutions'], $this->snapshot('plaid_institutions', ['supports_investments']), 'plaid_institutions byte-identical');
            foreach (array_diff($tables, ['plaid_institutions']) as $table) {
                $this->assertSame($before[$table], $this->snapshot($table), "{$table} byte-identical");
            }
            $this->assertSame(1, (int) DB::table('plaid_institutions')->whereNull('supports_investments')->count(), 'every earlier institution reads not known');
            foreach (self::NEW_TABLES as $table) {
                $this->assertTrue($this->hasTable($table), "{$table} exists after the migration");
                $this->assertSame(0, (int) DB::table($table)->count(), "{$table} starts empty (no billed call has been made)");
            }
        } finally {
            if (!$this->hasTable('plaid_investment_checks')) {
                $this->migrateInvestments();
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
            [$itemId, $userId, 'item-investment-mig', 'ins_investment_mig', 'Migration Bank', str_repeat('a', 64)]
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
            'plaid_account_id'     => 'acc-investment-mig',
            'name'                 => 'Migration brokerage',
            'type'                 => 'investment',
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
            'plaid_transaction_id' => 'txn-investment-mig-1',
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
            'action'        => 'liabilities',
            'kind'          => 'plan',
            'message'       => 'Your Plaid account does not include liabilities. Ask Plaid to enable it.',
            'answered_at'   => '2026-12-09 09:30:00',
            'retry_at'      => '2026-12-10 09:30:00',
            'created_at'    => '2026-12-09 09:30:00',
            'updated_at'    => '2026-12-09 09:30:00',
        ]);
        DB::table('plaid_product_refusals')->insert([
            'id'              => (string) Str::uuid(),
            'user_id'         => $userId,
            'key_fingerprint' => str_repeat('a', 64),
            'product'         => 'liabilities',
            'retry_at'        => '2026-12-11 09:00:00',
            'created_at'      => '2026-12-09 09:30:00',
            'updated_at'      => '2026-12-09 09:30:00',
        ]);
        DB::table('plaid_institutions')->insert([
            'id'                => (string) Str::uuid(),
            'user_id'           => $userId,
            'institution_id'    => 'ins_investment_mig',
            'name'              => 'Migration Bank',
            'website'           => 'https://bank.example.test',
            'oauth'             => false,
            'health'            => 'healthy',
            'health_checked_at' => '2026-12-09 08:00:00',
            'created_at'        => '2026-12-09 08:00:00',
            'updated_at'        => '2026-12-09 08:00:00',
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
