<?php

namespace Tests\Support;

use ClarionApp\EloquentMultiChainBridge\Commands\NewBlock;
use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * What replicated-payloads.json recorded: for every bridged model, the
 * attributes one row was saved with (in the order they were set) and the
 * payload the bridge published for it on Laravel 11, plus two soft deletes.
 *
 * Also the receiving side: a payload handed to the bridge's real
 * `datastream:new-block` command inside a block, the way another node gets
 * it, and the row read back through its model.
 *
 * For a Tests\TestCase or a Tests\RealDatabase\RealDatabaseTestCase.
 */
trait ReplicatedPayloadsFixture
{
    /**
     * Per model, the one column a second payload changes to show a present
     * row is updated in place, and the value it changes to.
     *
     * @var array<string, array{0: string, 1: mixed}>
     */
    protected static array $updatedColumn = [
        'PlaidItem'                  => ['institution_name', 'Renamed Bank "two" / ü'],
        'PlaidAccount'               => ['name', 'Renamed account'],
        'PlaidInstitution'           => ['name', 'Renamed institution'],
        'PlaidInstitutionLogo'       => ['format', 'webp'],
        'PlaidTransaction'           => ['location_city', 'Genève'],
        'PlaidRecurringStream'       => ['description', 'Renamed stream'],
        'PlaidLiability'             => ['loan_name', 'Renamed loan'],
        'PlaidSecurity'              => ['name', 'Renamed security'],
        'PlaidInvestmentAccount'     => ['holdings_count', 2],
        'PlaidInvestmentReceipt'     => ['transactions_received_at', '2026-12-23 12:40:41'],
        'PlaidInvestmentTransaction' => ['name', 'Renamed investment transaction'],
        'PlaidStatement'             => ['document_state', 'removed'],
    ];

    /** @return array<string, mixed> replicated-payloads.json */
    protected static function replicatedPayloads(): array
    {
        return UpgradeFixtures::load('replicated-payloads.json');
    }

    /** @return list<string> the model short names, parents first, as recorded */
    protected static function payloadOrder(): array
    {
        return self::replicatedPayloads()['dependency_order'];
    }

    /** @return array<string, mixed> one model's fixture entry */
    protected static function payloadEntry(string $name): array
    {
        return self::replicatedPayloads()['models'][$name];
    }

    /**
     * Every model in src/Models that uses the bridge, found by reflection.
     *
     * @return list<string> short names, sorted
     */
    protected static function bridgedModelNames(): array
    {
        $names = [];
        foreach (glob(dirname(__DIR__, 2).'/src/Models/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\PlaidIntegration\\Models\\'.basename($file, '.php');
            if (class_exists($class) && in_array(EloquentMultiChainBridge::class, class_uses_recursive($class), true)) {
                $names[] = basename($file, '.php');
            }
        }
        sort($names);

        return $names;
    }

    /**
     * The attributes of one fixture row, in the order they were set: a value
     * recorded as a Carbon becomes one again, every other value is used as
     * decoded (floats included, since the fixture writes some as floats).
     *
     * @return array<string, mixed>
     */
    protected static function fixtureAttributes(string $name): array
    {
        $values = [];
        foreach (self::payloadEntry($name)['attributes'] as $pair) {
            $values[$pair['column']] = ($pair['carbon'] ?? false) ? Carbon::parse($pair['value']) : $pair['value'];
        }

        return $values;
    }

    /** @return class-string<Model> */
    protected static function modelClass(string $name): string
    {
        return self::payloadEntry($name)['class'];
    }

    /**
     * Hands one published JSON text to `datastream:new-block` in a block, as
     * the chain delivers it. Returns what the command threw, or null.
     */
    protected function applyPayload(string $json): ?\Throwable
    {
        Artisan::registerCommand($this->app->make(NewBlock::class));

        $block = ['vout' => [['items' => [['data' => bin2hex($json)]]]]];
        try {
            $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]), 'datastream:new-block exits 0');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }

    /**
     * The row with $id read through its model (removed rows included), as
     * toArray() gives it, keys sorted. Null when there is no such row.
     *
     * @return array<string, mixed>|null
     */
    protected function readBack(string $name, string $id): ?array
    {
        $class = self::modelClass($name);
        $model = $class::withTrashed()->find($id);
        if ($model === null) {
            return null;
        }

        $values = $model->toArray();
        ksort($values);

        return $values;
    }

    /**
     * What the same row reads back as when this node saves it itself through
     * Eloquent, bridge off: the reference for the columns a payload does not
     * carry (their defaults). The row is removed again afterwards.
     *
     * @return array<string, mixed>
     */
    protected function nativeReadBack(string $name): array
    {
        $class = self::modelClass($name);
        $disabled = config('eloquent-multichain-bridge.disabled');
        config(['eloquent-multichain-bridge.disabled' => true]);
        try {
            $model = new $class();
            $model->forceFill(self::fixtureAttributes($name))->save();
            $values = $this->readBack($name, (string) $model->getKey());
        } finally {
            config(['eloquent-multichain-bridge.disabled' => $disabled]);
        }
        DB::table($model->getTable())->where('id', $model->getKey())->delete();
        $this->assertSame(0, DB::table($model->getTable())->where('id', $model->getKey())->count(), "{$name}: the native row is gone again");
        $this->assertNotNull($values, "{$name}: the native row reads back");

        return $values;
    }

    /**
     * The JSON text of a payload whose tableData has $changes applied, keys
     * kept in the published order.
     *
     * @param array<string, mixed> $changes
     */
    protected static function changedPayload(string $json, array $changes): string
    {
        $entry = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        foreach ($changes as $column => $value) {
            \PHPUnit\Framework\Assert::assertArrayHasKey($column, $entry['tableData'], "the payload carries {$column}");
            $entry['tableData'][$column] = $value;
        }

        return json_encode($entry, JSON_THROW_ON_ERROR);
    }

    /**
     * Applies every model's payload, parents first, to an empty node and
     * checks each one is written and reads back as published; the columns a
     * payload leaves out read back as a native save leaves them. Returns the
     * read-backs by model. A model in $refused is instead checked to be
     * refused exactly as listed, with nothing written.
     *
     * @param array<string, array{class: class-string, code: string, prefix: string}> $refused
     * @return array<string, array<string, mixed>>
     */
    protected function applyEveryPayloadToAnEmptyNode(array $refused): array
    {
        $readBacks = [];
        foreach (self::payloadOrder() as $name) {
            $entry = self::payloadEntry($name);
            $published = $entry['published'];
            $id = $entry['id'];
            $table = $entry['table'];

            $native = $this->nativeReadBack($name);
            $this->assertSame(0, DB::table($table)->where('id', $id)->count(), "{$name}: premise: the row is absent before its payload arrives");

            $thrown = $this->applyPayload($published['json']);
            if (isset($refused[$name])) {
                $this->assertRefusedAsListed($name, $refused[$name], $thrown, $table);
                $this->assertSame(0, DB::table($table)->where('id', $id)->count(), "{$name}: a refused payload writes nothing");
                continue;
            }
            $this->assertNull($thrown, "{$name}: the payload is applied".($thrown ? ': '.get_class($thrown).': '.$thrown->getMessage() : ''));
            $this->assertSame(1, DB::table($table)->where('id', $id)->count(), "{$name}: the payload inserted one row");

            $read = $this->readBack($name, $id);
            $this->assertSame(array_keys($native), array_keys((array) $read), "{$name}: the applied row has the columns a native row has");
            $expected = $native;
            foreach ($published['tableData'] as $column => $value) {
                $expected[$column] = $value;
            }
            ksort($expected);
            $this->assertSame($expected, $read, "{$name}: the applied row reads back as published, and like a native row for the columns the payload leaves out");
            $readBacks[$name] = $read;
        }

        return $readBacks;
    }

    /**
     * @param array{class: class-string, code: string, prefix: string} $listed
     */
    protected function assertRefusedAsListed(string $name, array $listed, ?\Throwable $thrown, string $table): void
    {
        $this->assertNotNull($thrown, "{$name}: listed as refused, so the payload is refused");
        $this->assertSame($listed['class'], get_class($thrown), "{$name}: refused with the listed exception");
        $driverCode = $thrown instanceof \Illuminate\Database\QueryException ? (string) ($thrown->errorInfo[1] ?? '') : '';
        $this->assertSame($listed['code'], $driverCode, "{$name}: refused with the listed driver error");
        $this->assertStringStartsWith($listed['prefix'], $thrown->getMessage(), "{$name}: refused with the listed message");
    }
}
