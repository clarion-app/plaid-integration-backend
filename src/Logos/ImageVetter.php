<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * Decides whether downloaded bytes are an acceptable picture and returns the
 * re-encoded copy that is stored (research R5). The original bytes are never
 * kept, so a polyglot or EXIF data cannot survive.
 */
final class ImageVetter
{
    public function vet(string $bytes): VettedImage|LogoFailure
    {
        $maxBytes = (int) config('plaid-integration.logo_max_bytes', 262144);
        $maxDimension = (int) config('plaid-integration.logo_max_dimension', 1024);

        if (strlen($bytes) > $maxBytes) {
            return LogoFailure::tooLarge();
        }

        $sniffed = $this->sniff($bytes);
        if ($sniffed instanceof LogoFailure) {
            return $sniffed;
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info[2] ?? null) !== $sniffed['type']) {
            return LogoFailure::corrupt();
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width < 1 || $height < 1) {
            return LogoFailure::corrupt();
        }
        if ($width > $maxDimension || $height > $maxDimension) {
            return LogoFailure::tooLargeDimensions();
        }

        $image = $this->decode($bytes);
        if ($image === null || imagesx($image) !== $width || imagesy($image) !== $height) {
            return LogoFailure::corrupt();
        }

        $format = $sniffed['output'];
        ob_start();
        try {
            $ok = match ($format) {
                'jpeg' => imagejpeg($image, null, 90),
                'webp' => imagewebp($image, null, 90),
                default => $this->png($image, $this->hasAlpha($bytes)),
            };
        } finally {
            $out = (string) ob_get_clean();
        }
        if (!$ok || $out === '') {
            return LogoFailure::corrupt();
        }
        if (strlen($out) > $maxBytes) {
            return LogoFailure::tooLarge();
        }

        return new VettedImage($out, $format, $width, $height, hash('sha256', $out));
    }

    /**
     * Whether a PNG source can carry transparency. Saving the alpha channel of
     * an opaque RGB or grey picture would add a byte per pixel, so a near-limit
     * picture would grow past the size limit on re-encoding. Other sources
     * (GIF, palette PNG) keep it.
     */
    private function hasAlpha(string $bytes): bool
    {
        if (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || strlen($bytes) < 26) {
            return true;
        }

        return !in_array(ord($bytes[25]), [0, 2], true);
    }

    private function png(\GdImage $image, bool $alpha = true): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, $alpha);

        return imagepng($image);
    }

    private function decode(string $bytes): ?\GdImage
    {
        set_error_handler(static fn () => true);
        try {
            $image = imagecreatefromstring($bytes);
        } catch (\Throwable) {
            $image = false;
        } finally {
            restore_error_handler();
        }

        return $image instanceof \GdImage ? $image : null;
    }

    /** @return array{type: int, output: string}|LogoFailure */
    private function sniff(string $bytes): array|LogoFailure
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return ['type' => IMAGETYPE_PNG, 'output' => 'png'];
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return ['type' => IMAGETYPE_JPEG, 'output' => 'jpeg'];
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return ['type' => IMAGETYPE_GIF, 'output' => 'png'];
        }
        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return ['type' => IMAGETYPE_WEBP, 'output' => 'webp'];
        }

        // Recognisable but unsupported: SVG, HTML, ICO, BMP, AVIF. Anything else carries no image signature.
        $head = ltrim(substr($bytes, 0, 512), "\xEF\xBB\xBF \t\r\n");
        if (
            preg_match('/^<(\?xml|svg|!doctype|html|!--|head|body|script)/i', $head) === 1
            || str_starts_with($bytes, "\x00\x00\x01\x00")
            || str_starts_with($bytes, 'BM')
            || (strlen($bytes) >= 12 && substr($bytes, 4, 4) === 'ftyp')
        ) {
            return LogoFailure::unsupportedFormat();
        }

        return LogoFailure::notAnImage();
    }
}
