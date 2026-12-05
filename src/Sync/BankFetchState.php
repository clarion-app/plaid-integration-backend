<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidBankFetch;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * The `bank_fetch` object of an Item (API §Item, data-model §Computed): pure,
 * it runs no query. The caller passes the eager-loaded rows, whether this node
 * holds the link's token, and whether the owner's keys changed, computed once
 * per request.
 *
 * A stored `requesting` or `following_up` row shows as in progress only inside
 * its bound and while the link is eligible, so the display stays bounded when
 * the scheduler itself is down (research R4).
 */
final class BankFetchState
{
    public const ACTION = OnDemandCatalog::ACTION_BANK_FETCH;

    public const IN_PROGRESS_MESSAGE = 'A fetch from the bank is already under way for this link.';
    public const TOO_SOON_MESSAGE = 'A fetch from the bank was made recently.';

    public const STATE_IDLE = 'idle';
    public const STATE_REQUESTING = 'requesting';
    public const STATE_FOLLOWING_UP = 'following_up';
    public const STATE_ENDED = 'ended';

    public const OUTCOME_FOUND = 'found';
    public const OUTCOME_NOTHING_NEW = 'nothing_new';
    public const OUTCOME_NO_RESULT = 'no_result';
    public const OUTCOME_STOPPED = 'stopped';
    public const OUTCOME_UNAVAILABLE = 'unavailable';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_LINK_ERROR = 'link_error';

    /** @return list<int> */
    public static function ladder(): array
    {
        return PollLadder::minutes('bank_fetch_check_minutes', [1, 2, 3, 4, 5]);
    }

    /** The instant after which a stored `requesting` or `following_up` row no longer counts as in progress. */
    public static function inProgressUntil(PlaidBankFetch $row): ?Carbon
    {
        if ($row->state === self::STATE_REQUESTING && $row->requested_at !== null) {
            return $row->requested_at->copy()->addSeconds((int) config('plaid-integration.bank_fetch_http_timeout_seconds') + 60);
        }
        if ($row->state === self::STATE_FOLLOWING_UP && $row->accepted_at !== null) {
            return self::deadline($row);
        }

        return null;
    }

    /** accepted_at + the ladder's total + the margin. */
    public static function deadline(PlaidBankFetch $row): Carbon
    {
        return $row->accepted_at->copy()->addMinutes(
            PollLadder::total(self::ladder()) + (int) config('plaid-integration.bank_fetch_margin_minutes', 5)
        );
    }

    /** A stored in-progress row still inside its bound (the link's eligibility is the caller's concern). */
    public static function isInProgress(?PlaidBankFetch $row, Carbon $now): bool
    {
        $until = $row === null ? null : self::inProgressUntil($row);

        return $until !== null && $now->lessThan($until);
    }

    /**
     * @return array{offered: bool, reason: ?string, state: string, requested_at: ?string,
     *               in_progress_until: ?string, ended_at: ?string, outcome: ?string,
     *               message: ?string, retry_at: ?string}
     */
    public static function view(
        ?PlaidBankFetch $row,
        ?PlaidItemSyncState $syncState,
        PlaidItem $item,
        ?PlaidActionMemo $memo,
        bool $hasSecret,
        bool $keysChanged,
        Carbon $now,
    ): array {
        $eligible = $syncState !== null
            && !in_array($syncState->status, SyncDispatcher::UNSYNCABLE_STATUSES, true)
            && $item->disconnected_at === null
            && !$keysChanged
            && $hasSecret;

        // State shown, from the stored row and its bounds.
        $state = self::STATE_IDLE;
        $outcome = null;
        $endedAt = null;
        $until = null;
        $storedMessage = null;
        if ($row !== null && $row->state !== self::STATE_IDLE) {
            if (in_array($row->state, [self::STATE_REQUESTING, self::STATE_FOLLOWING_UP], true)) {
                $bound = self::inProgressUntil($row);
                if ($eligible && $bound !== null && $now->lessThan($bound)) {
                    $state = 'in_progress';
                    $until = $bound;
                } else {
                    $state = self::STATE_ENDED;
                    $outcome = $eligible ? self::OUTCOME_NO_RESULT : self::OUTCOME_STOPPED;
                    $endedAt = $eligible ? ($bound ?? $now) : $now;
                }
            } else {
                $state = self::STATE_ENDED;
                $outcome = $row->outcome;
                $endedAt = $row->ended_at;
                $storedMessage = $row->message;
            }
        }

        // Whether a POST would be refused now, in the API's order.
        $refusal = OnDemandEligibility::refusal($syncState, $keysChanged, $hasSecret, true);
        $retryAt = null;
        if ($refusal === null && $memo !== null && $memo->retry_at !== null && $memo->retry_at->greaterThan($now)) {
            $refusal = ['error' => 'unavailable', 'message' => $memo->message];
            $retryAt = $memo->retry_at;
        }
        if ($refusal === null && $state === 'in_progress') {
            $refusal = ['error' => 'in_progress', 'message' => self::IN_PROGRESS_MESSAGE];
        }
        if ($refusal === null && $row !== null && $row->requested_at !== null) {
            $soonest = $row->requested_at->copy()->addMinutes((int) config('plaid-integration.bank_fetch_min_interval_minutes', 30));
            if ($soonest->greaterThan($now)) {
                $refusal = ['error' => 'too_soon', 'message' => self::TOO_SOON_MESSAGE];
                $retryAt = $soonest;
            }
        }

        $message = $refusal['message'] ?? $storedMessage;
        // A failed or unavailable end keeps its own sentence beside a "too soon" refusal.
        if ($refusal !== null && ($refusal['error'] ?? null) === 'too_soon' && $storedMessage !== null) {
            $message = $storedMessage;
        }

        return [
            'offered'           => $refusal === null,
            'reason'            => $refusal['error'] ?? null,
            'state'             => $state,
            'requested_at'      => ItemResource::iso($row?->requested_at),
            'in_progress_until' => ItemResource::iso($until),
            'ended_at'          => ItemResource::iso($endedAt),
            'outcome'           => $outcome,
            'message'           => $message,
            'retry_at'          => ItemResource::iso($retryAt),
        ];
    }
}
