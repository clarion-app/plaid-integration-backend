<?php

namespace Tests\Feature\Concerns;

use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stored bytes a storage or cleanup test sets up straight in the tables: a
 * picture of a chosen size, a merchant row that points at it, and an
 * institution logo written through the model (so the bridge sees it, as it
 * would on the node that writes it).
 *
 * For a Tests\TestCase that also uses SeedsLogoRows (LogoJourneys includes it).
 */
trait StoresLogoBytes
{
    /**
     * A small budget so a few hundred kilobytes fill it: 600,000 in all, 100,000
     * of it the institution reserve, so merchant pictures may use up to 500,000
     * counting the 262,144 one fetch is allowed to add.
     */
    protected function smallBudget(int $total = 600000, int $reserve = 100000): void
    {
        config([
            'plaid-integration.logo_storage_bytes'           => $total,
            'plaid-integration.logo_institution_reserve_bytes' => $reserve,
        ]);
    }

    /** A picture row of exactly $bytes bytes. @return string its id */
    protected function imageRow(int $bytes, ?string $sha = null): string
    {
        $id = (string) Str::uuid();
        $now = now()->toDateTimeString();

        DB::table('plaid_logo_images')->insert([
            'id'             => $id,
            'content_sha256' => $sha ?? hash('sha256', $id),
            'format'         => 'png',
            'width'          => 8,
            'height'         => 8,
            'byte_size'      => $bytes,
            'data'           => str_repeat('x', $bytes),
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        return $id;
    }

    /** A `stored` merchant row for $url pointing at $imageId. @return string the row id */
    protected function storedRow(string $url, string $imageId): string
    {
        return $this->merchantRow($url, [
            'status'          => 'stored',
            'attempts'        => 1,
            'image_id'        => $imageId,
            'last_attempt_at' => now()->toDateTimeString(),
            'stored_at'       => now()->toDateTimeString(),
        ]);
    }

    /** An institution logo of $bytes raw bytes, written through the model. */
    protected function institutionLogoRow(string $userId, string $institutionId, int $bytes = 1000): PlaidInstitutionLogo
    {
        $logo = new PlaidInstitutionLogo();
        $logo->forceFill([
            'id'             => DeterministicId::institutionLogo($userId, $institutionId),
            'user_id'        => $userId,
            'institution_id' => $institutionId,
            'served_id'      => (string) Str::uuid(),
            'content_sha256' => hash('sha256', $userId.$institutionId.$bytes),
            'format'         => 'png',
            'width'          => 8,
            'height'         => 8,
            'byte_size'      => $bytes,
            'data'           => base64_encode(str_repeat('y', min($bytes, 3000))),
        ])->save();

        return $logo;
    }

    /** @return list<string> every institution logo row id, soft-deleted ones included */
    protected function institutionLogoRows(): array
    {
        return PlaidInstitutionLogo::withTrashed()->pluck('institution_id')->sort()->values()->all();
    }
}
