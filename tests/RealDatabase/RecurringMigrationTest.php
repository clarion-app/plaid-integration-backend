<?php

namespace Tests\RealDatabase;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The recurring-streams migration on the production engine (FR-025, research
 * R14, quickstart §12; data-model §New tables, §Changed tables).
 *
 * The harness has already migrated everything, so the test rolls back only
 * the recurring migration inside its own throwaway database, writes data the
 * way specs 137 to 142 left it, migrates up again and compares. The expected
 * schema is a literal copy of the data model, not read back from the
 * migration.
 */
#[Group('real-db')]
class RecurringMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_09_000001_add_recurring_streams.php';

    private const NEW_TABLES = ['plaid_recurring_streams', 'plaid_recurring_checks'];

    protected array $seedTables = ['plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos'];

    /** column => [DATA_TYPE(s), CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, 'unsigned'?, COLUMN_TYPE or null] */
    private const STREAM_COLUMNS = [
        'id'                           => [['char', 'uuid'], null, 'NO', false, null],
        'user_id'                      => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_item_id'                => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_account_id'             => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_stream_id'              => [['varchar'], 64, 'NO', false, null],
        'direction'                    => [['varchar'], 8, 'NO', false, null],
        'description'                  => [['varchar'], 512, 'NO', false, null],
        'merchant_name'                => [['varchar'], 255, 'YES', false, null],
        'frequency'                    => [['varchar'], 16, 'NO', false, null],
        'category_primary'             => [['varchar'], 128, 'YES', false, null],
        'category_detailed'            => [['varchar'], 128, 'YES', false, null],
        'average_amount'               => [['decimal'], null, 'YES', false, 'decimal(19,4)'],
        'average_currency_code'        => [['varchar'], 16, 'YES', false, null],
        'average_currency_is_official' => [['tinyint'], null, 'NO', false, 'tinyint(1)'],
        'last_amount'                  => [['decimal'], null, 'YES', false, 'decimal(19,4)'],
        'last_currency_code'           => [['varchar'], 16, 'YES', false, null],
        'last_currency_is_official'    => [['tinyint'], null, 'NO', false, 'tinyint(1)'],
        'first_date'                   => [['date'], null, 'YES', false, null],
        'last_date'                    => [['date'], null, 'YES', false, null],
        'predicted_next_date'          => [['date'], null, 'YES', false, null],
        'plaid_is_active'              => [['tinyint'], null, 'NO', false, 'tinyint(1)'],
        'plaid_status'                 => [['varchar'], 24, 'NO', false, null],
        'ended_at'                     => [['timestamp'], null, 'YES', false, null],
        'end_reason'                   => [['varchar'], 16, 'YES', false, null],
        'transaction_ids'              => [['mediumtext'], 16777215, 'NO', false, null],
        'created_at'                   => [['timestamp'], null, 'YES', false, null],
        'updated_at'                   => [['timestamp'], null, 'YES', false, null],
        'deleted_at'                   => [['timestamp'], null, 'YES', false, null],
    ];

    private const CHECK_COLUMNS = [
        'id'                 => [['char', 'uuid'], null, 'NO', false, null],
        'plaid_item_id'      => [['char', 'uuid'], null, 'NO', false, null],
        'user_id'            => [['char', 'uuid'], null, 'NO', false, null],
        'state'              => [['varchar'], 16, 'NO', false, null],
        'attempt_id'         => [['char', 'uuid'], null, 'YES', false, null],
        'requested_at'       => [['timestamp'], null, 'YES', false, null],
        'received_at'        => [['timestamp'], null, 'YES', false, null],
        'claimed_change_seq' => [['bigint'], null, 'NO', true, null],
        'seen_change_seq'    => [['bigint'], null, 'NO', true, null],
        'outcome'            => [['varchar'], 24, 'YES', false, null],
        'message'            => [['varchar'], 255, 'YES', false, null],
        'last_error_code'    => [['varchar'], 64, 'YES', false, null],
        'created_at'         => [['timestamp'], null, 'YES', false, null],
        'updated_at'         => [['timestamp'], null, 'YES', false, null],
    ];

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function migrateRecurring(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackRecurring(): int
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
    public function the_migration_exists_and_the_two_changed_tables_have_their_new_columns(): void
    {
        $this->assertReady();

        $this->assertFileExists($this->migrationFile(), 'the recurring migration is part of the package');

        $seq = $this->column('plaid_item_sync_states', 'transactions_change_seq');
        $this->assertNotNull($seq, 'plaid_item_sync_states.transactions_change_seq must exist');
        $this->assertSame('bigint', strtolower((string) $seq->DATA_TYPE));
        $this->assertStringContainsString('unsigned', strtolower((string) $seq->COLUMN_TYPE));
        $this->assertSame('NO', $seq->IS_NULLABLE);
        $this->assertSame('0', (string) $seq->COLUMN_DEFAULT, 'every earlier link reads 0');

        $received = $this->column('plaid_items', 'recurring_received_at');
        $this->assertNotNull($received, 'plaid_items.recurring_received_at must exist');
        $this->assertSame('timestamp', strtolower((string) $received->DATA_TYPE));
        $this->assertSame('YES', $received->IS_NULLABLE);
        $this->assertNull($received->COLUMN_DEFAULT === 'NULL' ? null : $received->COLUMN_DEFAULT, 'no default instant');
    }

    #[Test]
    public function the_two_new_tables_have_the_data_model_columns_and_defaults(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_recurring_streams', self::STREAM_COLUMNS);
        $this->assertColumns('plaid_recurring_checks', self::CHECK_COLUMNS);

        $this->assertSame('idle', trim((string) $this->column('plaid_recurring_checks', 'state')->COLUMN_DEFAULT, "'"), 'state defaults to idle');
        $this->assertSame('0', (string) $this->column('plaid_recurring_checks', 'claimed_change_seq')->COLUMN_DEFAULT);
        $this->assertSame('0', (string) $this->column('plaid_recurring_checks', 'seen_change_seq')->COLUMN_DEFAULT);
        $this->assertNull($this->column('plaid_recurring_checks', 'deleted_at'), 'a soft-deleted check row would keep its unique key and block every claim');
    }

    #[Test]
    public function the_unique_keys_and_the_indexes_exist_and_there_is_no_separate_user_id_index_on_streams(): void
    {
        $this->assertReady();

        $this->assertTrue($this->hasIndex('plaid_recurring_streams', ['user_id', 'plaid_stream_id'], unique: true), 'unique(user_id, plaid_stream_id)');
        $this->assertTrue($this->hasIndex('plaid_recurring_streams', ['user_id', 'plaid_item_id'], unique: false), 'index(user_id, plaid_item_id)');
        $this->assertFalse($this->hasIndex('plaid_recurring_streams', ['user_id'], unique: false), 'both composite keys lead with user_id, so no separate index');
        $this->assertTrue($this->hasIndex('plaid_recurring_checks', ['plaid_item_id'], unique: true), 'unique(plaid_item_id)');
        $this->assertSame(
            ['user_id', 'pending_transaction_id'],
            $this->indexColumns('plaid_transactions', 'plaid_transactions_user_pending_index'),
            'the membership resolution index (research R6)'
        );
        $this->assertTrue($this->hasIndex('plaid_transactions', ['user_id', 'plaid_transaction_id'], unique: true), 'premise: the earlier unique key stays');
    }

    #[Test]
    public function the_unique_keys_refuse_a_duplicate_and_the_check_row_takes_its_defaults(): void
    {
        $this->assertReady();
        $this->assertTrue($this->hasTable('plaid_recurring_streams') && $this->hasTable('plaid_recurring_checks'), 'the new tables exist');

        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();

        DB::table('plaid_recurring_checks')->insert(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId]);
        $row = DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertSame('idle', $row->state);
        $this->assertSame(0, (int) $row->claimed_change_seq);
        $this->assertSame(0, (int) $row->seen_change_seq);
        $this->assertNull($row->requested_at);
        $this->assertSame(0, DB::table('plaid_recurring_checks')->insertOrIgnore(['id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $userId]), 'a second row for the link is ignored by INSERT IGNORE');

        DB::table('plaid_recurring_streams')->insert($this->streamRow($userId, $itemId, 'stream-1'));
        $this->assertSame(0, DB::table('plaid_recurring_streams')->insertOrIgnore($this->streamRow($userId, $itemId, 'stream-1')), 'the same stream for the same user');
        $this->assertSame(1, DB::table('plaid_recurring_streams')->insertOrIgnore($this->streamRow((string) Str::uuid(), $itemId, 'stream-1')), 'another user may hold the same Plaid stream id');
    }

    #[Test]
    public function the_new_columns_hold_their_maximum_values_and_the_engine_refuses_one_more(): void
    {
        $this->assertReady();
        $this->assertStringContainsString('STRICT_TRANS_TABLES', (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m, 'premise: the harness engine refuses over-long writes');
        $this->assertTrue($this->hasTable('plaid_recurring_streams'), 'the new table exists');

        $userId = (string) Str::uuid();
        $itemId = (string) Str::uuid();
        $ids = json_encode(array_map(fn (int $i) => str_pad((string) $i, 64, 'x', STR_PAD_LEFT), range(1, 500)));
        $this->assertGreaterThan(30000, strlen($ids), 'premise: 500 ids of 64 characters do not fit a plain TEXT column');

        $full = $this->streamRow($userId, $itemId, str_repeat('s', 64), [
            'description'       => str_repeat('é', 512),
            'merchant_name'     => str_repeat('€', 255),
            'category_primary'  => str_repeat('漢', 128),
            'category_detailed' => str_repeat('é', 128),
            'average_amount'    => '123456789012345.6789',
            'last_amount'       => '-123456789012345.6789',
            'transaction_ids'   => $ids,
        ]);
        DB::table('plaid_recurring_streams')->insert($full);

        $stored = (array) DB::table('plaid_recurring_streams')->where('user_id', $userId)->first();
        $this->assertSame($full['description'], $stored['description']);
        $this->assertSame($full['merchant_name'], $stored['merchant_name']);
        $this->assertSame($ids, $stored['transaction_ids']);
        $this->assertSame('123456789012345.6789', $stored['average_amount'], '15 integer digits at scale 4');
        $this->assertSame('-123456789012345.6789', $stored['last_amount']);

        foreach ([
            'a 513-character description'   => ['description' => str_repeat('é', 513)],
            'a 65-character stream id'      => ['plaid_stream_id' => str_repeat('s', 65)],
            'a 17-character currency code'  => ['average_currency_code' => str_repeat('€', 17)],
            'an amount past 15 integer digits' => ['average_amount' => '1234567890123456.0000'],
        ] as $label => $override) {
            try {
                DB::table('plaid_recurring_streams')->insert($this->streamRow((string) Str::uuid(), $itemId, 'other-'.Str::random(6), $override));
                $this->fail("{$label} must be refused by strict MariaDB");
            } catch (QueryException $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }
    }

    #[Test]
    public function rolling_the_migration_back_and_up_leaves_every_earlier_row_byte_identical_with_the_new_columns_at_their_defaults(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile(), 'the recurring migration is part of the package');

        $this->assertSame(0, $this->rollBackRecurring(), 'down() succeeds on the production engine');
        try {
            foreach (self::NEW_TABLES as $table) {
                $this->assertFalse($this->hasTable($table), "down() drops {$table}");
            }
            $this->assertFalse($this->hasColumn('plaid_items', 'recurring_received_at'), 'down() drops recurring_received_at');
            $this->assertFalse($this->hasColumn('plaid_item_sync_states', 'transactions_change_seq'), 'down() drops transactions_change_seq');
            $this->assertSame([], $this->indexColumns('plaid_transactions', 'plaid_transactions_user_pending_index'), 'down() drops the pending index');
            foreach (['plaid_items', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions', 'plaid_action_memos', 'plaid_bank_fetches', 'plaid_merchant_logos'] as $table) {
                $this->assertTrue($this->hasTable($table), "down() drops only what this migration made ({$table})");
            }
            $this->assertTrue($this->hasColumn('plaid_accounts', 'balance_realtime_at'), 'the spec 142 column stays');
            $this->assertTrue($this->hasColumn('plaid_item_sync_states', 'transactions_changed_at'), 'the spec 142 column stays');
            $this->assertTrue($this->hasColumn('plaid_transactions', 'pending_transaction_id'), 'the column the index covers stays');

            $this->seedEarlierData();
            $before = [
                'plaid_items'            => $this->snapshot('plaid_items'),
                'plaid_item_secrets'     => $this->snapshot('plaid_item_secrets'),
                'plaid_item_sync_states' => $this->snapshot('plaid_item_sync_states'),
                'plaid_accounts'         => $this->snapshot('plaid_accounts'),
                'plaid_transactions'     => $this->snapshot('plaid_transactions'),
                'plaid_action_memos'     => $this->snapshot('plaid_action_memos'),
            ];
            $this->assertCount(4, $before['plaid_transactions'], 'premise: earlier transactions exist, with and without a pending id');
            $this->assertCount(1, $before['plaid_action_memos'], 'premise: an earlier memo exists');

            $this->assertSame(0, $this->migrateRecurring(), 'the migration runs against data from specs 137 to 142');

            $this->assertSame($before['plaid_items'], $this->snapshot('plaid_items', ['recurring_received_at']), 'plaid_items byte-identical');
            $this->assertSame($before['plaid_item_secrets'], $this->snapshot('plaid_item_secrets'), 'plaid_item_secrets byte-identical');
            $this->assertSame($before['plaid_item_sync_states'], $this->snapshot('plaid_item_sync_states', ['transactions_change_seq']), 'plaid_item_sync_states byte-identical');
            $this->assertSame($before['plaid_accounts'], $this->snapshot('plaid_accounts'), 'plaid_accounts byte-identical');
            $this->assertSame($before['plaid_transactions'], $this->snapshot('plaid_transactions'), 'plaid_transactions byte-identical');
            $this->assertSame($before['plaid_action_memos'], $this->snapshot('plaid_action_memos'), 'plaid_action_memos byte-identical');

            $this->assertSame(1, (int) DB::table('plaid_item_sync_states')->count(), 'premise: the link is still there');
            $this->assertSame(0, (int) DB::table('plaid_item_sync_states')->where('transactions_change_seq', '<>', 0)->count(), 'every earlier link reads 0');
            $this->assertSame(0, (int) DB::table('plaid_items')->whereNotNull('recurring_received_at')->count(), 'no earlier link has received streams');
            foreach (self::NEW_TABLES as $table) {
                $this->assertTrue($this->hasTable($table), "{$table} exists after the migration");
                $this->assertSame(0, (int) DB::table($table)->count(), "{$table} starts empty (no billed call has been made)");
            }
            $this->assertSame(
                ['user_id', 'pending_transaction_id'],
                $this->indexColumns('plaid_transactions', 'plaid_transactions_user_pending_index'),
                'the index is built over the existing rows'
            );
        } finally {
            if (!$this->hasTable('plaid_recurring_streams')) {
                $this->migrateRecurring();
            }
        }
    }

    /** One plaid_recurring_streams row with every NOT NULL column. */
    private function streamRow(string $userId, string $itemId, string $streamId, array $override = []): array
    {
        return $override + [
            'id'                           => (string) Str::uuid(),
            'user_id'                      => $userId,
            'plaid_item_id'                => $itemId,
            'plaid_account_id'             => (string) Str::uuid(),
            'plaid_stream_id'              => $streamId,
            'direction'                    => 'outflow',
            'description'                  => 'Migration stream',
            'merchant_name'                => null,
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
            [$itemId, $userId, 'item-recurring-mig', 'ins_recurring_mig', 'Migration Bank', str_repeat('a', 64)]
        );
        DB::statement(
            'INSERT INTO plaid_item_secrets (id, plaid_item_id, user_id, access_token, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [(string) Str::uuid(), $itemId, $userId, 'ciphertext-not-a-token']
        );
        DB::statement(
            'INSERT INTO plaid_item_sync_states (id, plaid_item_id, user_id, status, update_status, last_success_at, sync_started_at, sync_finished_at, transactions_changed_at, retry_count, detail_backfill, created_at, updated_at) '
            ."VALUES (?, ?, ?, 'active', 'HISTORICAL_UPDATE_COMPLETE', '2026-12-08 09:00:00', '2026-12-08 08:59:00', '2026-12-08 09:00:00', '2026-12-08 09:00:00', 0, 'done', '2026-12-08 08:00:00', '2026-12-08 09:00:00')",
            [(string) Str::uuid(), $itemId, $userId]
        );

        foreach ($accountIds as $i => $accountId) {
            DB::table('plaid_accounts')->insert([
                'id'                   => $accountId,
                'user_id'              => $userId,
                'plaid_item_id'        => $itemId,
                'plaid_account_id'     => 'acc-recurring-'.$i,
                'name'                 => 'Migration account '.$i,
                'type'                 => 'depository',
                'currency_code'        => 'USD',
                'currency_is_official' => true,
                'current_balance'      => $i === 0 ? '1234567890123.4500' : '-17.2500',
                'balance_updated_at'   => '2026-12-08 09:00:00',
                'balance_realtime_at'  => $i === 0 ? '2026-12-08 08:30:00' : null,
                'created_at'           => '2026-12-08 09:00:00',
                'updated_at'           => '2026-12-08 09:00:00',
            ]);
        }

        // A pending transaction, the posted one that replaced it (carrying
        // pending_transaction_id), and two plain ones.
        $rows = [
            ['txn-rec-mig-pending', true, null],
            ['txn-rec-mig-posted', false, 'txn-rec-mig-pending'],
            ['txn-rec-mig-plain-1', false, null],
            ['txn-rec-mig-plain-2', false, null],
        ];
        foreach ($rows as $i => [$plaidId, $pending, $pendingId]) {
            DB::table('plaid_transactions')->insert([
                'id'                     => (string) Str::uuid(),
                'user_id'                => $userId,
                'plaid_account_id'       => $accountIds[$i % 2],
                'plaid_transaction_id'   => $plaidId,
                'pending_transaction_id' => $pendingId,
                'date'                   => '2026-12-0'.($i + 1),
                'name'                   => 'Migration purchase '.$i,
                'amount'                 => '12.3400',
                'currency_is_official'   => true,
                'pending'                => $pending,
                'payment_channel'        => 'online',
                'created_at'             => '2026-12-08 10:00:00',
                'updated_at'             => '2026-12-08 10:00:00',
            ]);
        }

        DB::table('plaid_action_memos')->insert([
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $itemId,
            'user_id'       => $userId,
            'action'        => 'bank_fetch',
            'kind'          => 'plan',
            'message'       => 'Your Plaid account does not include fetching from the bank on demand.',
            'answered_at'   => '2026-12-08 09:30:00',
            'retry_at'      => '2026-12-09 09:30:00',
            'created_at'    => '2026-12-08 09:30:00',
            'updated_at'    => '2026-12-08 09:30:00',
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

    /** @return list<string> the named index's columns in order; [] when there is no such index */
    private function indexColumns(string $table, string $indexName): array
    {
        return $this->indexes($table)[$indexName]['columns'] ?? [];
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
