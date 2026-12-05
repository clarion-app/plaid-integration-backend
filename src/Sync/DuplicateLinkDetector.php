<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;

/**
 * Plaid does not deduplicate Items (research R4, FR-005). A new link is a
 * duplicate when the same user already has a live link to the same
 * institution with a stored account of the same mask AND type. Another
 * user's links never count.
 */
class DuplicateLinkDetector
{
    /**
     * @param list<array{mask?: ?string, type?: ?string}> $accounts the accounts Link's onSuccess reported
     * @return string|null the existing link's id
     */
    public function existingLinkId(string $userId, ?string $institutionId, array $accounts): ?string
    {
        if ($institutionId === null || $institutionId === '') {
            return null;
        }

        $pairs = [];
        foreach ($accounts as $account) {
            $mask = $account['mask'] ?? null;
            $type = $account['type'] ?? null;
            if (is_string($mask) && $mask !== '' && is_string($type) && $type !== '') {
                $pairs[] = [$mask, $type];
            }
        }
        if ($pairs === []) {
            return null;
        }

        $itemIds = PlaidItem::where('user_id', $userId)
            ->where('institution_id', $institutionId)
            ->whereNull('disconnected_at')
            ->whereHas('syncState', fn ($q) => $q->whereNotIn('status', [
                PlaidItemSyncState::STATUS_REMOVING,
                PlaidItemSyncState::STATUS_DISCONNECTED,
            ]))
            ->orderBy('created_at')
            ->pluck('id')
            ->all();
        if ($itemIds === []) {
            return null;
        }

        $match = PlaidAccount::where('user_id', $userId)
            ->whereIn('plaid_item_id', $itemIds)
            ->where(function ($q) use ($pairs) {
                foreach ($pairs as [$mask, $type]) {
                    $q->orWhere(fn ($pair) => $pair->where('mask', $mask)->where('type', $type));
                }
            })
            ->first();

        return $match?->plaid_item_id;
    }
}
