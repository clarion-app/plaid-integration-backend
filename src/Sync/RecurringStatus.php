<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * What the screen says about one link's recurring payments (spec 143
 * research R9, contracts/api.md §RecurringLink). Pure: no query; the caller
 * loads the rows. First match wins. Every sentence is a constant, no Plaid
 * text, attempt id or error code ever reaches the output.
 */
final class RecurringStatus
{
    public const STATE_REMOVED = 'removed';
    public const STATE_OTHER_NODE = 'other_node';
    public const STATE_PAUSED = 'paused';
    public const STATE_UNAVAILABLE = 'unavailable';
    public const STATE_CHECKING = 'checking';
    public const STATE_WAITING = 'waiting';
    public const STATE_NOT_READY = 'not_ready';
    public const STATE_FAILED = 'failed';
    public const STATE_CURRENT = 'current';

    public const REMOVED_MESSAGE = 'These recurring payments are no longer updated because the link was removed.';
    public const OTHER_NODE_MESSAGE = 'Recurring payments are checked on the node where this link was made.';
    public const PAUSED_LINK_MESSAGE = 'Recurring payments are not updated while this link cannot download. They will be checked again after it is repaired.';
    public const PAUSED_KEYS_MESSAGE = 'Recurring payments are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    public const FAILED_MESSAGE = OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_RECURRING_STREAMS];

    /** Seconds added to the two HTTP timeouts before a requesting row reads as dead. */
    private const IN_PROGRESS_MARGIN_SECONDS = 60;

    public static function view(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidRecurringCheck $check,
        ?PlaidActionMemo $memo,
        bool $hasSecret,
        bool $keysChanged,
        Carbon $now,
    ): array {
        [$status, $message, $reason, $nextCheckAt] = self::decide($item, $state, $check, $memo, $hasSecret, $keysChanged, $now);

        return [
            'item_id'          => $item->getAttribute('id'),
            'institution_name' => $item->getAttribute('institution_name'),
            'state'            => $status,
            'reason'           => $reason,
            'message'          => $message,
            'received_at'      => ItemResource::iso($item->getAttribute('recurring_received_at')),
            'next_check_at'    => $nextCheckAt,
        ];
    }

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string} state, message, reason, next_check_at */
    private static function decide(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidRecurringCheck $check,
        ?PlaidActionMemo $memo,
        bool $hasSecret,
        bool $keysChanged,
        Carbon $now,
    ): array {
        // Rows 1 to 3c: the eligibility rows that are not "waiting".
        $refusal = RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret);
        switch ($refusal) {
            case RecurringEligibility::REMOVED:
                return [self::STATE_REMOVED, self::REMOVED_MESSAGE, null, null];
            case RecurringEligibility::OTHER_NODE:
                return [self::STATE_OTHER_NODE, self::OTHER_NODE_MESSAGE, null, null];
            case RecurringEligibility::PAUSED:
                $linkCannotDownload = $state !== null && in_array($state->status, SyncDispatcher::UNSYNCABLE_STATUSES, true);

                return [self::STATE_PAUSED, $linkCannotDownload ? self::PAUSED_LINK_MESSAGE : self::PAUSED_KEYS_MESSAGE, null, null];
        }

        // Row 4: a live memo.
        $retryAt = $memo?->retry_at;
        if ($memo !== null && $retryAt !== null && $retryAt->getTimestamp() > $now->getTimestamp()) {
            return [self::STATE_UNAVAILABLE, $memo->message, $memo->kind, ItemResource::iso($retryAt)];
        }

        // Row 5: a request in progress, within its bound.
        if ($check !== null && $check->state === 'requesting' && $check->requested_at !== null) {
            $bound = (int) config('plaid-integration.recurring_http_timeout_seconds', 30)
                + (int) config('plaid-integration.recurring_http_connect_timeout_seconds', 10)
                + self::IN_PROGRESS_MARGIN_SECONDS;
            if ($now->getTimestamp() <= $check->requested_at->getTimestamp() + $bound) {
                return [self::STATE_CHECKING, $check->message, null, null];
            }
        }

        // Row 6: nothing ever received, and nothing asked yet or the history still downloading.
        if ($check?->received_at === null
            && ($refusal === RecurringEligibility::WAITING || $check === null || $check->requested_at === null)) {
            return [self::STATE_WAITING, OnDemandCatalog::NOT_YET_MESSAGE, null, null];
        }

        // Row 7.
        if ($check?->outcome === 'not_ready') {
            return [self::STATE_NOT_READY, OnDemandCatalog::NOT_YET_MESSAGE, null, null];
        }

        // Row 8.
        if (in_array($check?->outcome, ['failed', 'link_error'], true)) {
            return [self::STATE_FAILED, $check->message ?? self::FAILED_MESSAGE, null, null];
        }

        // Row 9.
        return [self::STATE_CURRENT, null, null, null];
    }
}
