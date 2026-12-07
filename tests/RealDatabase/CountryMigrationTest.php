<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The schema the harness-migrated MariaDB ends up with once the link
 * countries migration has run (the data model, G22).
 *
 * The harness has already migrated everything, so the tests that need the
 * state before the migration roll back only this one file, insert a row the
 * way the earlier migrations left it (without naming the new column), migrate
 * up again and compare. The expectations are a literal copy of the intended
 * schema, not read back from the migration.
 */
#[Group('real-db')]
class CountryMigrationTest extends RealDatabaseTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_13_000001_add_link_countries.php';

    private function migrationFile(): string
    {
        return dirname(__DIR__, 2).'/'.self::MIGRATION;
    }

    private function migrateCountries(): int
    {
        return Artisan::call('migrate', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function rollBackCountries(): int
    {
        return Artisan::call('migrate:rollback', ['--path' => $this->migrationFile(), '--realpath' => true, '--force' => true]);
    }

    private function column(string $table, string $name): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT '
            .'FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $name]
        );
    }

    /** @return list<string> every column with its type, nullability and default, in table order */
    private function describe(string $table): array
    {
        return array_map(
            fn ($row) => $row->COLUMN_NAME.' '.$row->COLUMN_TYPE.' '.$row->IS_NULLABLE.' '.var_export($row->COLUMN_DEFAULT, true),
            DB::select('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table])
        );
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(array $without = []): array
    {
        return array_map(
            fn ($row) => array_diff_key((array) $row, array_flip($without)),
            DB::select('SELECT * FROM `plaid_items` ORDER BY id')
        );
    }

    /** A link row as the earlier migrations leave one: the new column is not named. */
    private function insertEarlierLink(string $suffix): string
    {
        $id = (string) Str::uuid();
        DB::statement(
            'INSERT INTO plaid_items (id, user_id, plaid_item_id, institution_id, institution_name, key_fingerprint, created_at, updated_at) '
            .'VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$id, (string) Str::uuid(), 'item-existing-'.$suffix, 'ins_existing_'.$suffix, 'Existing Bank '.$suffix, str_repeat('a', 64)]
        );

        return $id;
    }

    #[Test]
    public function the_migration_file_is_part_of_the_package(): void
    {
        $this->assertFileExists($this->migrationFile());
    }

    #[Test]
    public function the_country_column_is_a_nullable_varchar_64_with_no_default(): void
    {
        $this->assertReady();

        $column = $this->column('plaid_items', 'country_codes');
        $this->assertNotNull($column, 'plaid_items.country_codes must exist');
        $this->assertSame('varchar', strtolower((string) $column->DATA_TYPE));
        $this->assertSame(64, (int) $column->CHARACTER_MAXIMUM_LENGTH);
        $this->assertSame('YES', $column->IS_NULLABLE);
        $this->assertContains($column->COLUMN_DEFAULT, [null, 'NULL'], 'no non-null default');
    }

    #[Test]
    public function every_earlier_item_column_keeps_its_type_nullability_and_default(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());

        $with = $this->describe('plaid_items');
        $this->assertNotEmpty($with, 'premise: the table exists');
        $withoutCountries = array_values(array_filter($with, fn (string $line) => !str_starts_with($line, 'country_codes ')));
        $this->assertCount(count($with) - 1, $withoutCountries, 'premise: the new column is in the table');

        $this->assertSame(0, $this->rollBackCountries(), 'down() succeeds on the production engine');
        try {
            $this->assertSame($withoutCountries, $this->describe('plaid_items'), 'the table without the migration is the table with it minus the one column');
        } finally {
            if ($this->column('plaid_items', 'country_codes') === null) {
                $this->migrateCountries();
            }
        }
    }

    #[Test]
    public function a_link_inserted_before_the_migration_reads_null_after_it_and_is_otherwise_untouched(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());

        $this->assertSame(0, $this->rollBackCountries(), 'down() succeeds on the production engine');
        try {
            $this->assertNull($this->column('plaid_items', 'country_codes'), 'premise: rolled back');
            $id = $this->insertEarlierLink('1');
            $before = $this->snapshot();
            $this->assertCount(1, $before, 'premise: one earlier row');

            $this->assertSame(0, $this->migrateCountries(), 'the migration runs against an earlier row');

            $row = DB::table('plaid_items')->where('id', $id)->first();
            $this->assertNotNull($row);
            $this->assertObjectHasProperty('country_codes', $row);
            $this->assertNull($row->country_codes, 'an earlier link reads NULL, which the code reads as US');
            $this->assertSame($before, $this->snapshot(['country_codes']), 'every other value is byte-identical');
        } finally {
            if ($this->column('plaid_items', 'country_codes') === null) {
                $this->migrateCountries();
            }
        }
    }

    #[Test]
    public function rolling_back_drops_only_the_column_and_leaves_every_row_byte_identical(): void
    {
        $this->assertReady();
        $this->assertFileExists($this->migrationFile());

        $first = $this->insertEarlierLink('2');
        $second = $this->insertEarlierLink('3');
        DB::table('plaid_items')->where('id', $second)->update(['country_codes' => 'US,GB']);
        $before = $this->snapshot(['country_codes']);
        $this->assertCount(2, $before, 'premise: two rows');
        $tables = DB::select("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");

        $this->assertSame(0, $this->rollBackCountries(), 'down() succeeds on the production engine');
        try {
            $this->assertNull($this->column('plaid_items', 'country_codes'), 'down() drops the column');
            $this->assertSame($before, $this->snapshot(), 'every other column of every row is byte-identical');
            $this->assertEquals($tables, DB::select("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"), 'no table was dropped or made');
            $this->assertNotNull(DB::table('plaid_items')->where('id', $first)->first());
        } finally {
            if ($this->column('plaid_items', 'country_codes') === null) {
                $this->migrateCountries();
            }
        }
        $this->assertNotNull($this->column('plaid_items', 'country_codes'), 'the column is back for the next test');
    }

    #[Test]
    public function the_column_matches_the_one_the_fast_suite_declares_by_hand(): void
    {
        $this->assertReady();

        $declared = $this->declaredColumn();
        $this->assertNotNull($declared, 'declarePlaidTables() declares plaid_items.country_codes');
        $this->assertSame('varchar', strtolower((string) $declared['type']), 'same type family');
        $this->assertSame(0, (int) $declared['notnull'], 'nullable, as in the migration');
        $this->assertNull($declared['dflt_value'], 'no default, as in the migration');

        $real = $this->column('plaid_items', 'country_codes');
        $this->assertNotNull($real);
        $this->assertSame(strtolower((string) $declared['type']), strtolower((string) $real->DATA_TYPE));
        $this->assertSame($declared['notnull'] ? 'NO' : 'YES', $real->IS_NULLABLE);
        // SQLite keeps no length for a varchar, so the length is pinned on the engine side only.
        $this->assertSame(64, (int) $real->CHARACTER_MAXIMUM_LENGTH);
    }

    /** @return array{type: string, notnull: int, dflt_value: mixed}|null the hand-declared SQLite column, read from a scratch in-memory schema */
    private function declaredColumn(): ?array
    {
        $previous = config('database.default');
        config(['database.connections.declared' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        try {
            config(['database.default' => 'declared']);
            DB::purge('declared');
            $declarer = new class('declared') extends TestCase {
            };
            (new \ReflectionMethod(TestCase::class, 'declarePlaidTables'))->invoke($declarer);
            $this->assertTrue(Schema::connection('declared')->hasTable('plaid_items'), 'premise: the scratch schema has the table');
            foreach (DB::connection('declared')->select('PRAGMA table_info(plaid_items)') as $row) {
                if ($row->name === 'country_codes') {
                    return ['type' => (string) $row->type, 'notnull' => (int) $row->notnull, 'dflt_value' => $row->dflt_value];
                }
            }

            return null;
        } finally {
            config(['database.default' => $previous]);
            DB::purge('declared');
        }
    }
}
