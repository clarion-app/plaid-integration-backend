<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentCheck;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * What the screen says about one link's investments. Pure: no query; the
 * caller loads the rows. First match wins. Every sentence is a constant: no
 * Plaid text, attempt id or error code ever reaches the output. The same
 * block is the Item's `investments` and the Investments screen's link entry,
 * so the two screens cannot disagree.
 */
final class InvestmentStatus
{
    public const STATE_REMOVED = 'removed';
    public const STATE_OTHER_NODE = 'other_node';
    public const STATE_PAUSED = 'paused';
    public const STATE_NOT_APPLICABLE = 'not_applicable';
    public const STATE_WAITING = 'waiting';
    public const STATE_UNAVAILABLE = 'unavailable';
    public const STATE_NOT_CONSENTED = 'not_consented';
    public const STATE_CHECKING = 'checking';
    public const STATE_NOT_READY = 'not_ready';
    public const STATE_FAILED = 'failed';
    public const STATE_DOWNLOADING = 'downloading';
    public const STATE_CURRENT = 'current';

    public const REMOVED_MESSAGE = 'Investment details are no longer updated because the link was removed.';
    public const OTHER_NODE_MESSAGE = 'Investment details are checked, and can be added, on the node where this link was made.';
    public const PAUSED_LINK_MESSAGE = 'Investment details are not updated while this link cannot download. They will be checked again after it is repaired.';
    public const PAUSED_KEYS_MESSAGE = 'Investment details are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    public const WAITING_HISTORY_MESSAGE = "Investment details will appear after this link's transactions have downloaded.";
    public const NOT_CONSENTED_MESSAGE = "Add investment details to see the holdings and activity of this link's investment accounts.";
    public const WAITING_FIRST_MESSAGE = 'Investment details will appear in a few minutes.';
    public const DOWNLOADING_MESSAGE = 'Investment transactions are still being downloaded. Clarion will continue shortly.';
    public const GAP_MESSAGE = 'Some investment transactions may be missing; Clarion will re-read them next month.';

    /** Seconds past a check's last progress after which a `requesting` row is treated as dead. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    private const PRODUCT = 'investments';

    /**
     * How long a check that has not moved still counts as running: the
     * transactions call's timeout and the connect timeout, and a margin.
     * The claim reads this same value.
     */
    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.investments_transactions_timeout_seconds', 150)
            + (int) config('plaid-integration.investments_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }

    /**
     * @param ?PlaidActionMemo     $memo       the link's `investments` memo
     * @param ?PlaidProductRefusal $keysRefusal the owner's refusal row for the keys; only an explicit `investments` one counts
     *
     * @return array{state: string, reason: ?string, failed_part: ?string, message: ?string, holdings_received_at: ?string, transactions_received_at: ?string, checked_at: ?string, next_check_at: ?string, consent_offered: bool}
     */
    public static function view(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidInvestmentCheck $check,
        ?PlaidActionMemo $memo,
        ?PlaidConsentStep $step,
        bool $hasSecret,
        bool $keysChanged,
        bool $hasInvestmentAccounts,
        ?PlaidProductRefusal $keysRefusal,
        ?PlaidInstitution $institution,
        ?Carbon $holdingsReceivedAt,
        ?Carbon $transactionsReceivedAt,
        Carbon $now,
    ): array {
        [$status, $message, $reason, $nextCheckAt, $offered, $failedPart] = self::decide(
            $item, $state, $check, $memo, $step, $hasSecret, $keysChanged, $hasInvestmentAccounts, $keysRefusal, $institution, $now
        );

        return [
            'state'                    => $status,
            'reason'                   => $reason,
            'failed_part'              => $failedPart,
            'message'                  => $message,
            'holdings_received_at'     => ItemResource::iso($holdingsReceivedAt),
            'transactions_received_at' => ItemResource::iso($transactionsReceivedAt),
            'checked_at'               => ItemResource::iso($check?->completed_at),
            'next_check_at'            => $nextCheckAt,
            'consent_offered'          => $offered,
        ];
    }

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: bool, 5: ?string} state, message, reason, next_check_at, consent_offered, failed_part */
    private static function decide(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidInvestmentCheck $check,
        ?PlaidActionMemo $memo,
        ?PlaidConsentStep $step,
        bool $hasSecret,
        bool $keysChanged,
        bool $hasAccounts,
        ?PlaidProductRefusal $keysRefusal,
        ?PlaidInstitution $institution,
        Carbon $now,
    ): array {
        // Rows 1 to 3b.
        $base = RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret);
        if ($base === RecurringEligibility::REMOVED) {
            return [self::STATE_REMOVED, self::REMOVED_MESSAGE, null, null, false, null];
        }
        if ($base === RecurringEligibility::OTHER_NODE) {
            return [self::STATE_OTHER_NODE, self::OTHER_NODE_MESSAGE, null, null, false, null];
        }
        $cannotDownload = $state !== null && in_array($state->status, SyncDispatcher::UNSYNCABLE_STATUSES, true);
        if ($cannotDownload || LiabilityEligibility::consentExpired($item, $state, $now)) {
            return [self::STATE_PAUSED, self::PAUSED_LINK_MESSAGE, null, null, false, null];
        }
        if ($base === RecurringEligibility::PAUSED) {
            return [self::STATE_PAUSED, self::PAUSED_KEYS_MESSAGE, null, null, false, null];
        }

        // Row 4.
        if (!$hasAccounts) {
            return [self::STATE_NOT_APPLICABLE, null, null, null, false, null];
        }

        // Row 5.
        if ($base === RecurringEligibility::WAITING) {
            return [self::STATE_WAITING, self::WAITING_HISTORY_MESSAGE, null, null, false, null];
        }

        // Another product's memo never changes an investments answer.
        if ($memo !== null && $memo->action !== OnDemandCatalog::ACTION_INVESTMENTS) {
            $memo = null;
        }

        $consented = $item->hasConsented(self::PRODUCT);
        $grantedAt = ($step !== null && $step->outcome === 'granted') ? $step->confirmed_at : null;
        $live = ConsentAvailability::liveMemo($memo, $grantedAt, $now);

        // Only an explicit refusal counts; the ladder's inferred one never hides the consent action.
        $refusalLive = $keysRefusal !== null
            && $keysRefusal->product === self::PRODUCT
            && $keysRefusal->retry_at !== null
            && $keysRefusal->retry_at->getTimestamp() > $now->getTimestamp();

        // Row 6.
        if ($live?->kind === OnDemandCatalog::REASON_PLAN) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::PLAN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENTS], OnDemandCatalog::REASON_PLAN, ItemResource::iso($live->retry_at), false, null];
        }
        if (!$consented && $refusalLive) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::PLAN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENTS], OnDemandCatalog::REASON_PLAN, ItemResource::iso($keysRefusal->retry_at), false, null];
        }

        // Row 7.
        if ($live?->kind === OnDemandCatalog::REASON_INSTITUTION) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[OnDemandCatalog::ACTION_INVESTMENTS], OnDemandCatalog::REASON_INSTITUTION, ItemResource::iso($live->retry_at), false, null];
        }
        if (!$consented && ProductAccounts::institutionOffers(self::PRODUCT, $institution) === false) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[OnDemandCatalog::ACTION_INVESTMENTS], OnDemandCatalog::REASON_INSTITUTION, null, false, null];
        }

        // Rows 8 and 8a.
        $consentMemo = $live?->kind === OnDemandCatalog::REASON_CONSENT;
        if (!$consented || $consentMemo) {
            $message = $consentMemo
                ? OnDemandCatalog::CONSENT_MESSAGES[OnDemandCatalog::ACTION_INVESTMENTS]
                : self::NOT_CONSENTED_MESSAGE;

            return [self::STATE_NOT_CONSENTED, $message, null, null, true, null];
        }

        // Row 9: a check in progress, within the claim's own bound, read from its last progress.
        $progressAt = $check?->progress_at ?? $check?->requested_at;
        if ($check !== null && $check->state === 'requesting' && $progressAt !== null
            && $now->getTimestamp() < $progressAt->getTimestamp() + self::inProgressBound()) {
            return [self::STATE_CHECKING, $check->message, null, null, false, null];
        }

        // Row 10: no check has ever been answered on this node.
        if ($check === null || $check->outcome === null) {
            return [self::STATE_WAITING, self::WAITING_FIRST_MESSAGE, null, null, false, null];
        }

        // Row 11.
        if ($check->outcome === 'not_ready') {
            return [self::STATE_NOT_READY, OnDemandCatalog::NOT_READY_MESSAGES[OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS], null, null, false, null];
        }

        // Row 12.
        $failed = in_array($check->outcome, ['failed', 'link_error'], true)
            || ($check->outcome === 'partial' && $check->failed_part !== null);
        if ($failed) {
            $part = $check->failed_part;
            $fallback = $part === 'transactions'
                ? OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENT_TRANSACTIONS]
                : OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_INVESTMENT_HOLDINGS];

            return [self::STATE_FAILED, $check->message ?? $fallback, null, null, false, $part];
        }

        // Row 13: cut short by the page cap, the run deadline or a shift.
        if ($check->outcome === 'partial') {
            return [self::STATE_DOWNLOADING, self::DOWNLOADING_MESSAGE, null, null, false, null];
        }

        // Row 14.
        return [self::STATE_CURRENT, $check->gap_noted_at !== null ? self::GAP_MESSAGE : null, null, null, false, null];
    }
}
