<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The schema the harness-migrated MariaDB ends up with once the connection
 * health migration has run (the data model).
 *
 * The expectations are a literal copy of the intended schema, not read back from
 * the migration. A link that existed before the migration gets the new
 * `plaid_items` columns through `ADD COLUMN`, which fills existing rows with
 * NULL, so the test inserts a row the way such a row exists: without naming
 * any of the new columns.
 */
#[Group('real-db')]
class ConnectionHealthMigrationTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['plaid_institutions', 'plaid_item_health_polls', 'plaid_institution_polls'];

    /** column => [DATA_TYPE, CHARACTER_MAXIMUM_LENGTH] of the six new plaid_items columns; all nullable. */
    private const ITEM_COLUMNS = [
        'consent_expires_at'   => ['datetime', null],
        'bank_last_success_at' => ['datetime', null],
        'bank_last_failure_at' => ['datetime', null],
        'health_checked_at'    => ['timestamp', null],
        'health_problem'       => ['varchar', 255],
        'repaired_at'          => ['timestamp', null],
    ];

    /** column => [DATA_TYPE(s), CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE] */
    private const INSTITUTION_COLUMNS = [
        'id'                => [['char', 'uuid'], null, 'NO'],
        'user_id'           => [['char', 'uuid'], null, 'NO'],
        'institution_id'    => [['varchar'], 64, 'NO'],
        'name'              => [['varchar'], 255, 'YES'],
        'website'           => [['varchar'], 512, 'YES'],
        'oauth'             => [['tinyint'], null, 'YES'],
        'health'            => [['varchar'], 16, 'YES'],
        'health_checked_at' => [['timestamp'], null, 'YES'],
        'created_at'        => [['timestamp'], null, 'YES'],
        'updated_at'        => [['timestamp'], null, 'YES'],
        'deleted_at'        => [['timestamp'], null, 'YES'],
    ];

    private const ITEM_POLL_COLUMNS = [
        'id'                   => [['char', 'uuid'], null, 'NO'],
        'plaid_item_id'        => [['char', 'uuid'], null, 'NO'],
        'user_id'              => [['char', 'uuid'], null, 'NO'],
        'next_check_at'        => [['timestamp'], null, 'YES'],
        'last_attempt_at'      => [['timestamp'], null, 'YES'],
        'recheck_due_at'       => [['timestamp'], null, 'YES'],
        'last_recheck_at'      => [['timestamp'], null, 'YES'],
        'last_error_code'      => [['varchar'], 64, 'YES'],
        'consecutive_failures' => [['tinyint'], null, 'NO'],
        'created_at'           => [['timestamp'], null, 'YES'],
        'updated_at'           => [['timestamp'], null, 'YES'],
    ];

    private const INSTITUTION_POLL_COLUMNS = [
        'id'                   => [['char', 'uuid'], null, 'NO'],
        'user_id'              => [['char', 'uuid'], null, 'NO'],
        'institution_id'       => [['varchar'], 64, 'NO'],
        'next_check_at'        => [['timestamp'], null, 'YES'],
        'last_attempt_at'      => [['timestamp'], null, 'YES'],
        'last_error_code'      => [['varchar'], 64, 'YES'],
        'consecutive_failures' => [['tinyint'], null, 'NO'],
        'created_at'           => [['timestamp'], null, 'YES'],
        'updated_at'           => [['timestamp'], null, 'YES'],
    ];

    #[Test]
    public function strict_sql_mode_is_the_premise(): void
    {
        $this->assertReady();

        $mode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;

        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode, 'the harness engine refuses over-long writes');
    }

    #[Test]
    public function the_six_new_item_columns_have_the_data_model_types_and_are_nullable(): void
    {
        $this->assertReady();

        $this->assertCount(6, self::ITEM_COLUMNS);

        foreach (self::ITEM_COLUMNS as $name => [$type, $length]) {
            $column = $this->column('plaid_items', $name);
            $this->assertNotNull($column, "plaid_items.{$name} must exist");

            $this->assertSame($type, strtolower((string) $column->DATA_TYPE), "{$name} data type");
            $this->assertSame('YES', $column->IS_NULLABLE, "{$name} is nullable");
            $this->assertContains($column->COLUMN_DEFAULT, [null, 'NULL'], "{$name} has no non-null default");

            if ($length !== null) {
                $this->assertSame($length, (int) $column->CHARACTER_MAXIMUM_LENGTH, "{$name} length");
            }
        }
    }

    #[Test]
    public function the_plaid_supplied_instants_are_datetime_not_timestamp(): void
    {
        $this->assertReady();

        foreach (['consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at'] as $name) {
            $column = $this->column('plaid_items', $name);
            $this->assertNotNull($column, "{$name} must exist");
            $this->assertSame('datetime', strtolower((string) $column->DATA_TYPE), "{$name}: a timestamp ends in 2038");
        }

        foreach (['health_checked_at', 'repaired_at'] as $name) {
            $column = $this->column('plaid_items', $name);
            $this->assertNotNull($column, "{$name} must exist");
            $this->assertSame('timestamp', strtolower((string) $column->DATA_TYPE), "{$name} is Clarion's own clock");
        }
    }

    #[Test]
    public function the_institution_table_has_the_data_model_columns(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_institutions', self::INSTITUTION_COLUMNS);
    }

    #[Test]
    public function the_item_poll_table_has_the_data_model_columns_and_no_soft_delete(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_item_health_polls', self::ITEM_POLL_COLUMNS);
        $this->assertNull($this->column('plaid_item_health_polls', 'deleted_at'), 'a soft-deleted row would block every later claim');
    }

    #[Test]
    public function the_institution_poll_table_has_the_data_model_columns_and_no_soft_delete(): void
    {
        $this->assertReady();

        $this->assertColumns('plaid_institution_polls', self::INSTITUTION_POLL_COLUMNS);
        $this->assertNull($this->column('plaid_institution_polls', 'deleted_at'), 'a soft-deleted row would block every later claim');
    }

    #[Test]
    public function the_failure_counters_are_unsigned_tiny_integers_defaulting_to_zero(): void
    {
        $this->assertReady();

        foreach (['plaid_item_health_polls', 'plaid_institution_polls'] as $table) {
            $column = DB::selectOne(
                'SELECT COLUMN_TYPE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS '
                .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, 'consecutive_failures']
            );

            $this->assertNotNull($column, "{$table}.consecutive_failures must exist");
            $this->assertStringContainsString('tinyint', strtolower((string) $column->COLUMN_TYPE));
            $this->assertStringContainsString('unsigned', strtolower((string) $column->COLUMN_TYPE));
            $this->assertSame('0', (string) $column->COLUMN_DEFAULT, "{$table} default");
        }
    }

    #[Test]
    public function the_unique_keys_and_the_due_index_exist(): void
    {
        $this->assertReady();

        $this->assertSame(['user_id', 'institution_id'], $this->uniqueIndexColumns('plaid_institutions', ['user_id', 'institution_id']));
        $this->assertSame(['user_id', 'institution_id'], $this->uniqueIndexColumns('plaid_institution_polls', ['user_id', 'institution_id']));
        $this->assertSame(['plaid_item_id'], $this->uniqueIndexColumns('plaid_item_health_polls', ['plaid_item_id']));

        $due = DB::select(
            'SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND SEQ_IN_INDEX = 1',
            ['plaid_item_health_polls', 'next_check_at']
        );
        $this->assertNotSame([], $due, 'plaid_item_health_polls has an index starting at next_check_at');
    }

    #[Test]
    public function a_link_inserted_without_naming_the_new_columns_reads_them_all_as_null(): void
    {
        $this->assertReady();

        $id = (string) Str::uuid();
        DB::statement(
            'INSERT INTO plaid_items (id, user_id, plaid_item_id, institution_id, institution_name, key_fingerprint, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$id, (string) Str::uuid(), 'item-existing-1', 'ins_existing_1', 'Existing Bank', str_repeat('a', 64)]
        );

        $row = DB::table('plaid_items')->where('id', $id)->first();

        foreach (array_keys(self::ITEM_COLUMNS) as $name) {
            $this->assertObjectHasProperty($name, $row, "{$name} must exist");
            $this->assertNull($row->{$name}, "{$name} reads null on a link that predates the feature");
        }
        $this->assertSame('ins_existing_1', $row->institution_id, 'the existing columns are untouched');
        $this->assertSame('Existing Bank', $row->institution_name);
    }

    /** @param array<string, array{0: list<string>, 1: int|null, 2: string}> $expected */
    private function assertColumns(string $table, array $expected): void
    {
        foreach ($expected as $name => [$types, $length, $nullable]) {
            $column = $this->column($table, $name);
            $this->assertNotNull($column, "{$table}.{$name} must exist");

            $this->assertContains(strtolower((string) $column->DATA_TYPE), $types, "{$table}.{$name} data type");
            $this->assertSame($nullable, $column->IS_NULLABLE, "{$table}.{$name} nullability");

            if ($length !== null) {
                $this->assertSame($length, (int) $column->CHARACTER_MAXIMUM_LENGTH, "{$table}.{$name} length");
            }
        }
    }

    /** @param list<string> $columns the columns the unique index must cover, in order @return list<string> the columns of the unique index that covers exactly them, or [] */
    private function uniqueIndexColumns(string $table, array $columns): array
    {
        $rows = DB::select(
            'SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX FROM INFORMATION_SCHEMA.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );

        $byIndex = [];
        foreach ($rows as $row) {
            $byIndex[$row->INDEX_NAME][] = $row->COLUMN_NAME;
        }

        foreach ($byIndex as $indexColumns) {
            if ($indexColumns === $columns) {
                return $indexColumns;
            }
        }

        return [];
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }
}
