<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Models\PlaidLogoImage;
use ClarionApp\PlaidIntegration\Models\PlaidMerchantLogo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Text and blob bounds of the logo tables on the production engine (data-model
 * §7, CLAUDE.md length rule). SQLite never enforces a length; strict MariaDB
 * refuses an over-long string and a plain BLOB, so only a real save proves the
 * columns hold what the code writes.
 *
 * This is the model half: values are written straight through the models.
 * T040 extends it with the values the real job writes.
 */
#[Group('real-db')]
class LogoLengthTest extends RealDatabaseTestCase
{
    protected array $seedTables = ['plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos', 'jobs', 'failed_jobs'];

    private function merchant(string $url, array $attributes = []): PlaidMerchantLogo
    {
        $logo = new PlaidMerchantLogo();
        $logo->forceFill(array_merge(['url' => $url, 'status' => 'pending', 'attempts' => 0], $attributes))->save();

        return $logo;
    }

    #[Test]
    public function a_512_character_multibyte_address_is_stored_whole(): void
    {
        $this->assertReady();

        $url = 'https://logos.example/'.str_repeat('é', 490);
        $this->assertSame(512, mb_strlen($url, 'UTF-8'), 'premise: 512 characters, 1,002 bytes');

        $this->merchant($url);

        $stored = (string) DB::table('plaid_merchant_logos')->value('url');
        $this->assertSame(512, mb_strlen($stored, 'UTF-8'));
        $this->assertSame($url, $stored, 'an address is stored whole, never cut');
    }

    #[Test]
    public function every_failure_code_fits_the_failure_column(): void
    {
        $this->assertReady();

        $codes = LogoFailure::codes();
        $this->assertCount(16, $codes, 'the whole catalogue is exercised');

        foreach ($codes as $i => $code) {
            $this->merchant('https://logos.example/code-'.$i, ['status' => 'refused', 'attempts' => 1, 'failure' => $code, 'http_status' => 599]);
        }

        $stored = DB::table('plaid_merchant_logos')->orderBy('url')->pluck('failure')->all();
        $this->assertEqualsCanonicalizing($codes, $stored, 'every code is stored whole');
        $this->assertSame(599, (int) DB::table('plaid_merchant_logos')->max('http_status'), 'the widest HTTP status fits');
    }

    #[Test]
    public function a_65_character_institution_id_written_through_the_model_is_cut_to_64(): void
    {
        $this->assertReady();

        $userId = (string) Str::uuid();
        $logo = new PlaidInstitutionLogo();
        $logo->forceFill([
            'id'             => (string) Str::uuid(),
            'user_id'        => $userId,
            'institution_id' => str_repeat('i', 65),
            'served_id'      => (string) Str::uuid(),
            'content_sha256' => str_repeat('a', 64),
            'format'         => 'png',
            'width'          => 8,
            'height'         => 8,
            'byte_size'      => 3,
            'data'           => 'AAAA',
        ])->save();

        $this->assertSame(str_repeat('i', 64), DB::table('plaid_institution_logos')->where('user_id', $userId)->value('institution_id'),
            'the model cut is a backstop; InstitutionLogoWriter skips such a logo (T078)');
    }

    #[Test]
    public function an_institution_logo_of_349528_base64_characters_is_stored_whole(): void
    {
        $this->assertReady();

        $base64 = str_repeat('QUJD', intdiv(349528, 4));
        $this->assertSame(349528, strlen($base64));

        $userId = (string) Str::uuid();
        $logo = new PlaidInstitutionLogo();
        $logo->forceFill([
            'id'             => (string) Str::uuid(),
            'user_id'        => $userId,
            'institution_id' => 'ins_big_logo',
            'served_id'      => (string) Str::uuid(),
            'content_sha256' => hash('sha256', 'big'),
            'format'         => 'png',
            'width'          => 1024,
            'height'         => 1024,
            'byte_size'      => 262144,
            'data'           => $base64,
        ])->save();

        $stored = (string) DB::table('plaid_institution_logos')->where('user_id', $userId)->value('data');
        $this->assertSame(349528, strlen($stored));
        $this->assertSame(hash('sha256', $base64), hash('sha256', $stored));
    }

    #[Test]
    public function a_262144_byte_image_round_trips_through_the_model_with_the_same_sha256(): void
    {
        $this->assertReady();

        $bytes = random_bytes(262144);
        $image = new PlaidLogoImage();
        $image->forceFill([
            'content_sha256' => hash('sha256', $bytes),
            'format'         => 'png',
            'width'          => 1024,
            'height'         => 1024,
            'byte_size'      => 262144,
            'data'           => $bytes,
        ])->save();

        $row = DB::selectOne('SELECT LENGTH(data) AS n, SHA2(data, 256) AS h FROM plaid_logo_images WHERE id = ?', [$image->id]);
        $this->assertSame(262144, (int) $row->n, 'a plain BLOB would have refused the write');
        $this->assertSame(hash('sha256', $bytes), $row->h);
        $this->assertSame(hash('sha256', $bytes), hash('sha256', (string) PlaidLogoImage::findOrFail($image->id)->data));
    }
}
