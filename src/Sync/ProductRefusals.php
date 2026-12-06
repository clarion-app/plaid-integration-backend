<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
     * Upsert the refusal. The row is inserted first (INSERT IGNORE on the
     * unique user, fingerprint, product) and only then locked, so two clicks
     * never take a gap lock on a row that does not exist yet. Call it with no
     * other lock held.
     */
    public static function remember(string $userId, string $fingerprint, string $product, ?string $errorCode, Carbon $now): void
    {
        $retryAt = $now->copy()->addHours((int) config('plaid-integration.liabilities_plan_unavailable_hours', 24))->addSecond();
        $values = [
            'retry_at'        => $retryAt,
            'last_error_code' => $errorCode === null ? null : mb_substr($errorCode, 0, 64),
        ];

        DB::transaction(function () use ($userId, $fingerprint, $product, $values, $now) {
            PlaidProductRefusal::insertOrIgnore([[
                'id'              => (string) Str::uuid(),
                'user_id'         => $userId,
                'key_fingerprint' => mb_substr($fingerprint, 0, 64),
                'product'         => mb_substr($product, 0, 32),
                'created_at'      => $now,
                'updated_at'      => $now,
            ] + $values]);

            $row = PlaidProductRefusal::where('user_id', $userId)
                ->where('key_fingerprint', $fingerprint)
                ->where('product', $product)
                ->lockForUpdate()
                ->firstOrFail();
            $row->forceFill($values)->save();
        });
    }
}
