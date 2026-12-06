<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The liabilities migration on the production engine.
 *
 * The harness has already migrated everything, so the test rolls back only
 * the liabilities migration inside its own throwaway database, writes data
 * the way the earlier migrations left it, migrates up again and compares. The
 * expected schema is written out here in full, not read back from the
 * migration.
 */
#[Group('real-db')]
class LiabilityMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_10_000001_add_liabilities.php';

    private const NEW_TABLES = ['plaid_liabilities', 'plaid_liability_checks', 'plaid_consent_steps', 'plaid_product_refusals'];

    protected array $seedTables = [
        'plaid_liabilities', 'plaid_liability_checks', 'plaid_consent_steps', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_institutions',
    ];

    private const UUID = [['char', 'uuid'], null, 'NO', false, null];
    private const UUID_NULL = [['char', 'uuid'], null, 'YES', false, null];
    private const TS = [['timestamp'], null, 'YES', false, null];
    private const TS_REQUIRED = [['timestamp'], null, 'NO', false, null];
    private const DATE = [['date'], null, 'YES', false, null];
    private const MONEY = [['decimal'], null, 'YES', false, 'decimal(19,4)'];

    /** @return array<string, array{0: list<string>, 1: int|null, 2: string, 3: bool, 4: string|null}> */
    private static function liabilityColumns(): array
    {
        $varchar = static fn (int $length, string $nullable = 'YES') => [['varchar'], $length, $nullable, false, null];

        return [
            'id'                           => self::UUID,
            'user_id'                      => self::UUID,
            'plaid_item_id'                => self::UUID,
            'plaid_account_id'             => self::UUID,
            'kind'                         => $varchar(16, 'NO'),
            'aprs'                         => [['text'], 65535, 'NO', false, null],
            'is_overdue'                   => [['tinyint'], null, 'YES', false, 'tinyint(1)'],
            'last_payment_amount'          => self::MONEY,
            'last_payment_date'            => self::DATE,
            'last_statement_balance'       => self::MONEY,
            'last_statement_issue_date'    => self::DATE,
            'minimum_payment_amount'       => self::MONEY,
            'next_payment_due_date'        => self::DATE,
            'interest_rate_percentage'     => [['decimal'], null, 'YES', false, 'decimal(10,6)'],
            'interest_rate_type'           => $varchar(16),
            'origination_principal_amount' => self::MONEY,
            'origination_date'             => self::DATE,
            'outstanding_interest_amount'  => self::MONEY,
            'expected_payoff_date'         => self::DATE,
            'loan_name'                    => $varchar(255),
            'loan_status_type'             => $varchar(32),
            'loan_status_end_date'         => self::DATE,
            'repayment_plan_type'          => $varchar(48),
            'repayment_plan_description'   => $varchar(255),
            'maturity_date'                => self::DATE,
            'next_monthly_payment'         => self::MONEY,
            'past_due_amount'              => self::MONEY,
            'current_late_fee'             => self::MONEY,
            'escrow_balance'               => self::MONEY,
            'loan_type_description'        => $varchar(255),
            'loan_term'                    => $varchar(64),
            'received_at'                  => self::TS_REQUIRED,
            'created_at'                   => self::TS,
            'updated_at'                   => self::TS,
            'deleted_at'                   => self::TS,
        ];
    }

    private const CHECK_COLUMNS = [
        'id'              => self::UUID,
        'plaid_item_id'   => self::UUID,
        'user_id'         => self::UUID,
        'state'           => [['varchar'], 16, 'NO', false, null],
        'attempt_id'      => self::UUID_NULL,
        'requested_at'    => self::TS,
        'recent_requests' => [['varchar'], 64, 'NO', false, null],
        'received_at'     => self::TS,
        'outcome'         => [['varchar'], 24, 'YES', false, null],
        'message'         => [['varchar'], 255, 'YES', false, null],
        'last_error_code' => [['varchar'], 64, 'YES', false, null],
        'created_at'      => self::TS,
        'updated_at'      => self::TS,
    ];

    private const STEP_COLUMNS = [
        'id'                 => self::UUID,
        'plaid_item_id'      => self::UUID,
        'user_id'            => self::UUID,
        'product'            => [['varchar'], 32, 'NO', false, null],
        'state'              => [['varchar'], 16, 'NO', false, null],
        'started_at'         => self::TS,
        'confirm_attempt_id' => self::UUID_NULL,
        'confirm_claimed_at' => self::TS,
        'confirm_attempts'   => [['tinyint'], null, 'NO', true, null],
        'confirmed_at'       => self::TS,
        'outcome'            => [['varchar'], 24, 'YES', false, null],
        'last_error_code'    => [['varchar'], 64, 'YES', false, null],
        'created_at'         => self::TS,
        'updated_at'         => self::TS,
    ];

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

    private function migrateLiabilities(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackLiabilities(): int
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
    public function the_migration_file_exists_and_the_changed_tables_have_their_new_columns(): void
    {
        $this->assertReady();

        $this->assertFileExists($this->migrationFile(), 'the liabilities migration is part of the package');

        $products = $this->column('plaid_items', 'consented_products');
        $this->assertNotNull($products, 'plaid_items.consented_products must exist');
        $this->assertSame('varchar', strtolower((string) $products->DATA_TYPE));
        $this->assertSame(255, (int) $products->CHARACTER_MAXIMUM_LENGTH);
        $this->assertSame('NO', $products->IS_NULLABLE);
        $this->assertSame('transactions', trim((string) $products->COLUMN_DEFAULT, "'"), 'every earlier link reads transactions');

        $at = $this->column('plaid_items', 'consented_products_at');
        $this->assertNotNull($at, 'plaid_items.consented_products_at must exist');
        $this->assertSame('timestamp', strtolower((string) $at->DATA_TYPE));
        $this->assertSame('YES', $at->IS_NULLABLE);

        $supports = $this->column('plaid_institutions', 'supports_liabilities');
        $this->assertNotNull($supports, 'plaid_institutions.supports_liabilities must exist');
        $this->assertSame('tinyint(1)', strtolower((string) $supports->COLUMN_TYPE));
        $this->assertSame('YES', $supports->IS_NULLABLE, 'null means not known');
    }

    #[Test]
    public function the_four_new_tables_have_the_expected_columns_and_defaults(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_liabilities', self::liabilityColumns());
        $this->assertColumns('plaid_liability_checks', self::CHECK_COLUMNS);
        $this->assertColumns('plaid_consent_steps', self::STEP_COLUMNS);
        $this->assertColumns('plaid_product_refusals', self::REFUSAL_COLUMNS);

        $this->assertSame('idle', trim((string) $this->column('plaid_liability_checks', 'state')->COLUMN_DEFAULT, "'"), 'check state defaults to idle');
        $this->assertSame('', trim((string) $this->column('plaid_liability_checks', 'recent_requests')->COLUMN_DEFAULT, "'"), 'recent_requests defaults to the empty string');
        $this->assertSame('idle', trim((string) $this->column('plaid_consent_steps', 'state')->COLUMN_DEFAULT, "'"), 'step state defaults to idle');
        $this->assertSame('0', (string) $this->column('plaid_consent_steps', 'confirm_attempts')->COLUMN_DEFAULT, 'confirm_attempts defaults to 0');
        foreach (['plaid_liability_checks', 'plaid_consent_steps', 'plaid_product_refusals'] as $table) {
            $this->assertNull($this->column($table, 'deleted_at'), "{$table}: a soft-deleted row would keep its unique key and block every claim");
        }
    }

    #[Test]
    public function the_unique_keys_and_the_index_exist(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('plaid_liabilities', ['user_id', 'plaid_account_id'], unique: true), 'unique(user_id, plaid_account_id)');
        $this->assertTrue($this->hasIndex('plaid_liabilities', ['user_id', 'plaid_item_id'], unique: false), 'index(user_id, plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_liability_checks', ['plaid_item_id'], unique: true), 'unique(plaid_item_id)');
        $this->assertTrue($this->hasIndex('plaid_consent_steps', ['plaid_item_id', 'product'], unique: true), 'unique(plaid_item_id, product)');
        $this->assertTrue($this->hasIndex('plaid_product_refusals', ['user_id', 'key_fingerprint', 'product'], unique: true), 'unique(user_id, key_fingerprint, product)');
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

        DB::table('plaid_liability_checks')->insert(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId]);
        $check = DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertSame('idle', $check->state);
        $this->assertSame('', $check->recent_requests);
        $this->assertNull($check->requested_at);
        $this->assertSame(0, DB::table('plaid_liability_checks')->insertOrIgnore(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId]), 'a second check row for the link is ignored');

        DB::table('plaid_consent_steps')->insert(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId, 'product' => 'liabilities']);
        $step = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->first();
        $this->assertSame('idle', $step->state);
        $this->assertSame(0, (int) $step->confirm_attempts);
        $this->assertSame(0, DB::table('plaid_consent_steps')->insertOrIgnore(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId, 'product' => 'liabilities']), 'the same product for the same link');
        $this->assertSame(1, DB::table('plaid_consent_steps')->insertOrIgnore(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId, 'product' => 'statements']), 'another product may have its own row');

        $refusal = ['id' => (string) Str::uuid(), 'user_id' => $userId, 'key_fingerprint' => str_repeat('f', 64), 'product' => 'liabilities', 'retry_at' => '2026-12-11 09:00:00'];
        DB::table('plaid_product_refusals')->insert($refusal);
        $this->assertSame(0, DB::table('plaid_product_refusals')->insertOrIgnore(['id' => (string) Str::uuid()] + $refusal), 'the same keys and product for the same user');
        $this->assertSame(1, DB::table('plaid_product_refusals')->insertOrIgnore(['id' => (string) Str::uuid(), 'key_fingerprint' => str_repeat('e', 64)] + $refusal), 'other keys may hold their own refusal');

        $accountId = (string) Str::uuid();
        DB::table('plaid_liabilities')->insert($this->liabilityRow($userId, $itemId, $accountId));
        $this->assertSame(0, DB::table('plaid_liabilities')->insertOrIgnore($this->liabilityRow($userId, $itemId, $accountId)), 'one row per user and account');
        $this->assertSame(1, DB::table('plaid_liabilities')->insertOrIgnore($this->liabilityRow((string) Str::uuid(), $itemId, $accountId)), 'another user may hold the same account id');
    }

    #[Test]
    public function rolling_the_migration_back_and_up_leaves_every_earlier_row_byte_identical_with_the_new_columns_at_their_defaults(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the liabilities migration is part of the package');

        $this->assertSame(0, $this->rollBackLiabilities(), 'down() succeeds on the production engine');
        try {
            foreach (self::NEW_TABLES as $table) {
                $this->assertFalse($this->hasTable($table), "down() drops {$table}");
            }
            $this->assertFalse($this->hasColumn('plaid_items', 'consented_products'), 'down() drops consented_products');
            $this->assertFalse($this->hasColumn('plaid_items', 'consented_products_at'), 'down() drops consented_products_at');
            $this->assertFalse($this->hasColumn('plaid_institutions', 'supports_liabilities'), 'down() drops supports_liabilities');
            foreach (['plaid_items', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_institutions', 'plaid_recurring_streams', 'plaid_recurring_checks'] as $table) {
                $this->assertTrue($this->hasTable($table), "down() drops only what this migration made ({$table})");
            }
            $this->assertTrue($this->hasColumn('plaid_items', 'recurring_received_at'), 'the recurring column stays');
            $this->assertTrue($this->hasColumn('plaid_institutions', 'health_checked_at'), 'the health column stays');

            $this->seedEarlierData();
            $before = [
                'plaid_items'             => $this->snapshot('plaid_items'),
                'plaid_item_secrets'      => $this->snapshot('plaid_item_secrets'),
                'plaid_item_sync_states'  => $this->snapshot('plaid_item_sync_states'),
                'plaid_accounts'          => $this->snapshot('plaid_accounts'),
                'plaid_transactions'      => $this->snapshot('plaid_transactions'),
                'plaid_action_memos'      => $this->snapshot('plaid_action_memos'),
                'plaid_recurring_streams' => $this->snapshot('plaid_recurring_streams'),
                'plaid_recurring_checks'  => $this->snapshot('plaid_recurring_checks'),
                'plaid_institutions'      => $this->snapshot('plaid_institutions'),
            ];
            $this->assertCount(2, $before['plaid_transactions'], 'premise: earlier transactions exist');
            $this->assertCount(1, $before['plaid_action_memos'], 'premise: an earlier memo exists');
            $this->assertCount(1, $before['plaid_recurring_streams'], 'premise: an earlier recurring stream exists');
            $this->assertCount(1, $before['plaid_institutions'], 'premise: an earlier institution row exists');

            $this->assertSame(0, $this->migrateLiabilities(), 'the migration runs against data from the earlier migrations');

            $this->assertSame($before['plaid_items'], $this->snapshot('plaid_items', ['consented_products', 'consented_products_at']), 'plaid_items byte-identical');
            $this->assertSame($before['plaid_institutions'], $this->snapshot('plaid_institutions', ['supports_liabilities']), 'plaid_institutions byte-identical');
            foreach (['plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_recurring_streams', 'plaid_recurring_checks'] as $table) {
                $this->assertSame($before[$table], $this->snapshot($table), "{$table} byte-identical");
            }

            $this->assertSame(1, (int) DB::table('plaid_items')->count(), 'premise: the link is still there');
            $this->assertSame(0, (int) DB::table('plaid_items')->where('consented_products', '<>', 'transactions')->count(), 'every earlier link reads transactions');
            $this->assertSame(0, (int) DB::table('plaid_items')->whereNotNull('consented_products_at')->count(), 'no earlier link has been asked');
            $this->assertSame(1, (int) DB::table('plaid_institutions')->whereNull('supports_liabilities')->count(), 'every earlier institution reads not known');
            foreach (self::NEW_TABLES as $table) {
                $this->assertTrue($this->hasTable($table), "{$table} exists after the migration");
                $this->assertSame(0, (int) DB::table($table)->count(), "{$table} starts empty (no billed call has been made)");
            }
        } finally {
            if (!$this->hasTable('plaid_liabilities')) {
                $this->migrateLiabilities();
            }
        }
    }

    /** One plaid_liabilities row with every NOT NULL column. */
    private function liabilityRow(string $userId, string $itemId, string $accountId): array
    {
        return [
            'id'               => (string) Str::uuid(),
            'user_id'          => $userId,
            'plaid_item_id'    => $itemId,
            'plaid_account_id' => $accountId,
            'kind'             => 'credit',
            'aprs'             => '[]',
            'received_at'      => '2026-12-10 09:00:00',
            'created_at'       => '2026-12-10 09:00:00',
            'updated_at'       => '2026-12-10 09:00:00',
        ];
    }

    private function seedEarlierData(): void
    {
        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $accountIds = [(string) Str::uuid(), (string) Str::uuid()];

        DB::statement(
            'INSERT INTO plaid_items (id, user_id, plaid_item_id, institution_id, institution_name, key_fingerprint, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$itemId, $userId, 'item-liability-mig', 'ins_liability_mig', 'Migration Bank', str_repeat('a', 64)]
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

        foreach ($accountIds as $i => $accountId) {
            DB::table('plaid_accounts')->insert([
                'id'                   => $accountId,
                'user_id'              => $userId,
                'plaid_item_id'        => $itemId,
                'plaid_account_id'     => 'acc-liability-'.$i,
                'name'                 => 'Migration account '.$i,
                'type'                 => $i === 0 ? 'credit' : 'depository',
                'currency_code'        => 'USD',
                'currency_is_official' => true,
                'current_balance'      => $i === 0 ? '1234567890123.4500' : '-17.2500',
                'balance_updated_at'   => '2026-12-09 09:00:00',
                'created_at'           => '2026-12-09 09:00:00',
                'updated_at'           => '2026-12-09 09:00:00',
            ]);
        }

        foreach ([['txn-liab-mig-1', 0], ['txn-liab-mig-2', 1]] as $i => [$plaidId, $accountIndex]) {
            DB::table('plaid_transactions')->insert([
                'id'                   => (string) Str::uuid(),
                'user_id'              => $userId,
                'plaid_account_id'     => $accountIds[$accountIndex],
                'plaid_transaction_id' => $plaidId,
                'date'                 => '2026-12-0'.($i + 1),
                'name'                 => 'Migration purchase '.$i,
                'amount'               => '12.3400',
                'currency_is_official' => true,
                'pending'              => false,
                'payment_channel'      => 'online',
                'created_at'           => '2026-12-09 10:00:00',
                'updated_at'           => '2026-12-09 10:00:00',
            ]);
        }

        DB::table('plaid_action_memos')->insert([
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $itemId,
            'user_id'       => $userId,
            'action'        => 'recurring_streams',
            'kind'          => 'plan',
            'message'       => 'Your Plaid account does not include recurring transactions. Ask Plaid to enable it.',
            'answered_at'   => '2026-12-09 09:30:00',
            'retry_at'      => '2026-12-10 09:30:00',
            'created_at'    => '2026-12-09 09:30:00',
            'updated_at'    => '2026-12-09 09:30:00',
        ]);

        DB::table('plaid_recurring_streams')->insert([
            'id'                           => (string) Str::uuid(),
            'user_id'                      => $userId,
            'plaid_item_id'                => $itemId,
            'plaid_account_id'             => $accountIds[1],
            'plaid_stream_id'              => 'stream-liability-mig',
            'direction'                    => 'outflow',
            'description'                  => 'Migration stream',
            'frequency'                    => 'MONTHLY',
            'average_amount'               => '9.9900',
            'average_currency_code'        => 'USD',
            'average_currency_is_official' => true,
            'last_amount'                  => '9.9900',
            'last_currency_code'           => 'USD',
            'last_currency_is_official'    => true,
            'first_date'                   => '2026-01-01',
            'last_date'                    => '2026-11-01',
            'predicted_next_date'          => '2026-12-01',
            'plaid_is_active'              => true,
            'plaid_status'                 => 'MATURE',
            'transaction_ids'              => '[]',
            'created_at'                   => '2026-12-09 09:00:00',
            'updated_at'                   => '2026-12-09 09:00:00',
        ]);
        DB::table('plaid_recurring_checks')->insert([
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $itemId,
            'user_id'       => $userId,
            'state'         => 'idle',
            'received_at'   => '2026-12-09 09:00:00',
            'outcome'       => 'ok',
            'created_at'    => '2026-12-09 09:00:00',
            'updated_at'    => '2026-12-09 09:00:00',
        ]);

        DB::table('plaid_institutions')->insert([
            'id'                => (string) Str::uuid(),
            'user_id'           => $userId,
            'institution_id'    => 'ins_liability_mig',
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
