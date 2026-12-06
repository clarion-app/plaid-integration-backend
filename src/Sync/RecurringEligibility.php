<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;

/**
 * Why a link cannot be asked for its recurring streams now (spec 143
 * research R4), first match wins in R4's order. Pure: it reads rows the
 * caller has already locked or loaded and runs no query, so the claim and the
 * screen cannot disagree.
 */
final class RecurringEligibility
{
    public const REMOVED = 'removed';
    public const OTHER_NODE = 'other_node';
    public const PAUSED = 'paused';
    public const WAITING = 'waiting';

    /**
     * @param bool $keysChanged the owner's keys are missing or differ from the link's
     * @param bool $hasSecret   a non-trashed secret row exists on this node
     *
     * @return string|null removed | other_node | paused | waiting, or null when the link may be asked
     */
    public static function refusal(PlaidItem $item, ?PlaidItemSyncState $state, bool $keysChanged, bool $hasSecret): ?string
    {
        // 1. Removed, with its data kept or not.
        if ($item->getAttribute('deleted_at') !== null || $item->getAttribute('disconnected_at') !== null) {
            return self::REMOVED;
        }

        // 2. A peer: no per-node row at all.
        if ($state === null && !$hasSecret) {
            return self::OTHER_NODE;
        }

        // 3. The link cannot download.
        if ($state !== null && in_array($state->status, SyncDispatcher::UNSYNCABLE_STATUSES, true)) {
            return self::PAUSED;
        }

        // 4. The owner's keys are missing or changed.
        if ($keysChanged) {
            return self::PAUSED;
        }

        // 5. A sync state without a token, or a token without a sync state.
        if ($state === null || !$hasSecret) {
            return self::OTHER_NODE;
        }

        // 6. The first history is still downloading.
        if ($state->update_status !== ItemResource::HISTORY_COMPLETE) {
            return self::WAITING;
        }

        return null;
    }
}
