<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rows a test writes straight into the tables, for the cases the download
 * cannot produce: a transaction a peer node replicated (any address, or a
 * soft-deleted one), and a merchant logo row with a chosen id and state so
 * the claim order is the one the test needs.
 *
 * For a Tests\TestCase. Journeys that start from a download use
 * LinksInstitutions instead.
 */
trait SeedsLogoRows
{
    private int $logoRowCounter = 0;

    /** A transaction row as another node's bridge block leaves it. Returns its id. */
    protected function peerTransaction(string $userId, ?string $logoUrl, bool $deleted = false): string
    {
        $id = (string) Str::uuid();
        $now = now()->toDateTimeString();

        DB::table('plaid_transactions')->insert([
            'id'                   => $id,
            'user_id'              => $userId,
            'plaid_account_id'     => (string) Str::uuid(),
            'plaid_transaction_id' => 'peer-'.Str::random(12),
            'date'                 => '2026-12-01',
            'name'                 => 'Peer purchase',
            'amount'               => '12.5000',
            'currency_is_official' => 1,
            'pending'              => 0,
            'logo_url'             => $logoUrl,
            'created_at'           => $now,
            'updated_at'           => $now,
            'deleted_at'           => $deleted ? $now : null,
        ]);

        return $id;
    }

    /**
     * A merchant logo row with an id that sorts in creation order, so "then
     * id" in the claim order is the order the test made them in.
     *
     * @return string the row id
     */
    protected function merchantRow(string $url, array $attributes = []): string
    {
        $id = sprintf('00000000-0000-4000-8000-%012d', ++$this->logoRowCounter);
        $now = now()->toDateTimeString();

        DB::table('plaid_merchant_logos')->insert(array_merge([
            'id'         => $id,
            'url'        => $url,
            'status'     => 'pending',
            'attempts'   => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $attributes));

        return $id;
    }

    /** The merchant logo row of an address, or null. */
    protected function logoRow(string $url): ?object
    {
        return DB::table('plaid_merchant_logos')->where('url', $url)->first();
    }

    /** @return array<string, object> the merchant rows keyed by address */
    protected function logoRowsByUrl(): array
    {
        return DB::table('plaid_merchant_logos')->get()->keyBy('url')->all();
    }
}
