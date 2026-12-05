<?php

namespace ClarionApp\PlaidIntegration\Logos;

use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps an institution's logo from the daily institution check
 * (contracts/logo-pipeline.md §Institution logo, research R11). It never
 * throws and never removes a logo because of a bad answer; it logs codes
 * only, never the picture or any answer text.
 */
class InstitutionLogoWriter
{
    /** The base64 length of the largest accepted picture (262,144 bytes). */
    private const MAX_BASE64_LENGTH = 349528;

    /** @param array<string, mixed> $response the /institutions/get_by_id answer */
    public function keep(string $userId, string $institutionId, array $response): void
    {
        try {
            $this->write($userId, $institutionId, $response);
        } catch (Throwable) {
            self::note(LogoFailure::INTERRUPTED);
        }
    }

    private function write(string $userId, string $institutionId, array $response): void
    {
        if (preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $institutionId) !== 1) {
            self::note('institution_id_invalid');

            return;
        }

        $logo = is_array($response['institution'] ?? null) ? ($response['institution']['logo'] ?? null) : null;
        if (!is_string($logo) || $logo === '') {
            self::note('no_logo');

            return;
        }
        if (strlen($logo) > self::MAX_BASE64_LENGTH) {
            self::note(LogoFailure::TOO_LARGE);

            return;
        }
        $bytes = base64_decode($logo, true);
        if ($bytes === false || $bytes === '') {
            self::note(LogoFailure::CORRUPT);

            return;
        }

        $vetted = (new ImageVetter())->vet($bytes);
        if ($vetted instanceof LogoFailure) {
            self::note($vetted->code);

            return;
        }

        $id = DeterministicId::institutionLogo($userId, $institutionId);
        $existing = PlaidInstitutionLogo::withTrashed()->find($id);
        if ($existing !== null && !$existing->trashed() && $existing->content_sha256 === $vetted->sha256 && (string) $existing->data !== '') {
            return;
        }

        try {
            DB::transaction(function () use ($id, $userId, $institutionId, $vetted, $existing) {
                $row = PlaidInstitutionLogo::withTrashed()->whereKey($id)->lockForUpdate()->first();
                if ($row !== null && !$row->trashed() && $row->content_sha256 === $vetted->sha256 && (string) $row->data !== '') {
                    return;
                }

                $size = strlen($vetted->bytes);
                $others = (int) DB::table('plaid_institution_logos')
                    ->whereNull('deleted_at')
                    ->where('id', '!=', $id)
                    ->sum('byte_size');
                if ($others + $size > (int) config('plaid-integration.logo_institution_reserve_bytes')) {
                    self::note(LogoFailure::STORAGE_FULL);

                    return;
                }

                if ($row === null) {
                    $row = new PlaidInstitutionLogo();
                    $row->id = $id;
                    $row->user_id = $userId;
                    $row->institution_id = $institutionId;
                } elseif ($row->trashed()) {
                    // Not restore(): that saves (and publishes) the emptied row
                    // first. The one save below restores and rewrites together.
                    $row->deleted_at = null;
                }

                $row->served_id = (string) Str::uuid();
                $row->content_sha256 = $vetted->sha256;
                $row->format = $vetted->format;
                $row->width = $vetted->width;
                $row->height = $vetted->height;
                $row->byte_size = $size;
                $row->data = base64_encode($vetted->bytes);
                $row->save();
            });
        } catch (Throwable) {
            self::note(LogoFailure::INTERRUPTED);
        }
    }

    private static function note(string $code): void
    {
        try {
            Log::info('plaid-integration: institution logo not kept', ['code' => $code]);
        } catch (Throwable) {
        }
    }
}
