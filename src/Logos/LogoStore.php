<?php

namespace ClarionApp\PlaidIntegration\Logos;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The logo store: how many bytes are held, whether a merchant picture still
 * fits, and the one transaction that stores a vetted picture for a claim
 * (research R6, R7; contract §Job 4).
 */
class LogoStore
{
    /** Merchant image bytes plus non-deleted institution logo bytes. */
    public function usage(): int
    {
        $merchant = (int) DB::table('plaid_logo_images')->sum('byte_size');
        $institution = (int) DB::table('plaid_institution_logos')->whereNull('deleted_at')->sum('byte_size');

        return $merchant + $institution;
    }

    /** The one budget formula (data-model §5, contract §tend 4). */
    public function merchantRoomFor(int $bytes): bool
    {
        $ceiling = (int) config('plaid-integration.logo_storage_bytes') - (int) config('plaid-integration.logo_institution_reserve_bytes');

        return $this->usage() + $bytes <= $ceiling;
    }

    /**
     * @return true|false|LogoFailure true: stored; false: the claim no longer
     *         holds the row, nothing was written; LogoFailure: storage_full
     */
    public function storeForClaim(string $rowId, string $token, VettedImage $image): bool|LogoFailure
    {
        return DB::transaction(function () use ($rowId, $token, $image) {
            $row = DB::table('plaid_merchant_logos')->where('id', $rowId)->where('claim_token', $token)->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }

            if (!$this->merchantRoomFor(strlen($image->bytes))) {
                return LogoFailure::storageFull();
            }

            $now = Carbon::now()->toDateTimeString();
            $imageId = null;
            for ($try = 0; $try < 2 && $imageId === null; $try++) {
                DB::table('plaid_logo_images')->insertOrIgnore([
                    'id'             => (string) Str::uuid(),
                    'content_sha256' => $image->sha256,
                    'format'         => $image->format,
                    'width'          => $image->width,
                    'height'         => $image->height,
                    'byte_size'      => strlen($image->bytes),
                    'data'           => $image->bytes,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
                $imageId = DB::table('plaid_logo_images')->where('content_sha256', $image->sha256)->lockForUpdate()->value('id');
            }
            if ($imageId === null) {
                return LogoFailure::interrupted();
            }

            DB::table('plaid_merchant_logos')->where('id', $rowId)->where('claim_token', $token)->update([
                'status'          => 'stored',
                'image_id'        => $imageId,
                'stored_at'       => $now,
                'failure'         => null,
                'http_status'     => null,
                'next_attempt_at' => null,
                'updated_at'      => $now,
            ]);

            return true;
        });
    }
}
