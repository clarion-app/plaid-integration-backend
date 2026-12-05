<?php

namespace Tests\Feature\Concerns;

use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Real picture bytes and the rows that hold them, for the tests of
 * GET /logos/{id} (spec 141 T059-T061): GD makes a small valid image in each
 * of the three stored formats, and rows are written the way the pipeline
 * leaves them (a deduplicated picture row; an institution logo row with the
 * data in base64).
 *
 * For a Tests\TestCase.
 */
trait ServesLogos
{
    protected const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    /** @return string the bytes of a 6 x 6 picture */
    protected function pictureBytes(string $format, int $red = 200): string
    {
        $image = imagecreatetruecolor(6, 6);
        imagefill($image, 0, 0, imagecolorallocate($image, $red, 30, 30));
        ob_start();
        match ($format) {
            'png'  => imagepng($image),
            'jpeg' => imagejpeg($image),
            'webp' => imagewebp($image),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    /** A picture row of $bytes; returns its id (the served id of a merchant logo). */
    protected function pictureRow(string $bytes, string $format = 'png'): string
    {
        $id = (string) Str::uuid();
        $now = now()->toDateTimeString();

        DB::table('plaid_logo_images')->insert([
            'id'             => $id,
            'content_sha256' => hash('sha256', $bytes),
            'format'         => $format,
            'width'          => 6,
            'height'         => 6,
            'byte_size'      => strlen($bytes),
            'data'           => $bytes,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        return $id;
    }

    /** An institution logo written through the model; returns it (read ->served_id). */
    protected function institutionPicture(string $userId, string $institutionId, string $bytes, string $format = 'png'): PlaidInstitutionLogo
    {
        $logo = new PlaidInstitutionLogo();
        $logo->forceFill([
            'id'             => DeterministicId::institutionLogo($userId, $institutionId),
            'user_id'        => $userId,
            'institution_id' => $institutionId,
            'served_id'      => (string) Str::uuid(),
            'content_sha256' => hash('sha256', $bytes),
            'format'         => $format,
            'width'          => 6,
            'height'         => 6,
            'byte_size'      => strlen($bytes),
            'data'           => base64_encode($bytes),
        ])->save();

        return $logo;
    }

    /** GET /logos/{id} as $user, asking for a picture. */
    protected function fetchLogo($user, string $id, array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user, 'api')->get($this->api('/logos/'.$id), ['Accept' => 'image/*'] + $headers);
    }

    /**
     * Whether $id is a UUID built from $hex (the first 32 hex digits of a
     * hash) with any version and variant nibble.
     */
    protected function isDerivedFrom(string $id, string $hex): bool
    {
        $a = str_replace('-', '', strtolower($id));
        $b = substr(strtolower($hex), 0, 32);
        if (strlen($a) !== 32 || strlen($b) !== 32) {
            return false;
        }

        // positions 12 (version) and 16 (variant) are not compared
        return substr($a, 0, 12) === substr($b, 0, 12)
            && substr($a, 13, 3) === substr($b, 13, 3)
            && substr($a, 17) === substr($b, 17);
    }
}
