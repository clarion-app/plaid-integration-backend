<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Closure;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The claim of one recurring-streams request (spec 143 research R4,
 * contracts/recurring-checks.md §Claim), in one transaction and before any
 * HTTP call. Lock order: sync state, then the memo, then the check row.
 *
 * The check row is inserted first (INSERT IGNORE on the unique link id) and
 * only then locked, so two links never deadlock in an index gap. The
 * interval gate is strict on whole seconds: a claim at 10:00:00.9 stores
 * 10:00:00 and the next is allowed only after 11:00:00, a real gap over
 * 3600 s, so any 24 hours hold at most 24 requests.
 */
final class RecurringCheckClaims
{
    /** Seconds added to the two HTTP timeouts before a requesting row reads as dead. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    /**
     * @param (Closure(string): ?PlaidCredential)|null $credentialFor the owner's keys; the command passes its per-run cache
     */
    public function claim(string $itemId, Carbon $now, ?Closure $credentialFor = null): ?RecurringClaim
    {
        $now = $now->copy()->startOfSecond();

        return DB::transaction(function () use ($itemId, $now, $credentialFor) {
            // 1. The sync state is the first lock.
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return null;
            }

            // 2. The link, the owner's keys, the token; eligibility.
            $item = PlaidItem::find($itemId);
            if ($item === null) {
                return null;
            }
            $credential = $credentialFor !== null
                ? $credentialFor((string) $item->user_id)
                : PlaidCredential::where('user_id', (string) $item->user_id)->first();
            $secret = PlaidItemSecret::where('plaid_item_id', $itemId)->first();
            $hasSecret = $secret !== null;
            $keysChanged = LinkAvailability::keysChangedAgainst($item, LinkAvailability::fingerprintOf($credential));
            if (RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret) !== null || $credential === null) {
                return null;
            }

            // 3. A live "not available" memo holds the link off (locks the memo row).
            if (ActionMemos::refusal($itemId, OnDemandCatalog::ACTION_RECURRING_STREAMS, $now) !== null) {
                return null;
            }

            // 4. Insert first, then lock.
            PlaidRecurringCheck::insertOrIgnore([[
                'id'            => (string) Str::uuid(),
                'plaid_item_id' => $itemId,
                'user_id'       => (string) $item->user_id,
                'state'         => 'idle',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);
            $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($check === null) {
                return null;
            }

            // 5. Busy: a request in progress within its bound.
            if ($check->state === 'requesting' && $check->requested_at !== null
                && $now->getTimestamp() < $check->requested_at->getTimestamp() + self::inProgressBound()) {
                return null;
            }

            // 6. Interval (FR-012), strict on whole seconds.
            if ($check->requested_at !== null
                && $now->getTimestamp() <= $check->requested_at->getTimestamp() + self::intervalSeconds()) {
                return null;
            }

            // 7. Owed: a never received, b changed since, c a later download
            // after "not ready", d daily.
            $owed = ($check->received_at === null && $check->outcome !== 'not_ready')
                || (int) $state->transactions_change_seq > (int) $check->seen_change_seq
                || ($check->outcome === 'not_ready' && $check->requested_at !== null && $state->last_success_at !== null
                    && $state->last_success_at->getTimestamp() > $check->requested_at->getTimestamp())
                || $check->requested_at === null
                || $now->getTimestamp() >= $check->requested_at->getTimestamp() + self::dailySeconds();
            if (!$owed) {
                return null;
            }

            // 8. Claim. The previous outcome and message stay until the record step.
            $attemptId = (string) Str::uuid();
            $check->forceFill([
                'state'              => 'requesting',
                'attempt_id'         => $attemptId,
                'requested_at'       => $now,
                'claimed_change_seq' => (int) $state->transactions_change_seq,
            ])->save();

            return new RecurringClaim($attemptId, $item, $credential, (string) $secret->access_token);
        });
    }

    public static function intervalSeconds(): int
    {
        return (int) config('plaid-integration.recurring_min_interval_minutes', 60) * 60;
    }

    public static function dailySeconds(): int
    {
        return (int) config('plaid-integration.recurring_daily_check_hours', 24) * 3600;
    }

    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.recurring_http_timeout_seconds', 30)
            + (int) config('plaid-integration.recurring_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }
}
