<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * Whether a link may be offered the consent step for a product, and if not,
 * why. Pure. The status view, the link-token start and the completion all
 * read it, so they cannot disagree.
 */
final class ConsentAvailability
{
    public const LINK_UNAVAILABLE = 'link_unavailable';
    public const OTHER_NODE = 'other_node';
    public const KEYS_CHANGED = 'keys_changed';
    public const NEEDS_REPAIR = 'needs_repair';
    public const WAITING = 'waiting';
    public const ALREADY_CONSENTED = 'already_consented';
    public const NO_ACCOUNTS = 'no_accounts';
    public const PRODUCT_UNAVAILABLE = 'product_unavailable';

    /**
     * @param ?PlaidActionMemo $memo             the link's memo for the product's action
     * @param ?Carbon          $grantedAt        `confirmed_at` of the link's latest granted step for the product
     * @param bool             $keysRefusalLive  a live refusal of the product for the owner's keys
     * @param bool             $hasProductAccounts the link has an account the product reports on (ProductAccounts::hasAny())
     * @param ?bool            $institutionOffers the institution's flag for the product (ProductAccounts::institutionOffers(); null: not known)
     */
    public static function refusal(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        string $product,
        bool $keysChanged,
        bool $hasSecret,
        bool $hasProductAccounts,
        ?PlaidActionMemo $memo,
        ?Carbon $grantedAt,
        bool $keysRefusalLive,
        ?bool $institutionOffers,
        Carbon $now,
    ): ?string {
        // Row 1. A missing sync state with no secret is a peer (row 2), not an unavailable link.
        if ($item->getAttribute('deleted_at') !== null
            || $item->getAttribute('disconnected_at') !== null
            || ($state === null && $hasSecret)
            || ($state !== null
                && in_array($state->status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true))) {
            return self::LINK_UNAVAILABLE;
        }

        // Row 2.
        if (!$hasSecret) {
            return self::OTHER_NODE;
        }

        // Rows 3 onward need the sync state, which a link with a secret always has by here.
        if ($state === null) {
            return self::OTHER_NODE;
        }

        // Row 3.
        if ($keysChanged) {
            return self::KEYS_CHANGED;
        }

        // Row 4.
        if ($state->status === PlaidItemSyncState::STATUS_NEEDS_ATTENTION
            || LiabilityEligibility::consentExpired($item, $state, $now)) {
            return self::NEEDS_REPAIR;
        }

        // Row 5.
        if ($state->update_status !== \ClarionApp\PlaidIntegration\Http\Resources\ItemResource::HISTORY_COMPLETE) {
            return self::WAITING;
        }

        $live = self::liveMemo($memo, $grantedAt, $now);
        $consented = $item->hasConsented($product);

        // Row 6: a live consent memo says Plaid asked for exactly this, so it overrides.
        if ($consented && $live?->kind !== OnDemandCatalog::REASON_CONSENT) {
            return self::ALREADY_CONSENTED;
        }

        // Row 7.
        if (!$hasProductAccounts) {
            return self::NO_ACCOUNTS;
        }

        // Row 8.
        if ($live !== null && in_array($live->kind, [OnDemandCatalog::REASON_PLAN, OnDemandCatalog::REASON_INSTITUTION], true)) {
            return self::PRODUCT_UNAVAILABLE;
        }
        if (!$consented && ($keysRefusalLive || $institutionOffers === false)) {
            return self::PRODUCT_UNAVAILABLE;
        }

        return null;
    }

    /**
     * The memo when it still holds: its retry time is ahead and it is not
     * older than the latest granted consent (a grant lifts what came before).
     */
    public static function liveMemo(?PlaidActionMemo $memo, ?Carbon $grantedAt, Carbon $now): ?PlaidActionMemo
    {
        if ($memo === null) {
            return null;
        }

        $retryAt = $memo->retry_at;
        if ($retryAt === null || $retryAt->getTimestamp() <= $now->getTimestamp()) {
            return null;
        }

        $answeredAt = $memo->answered_at;
        if ($grantedAt !== null && $answeredAt !== null && $answeredAt->getTimestamp() < $grantedAt->getTimestamp()) {
            return null;
        }

        return $memo;
    }
}
