<?php

namespace Tests\Unit\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Sync\ChangeWriter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Per-key decimal scale in ChangeWriter (research R7). Coordinates are
 * compared at scale 6 while money keeps scale 4, so an unchanged value leaves
 * a saved model clean whatever shape it arrives in (a float from the JSON
 * decode, an exact string, a longer string) and whatever shape the engine
 * hands back (SQLite floats, MariaDB strings).
 *
 * The real ChangeWriter runs against a small probe model on SQLite; nothing
 * about the writer is replaced.
 */
class ChangeWriterScaleTest extends TestCase
{
    private const SCALES = ['amount' => 4, 'location_lat' => 6, 'location_lon' => 6];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('scale_probes', function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 19, 4)->nullable();
            $table->decimal('location_lat', 9, 6)->nullable();
            $table->decimal('location_lon', 10, 6)->nullable();
        });
    }

    #[Test]
    public function sqlite_really_hands_a_coordinate_back_as_a_float(): void
    {
        DB::table('scale_probes')->insert(['location_lat' => '40.740352']);

        $this->assertIsFloat(DB::table('scale_probes')->value('location_lat'), 'premise: the engine returns a float');
    }

    /** @return iterable<string, array{0: mixed, 1: mixed}> */
    public static function unchangedCoordinateShapes(): iterable
    {
        yield 'float' => [40.740352, -73.987654];
        yield 'exact string' => ['40.740352', '-73.987654'];
        yield 'longer string' => ['40.7403520000', '-73.9876540000'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('unchangedCoordinateShapes')]
    public function an_unchanged_coordinate_leaves_a_saved_model_clean(mixed $lat, mixed $lon): void
    {
        $id = ScaleProbe::create(['location_lat' => '40.740352', 'location_lon' => '-73.987654'])->id;
        $model = ScaleProbe::findOrFail($id);

        ChangeWriter::assign($model, ['location_lat' => $lat, 'location_lon' => $lon], ['location_lat' => 6, 'location_lon' => 6]);

        $this->assertFalse($model->isDirty(), 'an unchanged coordinate must not dirty the model: '.json_encode($model->getDirty()));
        $this->assertFalse(ChangeWriter::saveIfChanged($model), 'nothing is saved, so nothing is published');
    }

    #[Test]
    public function a_changed_coordinate_makes_the_model_dirty(): void
    {
        $id = ScaleProbe::create(['location_lat' => '40.740352', 'location_lon' => '-73.987654'])->id;
        $model = ScaleProbe::findOrFail($id);

        ChangeWriter::assign($model, ['location_lat' => 40.740353, 'location_lon' => -73.987654], self::SCALES);

        $this->assertTrue($model->isDirty('location_lat'));
        $this->assertFalse($model->isDirty('location_lon'));
        $this->assertTrue(ChangeWriter::saveIfChanged($model));
        $this->assertSame('40.740353', ScaleProbe::findOrFail($id)->location_lat);
    }

    #[Test]
    public function a_coordinate_changing_beyond_scale_six_counts_as_unchanged(): void
    {
        $id = ScaleProbe::create(['location_lat' => '40.740352'])->id;
        $model = ScaleProbe::findOrFail($id);

        ChangeWriter::assign($model, ['location_lat' => '40.7403521'], self::SCALES);

        $this->assertFalse($model->isDirty(), 'the seventh decimal is below the stored scale');
    }

    #[Test]
    public function a_coordinate_going_to_null_is_a_change_and_back_again_is_a_change(): void
    {
        $id = ScaleProbe::create(['location_lat' => '40.740352'])->id;
        $model = ScaleProbe::findOrFail($id);

        ChangeWriter::assign($model, ['location_lat' => null], self::SCALES);
        $this->assertTrue($model->isDirty('location_lat'));
        ChangeWriter::saveIfChanged($model);
        $this->assertNull(ScaleProbe::findOrFail($id)->location_lat);

        $model = ScaleProbe::findOrFail($id);
        ChangeWriter::assign($model, ['location_lat' => '40.740352'], self::SCALES);
        $this->assertTrue($model->isDirty('location_lat'));
    }

    #[Test]
    public function the_old_list_form_still_compares_money_at_scale_four(): void
    {
        $id = ScaleProbe::create(['amount' => '42.1500'])->id;
        $model = ScaleProbe::findOrFail($id);

        ChangeWriter::assign($model, ['amount' => 42.15], ['amount']);
        $this->assertFalse($model->isDirty(), 'list form: an unchanged amount stays clean');

        ChangeWriter::assign($model, ['amount' => '42.1501'], ['amount']);
        $this->assertTrue($model->isDirty('amount'), 'list form: a changed amount is dirty');
    }

    #[Test]
    public function the_keyed_form_keeps_money_at_scale_four_alongside_coordinates(): void
    {
        $id = ScaleProbe::create(['amount' => '42.1500', 'location_lat' => '40.740352'])->id;
        $model = ScaleProbe::findOrFail($id);

        ChangeWriter::assign($model, ['amount' => 42.15, 'location_lat' => 40.740352], self::SCALES);
        $this->assertFalse($model->isDirty());

        ChangeWriter::assign($model, ['amount' => '42.15004'], self::SCALES);
        $this->assertFalse($model->isDirty(), 'the fifth decimal of an amount is below scale four');
    }

    #[Test]
    public function decimals_differ_honours_each_keys_scale_and_the_list_form(): void
    {
        $id = ScaleProbe::create(['amount' => '42.1500', 'location_lat' => '40.740352'])->id;
        $model = ScaleProbe::findOrFail($id);

        $this->assertFalse(ChangeWriter::decimalsDiffer($model, ['location_lat' => '40.7403520'], ['location_lat' => 6]));
        $this->assertTrue(ChangeWriter::decimalsDiffer($model, ['location_lat' => '40.740353'], ['location_lat' => 6]));
        $this->assertFalse(ChangeWriter::decimalsDiffer($model, ['amount' => 42.15], ['amount']));
        $this->assertTrue(ChangeWriter::decimalsDiffer($model, ['amount' => 42.16], ['amount']));
    }
}

class ScaleProbe extends Model
{
    protected $table = 'scale_probes';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'amount'       => PlainDecimalCast::class.':4',
        'location_lat' => PlainDecimalCast::class.':6',
        'location_lon' => PlainDecimalCast::class.':6',
    ];
}
