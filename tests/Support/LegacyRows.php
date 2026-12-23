<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * The rows legacy-ids.json recorded as Laravel 11 stored them, put back into
 * the test database exactly as they are (DB::table()->insert, parents first).
 * The ciphertexts in them need UpgradeFixtures::APP_KEY.
 *
 * For a Tests\TestCase.
 */
trait LegacyRows
{
    /** @return array<string, mixed> legacy-ids.json */
    protected function legacyIds(): array
    {
        return UpgradeFixtures::load('legacy-ids.json');
    }

    /** @return list<array<string, mixed>> one table's recorded rows, in the order they were stored */
    protected function legacyRows(string $table): array
    {
        return $this->legacyIds()['rows']['tables'][$table];
    }

    /** @return array<string, mixed> the recorded row of $table whose $column is $value */
    protected function legacyRow(string $table, string $column, string $value): array
    {
        $matches = array_values(array_filter($this->legacyRows($table), fn (array $row) => $row[$column] === $value));
        $this->assertCount(1, $matches, "legacy-ids.json holds one {$table} row with {$column} {$value}");

        return $matches[0];
    }

    /** @return array<string, mixed> the recorded link ('a' or 'b') */
    protected function legacyLink(string $key): array
    {
        $matches = array_values(array_filter($this->legacyIds()['links'], fn (array $link) => $link['key'] === $key));
        $this->assertCount(1, $matches, "legacy-ids.json holds link {$key}");

        return $matches[0];
    }

    /**
     * Insert every recorded row of the named tables, in the recorded insert
     * order (parents first), or only the rows $only keeps.
     *
     * @param list<string>|null $tables
     * @param (callable(string, array): bool)|null $only
     */
    protected function insertLegacyRows(?array $tables = null, ?callable $only = null): void
    {
        foreach ($this->legacyIds()['rows']['insert_order'] as $table) {
            if ($tables !== null && !in_array($table, $tables, true)) {
                continue;
            }
            foreach ($this->legacyRows($table) as $row) {
                if ($only === null || $only($table, $row)) {
                    DB::table($table)->insert($row);
                }
            }
        }
    }
}
