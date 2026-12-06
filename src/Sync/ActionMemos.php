<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The "not available" memo of an on-demand action (spec 142 R8): one row per
 * link and action. Callers hold the link's sync-state lock; the memo is the
 * next lock in the order (R11). Only BankFetchRequests,
 * RealtimeBalanceWriter, RecurringStreamWriter (spec 143), LiabilityWriter
 * and ConsentSteps write it.
 *
 * refusal() locks the memo, which takes a gap lock when the row does not
 * exist. The liability claim and the consent step read the memo plainly
 * instead, behind the sync-state lock that already serialises its writers.
 */
final class ActionMemos
{
    /** Locks the memo row (if any) and returns the 409 body while it is live. */
    public static function refusal(string $itemId, string $action, Carbon $now): ?array
    {
        $memo = PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', $action)->lockForUpdate()->first();
        if ($memo === null || $memo->retry_at === null || !$memo->retry_at->greaterThan($now)) {
            return null;
        }

        return ['error' => 'unavailable', 'message' => $memo->message, 'retry_at' => ItemResource::iso($memo->retry_at)];
    }

    /**
     * Upsert the memo. The row is inserted first (INSERT IGNORE on the unique
     * (plaid_item_id, action)) and only then locked: locking a memo that does
     * not exist yet takes a gap lock in the index, and two links recording a
     * memo into the same gap would then deadlock on their inserts on InnoDB.
     */
    public static function remember(PlaidItem|string $item, string $userId, string $action, array $class, ?string $code, Carbon $now, ?Carbon $retryAt = null): void
    {
        $itemId = $item instanceof PlaidItem ? $item->id : $item;
        $values = [
            'user_id'         => $userId,
            'kind'            => $class['reason'],
            'message'         => mb_substr((string) $class['message'], 0, 255),
            'answered_at'     => $now,
            'retry_at'        => $retryAt ?? $now->copy()->addHours((int) config('plaid-integration.on_demand_unavailable_hours', 24)),
            'last_error_code' => $code === null ? null : mb_substr($code, 0, 64),
        ];

        PlaidActionMemo::insertOrIgnore([[
            'id'            => (string) Str::uuid(),
            'plaid_item_id' => $itemId,
            'action'        => $action,
            'created_at'    => $now,
            'updated_at'    => $now,
        ] + $values]);

        $memo = PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', $action)->lockForUpdate()->firstOrFail();
        $memo->forceFill($values)->save();
    }

    public static function forget(string $itemId, string $action): void
    {
        PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', $action)->delete();
    }
}
