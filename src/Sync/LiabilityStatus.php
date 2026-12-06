<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * What the screen says about one link's liability detail. Pure: no query; the
 * caller loads the rows. First match wins. Every sentence is a constant: no
 * Plaid text, attempt id or error code ever reaches the output.
 */
final class LiabilityStatus
{
    public const STATE_REMOVED = 'removed';
    public const STATE_OTHER_NODE = 'other_node';
    public const STATE_PAUSED = 'paused';
    public const STATE_NOT_APPLICABLE = 'not_applicable';
    public const STATE_WAITING = 'waiting';
    public const STATE_UNAVAILABLE = 'unavailable';
    public const STATE_NOT_CONSENTED = 'not_consented';
    public const STATE_CHECKING = 'checking';
    public const STATE_FAILED = 'failed';
    public const STATE_CURRENT = 'current';

    public const REMOVED_MESSAGE = 'Liability details are no longer updated because the link was removed.';
    public const OTHER_NODE_MESSAGE = 'Liability details are checked, and can be added, on the node where this link was made.';
    public const PAUSED_LINK_MESSAGE = 'Liability details are not updated while this link cannot download. They will be checked again after it is repaired.';
    public const PAUSED_KEYS_MESSAGE = 'Liability details are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    public const WAITING_HISTORY_MESSAGE = "Liability details will appear after this link's transactions have downloaded.";
    public const NOT_CONSENTED_MESSAGE = "Add liability details to see what you owe and when on this link's cards and loans.";
    public const WAITING_FIRST_MESSAGE = 'Liability details will appear in a few minutes.';

    private const PRODUCT = 'liabilities';

    /**
     * @param ?PlaidActionMemo $memo the link's `liabilities` memo
     *
     * @return array{state: string, reason: ?string, message: ?string, received_at: ?string, checked_at: ?string, next_check_at: ?string, consent_offered: bool}
     */
    public static function view(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidLiabilityCheck $check,
        ?PlaidActionMemo $memo,
        ?PlaidConsentStep $step,
        bool $hasSecret,
        bool $keysChanged,
        bool $hasLiabilityAccounts,
        ?PlaidProductRefusal $keysRefusal,
        ?PlaidInstitution $institution,
        ?Carbon $lastReceivedAt,
        Carbon $now,
    ): array {
        [$status, $message, $reason, $nextCheckAt, $offered] = self::decide(
            $item, $state, $check, $memo, $step, $hasSecret, $keysChanged, $hasLiabilityAccounts, $keysRefusal, $institution, $now
        );

        return [
            'state'           => $status,
            'reason'          => $reason,
            'message'         => $message,
            'received_at'     => ItemResource::iso($lastReceivedAt),
            'checked_at'      => ItemResource::iso($check?->received_at),
            'next_check_at'   => $nextCheckAt,
            'consent_offered' => $offered,
        ];
    }

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: bool} state, message, reason, next_check_at, consent_offered */
    private static function decide(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidLiabilityCheck $check,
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
            return [self::STATE_REMOVED, self::REMOVED_MESSAGE, null, null, false];
        }
        if ($base === RecurringEligibility::OTHER_NODE) {
            return [self::STATE_OTHER_NODE, self::OTHER_NODE_MESSAGE, null, null, false];
        }
        $cannotDownload = $state !== null && in_array($state->status, SyncDispatcher::UNSYNCABLE_STATUSES, true);
        if ($cannotDownload || LiabilityEligibility::consentExpired($item, $state, $now)) {
            return [self::STATE_PAUSED, self::PAUSED_LINK_MESSAGE, null, null, false];
        }
        if ($base === RecurringEligibility::PAUSED) {
            return [self::STATE_PAUSED, self::PAUSED_KEYS_MESSAGE, null, null, false];
        }

        // Row 4.
        if (!$hasAccounts) {
            return [self::STATE_NOT_APPLICABLE, null, null, null, false];
        }

        // Row 5.
        if ($base === RecurringEligibility::WAITING) {
            return [self::STATE_WAITING, self::WAITING_HISTORY_MESSAGE, null, null, false];
        }

        $consented = $item->hasConsented(self::PRODUCT);
        $grantedAt = ($step !== null && $step->outcome === 'granted') ? $step->confirmed_at : null;
        $live = ConsentAvailability::liveMemo($memo, $grantedAt, $now);
        $refusalLive = $keysRefusal !== null && $keysRefusal->retry_at !== null && $keysRefusal->retry_at->getTimestamp() > $now->getTimestamp();

        // Row 6.
        if ($live?->kind === OnDemandCatalog::REASON_PLAN) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::PLAN_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES], OnDemandCatalog::REASON_PLAN, ItemResource::iso($live->retry_at), false];
        }
        if (!$consented && $refusalLive) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::PLAN_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES], OnDemandCatalog::REASON_PLAN, ItemResource::iso($keysRefusal->retry_at), false];
        }

        // Row 7.
        if ($live?->kind === OnDemandCatalog::REASON_INSTITUTION) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES], OnDemandCatalog::REASON_INSTITUTION, ItemResource::iso($live->retry_at), false];
        }
        if (!$consented && $institution?->supports_liabilities === false) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES], OnDemandCatalog::REASON_INSTITUTION, null, false];
        }

        // Rows 8 and 8a.
        $consentMemo = $live?->kind === OnDemandCatalog::REASON_CONSENT;
        if (!$consented || $consentMemo) {
            $message = $consentMemo
                ? OnDemandCatalog::CONSENT_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES]
                : self::NOT_CONSENTED_MESSAGE;

            return [self::STATE_NOT_CONSENTED, $message, null, null, true];
        }

        // Row 9: a request in progress, within the claim's own bound.
        if ($check !== null && $check->state === 'requesting' && $check->requested_at !== null
            && $now->getTimestamp() < $check->requested_at->getTimestamp() + LiabilityCheckClaims::inProgressBound()) {
            return [self::STATE_CHECKING, $check->message, null, null, false];
        }

        // Row 10: no request has ever been answered on this node.
        if ($check === null || $check->outcome === null) {
            return [self::STATE_WAITING, self::WAITING_FIRST_MESSAGE, null, null, false];
        }

        // Row 11.
        if (in_array($check->outcome, ['failed', 'link_error'], true)) {
            return [
                self::STATE_FAILED,
                $check->message ?? OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_LIABILITIES],
                null,
                null,
                false,
            ];
        }

        // Row 12.
        return [self::STATE_CURRENT, null, null, null, false];
    }
}
