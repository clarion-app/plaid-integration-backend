<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of `plaid_consent_steps`: the progress of adding a product
 * to an existing link. It never writes the link, its sync state, its
 * accounts or its transactions.
 *
 * Lock order: the link's sync state first, then the step. The step is
 * inserted before it is locked, so a row that does not exist yet is never
 * locked (that would take a gap lock). Nothing here calls Plaid.
 */
final class ConsentSteps
{
    /** `/item/get` confirmations one started step may claim. */
    public const MAX_CONFIRMATIONS = 4;

    public const GRANTED = 'granted';
    public const NOT_GRANTED = 'not_granted';
    public const UNCONFIRMED = 'unconfirmed';
    public const ALREADY_CONSENTED = ConsentAvailability::ALREADY_CONSENTED;
    public const NOTHING_TO_CONFIRM = 'nothing_to_confirm';
    public const CONFIRMING = 'confirming';
    public const START_FAILED = 'start_failed';

    private const STATE_IDLE = 'idle';
    private const STATE_STARTED = 'started';
    private const STATE_CONFIRMING = 'confirming';

    /** The fixed sentence of an outcome, or null when it has none. */
    public static function message(string $outcome, string $product = 'liabilities'): ?string
    {
        return match ($outcome) {
            self::GRANTED     => ConsentCatalog::GRANTED_MESSAGES[$product] ?? null,
            self::NOT_GRANTED => ConsentCatalog::NOT_GRANTED_MESSAGES[$product] ?? null,
            self::UNCONFIRMED => ConsentCatalog::UNCONFIRMED,
            default           => null,
        };
    }

    /**
     * Start the step: the offer rule, then the step row `started` with a new
     * start time and no confirmations used. Returns the 409 body when the
     * link may not be offered the step (nothing is written), null once the
     * step is started.
     */
    public function start(PlaidItem $item, string $product, Carbon $now): ?array
    {
        return DB::transaction(function () use ($item, $product, $now) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            $row = PlaidItem::find($item->id);
            if ($row === null) {
                return ['error' => ConsentAvailability::LINK_UNAVAILABLE];
            }

            $refusal = self::refusal($row, $state, $product, $now);
            if ($refusal !== null) {
                return $refusal;
            }

            self::lockedStep($row, $product, $now)->forceFill([
                'state'              => self::STATE_STARTED,
                'started_at'         => $now,
                'confirm_attempt_id' => null,
                'confirm_claimed_at' => null,
                'confirm_attempts'   => 0,
            ])->save();

            return null;
        });
    }

    /**
     * Plaid refused to issue the token: the step goes back to `idle`. Only the
     * start this call made is ended, so a later start from another tab is
     * left alone.
     */
    public function markStartFailed(PlaidItem $item, string $product, Carbon $startedAt): void
    {
        DB::transaction(function () use ($item, $product, $startedAt) {
            PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();

            $step = self::lockedStep($item, $product, $startedAt);
            if ($step->state !== self::STATE_STARTED || $step->started_at === null
                || $step->started_at->getTimestamp() !== $startedAt->getTimestamp()) {
                return;
            }

            $step->forceFill(['state' => self::STATE_IDLE, 'outcome' => self::START_FAILED])->save();
        });
    }

    /**
     * Plaid refused the start because the product is not available: for the
     * plan (the owner's keys lack it) or for the institution. One second
     * transaction, taking the sync-state lock first, then the keys refusal or
     * the memo (each inserted before it is locked), then the step. Returns the
     * 409 body. A link that has gone or is being removed by now gets only its
     * step put back to `idle` (no memo, no refusal) and `link_unavailable`.
     *
     * @return array<string, mixed>
     */
    public function markProductUnavailable(PlaidItem $item, string $product, Carbon $startedAt, string $reason, ?string $errorCode): array
    {
        return DB::transaction(function () use ($item, $product, $startedAt, $reason, $errorCode) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            $row = PlaidItem::find($item->id);

            if ($state === null || $row === null || $row->disconnected_at !== null || TransactionSyncer::isStopped($state)) {
                $this->endStart($item, $product, $startedAt);

                return ['error' => ConsentAvailability::LINK_UNAVAILABLE];
            }

            $userId = (string) $row->user_id;
            $now = Carbon::now()->startOfSecond();

            if ($reason === OnDemandCatalog::REASON_PLAN) {
                $fingerprint = LinkAvailability::fingerprintOf(PlaidCredential::where('user_id', $userId)->first());
                $retryAt = null;
                if ($fingerprint !== null) {
                    ProductRefusals::remember($userId, $fingerprint, $product, $errorCode, $now);
                    $retryAt = ProductRefusals::live($userId, $fingerprint, $product, $now)?->retry_at;
                }
                $message = OnDemandCatalog::PLAN_MESSAGES[$product] ?? null;
            } else {
                $retryAt = $startedAt->copy()->startOfSecond()
                    ->addHours(OnDemandCatalog::productMemoHours($product, OnDemandCatalog::REASON_INSTITUTION))
                    ->addSecond();
                $message = OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[$product] ?? null;
                ActionMemos::remember(
                    $row,
                    $userId,
                    $product,
                    ['reason' => OnDemandCatalog::REASON_INSTITUTION, 'message' => $message],
                    $errorCode,
                    $now,
                    $retryAt,
                );
            }

            $this->endStart($item, $product, $startedAt, ConsentAvailability::PRODUCT_UNAVAILABLE);

            return [
                'error'    => ConsentAvailability::PRODUCT_UNAVAILABLE,
                'message'  => $message,
                'reason'   => $reason,
                'retry_at' => $retryAt === null ? null : ItemResource::iso($retryAt),
            ];
        });
    }

    /** Puts the step this start made back to `idle`; a newer start is left alone. */
    private function endStart(PlaidItem $item, string $product, Carbon $startedAt, string $outcome = self::START_FAILED): void
    {
        $step = self::lockedStep($item, $product, $startedAt);
        if ($step->state !== self::STATE_STARTED || $step->started_at === null
            || $step->started_at->getTimestamp() !== $startedAt->getTimestamp()) {
            return;
        }

        $step->forceFill(['state' => self::STATE_IDLE, 'outcome' => $outcome])->save();
    }

    /**
     * Claim one confirmation. Rows 1 to 6 of the offer rule come first (a
     * refusal is a 409; "already consented" is an answer, not an error), then
     * the step: it must be `started` inside its window, not claimed by another
     * completion a moment ago, and within the confirmation cap.
     */
    public function claimConfirmation(PlaidItem $item, string $product, Carbon $now): ConsentClaim
    {
        return DB::transaction(function () use ($item, $product, $now) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            $row = PlaidItem::find($item->id);
            if ($row === null) {
                return ConsentClaim::refused(['error' => ConsentAvailability::LINK_UNAVAILABLE]);
            }

            $refusal = self::refusal($row, $state, $product, $now, forCompletion: true);
            if ($refusal !== null) {
                return $refusal['error'] === ConsentAvailability::ALREADY_CONSENTED
                    ? ConsentClaim::answered(self::ALREADY_CONSENTED)
                    : ConsentClaim::refused($refusal);
            }

            // The sync-state lock above already serialises every writer of the
            // step, so reading it plainly never creates a row and never locks a gap.
            $step = PlaidConsentStep::where('plaid_item_id', $item->id)->where('product', $product)->first();
            if ($step === null
                || !in_array($step->state, [self::STATE_STARTED, self::STATE_CONFIRMING], true)
                || $step->started_at === null
                || $now->getTimestamp() - $step->started_at->getTimestamp() > self::windowSeconds()) {
                return ConsentClaim::answered(self::NOTHING_TO_CONFIRM);
            }

            if ($step->state === self::STATE_CONFIRMING && $step->confirm_claimed_at !== null
                && $now->getTimestamp() - $step->confirm_claimed_at->getTimestamp() < self::busySeconds()) {
                return ConsentClaim::answered(self::CONFIRMING);
            }

            if ((int) $step->confirm_attempts >= self::MAX_CONFIRMATIONS) {
                $step = PlaidConsentStep::whereKey($step->id)->lockForUpdate()->firstOrFail();
                $step->forceFill(['state' => self::STATE_IDLE, 'outcome' => self::UNCONFIRMED])->save();

                return ConsentClaim::answered(self::NOTHING_TO_CONFIRM);
            }

            $credential = PlaidCredential::where('user_id', (string) $row->user_id)->first();
            $secret = PlaidItemSecret::where('plaid_item_id', $item->id)->first();
            if ($credential === null || $secret === null) {
                return ConsentClaim::refused(['error' => ConsentAvailability::LINK_UNAVAILABLE]);
            }

            $attemptId = (string) Str::uuid();
            $step = PlaidConsentStep::whereKey($step->id)->lockForUpdate()->firstOrFail();
            $step->forceFill([
                'state'              => self::STATE_CONFIRMING,
                'confirm_attempt_id' => $attemptId,
                'confirm_claimed_at' => $now,
                'confirm_attempts'   => (int) $step->confirm_attempts + 1,
            ])->save();

            return ConsentClaim::claimed($attemptId, $now, $credential, (string) $secret->access_token);
        });
    }

    /**
     * The confirmation was answered and stored: the step is `idle`, confirmed
     * at the claim time, `granted` when the record now holds the product and
     * `not_granted` otherwise. Never a memo. Fenced by the attempt, so a
     * newer start or claim is not overwritten. Returns the outcome.
     */
    public function finishConfirmation(PlaidItem $item, string $product, string $attemptId, Carbon $askedAt): string
    {
        return DB::transaction(function () use ($item, $product, $attemptId, $askedAt) {
            PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();

            $row = PlaidItem::find($item->id);
            $outcome = $row !== null && $row->hasConsented($product) ? self::GRANTED : self::NOT_GRANTED;

            $step = PlaidConsentStep::where('plaid_item_id', $item->id)->where('product', $product)->lockForUpdate()->first();
            if ($step === null || $step->state !== self::STATE_CONFIRMING || $step->confirm_attempt_id !== $attemptId) {
                return $outcome;
            }

            $step->forceFill([
                'state'              => self::STATE_IDLE,
                'confirm_attempt_id' => null,
                'confirmed_at'       => $askedAt,
                'outcome'            => $outcome,
                'last_error_code'    => null,
            ])->save();

            return $outcome;
        });
    }

    /**
     * The confirmation could not be answered: the step goes back to `started`
     * (the token is still good), or to `idle` once it has used every
     * confirmation it is allowed. The link is not touched.
     */
    public function releaseConfirmation(PlaidItem $item, string $product, string $attemptId, ?string $errorCode): void
    {
        DB::transaction(function () use ($item, $product, $attemptId, $errorCode) {
            PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();

            $step = PlaidConsentStep::where('plaid_item_id', $item->id)->where('product', $product)->lockForUpdate()->first();
            if ($step === null || $step->state !== self::STATE_CONFIRMING || $step->confirm_attempt_id !== $attemptId) {
                return;
            }

            $step->forceFill([
                'state'              => (int) $step->confirm_attempts >= self::MAX_CONFIRMATIONS ? self::STATE_IDLE : self::STATE_STARTED,
                'confirm_attempt_id' => null,
                'outcome'            => self::UNCONFIRMED,
                'last_error_code'    => $errorCode === null ? null : mb_substr($errorCode, 0, 64),
            ])->save();
        });
    }

    /**
     * Why $item may not be offered the step for $product, as a 409 body, or
     * null. `$forCompletion` leaves out the two rows that only matter before
     * a start (no card or loan, product unavailable). The caller holds the
     * link's sync-state lock; every read here is plain.
     *
     * @return array<string, mixed>|null
     */
    public static function refusal(PlaidItem $item, ?PlaidItemSyncState $state, string $product, Carbon $now, bool $forCompletion = false): ?array
    {
        $userId = (string) $item->user_id;
        $credential = PlaidCredential::where('user_id', $userId)->first();
        $fingerprint = LinkAvailability::fingerprintOf($credential);
        $memo = PlaidActionMemo::where('plaid_item_id', $item->id)->where('action', $product)->first();
        $step = PlaidConsentStep::where('plaid_item_id', $item->id)->where('product', $product)->first();
        $grantedAt = ($step !== null && $step->outcome === self::GRANTED) ? $step->confirmed_at : null;
        $keysRefusal = ProductRefusals::live($userId, $fingerprint, $product, $now);
        $institution = $item->institution_id === null
            ? null
            : PlaidInstitution::where('user_id', $userId)->where('institution_id', $item->institution_id)->first();
        $offers = ProductAccounts::institutionOffers($product, $institution);

        $code = ConsentAvailability::refusal(
            $item,
            $state,
            $product,
            LinkAvailability::keysChangedAgainst($item, $fingerprint),
            PlaidItemSecret::where('plaid_item_id', $item->id)->exists(),
            ProductAccounts::hasAny($product, PlaidAccount::where('plaid_item_id', $item->id)->get()),
            $memo,
            $grantedAt,
            $keysRefusal !== null,
            is_bool($offers) ? $offers : null,
            $now,
        );

        if ($code === null) {
            return null;
        }
        if ($forCompletion && in_array($code, [ConsentAvailability::NO_ACCOUNTS, ConsentAvailability::PRODUCT_UNAVAILABLE], true)) {
            return null;
        }

        return match ($code) {
            ConsentAvailability::NEEDS_REPAIR => ['error' => $code, 'message' => ConsentCatalog::NEEDS_REPAIR_MESSAGES[$product] ?? null],
            ConsentAvailability::KEYS_CHANGED => ['error' => $code, 'message' => LinkAvailability::KEYS_CHANGED_MESSAGE],
            ConsentAvailability::PRODUCT_UNAVAILABLE => self::unavailable($product, ConsentAvailability::liveMemo($memo, $grantedAt, $now), $keysRefusal),
            default => ['error' => $code],
        };
    }

    /** @return array<string, mixed> */
    private static function unavailable(string $product, ?PlaidActionMemo $live, mixed $keysRefusal): array
    {
        if ($live !== null && in_array($live->kind, [OnDemandCatalog::REASON_PLAN, OnDemandCatalog::REASON_INSTITUTION], true)) {
            $reason = $live->kind;
            $retryAt = ItemResource::iso($live->retry_at);
        } elseif ($keysRefusal !== null) {
            $reason = OnDemandCatalog::REASON_PLAN;
            $retryAt = ItemResource::iso($keysRefusal->retry_at);
        } else {
            $reason = OnDemandCatalog::REASON_INSTITUTION;
            $retryAt = null;
        }

        $message = $reason === OnDemandCatalog::REASON_PLAN
            ? OnDemandCatalog::PLAN_MESSAGES[$product] ?? null
            : OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[$product] ?? null;

        return [
            'error'    => ConsentAvailability::PRODUCT_UNAVAILABLE,
            'message'  => $message,
            'reason'   => $reason,
            'retry_at' => $retryAt,
        ];
    }

    /** The step row, inserted if it was missing and then locked. */
    private static function lockedStep(PlaidItem $item, string $product, Carbon $now): PlaidConsentStep
    {
        PlaidConsentStep::insertOrIgnore([[
            'id'               => (string) Str::uuid(),
            'plaid_item_id'    => $item->id,
            'user_id'          => (string) $item->user_id,
            'product'          => mb_substr($product, 0, 32),
            'state'            => self::STATE_IDLE,
            'confirm_attempts' => 0,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]]);

        return PlaidConsentStep::where('plaid_item_id', $item->id)->where('product', $product)->lockForUpdate()->firstOrFail();
    }

    private static function windowSeconds(): int
    {
        return (int) config('plaid-integration.consent_step_window_minutes', 240) * 60;
    }

    private static function busySeconds(): int
    {
        return (int) config('plaid-integration.consent_confirm_busy_seconds', 30);
    }
}
