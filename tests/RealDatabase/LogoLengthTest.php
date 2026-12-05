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
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\RunsLogoJobs;
use Tests\Support\Fixtures\PlaidResponses;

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
    use MakesHealthLinks, RunsLogoJobs;

    protected array $seedTables = ['plaid_merchant_logos', 'plaid_logo_images', 'plaid_institution_logos', 'plaid_transactions', 'plaid_institutions', 'plaid_item_health_polls', 'plaid_institution_polls', 'jobs', 'failed_jobs'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->configureLogoQueue($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createLogoQueueTables();
    }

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

    // ---------------------------------------------------------------- through the job (T040)

    #[Test]
    public function a_512_character_multibyte_address_is_stored_whole_and_fetched_by_the_real_job(): void
    {
        $this->assertReady();
        $cdn = $this->startCdn();

        $url = 'https://logos.stand-in.test/'.str_repeat('é', 484);
        $this->assertSame(512, mb_strlen($url, 'UTF-8'), 'premise: 512 characters');
        $this->peerTransaction((string) Str::uuid(), $url);

        for ($i = 0; $i < 3; $i++) {
            $this->tendAndWork();
        }

        $row = DB::table('plaid_merchant_logos')->first();
        $this->assertNotNull($row, 'discovery made a row for the 512-character address');
        $this->assertSame($url, $row->url, 'the address is stored whole, never cut');
        $this->assertSame('stored', $row->status, 'and the job fetched it');
        $this->assertSame(1, $cdn->requestCount());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function every_failure_code_the_real_job_writes_fits_its_column_under_strict_mode(): void
    {
        $this->assertReady();
        config(['plaid-integration.logo_fetch_seconds' => 2, 'plaid-integration.logo_connect_seconds' => 1]);
        $cdn = $this->startCdn(['private.stand-in.test' => ['10.0.0.5'], 'gone.stand-in.test' => []]);
        $host = 'logos.stand-in.test';

        $cdn->script('/s404', ['mode' => 'status', 'status' => 404]);
        $cdn->script('/s410', ['mode' => 'status', 'status' => 410]);
        $cdn->script('/s429', ['mode' => 'status', 'status' => 429]);
        $cdn->script('/s599', ['mode' => 'status', 'status' => 599]);
        $cdn->script('/s403', ['mode' => 'status', 'status' => 403]);
        $cdn->script('/svg', ['mode' => 'svg']);
        $cdn->script('/html', ['mode' => 'html']);
        $cdn->script('/gzip', ['mode' => 'gzip']);
        $cdn->script('/corrupt', ['mode' => 'corrupt']);
        $cdn->script('/bigdim', ['mode' => 'big_dimensions']);
        $cdn->script('/big', ['mode' => 'oversized_with_length']);
        $cdn->script('/slow', ['mode' => 'sleep_past_timeout', 'seconds' => 8]);
        $cdn->script('/private', ['mode' => 'redirect', 'location' => 'https://private.stand-in.test/x.png']);
        $cdn->script('/r1', ['mode' => 'redirect', 'location' => "https://{$host}/r2"]);
        $cdn->script('/r2', ['mode' => 'redirect', 'location' => "https://{$host}/r3"]);
        $cdn->script('/r3', ['mode' => 'redirect', 'location' => "https://{$host}/r4"]);
        $cdn->script('/r4', ['mode' => 'redirect', 'location' => "https://{$host}/r5"]);

        $expected = [
            "https://{$host}/s404"    => ['refused', 'not_found', 404],
            "https://{$host}/s410"    => ['refused', 'not_found', 410],
            "https://{$host}/s429"    => ['retrying', 'http_error', 429],
            "https://{$host}/s599"    => ['retrying', 'http_error', 599],
            "https://{$host}/s403"    => ['refused', 'http_error', 403],
            "https://{$host}/svg"     => ['refused', 'unsupported_format', null],
            "https://{$host}/html"    => ['refused', 'unsupported_format', null],
            "https://{$host}/gzip"    => ['refused', 'not_an_image', null],
            "https://{$host}/corrupt" => ['refused', 'corrupt', null],
            "https://{$host}/bigdim"  => ['refused', 'too_large_dimensions', null],
            "https://{$host}/big"     => ['refused', 'too_large', null],
            "https://{$host}/slow"    => ['retrying', 'timeout', null],
            "https://{$host}/private" => ['refused', 'redirect_refused', null],
            "https://{$host}/r1"      => ['refused', 'too_many_redirects', null],
            'https://127.0.0.1/x'     => ['refused', 'address_refused', null],
            'https://untrusted.stand-in.test/tls' => ['retrying', 'tls_failed', null],
            'https://gone.stand-in.test/nowhere'  => ['retrying', 'unreachable', null],
        ];

        $userId = (string) Str::uuid();
        foreach (array_keys($expected) as $address) {
            $this->peerTransaction($userId, $address);
        }

        for ($i = 0; $i < count($expected) + 3; $i++) {
            $this->travel(1)->minutes();
            $this->tendAndWork();
        }

        foreach ($expected as $address => [$status, $failure, $http]) {
            $row = DB::table('plaid_merchant_logos')->where('url', $address)->first();
            $this->assertNotNull($row, "a row for {$address}");
            $this->assertSame($status, $row->status, $address);
            $this->assertSame($failure, $row->failure, $address);
            $this->assertSame($http, $row->http_status === null ? null : (int) $row->http_status, $address);
            $this->assertLessThanOrEqual(32, strlen((string) $row->failure));
        }
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'strict mode refused no write: no job failed');

        // `gave_up` is written by the command itself.
        $this->merchant('https://logos.stand-in.test/exhausted', ['status' => 'retrying', 'attempts' => 5, 'failure' => 'timeout', 'next_attempt_at' => now()->subHour(), 'last_attempt_at' => now()->subDay()]);
        $this->peerTransaction($userId, 'https://logos.stand-in.test/exhausted');
        $this->tendAndWork();
        $this->assertSame('gave_up', DB::table('plaid_merchant_logos')->where('url', 'https://logos.stand-in.test/exhausted')->value('failure'));
    }

    /** A noise picture: PNG cannot shrink it, so its size is set by its dimensions. */
    private function noisePng(int $width, int $height): string
    {
        mt_srand(141);
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    #[Test]
    public function a_near_maximum_institution_logo_goes_through_the_real_health_check_and_is_stored_whole_under_strict_mode(): void
    {
        $this->assertReady();

        $png = $this->noisePng(340, 256);
        $base64 = base64_encode($png);
        $this->assertLessThanOrEqual(349528, strlen($base64), 'premise: within the answer limit');
        $this->assertGreaterThan(349000, strlen($base64), 'premise: within 1% of it');
        $this->assertLessThanOrEqual(262144, strlen($png), 'premise: within the picture limit');

        $this->ownerWithKeys();
        $this->makeLink('big', 'ins_big');
        $log = sys_get_temp_dir().'/plaid-logo-length-'.bin2hex(random_bytes(4)).'.log';
        $this->scriptCountingPlaid($log, fn (array $body) => PlaidResponses::itemGet(null, null, null, 'ins_big'),
            fn (array $body) => PlaidResponses::institution('ins_big', logo: $base64));

        try {
            $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('plaid:check-health'), 'every write succeeded on strict MariaDB');
        } finally {
            @unlink($log);
        }

        $row = DB::table('plaid_institution_logos')->where('user_id', $this->userId)->first();
        $this->assertNotNull($row, 'the logo was stored on strict MariaDB');
        $stored = (string) $row->data;
        $this->assertGreaterThan(300000, strlen($stored), 'a near-maximum picture is stored whole, not cut to a text column');
        $this->assertLessThanOrEqual(349528, strlen($stored));
        $bytes = base64_decode($stored, true);
        $this->assertNotFalse($bytes, 'strict base64 round trip');
        $this->assertSame((int) $row->byte_size, strlen($bytes));
        $this->assertSame($row->content_sha256, hash('sha256', $bytes));
        $this->assertNotNull(DB::table('plaid_institutions')->where('institution_id', 'ins_big')->first(), 'and the institution write succeeded');
    }

    #[Test]
    public function a_65_character_institution_id_skips_the_logo_without_failing_the_institution_write(): void
    {
        $this->assertReady();

        $userId = (string) \Illuminate\Support\Str::uuid();
        $longId = str_repeat('i', 65);
        $png = base64_encode($this->noisePng(8, 8));

        $threw = null;
        try {
            $this->app->make(\ClarionApp\PlaidIntegration\Sync\HealthWriter::class)
                ->institution($userId, $longId, PlaidResponses::institution($longId, logo: $png));
        } catch (\Throwable $e) {
            $threw = get_class($e).': '.strtok($e->getMessage(), "\n");
        }

        $this->assertNull($threw, 'the institution write did not fail');
        $this->assertSame(1, DB::table('plaid_institutions')->where('user_id', $userId)->count(), 'the institution row is stored (its id cut to the column)');
        $this->assertSame(0, DB::table('plaid_institution_logos')->where('user_id', $userId)->count(), 'the logo is skipped, not stored under a cut id');
    }
}
