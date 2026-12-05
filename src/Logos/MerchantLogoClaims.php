<?php

namespace ClarionApp\PlaidIntegration\Logos;

use ClarionApp\PlaidIntegration\Models\PlaidMerchantLogo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Chooses, claims and settles merchant logo rows (research R3, R8; contract
 * §Job, §Offline). The claim is one conditional UPDATE, atomic on both
 * engines; every result is written conditional on the claim token, so a stale
 * job changes nothing. The offline streak lives in the cache and is never
 * bridged; losing it only restores plain counting.
 */
class MerchantLogoClaims
{
    public const STREAK_KEY = 'plaid-integration:logo-unreachable-streak';
    public const OFFLINE_UNTIL_KEY = 'plaid-integration:logo-offline-until';

    private const STREAK_TO_REFUND = 3;
    private const OFFLINE_PAUSE_MINUTES = 15;

    /**
     * The next due, referenced row: never attempted first, then the earliest
     * `next_attempt_at`, then `id`.
     */
    public function nextCandidate(): ?PlaidMerchantLogo
    {
        $now = Carbon::now()->toDateTimeString();

        return PlaidMerchantLogo::query()
            ->whereIn('status', ['pending', 'retrying'])
            ->where('attempts', '<', $this->maxAttempts())
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('plaid_transactions')
                ->whereColumn('plaid_transactions.logo_url', 'plaid_merchant_logos.url')
                ->whereNull('plaid_transactions.deleted_at'))
            ->orderByRaw('CASE WHEN next_attempt_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->first();
    }

    /** @return ?string the claim token, or null when the claim was lost */
    public function claim(PlaidMerchantLogo $row): ?string
    {
        $now = Carbon::now();
        $token = (string) Str::uuid();

        $won = DB::table('plaid_merchant_logos')
            ->where('id', $row->id)
            ->whereIn('status', ['pending', 'retrying'])
            ->where('attempts', '<', $this->maxAttempts())
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now->toDateTimeString()))
            ->update([
                'attempts'        => DB::raw('attempts + 1'),
                'claim_token'     => $token,
                'last_attempt_at' => $now->toDateTimeString(),
                'next_attempt_at' => $now->copy()->addHours((int) config('plaid-integration.logo_retry_hours', 6))->toDateTimeString(),
                'updated_at'      => $now->toDateTimeString(),
            ]);

        return $won === 1 ? $token : null;
    }

    /** A picture was stored for the claim: the network answered, so the offline streak ends. */
    public function succeeded(): void
    {
        $this->noteStreak(false);
    }

    /**
     * Record a failure for the claim (data-model §1 transitions), including
     * the offline refund. Conditional on the token.
     *
     * @return bool whether this claim still held the row
     */
    public function failed(string $rowId, string $token, LogoFailure $failure): bool
    {
        $streak = $this->noteStreak($failure->code === LogoFailure::UNREACHABLE);

        $row = DB::table('plaid_merchant_logos')->where('id', $rowId)->where('claim_token', $token)->first();
        if ($row === null) {
            return false;
        }

        $attempts = (int) $row->attempts;
        $refund = $failure->code === LogoFailure::UNREACHABLE && $streak >= self::STREAK_TO_REFUND;

        $values = [
            'failure'     => mb_substr($failure->code, 0, 32),
            'http_status' => $failure->httpStatus,
            'updated_at'  => Carbon::now()->toDateTimeString(),
        ];

        if ($refund) {
            $values['attempts'] = max(0, $attempts - 1);
            $values['status'] = $values['attempts'] === 0 ? 'pending' : 'retrying';
        } elseif (!$failure->isTemporary()) {
            $values['status'] = 'refused';
        } elseif ($attempts >= $this->maxAttempts()) {
            $values['status'] = 'unavailable';
        } else {
            $values['status'] = 'retrying';
        }

        $updated = DB::table('plaid_merchant_logos')
            ->where('id', $rowId)
            ->where('claim_token', $token)
            ->update($values);

        if ($updated === 1 && $refund) {
            Cache::put(self::OFFLINE_UNTIL_KEY, Carbon::now()->addMinutes(self::OFFLINE_PAUSE_MINUTES)->getTimestamp(), now()->addDay());
        }

        return $updated === 1;
    }

    /** Whether the node is in an offline pause (no dispatch until it ends). */
    public function offline(): bool
    {
        $until = Cache::get(self::OFFLINE_UNTIL_KEY);

        return is_numeric($until) && Carbon::now()->getTimestamp() < (int) $until;
    }

    /** @return int the streak after this result */
    private function noteStreak(bool $unreachable): int
    {
        $streak = $unreachable ? ((int) Cache::get(self::STREAK_KEY, 0)) + 1 : 0;
        Cache::put(self::STREAK_KEY, $streak, now()->addDay());

        return $streak;
    }

    private function maxAttempts(): int
    {
        return (int) config('plaid-integration.logo_max_attempts', 5);
    }
}
