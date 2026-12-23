<?php

namespace Tests\Unit\Upgrade;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * Every model that lets the framework draw its id keeps the generator it has
 * on Laravel 11: a version 4 UUID whose first 48 bits are the time it was
 * made, in units of 10 µs, followed by 74 independent random bits. Laravel 12
 * and later draw a version 7 UUID instead, whose bits after the millisecond
 * only count up; every check below tells the two apart.
 *
 * Neither generator reads the test clock, so nothing here freezes time; ids
 * are judged by their own prefix against microtime() read around them.
 */
class OrderedUuidDecisionTest extends TestCase
{
    /**
     * The models whose generator has been decided. A model that starts using
     * HasUuids fails models_using_hasuuids_are_the_decided_ones until it is
     * added here.
     */
    private const DECIDED = [
        'PlaidActionMemo',
        'PlaidBalanceRead',
        'PlaidBankFetch',
        'PlaidConsentStep',
        'PlaidCredential',
        'PlaidInstitution',
        'PlaidInstitutionLogo',
        'PlaidInstitutionPoll',
        'PlaidInvestmentAccount',
        'PlaidInvestmentCheck',
        'PlaidInvestmentReceipt',
        'PlaidInvestmentTransaction',
        'PlaidItemHealthPoll',
        'PlaidItemSecret',
        'PlaidItemSyncState',
        'PlaidLiability',
        'PlaidLiabilityCheck',
        'PlaidLogoImage',
        'PlaidMerchantLogo',
        'PlaidProductRefusal',
        'PlaidRecurringCheck',
        'PlaidRecurringStream',
        'PlaidSecurity',
        'PlaidStatement',
        'PlaidStatementCheck',
    ];

    /** Pairs with an equal prefix that the randomness check needs. */
    private const PAIRS_NEEDED = 200;

    /** Calls the randomness check may make before it gives up. */
    private const CALL_CAP = 200000;

    /** @return array<string, array{class-string<Model>}> */
    public static function uuidModels(): array
    {
        $models = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Models/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\PlaidIntegration\\Models\\'.basename($file, '.php');
            if (class_exists($class) && in_array(HasUuids::class, class_uses_recursive($class), true)) {
                $models[class_basename($class)] = [$class];
            }
        }
        ksort($models);

        return $models;
    }

    #[Test]
    public function models_using_hasuuids_are_the_decided_ones(): void
    {
        $this->assertSame(self::DECIDED, array_keys(self::uuidModels()));
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('uuidModels')]
    public function a_record_saved_without_an_id_gets_an_ordered_version_4_id_made_now(string $class): void
    {
        $model = $this->unsavedRecord($class);
        $this->assertNull($model->getKey(), 'premise: the record has no id before it is saved');

        $before = microtime(true);
        $model->save();
        $after = microtime(true);

        $id = (string) $model->getKey();
        $this->assertTrue(Str::isUuid($id), "{$class} id {$id} is a UUID");
        $this->assertSame(4, UuidShape::versionNibble($id), "{$class} id {$id} is version 4");
        $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$class} id {$id} has the RFC 4122 variant");
        $this->assertTrue(
            UuidShape::combPrefixIsNear($id, $before, $after),
            sprintf('%s id %s starts with the time it was made: prefix %.5f s, saved between %.5f and %.5f', $class, $id, UuidShape::combPrefix($id) / 100000, $before, $after),
        );
        $this->assertSame(1, DB::table($model->getTable())->where('id', $id)->count(), 'the row is stored under that id');
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('uuidModels')]
    public function a_thousand_ids_in_a_tight_loop_are_distinct(string $class): void
    {
        $model = new $class();
        $ids = [];
        for ($i = 0; $i < 1000; $i++) {
            $ids[] = $model->newUniqueId();
        }

        $this->assertCount(1000, array_unique($ids), "{$class} draws 1 000 distinct ids");
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('uuidModels')]
    public function ids_made_within_one_timestamp_have_independent_random_bits(string $class): void
    {
        $model = new $class();
        $previous = $model->newUniqueId();
        $pairs = 0;
        $greater = 0;
        $less = 0;
        $calls = 1;

        while ($pairs < self::PAIRS_NEEDED && $calls < self::CALL_CAP) {
            $id = $model->newUniqueId();
            $calls++;
            if (UuidShape::combPrefix($id) === UuidShape::combPrefix($previous)) {
                $pairs++;
                $order = strcmp(UuidShape::randomBits($id), UuidShape::randomBits($previous));
                if ($order > 0) {
                    $greater++;
                } elseif ($order < 0) {
                    $less++;
                }
            }
            $previous = $id;
        }

        $this->assertGreaterThanOrEqual(self::PAIRS_NEEDED, $pairs, "{$class}: only {$pairs} pairs with an equal 48-bit prefix in {$calls} calls");
        $this->assertGreaterThan(0, $greater, "{$class}: over {$pairs} pairs inside one timestamp the random bits never went up");
        $this->assertGreaterThan(0, $less, "{$class}: over {$pairs} pairs inside one timestamp the random bits never went down");
    }

    /** @param class-string<Model> $class */
    #[Test]
    #[DataProvider('uuidModels')]
    public function a_record_created_with_an_id_keeps_it(string $class): void
    {
        $given = '0e5c7a31-9b42-4d6e-8f10-2a3b4c5d6e7f';
        $model = $this->unsavedRecord($class);
        $model->setAttribute('id', $given);
        $model->save();

        $this->assertSame($given, (string) $model->getKey());
        $this->assertSame(1, DB::table($model->getTable())->where('id', $given)->count(), 'the row is stored under the given id');
    }

    /**
     * A record of $class with a value in every column its table requires,
     * set as raw attributes so no cast or model rule shapes the row. The
     * columns are read from the table itself.
     *
     * @param class-string<Model> $class
     */
    private function unsavedRecord(string $class): Model
    {
        /** @var Model $model */
        $model = new $class();
        $raw = [];
        foreach (DB::select('PRAGMA table_info('.$model->getTable().')') as $column) {
            if ($column->name === 'id' || (int) $column->notnull === 0 || $column->dflt_value !== null) {
                continue;
            }
            $raw[$column->name] = $this->valueFor((string) $column->name, strtolower((string) $column->type));
        }
        $model->setRawAttributes($raw);

        return $model;
    }

    private function valueFor(string $name, string $type): mixed
    {
        return match (true) {
            str_contains($type, 'int')      => 1,
            str_contains($type, 'numeric'),
            str_contains($type, 'decimal')  => '1',
            $type === 'datetime'            => '2026-12-23 12:34:56',
            $type === 'date'                => '2026-12-23',
            str_ends_with($name, '_id')     => (string) Str::uuid(),
            default                         => 'upgrade-'.$name,
        };
    }
}
