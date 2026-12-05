<?php

namespace Tests\Unit\Casts;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T012 — the exact-string cast for decimal(19,4) money (research R7), ported
 * from llm-client's PlainDecimalCast. SQLite gives decimal columns NUMERIC
 * affinity and hands back a PHP float; the cast must restore the exact string
 * at the column's scale and never return a float.
 *
 * llm-client has no dedicated test for its cast; these cases follow its
 * documented contract (get: Decimal::round(Decimal::fromNumeric($v), $scale);
 * set: pass-through, so a float written is normalised on read).
 */
class PlainDecimalCastTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('decimal_cast_probes', function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 19, 4)->nullable();
        });
    }

    #[Test]
    public function sqlite_really_returns_a_float_for_the_raw_column(): void
    {
        // Guards the premise: without it every case below would be vacuous.
        DB::table('decimal_cast_probes')->insert(['amount' => '1234.5600']);

        $this->assertIsFloat(DB::table('decimal_cast_probes')->value('amount'));
    }

    #[Test]
    public function it_reads_a_stored_decimal_as_the_exact_string_at_scale(): void
    {
        $id = DB::table('decimal_cast_probes')->insertGetId(['amount' => '1234.5600']);

        $value = DecimalCastProbe::find($id)->amount;

        $this->assertIsString($value);
        $this->assertSame('1234.5600', $value);
    }

    #[DataProvider('roundTrips')]
    #[Test]
    public function a_written_string_round_trips_exactly(string $written): void
    {
        $probe = DecimalCastProbe::create(['amount' => $written]);

        $read = DecimalCastProbe::find($probe->id)->amount;

        $this->assertIsString($read);
        $this->assertSame($written, $read);
    }

    public static function roundTrips(): array
    {
        return [
            'negative cent'      => ['-0.0100'],
            'positive cent'      => ['0.0100'],
            'four places'        => ['-12345.6789'],
            'zero'               => ['0.0000'],
            'large'              => ['999999999.9999'],
        ];
    }

    #[Test]
    public function a_written_float_is_normalised_to_the_scale_on_read_as_llm_client_does(): void
    {
        $probe = DecimalCastProbe::create(['amount' => 12.5]);

        $read = DecimalCastProbe::find($probe->id)->amount;

        $this->assertIsString($read);
        $this->assertSame('12.5000', $read);
    }

    #[Test]
    public function a_small_value_never_comes_back_in_scientific_notation(): void
    {
        $id = DB::table('decimal_cast_probes')->insertGetId(['amount' => '0.0001']);

        $this->assertSame('0.0001', DecimalCastProbe::find($id)->amount);
    }

    /**
     * T081 (j), reconciliation defect D4: JSON allows a money number in
     * exponent form, and PlaidClient::decode() keeps it as that exact string
     * (e.g. "1234567890123.45678e1"). normalize() is what the syncer and
     * AccountUpdater write, so expanding it through a PHP float would store a
     * rounded amount. It must be expanded digit for digit.
     */
    #[Test]
    #[DataProvider('exponentForms')]
    public function exponent_notation_is_expanded_exactly_without_a_float(string $input, string $expected): void
    {
        $this->assertSame($expected, PlainDecimalCast::normalize($input));
    }

    public static function exponentForms(): array
    {
        return [
            'beyond float precision' => ['1234567890123.45678e1', '12345678901234.5678'],
            'negative, large'        => ['-98765432109876.5432E0', '-98765432109876.5432'],
            'negative exponent'      => ['12345678901234567e-4', '1234567890123.4567'],
            'small'                  => ['1.5e-4', '0.0002'],
            'explicit plus'          => ['4.215E+1', '42.1500'],
        ];
    }

    #[Test]
    public function null_stays_null(): void
    {
        $id = DB::table('decimal_cast_probes')->insertGetId(['amount' => null]);

        $this->assertNull(DecimalCastProbe::find($id)->amount);
    }
}

class DecimalCastProbe extends Model
{
    protected $table = 'decimal_cast_probes';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'amount' => PlainDecimalCast::class.':4',
    ];
}
