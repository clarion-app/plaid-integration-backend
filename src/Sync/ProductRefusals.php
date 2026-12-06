<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * This node's memory that an owner's Plaid keys lack a product, learned when
 * /link/token/create refused it. A refusal belongs to one key fingerprint, so
 * saving different keys makes it inapplicable without deleting anything.
 */
class ProductRefusals
{
    /** The refusal still in force for these keys and this product, or null. */
    public static function live(string $userId, ?string $fingerprint, string $product, Carbon $now): ?PlaidProductRefusal
    {
        if ($fingerprint === null) {
            return null;
        }

        $row = PlaidProductRefusal::where('user_id', $userId)
            ->where('key_fingerprint', $fingerprint)
            ->where('product', $product)
            ->first();

        if ($row === null || $row->retry_at === null || $row->retry_at->getTimestamp() <= $now->getTimestamp()) {
            return null;
        }

        return $row;
    }

    /**
     * Upsert the refusal in ONE statement (INSERT ... ON DUPLICATE KEY UPDATE
     * on the unique user, fingerprint, product). No link's sync-state lock
     * serialises this row's writers: two of one owner's requests (two tabs,
     * or two links' consent starts) can write it at once. Insert-then-lock
     * would deadlock them when the row already exists, because each INSERT
     * IGNORE takes a shared lock on it and each FOR UPDATE then waits for the
     * other's. The single upsert takes the row's exclusive lock at once, so
     * the second writer only waits. No row that does not exist is ever locked.
     */
    public static function remember(string $userId, string $fingerprint, string $product, ?string $errorCode, Carbon $now): void
    {
        $retryAt = $now->copy()->addHours(OnDemandCatalog::productMemoHours($product, OnDemandCatalog::REASON_PLAN))->addSecond();

        PlaidProductRefusal::query()->upsert(
            [[
                'id'              => (string) Str::uuid(),
                'user_id'         => $userId,
                'key_fingerprint' => mb_substr($fingerprint, 0, 64),
                'product'         => mb_substr($product, 0, 32),
                'retry_at'        => $retryAt,
                'last_error_code' => $errorCode === null ? null : mb_substr($errorCode, 0, 64),
                'created_at'      => $now,
                'updated_at'      => $now,
            ]],
            ['user_id', 'key_fingerprint', 'product'],
            ['retry_at', 'last_error_code', 'updated_at'],
        );
    }
}
