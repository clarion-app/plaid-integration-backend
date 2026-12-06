<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;

/**
 * The link refusals both on-demand actions share (spec 142 research R3, API
 * 409 table), in R3 order. Pure: it reads rows the caller has already locked
 * or loaded and runs no query.
 */
final class OnDemandEligibility
{
    public const NOT_SYNCABLE = 'not_syncable';
    public const OTHER_NODE = 'other_node';
    public const HISTORY_DOWNLOADING = 'history_downloading';

    public const OTHER_NODE_MESSAGE = 'Fetching from the bank is available on the node where this link was made.';
    public const HISTORY_MESSAGE = 'This link is still downloading its history. Fetching from the bank will be available when it finishes.';

    /**
     * Why the link cannot be asked now, or null.
     *
     * @return array{error: string, message: ?string, status?: ?string, attention_reason?: ?string}|null
     */
    public static function refusal(?PlaidItemSyncState $state, bool $keysChanged, bool $hasSecret, bool $forBankFetch): ?array
    {
        // A node that holds neither the sync state nor the token only has the
        // bridged rows: the link was made on another node (R9), not a link that
        // cannot be synced.
        if ($state === null && !$hasSecret) {
            return ['error' => self::OTHER_NODE, 'message' => self::OTHER_NODE_MESSAGE];
        }

        $status = $state?->status;
        if ($status === null || in_array($status, SyncDispatcher::UNSYNCABLE_STATUSES, true)) {
            return [
                'error'            => self::NOT_SYNCABLE,
                'message'          => $state?->last_error_message,
                'status'           => $status,
                'attention_reason' => $status === PlaidItemSyncState::STATUS_NEEDS_ATTENTION ? $state->attention_reason : null,
            ];
        }

        if ($keysChanged) {
            return [
                'error'            => self::NOT_SYNCABLE,
                'message'          => LinkAvailability::KEYS_CHANGED_MESSAGE,
                'status'           => PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
                'attention_reason' => LinkAvailability::REASON_KEYS_CHANGED,
            ];
        }

        if (!$hasSecret) {
            return ['error' => self::OTHER_NODE, 'message' => self::OTHER_NODE_MESSAGE];
        }

        if ($forBankFetch && $state->update_status !== ItemResource::HISTORY_COMPLETE) {
            return ['error' => self::HISTORY_DOWNLOADING, 'message' => self::HISTORY_MESSAGE];
        }

        return null;
    }
}
