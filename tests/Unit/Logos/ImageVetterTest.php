<?php

namespace Tests\Unit\Logos;

use ClarionApp\PlaidIntegration\Logos\ImageVetter;
use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use ClarionApp\PlaidIntegration\Logos\VettedImage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T007 — what is accepted as an image and how the stored bytes stay inert
 * (research R5, logo-pipeline §Vetting). Every image is generated here with
 * GD, or built byte by byte where GD cannot make it (animated GIF, a header
 * that lies about its size, an EXIF segment).
 */
class ImageVetterTest extends TestCase
{
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertGdIsComplete();
        config([
            'plaid-integration.logo_max_bytes'     => 262144,
            'plaid-integration.logo_max_dimension' => 1024,
        ]);
    }

    private function assertGdIsComplete(): void
    {
        foreach (['imagecreatefromstring', 'imagepng', 'imagejpeg', 'imagewebp', 'imagecreatefromwebp', 'getimagesizefromstring'] as $function) {
            if (!function_exists($function)) {
                $this->fail("ext-gd must provide {$function}() (research R5); this node cannot vet images without it");
            }
        }
    }

    private function vetter(): ImageVetter
    {
        return $this->app->make(ImageVetter::class);
    }

    private function canvas(int $width, int $height, bool $noise = false): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 60, 20));
        if ($noise) {
            mt_srand(141);
            for ($i = 0; $i < $width * $height / 2; $i++) {
                imagesetpixel($image, mt_rand(0, $width - 1), mt_rand(0, $height - 1), imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
            }
        }

        return $image;
    }

    private function png(int $width = 8, int $height = 8, bool $noise = false): string
    {
        ob_start();
        imagepng($this->canvas($width, $height, $noise));

        return (string) ob_get_clean();
    }

    private function jpeg(int $width = 8, int $height = 8): string
    {
        ob_start();
        imagejpeg($this->canvas($width, $height), null, 95);

        return (string) ob_get_clean();
    }

    private function gif(int $width = 8, int $height = 8): string
    {
        ob_start();
        imagegif($this->canvas($width, $height));

        return (string) ob_get_clean();
    }

    private function webp(int $width = 8, int $height = 8): string
    {
        ob_start();
        imagewebp($this->canvas($width, $height), null, 90);

        return (string) ob_get_clean();
    }

    private function assertVetted(mixed $result, string $format, int $width, int $height): VettedImage
    {
        $this->assertInstanceOf(VettedImage::class, $result, $result instanceof LogoFailure ? "refused as {$result->code}" : 'a vetted image');
        $this->assertSame($format, $result->format);
        $this->assertSame($width, $result->width);
        $this->assertSame($height, $result->height);
        $this->assertSame(hash('sha256', $result->bytes), $result->sha256, 'sha256 is of the re-encoded bytes');
        $this->assertLessThanOrEqual(262144, strlen($result->bytes));

        return $result;
    }

    private function assertRefusedAs(mixed $result, string $code): void
    {
        $this->assertInstanceOf(LogoFailure::class, $result, "expected {$code}, got an accepted image");
        $this->assertSame($code, $result->code);
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    // --- accepted formats ------------------------------------------------------------------

    #[Test]
    public function gd_has_every_function_the_vetter_needs(): void
    {
        $this->assertGdIsComplete();
        $this->assertNotSame(0, imagetypes() & IMG_WEBP, 'GD is built with WebP');
        $this->assertNotSame(0, imagetypes() & IMG_GIF, 'GD is built with GIF');
    }

    #[Test]
    public function a_png_is_accepted_and_re_encoded_as_png(): void
    {
        $vetted = $this->assertVetted($this->vetter()->vet($this->png(16, 12)), 'png', 16, 12);

        $this->assertStringStartsWith(self::PNG_SIGNATURE, $vetted->bytes);
        $this->assertSame('image/png', getimagesizefromstring($vetted->bytes)['mime']);
    }

    #[Test]
    public function a_jpeg_is_accepted_and_re_encoded_as_jpeg(): void
    {
        $vetted = $this->assertVetted($this->vetter()->vet($this->jpeg(20, 10)), 'jpeg', 20, 10);

        $this->assertStringStartsWith("\xFF\xD8\xFF", $vetted->bytes);
        $this->assertSame('image/jpeg', getimagesizefromstring($vetted->bytes)['mime']);
    }

    #[Test]
    public function a_gif_becomes_a_png(): void
    {
        $vetted = $this->assertVetted($this->vetter()->vet($this->gif(9, 7)), 'png', 9, 7);

        $this->assertStringStartsWith(self::PNG_SIGNATURE, $vetted->bytes);
    }

    #[Test]
    public function an_animated_gif_keeps_only_its_first_frame_as_a_png(): void
    {
        $frame = "\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        $control = "\x21\xF9\x04\x00\x0A\x00\x00\x00";
        $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
        $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xFF\xFF\xFF\x00\x00\x00".$loop.$control.$frame.$control.$frame."\x3B";
        $this->assertSame(2, substr_count($gif, $frame), 'premise: two frames');

        $vetted = $this->assertVetted($this->vetter()->vet($gif), 'png', 1, 1);

        $this->assertStringStartsWith(self::PNG_SIGNATURE, $vetted->bytes);
        $this->assertStringNotContainsString('NETSCAPE', $vetted->bytes);
    }

    #[Test]
    public function a_webp_is_accepted_and_stays_webp(): void
    {
        $vetted = $this->assertVetted($this->vetter()->vet($this->webp(12, 12)), 'webp', 12, 12);

        $this->assertSame('RIFF', substr($vetted->bytes, 0, 4));
        $this->assertSame('WEBP', substr($vetted->bytes, 8, 4));
    }

    // --- limits ---------------------------------------------------------------------------

    #[Test]
    public function a_1024_by_1024_image_is_accepted_and_1025_is_refused(): void
    {
        $this->assertVetted($this->vetter()->vet($this->png(1024, 1024)), 'png', 1024, 1024);

        $this->assertRefusedAs($this->vetter()->vet($this->png(1025, 1025)), 'too_large_dimensions');
        $this->assertRefusedAs($this->vetter()->vet($this->png(1025, 8)), 'too_large_dimensions');
        $this->assertRefusedAs($this->vetter()->vet($this->png(8, 1025)), 'too_large_dimensions');
    }

    #[Test]
    public function exactly_262144_bytes_are_accepted_and_262145_are_refused_as_too_large(): void
    {
        $png = $this->png(8, 8);
        // Bytes after IEND are ignored by every decoder, so the picture stays valid at any length.
        $exact = $png.str_repeat("\0", 262144 - strlen($png));
        $over = $exact."\0";
        $this->assertSame(262144, strlen($exact));

        $this->assertVetted($this->vetter()->vet($exact), 'png', 8, 8);
        $this->assertRefusedAs($this->vetter()->vet($over), 'too_large');
    }

    #[Test]
    public function a_small_png_header_declaring_sixty_thousand_pixels_a_side_is_refused_without_being_decoded(): void
    {
        $header = self::PNG_SIGNATURE
            .$this->chunk('IHDR', pack('NNCCCCC', 60000, 60000, 8, 2, 0, 0, 0))
            .$this->chunk('IEND', '');
        $this->assertLessThan(100, strlen($header));

        $this->assertRefusedAs($this->vetter()->vet($header), 'too_large_dimensions');
    }

    // --- refused content ------------------------------------------------------------------

    #[Test]
    public function svg_and_ico_are_unsupported_formats(): void
    {
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>';
        $ico = "\x00\x00\x01\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00".str_repeat("\x00", 64);

        $this->assertRefusedAs($this->vetter()->vet($svg), 'unsupported_format');
        $this->assertRefusedAs($this->vetter()->vet($ico), 'unsupported_format');
    }

    #[Test]
    public function html_is_an_unsupported_format(): void
    {
        $this->assertRefusedAs(
            $this->vetter()->vet('<!DOCTYPE html><html><body><script>alert(1)</script></body></html>'),
            'unsupported_format',
        );
    }

    #[Test]
    public function bytes_with_no_image_signature_at_all_are_not_an_image(): void
    {
        $this->assertRefusedAs($this->vetter()->vet('just some text, no signature'), 'not_an_image');
    }

    #[Test]
    public function a_truncated_png_is_corrupt(): void
    {
        $png = $this->png(64, 64, true);
        $truncated = substr($png, 0, intdiv(strlen($png), 2));
        $this->assertGreaterThan(500, strlen($truncated), 'premise: a header and some data survive');

        $this->assertRefusedAs($this->vetter()->vet($truncated), 'corrupt');
    }

    // --- inertness ------------------------------------------------------------------------

    #[Test]
    public function a_png_with_html_appended_is_re_encoded_and_the_output_holds_none_of_it(): void
    {
        $polyglot = $this->png(8, 8).'<html><script>alert("polyglot")</script></html>';
        $this->assertStringContainsString('<html', $polyglot);

        $vetted = $this->assertVetted($this->vetter()->vet($polyglot), 'png', 8, 8);

        $this->assertStringNotContainsString('<html', $vetted->bytes);
        $this->assertStringNotContainsString('<script', $vetted->bytes);
        $this->assertStringNotContainsString('polyglot', $vetted->bytes);
    }

    #[Test]
    public function exif_data_in_a_jpeg_is_gone_after_re_encoding(): void
    {
        $jpeg = $this->jpeg(16, 16);
        $payload = "Exif\0\0GPS-SENTINEL-48.8584N-2.2945E";
        $withExif = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', 2 + strlen($payload)).$payload.substr($jpeg, 2);
        $this->assertStringContainsString('GPS-SENTINEL', $withExif, 'premise: the input carries the marker');
        $this->assertSame(16, getimagesizefromstring($withExif)[0], 'premise: the input is still a readable JPEG');

        $vetted = $this->assertVetted($this->vetter()->vet($withExif), 'jpeg', 16, 16);

        $this->assertStringNotContainsString('GPS-SENTINEL', $vetted->bytes);
        $this->assertStringNotContainsString('Exif', $vetted->bytes);
    }

    #[Test]
    public function the_sha256_is_of_the_re_encoded_bytes_and_equal_pictures_hash_equal(): void
    {
        $png = $this->png(10, 10);
        $first = $this->vetter()->vet($png);
        $second = $this->vetter()->vet($png.str_repeat("\0", 50)); // same picture, different original bytes

        $this->assertInstanceOf(VettedImage::class, $first);
        $this->assertInstanceOf(VettedImage::class, $second);
        $this->assertSame($first->sha256, $second->sha256, 'content, not the original bytes, decides the hash');
        $this->assertNotSame(hash('sha256', $png.str_repeat("\0", 50)), $second->sha256);
    }
}
