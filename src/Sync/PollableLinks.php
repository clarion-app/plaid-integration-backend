<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which links this node may poll for connection health: not removed,
 * disconnected or being removed, holding the access token (so a peer never
 * polls), and made with the owner's current keys (the same rule the sweep
 * applies). A link in needs_attention, failed or syncing_history is polled
 * too: a repair-needed link with an expiry is exactly the one whose date
 * matters.
 */
final class PollableLinks
{
    public const STATUSES = [
        PlaidItemSyncState::STATUS_SYNCING_HISTORY,
        PlaidItemSyncState::STATUS_ACTIVE,
        PlaidItemSyncState::STATUS_FAILED,
        PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
    ];

    /** The part of the rule a query can express. Keys and the token are checked by isPollable(). */
    public static function query(): Builder
    {
        return PlaidItem::query()
            ->whereNull('plaid_items.disconnected_at')
            ->whereHas('syncState', fn (Builder $q) => $q->whereIn('status', self::STATUSES))
            ->whereHas('secret');
    }

    /** The whole rule, against the owner's current key fingerprint (null: no keys). */
    public static function isPollable(PlaidItem $item, ?string $fingerprint): bool
    {
        if ($item->disconnected_at !== null || $item->trashed()) {
            return false;
        }

        $status = $item->syncState?->status;
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        $token = $item->secret?->access_token;
        if (!is_string($token) || $token === '') {
            return false;
        }

        return !LinkAvailability::keysChangedAgainst($item, $fingerprint);
    }
}
