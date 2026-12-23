<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatedPayloadsFixture;
use Tests\Support\UpgradeFixtures;

/**
 * The payloads the Laravel 11 line published, applied by the bridge's own
 * `datastream:new-block` command on the production engine (strict MariaDB),
 * parents first: each is written as a new row and as a change to a held row,
 * and reads back through its model as published.
 */
#[Group('real-db')]
class ReplicatedPayloadApplyStrictTest extends RealDatabaseTestCase
{
    use ReplicatedPayloadsFixture;

    /**
     * Payloads the bridge refuses on MariaDB today and not on SQLite, by
     * model, with the exception class, the driver error code and the
     * message's start. None: no bridged column name is a reserved word and
     * no bridged column holds an array.
     *
     * @var array<string, array{class: class-string, code: string, prefix: string}>
     */
    private const APPLY_REFUSED_ON_MARIADB = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->truncateFixtureTables();
        Carbon::setTestNow(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function every_recorded_key_is_a_column_of_the_migrated_table(): void
    {
        $this->assertReady();

        $this->assertSame([], $this->keysMissingFromTheMigratedSchema(), 'every tableData and attribute key of replicated-payloads.json is a column of the migrated table');
    }

    #[Test]
    public function every_recorded_payload_inserts_and_updates_a_row_on_mariadb_that_reads_back_as_published(): void
    {
        $this->assertReady();
        $this->assertSame([], $this->keysMissingFromTheMigratedSchema(), 'precondition: every recorded key is a migrated column');
        $order = self::payloadOrder();
        sort($order);
        $this->assertSame(self::bridgedModelNames(), $order, 'premise: every bridged model has a recorded payload');

        $readBacks = $this->applyEveryPayloadToAnEmptyNode(self::APPLY_REFUSED_ON_MARIADB);
        $this->assertCount(count(self::payloadOrder()) - count(self::APPLY_REFUSED_ON_MARIADB), $readBacks, 'every payload not listed as refused was applied');

        foreach (array_keys($readBacks) as $name) {
            $entry = self::payloadEntry($name);
            [$column, $value] = self::$updatedColumn[$name];

            $thrown = $this->applyPayload(self::changedPayload($entry['published']['json'], [$column => $value]));

            $this->assertNull($thrown, "{$name}: the changed payload is applied".($thrown ? ': '.$thrown->getMessage() : ''));
            $this->assertSame(1, DB::table($entry['table'])->where('id', $entry['id'])->count(), "{$name}: still one row");
            $expected = $readBacks[$name];
            $expected[$column] = $value;
            $this->assertSame($expected, $this->readBack($name, $entry['id']), "{$name}: only {$column} changed");
            $readBacks[$name] = $expected;
        }

        foreach (self::replicatedPayloads()['soft_deletes'] as $removal) {
            $name = $removal['model'];
            $thrown = $this->applyPayload($removal['published']['json']);

            $this->assertNull($thrown, "{$name}: the removal is applied".($thrown ? ': '.$thrown->getMessage() : ''));
            $expected = $readBacks[$name];
            foreach ($removal['published']['tableData'] as $column => $value) {
                $expected[$column] = $value;
            }
            $this->assertSame($expected, $this->readBack($name, $removal['id']), "{$name}: the row reads back as the removal published it");
        }
    }

    /** @return array<string, list<string>> recorded keys that are not columns of the migrated table, by table */
    private function keysMissingFromTheMigratedSchema(): array
    {
        $keys = [];
        foreach (self::replicatedPayloads()['models'] as $entry) {
            foreach (array_keys($entry['published']['tableData']) as $column) {
                $keys[$entry['published']['tableName']][$column] = true;
            }
            foreach ($entry['attributes'] as $pair) {
                $keys[$entry['table']][$pair['column']] = true;
            }
        }
        foreach (self::replicatedPayloads()['soft_deletes'] as $removal) {
            foreach (array_keys($removal['published']['tableData']) as $column) {
                $keys[$removal['published']['tableName']][$column] = true;
            }
        }

        $missing = [];
        foreach ($keys as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "{$table} is a migrated table");
            $absent = array_values(array_diff(array_keys($columns), Schema::getColumnListing($table)));
            if ($absent !== []) {
                $missing[$table] = $absent;
            }
        }

        return $missing;
    }

    private function truncateFixtureTables(): void
    {
        if ($this->skippedClass || !$this->migrated) {
            return;
        }
        foreach (self::replicatedPayloads()['models'] as $entry) {
            DB::table($entry['table'])->truncate();
        }
    }
}
