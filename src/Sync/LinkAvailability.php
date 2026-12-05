<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Support\Carbon;

/**
 * The keys_changed overlay (research R1, R5; data-model.md §Link state
 * machine): a link is in effect needs_attention/keys_changed whenever the
 * user has no keys or their keys' fingerprint differs from the one the link
 * was made with. It is computed when read and never written to the link.
 *
 * Used by the Item resource, the sweep, refresh, the job, and the two
 * update-mode flows (repair and update-accounts), whose state rules live in
 * updateModeRefusal() so POST /link-token and POST /items/{id}/repaired
 * cannot disagree (contracts/api.md).
 */
final class LinkAvailability
{
    public const REASON_KEYS_CHANGED = 'keys_changed';

    public const KEYS_CHANGED_MESSAGE = 'Your Plaid keys have changed since this link was made. Restore the original keys in Plaid settings, or remove this link.';

    public const MODE_REPAIR = 'repair';
    public const MODE_ACCOUNTS = 'accounts';

    /** Stored states in which accounts mode is allowed (FR-034, R11). */
    private const ACCOUNTS_STATUSES = [
        PlaidItemSyncState::STATUS_ACTIVE,
        PlaidItemSyncState::STATUS_FAILED,
    ];

    /** Stored states in which repair may renew an expiring or expired consent. */
    private const RENEWAL_STATUSES = [
        PlaidItemSyncState::STATUS_SYNCING_HISTORY,
        PlaidItemSyncState::STATUS_ACTIVE,
        PlaidItemSyncState::STATUS_FAILED,
    ];

    public static function keysChanged(PlaidItem $item, ?PlaidCredential $credential = null): bool
    {
        $credential ??= PlaidCredential::where('user_id', (string) $item->user_id)->first();

        return self::keysChangedAgainst($item, self::fingerprintOf($credential));
    }

    /** The user's current fingerprint, or null when they have no keys. */
    public static function fingerprintOf(?PlaidCredential $credential): ?string
    {
        return $credential === null ? null : KeyFingerprint::forCredential($credential);
    }

    /** The overlay predicate against an already computed current fingerprint. */
    public static function keysChangedAgainst(PlaidItem $item, ?string $currentFingerprint): bool
    {
        return $currentFingerprint === null || $currentFingerprint !== $item->key_fingerprint;
    }

    /**
     * Why an update-mode flow ($mode repair or accounts) may not run on this
     * link now, as {error, message}, or null when it may.
     *
     * - removing / disconnected (or no state): `link_unavailable`;
     * - the keys_changed overlay: `keys_changed`, telling the user to restore
     *   the original keys or remove the link;
     * - needs_attention/transactions_unavailable: `transactions_unavailable`
     *   (removal is the only way out);
     * - repair on a link that neither needs attention nor needs renewal
     *   (its consent expires within the warning window or has expired, and
     *   its stored status is syncing_history, active or failed):
     *   `not_needs_attention`;
     * - accounts on a link that is not active or failed: `not_updatable`.
     *
     * @return array{error: string, message: ?string}|null
     */
    public static function updateModeRefusal(PlaidItem $item, ?PlaidItemSyncState $state, string $mode, ?PlaidCredential $credential = null): ?array
    {
        $status = $state?->status;
        if ($status === null || in_array($status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true)) {
            return ['error' => 'link_unavailable', 'message' => null];
        }

        if (self::keysChanged($item, $credential)) {
            return ['error' => self::REASON_KEYS_CHANGED, 'message' => self::KEYS_CHANGED_MESSAGE];
        }

        if ($status === PlaidItemSyncState::STATUS_NEEDS_ATTENTION
            && $state->attention_reason === ErrorCatalog::REASON_TRANSACTIONS_UNAVAILABLE) {
            return ['error' => ErrorCatalog::REASON_TRANSACTIONS_UNAVAILABLE, 'message' => ErrorCatalog::TRANSACTIONS_UNAVAILABLE_MESSAGE];
        }

        if ($mode === self::MODE_ACCOUNTS) {
            return in_array($status, self::ACCOUNTS_STATUSES, true)
                ? null
                : ['error' => 'not_updatable', 'message' => null];
        }

        $repairable = $status === PlaidItemSyncState::STATUS_NEEDS_ATTENTION
            || (in_array($status, self::RENEWAL_STATUSES, true) && ConnectionHealth::needsRenewal($item, Carbon::now()));

        return $repairable ? null : ['error' => 'not_needs_attention', 'message' => null];
    }
}
