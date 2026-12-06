<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Support\Carbon;

/**
 * The "not available" memo of an on-demand action (spec 142 R8): one row per
 * link and action. Callers hold the link's sync-state lock; the memo is the
 * next lock in the order (R11). Only BankFetchRequests and
 * RealtimeBalanceWriter write it.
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

    public static function remember(PlaidItem|string $item, string $userId, string $action, array $class, ?string $code, Carbon $now): void
    {
        $itemId = $item instanceof PlaidItem ? $item->id : $item;
        $memo = PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', $action)->lockForUpdate()->first()
            ?? new PlaidActionMemo(['plaid_item_id' => $itemId, 'action' => $action]);
        $memo->forceFill([
            'user_id'         => $userId,
            'kind'            => $class['reason'],
            'message'         => $class['message'],
            'answered_at'     => $now,
            'retry_at'        => $now->copy()->addHours((int) config('plaid-integration.on_demand_unavailable_hours', 24)),
            'last_error_code' => $code,
        ])->save();
    }

    public static function forget(string $itemId, string $action): void
    {
        PlaidActionMemo::where('plaid_item_id', $itemId)->where('action', $action)->delete();
    }
}
