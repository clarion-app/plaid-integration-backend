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
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The claim of one statements check, in one transaction and before any HTTP
 * call. Lock order: sync state, then the check row.
 *
 * The check row is inserted first (INSERT IGNORE on the unique link id) and
 * only then locked, so two links never deadlock in an index gap. Every bound
 * holds from this first version: a live "not available" memo holds the link
 * off unless a consent was granted after it, one check in progress (measured
 * from its last progress), at least an hour between two claims, at most a
 * fixed number in any rolling 24 hours, and a check is owed only for one of
 * four reasons. The interval and the window are strict on whole seconds, so a
 * claim at 10:00:00.9 counts as 10:00:00 and the real gap is always over the
 * limit.
 *
 * The time bounds also serve the screen, so a check the screen calls dead is
 * one the claim may take over.
 */
final class StatementCheckClaims
{
    /** Seconds past a check's last progress that are added to its two calls' timeouts. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    private const WINDOW_SECONDS = 86400;

    private const PRODUCT = 'statements';

    /** Outcomes that owe another check on the next allowed claim. */
    public const RETRY_OUTCOMES = ['failed', 'not_ready'];

    /**
     * @param (Closure(string): ?PlaidCredential)|null $credentialFor the owner's keys; the command passes its per-run cache
     */
    public function claim(string $itemId, Carbon $now, ?Closure $credentialFor = null): ?StatementCheckClaim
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
                || StatementEligibility::refusal($item, $state, $keysChanged, true, StatementAccounts::hasAny($accounts), $now) !== null) {
                return null;
            }

            // 3. The latest granted consent and the memo, both plain reads.
            $grantedAt = PlaidConsentStep::where('plaid_item_id', $itemId)
                ->where('product', self::PRODUCT)
                ->where('outcome', 'granted')
                ->first()?->confirmed_at;
            $memo = PlaidActionMemo::where('plaid_item_id', $itemId)
                ->where('action', OnDemandCatalog::ACTION_STATEMENTS)
                ->first();
            if (ConsentAvailability::liveMemo($memo, $grantedAt, $now) !== null) {
                return null;
            }

            // 4. Insert first, then lock.
            PlaidStatementCheck::insertOrIgnore([[
                'id'            => (string) Str::uuid(),
                'plaid_item_id' => $itemId,
                'state'         => 'idle',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);
            $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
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

            // 5d. Owed: a never completed, b a consent confirmed since the last
            // request, c a check that failed or was not ready, or d the routine
            // check after the daily period.
            $owed = $check->completed_at === null
                || self::consentSince($grantedAt, $check->requested_at)
                || in_array($check->outcome, self::RETRY_OUTCOMES, true)
                || $now->getTimestamp() >= $check->completed_at->getTimestamp() + self::dailySeconds();
            if (!$owed) {
                return null;
            }

            // 6. Claim. The previous outcome and message stay until the record step.
            $kept = array_slice(array_values(array_filter($recent, fn (int $t) => $now->getTimestamp() - $t <= self::WINDOW_SECONDS)), -(self::maxPerDay() - 1));
            $kept[] = $now->getTimestamp();
            $attemptId = (string) Str::uuid();
            $check->forceFill([
                'state'           => 'requesting',
                'attempt_id'      => $attemptId,
                'requested_at'    => $now,
                'progress_at'     => $now,
                'recent_requests' => json_encode(array_values($kept)),
            ])->save();

            return new StatementCheckClaim(
                $attemptId,
                $item,
                $credential,
                (string) $secret->access_token,
                $check->completed_at !== null,
            );
        });
    }

    /**
     * The date range to refresh after a successful list, or null when none is
     * owed. Read after the list, from the rows it left, so a statement the
     * list just brought in counts. Never while a refusal holds the refresh
     * off, at most one in 24 hours. Owed when an open statement account that
     * has a statement is stale, or when an open account has none and the
     * link's last refresh is over the empty-account period old (or there was
     * none). Closed accounts count for nothing. The caller has already ruled
     * out a link's first completed check (StatementCheckClaim::$refreshAllowed).
     *
     * @return array{start: string, end: string}|null
     */
    public function refreshDue(string $itemId, Carbon $now): ?array
    {
        $now = $now->copy()->startOfSecond();
        $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->first();
        if ($check === null) {
            return null;
        }
        $accounts = PlaidAccount::where('plaid_item_id', $itemId)->get();
        $at = $now->getTimestamp();
        if ($check->refresh_unavailable_until !== null && $check->refresh_unavailable_until->getTimestamp() > $at) {
            return null;
        }
        if ($check->refreshed_at !== null && $at < $check->refreshed_at->getTimestamp() + 86400) {
            return null;
        }

        $open = [];
        foreach ($accounts as $account) {
            if (StatementAccounts::isOpenStatementAccount($account)) {
                $open[(string) $account->id] = null;
            }
        }
        if ($open === []) {
            return null;
        }

        $today = $now->copy()->startOfDay();
        foreach (PlaidStatement::where('plaid_item_id', $itemId)->get(['plaid_account_id', 'posted_on', 'period_year', 'period_month']) as $statement) {
            $accountId = (string) $statement->plaid_account_id;
            if (!array_key_exists($accountId, $open)) {
                continue;
            }
            $date = self::issuedOn($statement);
            if ($date !== null && ($open[$accountId] === null || $date->gt($open[$accountId]))) {
                $open[$accountId] = $date;
            }
        }

        $afterDays = max(1, (int) config('plaid-integration.statements_refresh_after_days', 25));
        $stale = false;
        $empty = false;
        $oldest = null;
        foreach ($open as $newest) {
            if ($newest === null) {
                $empty = true;

                continue;
            }
            if ($today->diffInDays($newest, false) <= -$afterDays) {
                $stale = true;
            }
            if ($oldest === null || $newest->lt($oldest)) {
                $oldest = $newest;
            }
        }
        if ($empty && !$stale) {
            $stale = $check->refreshed_at === null
                || $at >= $check->refreshed_at->getTimestamp() + $afterDays * 86400;
        }
        if (!$stale) {
            return null;
        }

        $floor = $today->copy()->subDays(730);
        $start = $oldest === null
            ? $today->copy()->subDays(max(1, (int) config('plaid-integration.statements_refresh_window_days', 62)))
            : $oldest->copy()->addDay();
        if ($start->lt($floor)) {
            $start = $floor;
        }

        return ['start' => $start->toDateString(), 'end' => $today->toDateString()];
    }

    /** The day a statement was issued: its date, or the last day of its period when Plaid gave none. */
    private static function issuedOn(PlaidStatement $statement): ?Carbon
    {
        if ($statement->posted_on !== null) {
            return Carbon::parse($statement->posted_on)->startOfDay();
        }
        if ($statement->period_year !== null && $statement->period_month !== null) {
            return Carbon::create((int) $statement->period_year, (int) $statement->period_month, 1)->endOfMonth()->startOfDay();
        }

        return null;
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
        $decoded = json_decode($stored, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $value) {
            if (is_int($value)) {
                $out[] = $value;
            }
        }

        return $out;
    }

    public static function intervalSeconds(): int
    {
        return (int) config('plaid-integration.statements_min_interval_minutes', 60) * 60;
    }

    public static function dailySeconds(): int
    {
        return (int) config('plaid-integration.statements_check_hours', 24) * 3600;
    }

    public static function maxPerDay(): int
    {
        return max(1, (int) config('plaid-integration.statements_max_requests_per_day', 4));
    }

    /**
     * How long a check that has not moved still counts as running: the list
     * and refresh timeouts, the connect timeout and a margin.
     */
    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.statements_list_timeout_seconds', 30)
            + (int) config('plaid-integration.statements_refresh_timeout_seconds', 30)
            + (int) config('plaid-integration.statements_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }
}
