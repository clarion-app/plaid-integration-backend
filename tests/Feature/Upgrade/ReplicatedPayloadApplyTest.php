<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatedPayloadsFixture;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * A node receiving the payloads the Laravel 11 line published writes them
 * through the bridge's own `datastream:new-block` command and reads them back
 * through the models exactly as they were published: as a new row, as a
 * change to a row it holds, and as a removal.
 */
class ReplicatedPayloadApplyTest extends TestCase
{
    use ReplicatedPayloadsFixture;

    /**
     * Payloads the bridge refuses on this engine today, by model, with the
     * exception class, the driver error code and the message's start. None
     * on SQLite: no bridged column holds an array or a JSON object.
     *
     * @var array<string, array{class: class-string, code: string, prefix: string}>
     */
    private const APPLY_REFUSED = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function every_recorded_payload_inserts_an_absent_row_that_reads_back_as_published(): void
    {
        $this->assertSame(self::bridgedModelNames(), self::sortedPayloadOrder(), 'premise: every bridged model has a recorded payload');

        $readBacks = $this->applyEveryPayloadToAnEmptyNode(self::APPLY_REFUSED);

        $this->assertCount(count(self::payloadOrder()) - count(self::APPLY_REFUSED), $readBacks, 'every payload not listed as refused was applied');
    }

    #[Test]
    public function a_recorded_payload_with_one_changed_column_updates_the_present_row_in_place(): void
    {
        $readBacks = $this->applyEveryPayloadToAnEmptyNode(self::APPLY_REFUSED);

        foreach (array_keys($readBacks) as $name) {
            $entry = self::payloadEntry($name);
            [$column, $value] = self::$updatedColumn[$name];
            $this->assertNotSame($value, $entry['published']['tableData'][$column], "{$name}: premise: {$column} changes");

            $thrown = $this->applyPayload(self::changedPayload($entry['published']['json'], [$column => $value]));

            $this->assertNull($thrown, "{$name}: the changed payload is applied".($thrown ? ': '.$thrown->getMessage() : ''));
            $this->assertSame(1, DB::table($entry['table'])->where('id', $entry['id'])->count(), "{$name}: still one row");
            $expected = $readBacks[$name];
            $expected[$column] = $value;
            $this->assertSame($expected, $this->readBack($name, $entry['id']), "{$name}: only {$column} changed");
        }
    }

    #[Test]
    public function a_recorded_removal_marks_the_present_row_removed(): void
    {
        $readBacks = $this->applyEveryPayloadToAnEmptyNode(self::APPLY_REFUSED);

        foreach (self::replicatedPayloads()['soft_deletes'] as $removal) {
            $name = $removal['model'];
            $this->assertArrayHasKey($name, $readBacks, "premise: {$name} is held before its removal arrives");
            $this->assertNull($readBacks[$name]['deleted_at'], "premise: {$name} is not removed yet");

            $thrown = $this->applyPayload($removal['published']['json']);

            $this->assertNull($thrown, "{$name}: the removal is applied".($thrown ? ': '.$thrown->getMessage() : ''));
            $expected = $readBacks[$name];
            foreach ($removal['published']['tableData'] as $column => $value) {
                $expected[$column] = $value;
            }
            $this->assertSame(UpgradeFixtures::CAPTURE_INSTANT, $expected['deleted_at']);
            $this->assertSame($expected, $this->readBack($name, $removal['id']), "{$name}: the row reads back as the removal published it");
            $class = self::modelClass($name);
            $this->assertNull($class::find($removal['id']), "{$name}: a removed row is no longer listed");
        }
    }

    /** @return list<string> */
    private static function sortedPayloadOrder(): array
    {
        $order = self::payloadOrder();
        sort($order);

        return $order;
    }
}
