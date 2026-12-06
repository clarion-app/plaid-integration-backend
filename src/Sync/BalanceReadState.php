<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * The `realtime_balance` object of an Account (API §Account, data-model
 * §Computed): pure, it runs no query. The caller passes the eager-loaded rows,
 * whether this node holds the link's token, and whether the owner's keys
 * changed, computed once per request.
 *
 * A stored `queued` or `reading` row shows as in progress only until
 * requested_at + the progress limit, so the display stays bounded when no
 * worker runs (research R5 step 5).
 */
final class BalanceReadState
{
    public const ACTION = OnDemandCatalog::ACTION_REALTIME_BALANCE;

    public const IN_PROGRESS_MESSAGE = 'A real-time balance reading is already in progress for this account.';
    public const TOO_SOON_MESSAGE = 'A real-time balance was read recently.';
    public const OTHER_NODE_MESSAGE = 'Real-time balance is available on the node where this link was made.';
    public const NOT_READY_MESSAGE = "This account's details are still downloading. Try again in a moment.";
    public const UNAVAILABLE_MESSAGE = 'This account is closed or no longer shared by the link.';

    public const ERROR_ACCOUNT_UNAVAILABLE = 'account_unavailable';
    public const ERROR_NOT_READY = 'account_not_ready';

    public const STATE_IDLE = 'idle';
    public const STATE_QUEUED = 'queued';
    public const STATE_READING = 'reading';
    public const STATE_ENDED = 'ended';

    public const OUTCOME_OK = 'ok';
    public const OUTCOME_EXPIRED = 'expired';
    public const OUTCOME_STOPPED = 'stopped';
    public const OUTCOME_ACCOUNT_MISSING = 'account_missing';
    public const OUTCOME_UNAVAILABLE = 'unavailable';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_LINK_ERROR = 'link_error';

    /** The instant a stored `queued` or `reading` row stops counting as in progress. */
    public static function inProgressUntil(?PlaidBalanceRead $row): ?Carbon
    {
        if ($row === null || $row->requested_at === null
            || !in_array($row->state, [self::STATE_QUEUED, self::STATE_READING], true)) {
            return null;
        }

        return $row->requested_at->copy()->addSeconds(self::progressLimit());
    }

    public static function isInProgress(?PlaidBalanceRead $row, Carbon $now): bool
    {
        $until = self::inProgressUntil($row);

        return $until !== null && $now->lessThan($until);
    }

    public static function progressLimit(): int
    {
        return (int) config('plaid-integration.balance_progress_limit_seconds', 120);
    }

    /** The latest instant a queued job may still start (limit - timeouts - 10 s margin). */
    public static function startWindow(): int
    {
        return self::progressLimit()
            - (int) config('plaid-integration.balance_http_timeout_seconds', 60)
            - (int) config('plaid-integration.balance_http_connect_timeout_seconds', 5)
            - 10;
    }

    /** An account closed or removed from the link cannot be read. */
    public static function accountUnavailable(PlaidAccount $account): bool
    {
        return $account->closed_at !== null || $account->trashed();
    }

    /**
     * @return array{offered: bool, reason: ?string, state: string, requested_at: ?string,
     *               in_progress_until: ?string, ended_at: ?string, outcome: ?string,
     *               message: ?string, retry_at: ?string}
     */
    public static function view(
        ?PlaidBalanceRead $row,
        ?PlaidItemSyncState $syncState,
        PlaidItem $item,
        PlaidAccount $account,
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

        $state = 'idle';
        $outcome = null;
        $endedAt = null;
        $until = null;
        $storedMessage = null;
        if ($row !== null && $row->state !== self::STATE_IDLE) {
            if (in_array($row->state, [self::STATE_QUEUED, self::STATE_READING], true)) {
                $bound = self::inProgressUntil($row);
                if ($eligible && $bound !== null && $now->lessThan($bound)) {
                    $state = 'in_progress';
                    $until = $bound;
                } else {
                    $state = self::STATE_ENDED;
                    $outcome = $eligible ? self::OUTCOME_EXPIRED : self::OUTCOME_STOPPED;
                    $endedAt = $eligible ? ($bound ?? $now) : $now;
                    $storedMessage = $eligible ? OnDemandCatalog::EXPIRED_MESSAGE : null;
                }
            } else {
                $state = self::STATE_ENDED;
                $outcome = $row->outcome;
                $endedAt = $row->ended_at;
                $storedMessage = $row->message;
            }
        }

        // Whether a POST would be refused now, in the API's order.
        $refusal = self::refusalBeforeClaim($syncState, $account, $keysChanged, $hasSecret);
        $retryAt = null;
        if ($refusal === null && $memo !== null && $memo->retry_at !== null && $memo->retry_at->greaterThan($now)) {
            $refusal = ['error' => 'unavailable', 'message' => $memo->message];
            $retryAt = $memo->retry_at;
        }
        if ($refusal === null && $state === 'in_progress') {
            $refusal = ['error' => 'in_progress', 'message' => self::IN_PROGRESS_MESSAGE];
        }
        if ($refusal === null && $row !== null && $row->requested_at !== null) {
            $soonest = self::soonest($row);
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

    public static function soonest(PlaidBalanceRead $row): Carbon
    {
        return $row->requested_at->copy()->addMinutes((int) config('plaid-integration.balance_min_interval_minutes', 5));
    }

    /**
     * The refusals that need no reading row, in API order: account_unavailable,
     * the link's (not_syncable, other_node), account_not_ready.
     *
     * @return array{error: string, message: ?string, status?: ?string, attention_reason?: ?string}|null
     */
    public static function refusalBeforeClaim(?PlaidItemSyncState $syncState, PlaidAccount $account, bool $keysChanged, bool $hasSecret): ?array
    {
        if (self::accountUnavailable($account)) {
            return ['error' => self::ERROR_ACCOUNT_UNAVAILABLE, 'message' => self::UNAVAILABLE_MESSAGE];
        }

        $refusal = OnDemandEligibility::refusal($syncState, $keysChanged, $hasSecret, false);
        if ($refusal !== null) {
            if ($refusal['error'] === OnDemandEligibility::OTHER_NODE) {
                $refusal['message'] = self::OTHER_NODE_MESSAGE;
            }

            return $refusal;
        }

        if ((string) $account->type === '') {
            return ['error' => self::ERROR_NOT_READY, 'message' => self::NOT_READY_MESSAGE];
        }

        return null;
    }
}
