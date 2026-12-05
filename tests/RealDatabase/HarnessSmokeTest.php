<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Support\ConnectionSpec;
use Tests\RealDatabase\Support\IsolationGuard;

/**
 * T016 — the harness every engine test needs (FR-033): the package's own
 * migrations build the six tables on real MariaDB, and the isolation guard
 * refuses a schema it did not create.
 */
#[Group('real-db')]
class HarnessSmokeTest extends RealDatabaseTestCase
{
    #[Test]
    public function the_six_tables_exist_after_the_packages_own_migrations(): void
    {
        $this->assertReady();

        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        $this->assertStringContainsStringIgnoringCase('mariadb', $version, 'the real engine is MariaDB');

        $tables = array_map(
            fn ($row) => $row->TABLE_NAME,
            DB::select(
                'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES '
                ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
            )
        );

        foreach (self::PLAID_TABLES as $table) {
            $this->assertContains($table, $tables, "{$table} must exist after the package migrations");
        }
    }

    #[Test]
    public function the_isolation_guard_refuses_a_schema_holding_a_foreign_table(): void
    {
        $this->assertReady();

        $spec = $this->getSpec();
        $second = 'plaid_guard_probe_'.bin2hex(random_bytes(4));

        // A second throwaway database inside this run's own container.
        $root = self::pdoFor($spec, null);
        $root->exec("CREATE DATABASE `{$second}`");

        try {
            $root->exec("CREATE TABLE `{$second}`.`somebody_elses_table` (id INT PRIMARY KEY)");

            $foreign = new ConnectionSpec(
                driver: $spec->driver,
                host: $spec->host,
                port: $spec->port,
                database: $second,
                username: $spec->username,
                password: $spec->password,
                origin: 'ephemeral',
                containerId: $spec->containerId,
            );

            $verdict = (new IsolationGuard())->check($foreign, $second);

            $this->assertFalse($verdict->isolated, 'a schema with a table the harness did not create must be refused');
            $this->assertFalse($verdict->checks['schema_is_empty'] ?? true);
            $this->assertStringContainsString("{$spec->host}:{$spec->port}/{$second}", $verdict->refusalMessage);

            // The same database, emptied, is accepted: the refusal is about the table.
            $root->exec("DROP TABLE `{$second}`.`somebody_elses_table`");
            $this->assertTrue((new IsolationGuard())->check($foreign, $second)->isolated);

            // And a name mismatch is refused even on an empty schema.
            $mismatch = (new IsolationGuard())->check($foreign, 'some_other_database');
            $this->assertFalse($mismatch->isolated);
            $this->assertFalse($mismatch->checks['database_name_matches'] ?? true);
        } finally {
            $root->exec("DROP DATABASE IF EXISTS `{$second}`");
        }
    }

    #[Test]
    public function the_resolved_driver_is_the_production_engine(): void
    {
        $this->assertReady();

        $this->assertContains($this->getSpec()->driver, ['mariadb', 'mysql']);
        $this->assertContains(DB::connection()->getDriverName(), ['mariadb', 'mysql']);
    }
}
