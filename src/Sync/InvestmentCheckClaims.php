<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Closure;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentCheck;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The claim of one investment check, in one transaction and before any HTTP
 * call. Lock order: sync state, then the check row.
 *
 * The check row is inserted first (INSERT IGNORE on the unique link id) and
 * only then locked, so two links never deadlock in an index gap. Every bound
 * holds from this first version: one check in progress (measured from its
 * last progress), at least an hour between two claims, at most a fixed number
 * in any rolling 24 hours, and a live "not available" memo holds the link off
 * unless a consent was granted after it. The interval and the window are
 * strict on whole seconds, so a claim at 10:00:00.9 counts as 10:00:00 and
 * the real gap is always over the limit.
 */
final class InvestmentCheckClaims
{
    private const WINDOW_SECONDS = 86400;

    private const PRODUCT = 'investments';

    /** Outcomes that owe another check on the next allowed claim. */
    public const RETRY_OUTCOMES = ['failed', 'partial', 'not_ready'];

    /**
     * @param (Closure(string): ?PlaidCredential)|null $credentialFor the owner's keys; the command passes its per-run cache
     */
    public function claim(string $itemId, Carbon $now, ?Closure $credentialFor = null): ?InvestmentClaim
    {
        $now = $now->copy()->startOfSecond();

        return DB::transaction(function () use ($itemId, $now, $credentialFor) {
            // 1. The sync state is the first lock.
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return null;
            }

            // 2. The link, the owner's keys, the token and the accounts: plain
            // reads, the lock above already serialises this link's writers.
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
                || InvestmentEligibility::refusal($item, $state, $keysChanged, true, InvestmentAccounts::hasAny($accounts), $now) !== null) {
                return null;
            }

            // 3. The latest granted consent and the memo, both plain reads.
            $grantedAt = PlaidConsentStep::where('plaid_item_id', $itemId)
                ->where('product', self::PRODUCT)
                ->where('outcome', 'granted')
                ->first()?->confirmed_at;
            $memo = PlaidActionMemo::where('plaid_item_id', $itemId)
                ->where('action', OnDemandCatalog::ACTION_INVESTMENTS)
                ->first();
            if (ConsentAvailability::liveMemo($memo, $grantedAt, $now) !== null) {
                return null;
            }

            // 4. Insert first, then lock.
            PlaidInvestmentCheck::insertOrIgnore([[
                'id'              => (string) Str::uuid(),
                'plaid_item_id'   => $itemId,
                'user_id'         => (string) $item->user_id,
                'state'           => 'idle',
                'recent_requests' => '',
                'created_at'      => $now,
                'updated_at'      => $now,
            ]]);
            $check = PlaidInvestmentCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($check === null) {
                return null;
            }

            // 5a. Busy: a check in progress within its bound, from its last progress.
            $progressAt = $check->progress_at ?? $check->requested_at;
            if ($check->state === 'requesting' && $progressAt !== null
                && $now->getTimestamp() < $progressAt->getTimestamp() + self::inProgressBound()) {
                return null;
            }

            // 5b. Interval, strict on whole seconds.
            if ($check->requested_at !== null
                && $now->getTimestamp() <= $check->requested_at->getTimestamp() + self::intervalSeconds()) {
                return null;
            }

            // 5c. Window: fewer than the daily maximum within the last 24 hours.
            $recent = self::recentRequests((string) $check->recent_requests);
            $inWindow = count(array_filter($recent, fn (int $t) => $now->getTimestamp() - $t <= self::WINDOW_SECONDS));
            if ($inWindow >= self::maxPerDay()) {
                return null;
            }

            // 6. Owed: a never completed, b a consent confirmed since the last
            // request, c a check that failed, was not ready, stopped part-way or
            // left a stored window, or d the routine check after the daily
            // period. A read accepted as possibly incomplete ends `ok` with no
            // window, so it owes no retry of its own; a failed part still does.
            $owed = $check->completed_at === null
                || self::consentSince($grantedAt, $check->requested_at)
                || $now->getTimestamp() >= $check->completed_at->getTimestamp() + self::dailySeconds()
                || in_array($check->outcome, self::RETRY_OUTCOMES, true)
                || $check->window_start !== null;
            if (!$owed) {
                return null;
            }

            // 7. The transactions window: the stored resume point, else a new one.
            $window = $this->window($check, $now);

            // 8. Claim. The previous outcome and message stay until the record step.
            $kept = array_slice($recent, -(self::maxPerDay() - 1));
            $kept[] = $now->getTimestamp();
            $attemptId = (string) Str::uuid();
            $check->forceFill([
                'state'           => 'requesting',
                'attempt_id'      => $attemptId,
                'requested_at'    => $now,
                'progress_at'     => $now,
                'recent_requests' => implode(',', $kept),
                'window_start'    => $window['start'],
                'window_end'      => $window['end'],
                'window_full'     => $window['full'],
                'next_offset'     => $window['offset'],
                'window_total'    => $window['total'],
                'seen_count'      => $window['seen'],
            ])->save();

            return new InvestmentClaim(
                $attemptId,
                $item,
                $credential,
                (string) $secret->access_token,
                ['start' => $window['start'], 'end' => $window['end'], 'offset' => $window['offset']],
            );
        });
    }

    /** Rule b: a granted confirmation in a later second than the last request (or no request yet). */
    public static function consentSince(?Carbon $grantedAt, ?Carbon $requestedAt): bool
    {
        return $grantedAt !== null
            && ($requestedAt === null || $grantedAt->getTimestamp() > $requestedAt->getTimestamp());
    }

    /**
     * The window the claim stores: the stored resume point as it is, else a
     * new one that ends today (UTC) and starts at the full history, or, once
     * the history is settled and was read in full within the month, a
     * little before what was read through last time.
     *
     * @return array{start: string, end: string, full: bool, offset: int, total: ?int, seen: int}
     */
    public function window(PlaidInvestmentCheck $check, Carbon $now): array
    {
        if ($check->window_start !== null && $check->window_end !== null) {
            return [
                'start'  => $check->window_start->toDateString(),
                'end'    => $check->window_end->toDateString(),
                'full'   => (bool) $check->window_full,
                'offset' => (int) $check->next_offset,
                'total'  => $check->window_total,
                'seen'   => (int) $check->seen_count,
            ];
        }

        $today = $now->copy()->setTimezone('UTC')->startOfDay();
        $months = min(24, max(1, (int) config('plaid-integration.investments_history_months', 24)));
        $full = $today->copy()->subMonthsNoOverflow($months)->toDateString();
        $monthly = $check->last_full_read_at === null
            || $now->getTimestamp() > $check->last_full_read_at->getTimestamp()
                + (int) config('plaid-integration.investments_full_read_days', 30) * 86400;

        $start = $full;
        if ($check->complete_through !== null && $check->history_settled_at !== null && !$monthly) {
            $narrow = $check->complete_through->copy()
                ->subDays((int) config('plaid-integration.investments_read_overlap_days', 30))
                ->toDateString();
            $start = max($narrow, $full);
        }

        return [
            'start'  => $start,
            'end'    => $today->toDateString(),
            'full'   => $start === $full,
            'offset' => 0,
            'total'  => null,
            'seen'   => 0,
        ];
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
        return (int) config('plaid-integration.investments_min_interval_minutes', 60) * 60;
    }

    public static function dailySeconds(): int
    {
        return (int) config('plaid-integration.investments_check_hours', 24) * 3600;
    }

    public static function maxPerDay(): int
    {
        return max(1, (int) config('plaid-integration.investments_max_requests_per_day', 4));
    }

    /** The one implementation lives in InvestmentStatus, which the screen reads too. */
    public static function inProgressBound(): int
    {
        return InvestmentStatus::inProgressBound();
    }
}
