<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Closure;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The claim of one liability request, in one transaction and before any HTTP
 * call. Lock order: sync state, then the check row.
 *
 * The check row is inserted first (INSERT IGNORE on the unique link id) and
 * only then locked, so two links never deadlock in an index gap. Three gates
 * hold from the first version: one request in progress, at least an hour
 * between two requests, and at most a fixed number in any rolling 24 hours.
 * The interval and the window are strict on whole seconds, so a claim at
 * 10:00:00.9 counts as 10:00:00 and the real gap is always over the limit.
 */
final class LiabilityCheckClaims
{
    /** Seconds added to the two HTTP timeouts before a requesting row reads as dead. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    private const WINDOW_SECONDS = 86400;

    /**
     * @param (Closure(string): ?PlaidCredential)|null $credentialFor the owner's keys; the command passes its per-run cache
     */
    public function claim(string $itemId, Carbon $now, ?Closure $credentialFor = null): ?LiabilityClaim
    {
        $now = $now->copy()->startOfSecond();

        return DB::transaction(function () use ($itemId, $now, $credentialFor) {
            // 1. The sync state is the first lock.
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return null;
            }

            // 2. The link, the owner's keys, the token and the accounts (plain
            // reads: the lock above already serialises this link's writers).
            $item = PlaidItem::find($itemId);
            if ($item === null) {
                return null;
            }
            $credential = $credentialFor !== null
                ? $credentialFor((string) $item->user_id)
                : PlaidCredential::where('user_id', (string) $item->user_id)->first();
            $secret = PlaidItemSecret::where('plaid_item_id', $itemId)->first();
            $keysChanged = LinkAvailability::keysChangedAgainst($item, LinkAvailability::fingerprintOf($credential));
            $accounts = PlaidAccount::where('plaid_item_id', $itemId)->get();

            if ($credential === null || $secret === null
                || LiabilityEligibility::refusal($item, $state, $keysChanged, true, LiabilityAccounts::hasAny($accounts), $now) !== null) {
                return null;
            }

            // 3. The latest granted consent for the product: a plain read, the
            // sync-state lock above already serialises its only writer.
            $grantedAt = PlaidConsentStep::where('plaid_item_id', $itemId)
                ->where('product', 'liabilities')
                ->where('outcome', 'granted')
                ->first()?->confirmed_at;

            // 3b. A live "not available" memo holds the link off, unless a consent
            // was granted after it was written. A plain read: the sync-state lock
            // already serialises the memo's writers, and a locking read of a row
            // that may not exist would take a gap lock.
            $memo = PlaidActionMemo::where('plaid_item_id', $itemId)
                ->where('action', OnDemandCatalog::ACTION_LIABILITIES)
                ->first();
            if (ConsentAvailability::liveMemo($memo, $grantedAt, $now) !== null) {
                return null;
            }

            // 3a. Insert first, then lock.
            PlaidLiabilityCheck::insertOrIgnore([[
                'id'            => (string) Str::uuid(),
                'plaid_item_id' => $itemId,
                'user_id'       => (string) $item->user_id,
                'state'         => 'idle',
                'recent_requests' => '',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);
            $check = PlaidLiabilityCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($check === null) {
                return null;
            }

            // 4. Busy: a request in progress within its bound.
            if ($check->state === 'requesting' && $check->requested_at !== null
                && $now->getTimestamp() < $check->requested_at->getTimestamp() + self::inProgressBound()) {
                return null;
            }

            // 5. Interval, strict on whole seconds.
            if ($check->requested_at !== null
                && $now->getTimestamp() <= $check->requested_at->getTimestamp() + self::intervalSeconds()) {
                return null;
            }

            // 6. Window: fewer than the daily maximum within the last 24 hours.
            $recent = self::recentRequests((string) $check->recent_requests);
            $inWindow = count(array_filter($recent, fn (int $t) => $now->getTimestamp() - $t <= self::WINDOW_SECONDS));
            if ($inWindow >= self::maxPerDay()) {
                return null;
            }

            // 7. Owed: a never received, b consent confirmed since the last request,
            // c the last request failed (the interval gate above spaces the retry),
            // or d the routine check once a day has passed.
            $owed = $check->received_at === null
                || self::consentSince($grantedAt, $check->requested_at)
                || $check->outcome === 'failed'
                || ($check->received_at !== null && $now->getTimestamp() >= $check->received_at->getTimestamp() + self::dailySeconds());
            if (!$owed) {
                return null;
            }

            // 8. Claim. The previous outcome and message stay until the record step.
            $kept = array_slice($recent, -(self::maxPerDay() - 1));
            $kept[] = $now->getTimestamp();
            $attemptId = (string) Str::uuid();
            $check->forceFill([
                'state'           => 'requesting',
                'attempt_id'      => $attemptId,
                'requested_at'    => $now,
                'recent_requests' => implode(',', $kept),
            ])->save();

            return new LiabilityClaim($attemptId, $item, $credential, (string) $secret->access_token);
        });
    }

    /** Rule b: a granted confirmation in a later second than the last request (or no request yet). */
    public static function consentSince(?Carbon $grantedAt, ?Carbon $requestedAt): bool
    {
        return $grantedAt !== null
            && ($requestedAt === null || $grantedAt->getTimestamp() > $requestedAt->getTimestamp());
    }

    /** @return list<int> epoch seconds, oldest first */
    public static function recentRequests(string $stored): array
    {
        $out = [];
        foreach (explode(',', $stored) as $part) {
            if ($part !== '' && ctype_digit($part)) {
                $out[] = (int) $part;
            }
        }

        return $out;
    }

    public static function intervalSeconds(): int
    {
        return (int) config('plaid-integration.liabilities_min_interval_minutes', 60) * 60;
    }

    public static function dailySeconds(): int
    {
        return (int) config('plaid-integration.liabilities_check_hours', 24) * 3600;
    }

    public static function maxPerDay(): int
    {
        return max(1, (int) config('plaid-integration.liabilities_max_requests_per_day', 4));
    }

    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.liabilities_http_timeout_seconds', 30)
            + (int) config('plaid-integration.liabilities_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }
}
