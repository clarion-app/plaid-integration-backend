<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;

/**
 * What the screen says about one link's statements. Pure: no query; the
 * caller loads the rows. First match wins, and a condition the owner must act
 * on, or that stops every download, outranks a transient one. Every sentence
 * is a constant: no Plaid text, attempt id, file name or error code ever
 * reaches the output. The same block is the Item's `statements` and the
 * Statements screen's link entry, so the two screens cannot disagree.
 */
final class StatementStatus
{
    public const STATE_REMOVED = 'removed';
    public const STATE_OTHER_NODE = 'other_node';
    public const STATE_PAUSED = 'paused';
    public const STATE_NOT_APPLICABLE = 'not_applicable';
    public const STATE_WAITING = 'waiting';
    public const STATE_UNAVAILABLE = 'unavailable';
    public const STATE_NOT_CONSENTED = 'not_consented';
    public const STATE_STORAGE_FULL = 'storage_full';
    public const STATE_CHECKING = 'checking';
    public const STATE_NOT_READY = 'not_ready';
    public const STATE_FAILED = 'failed';
    public const STATE_CURRENT = 'current';

    public const REMOVED_MESSAGE = 'Statements are no longer updated because the link was removed.';
    public const OTHER_NODE_MESSAGE = 'Statements are checked and downloaded, and can be added, on the node where this link was made.';
    public const PAUSED_LINK_MESSAGE = 'Statements are not updated while this link cannot download. They will be checked again after it is repaired.';
    public const PAUSED_KEYS_MESSAGE = 'Statements are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    public const WAITING_HISTORY_MESSAGE = "Statements will appear after this link's transactions have downloaded.";
    public const NOT_CONSENTED_MESSAGE = "Add statements to keep this link's bank statements on this node.";
    public const STORAGE_FULL_MESSAGE = 'Storage for statements on this node is full. Waiting statements will be downloaded once there is room.';
    public const WAITING_FIRST_MESSAGE = 'Statements will appear in a few minutes.';
    public const REFRESH_UNAVAILABLE_MESSAGE = 'Plaid does not collect new statements for this link automatically, so statements issued after it was linked may not appear.';

    private const PRODUCT = 'statements';

    /** Outcomes that carry a sentence worth showing while a later check runs or after it failed. */
    private const FAILURE_OUTCOMES = ['failed', 'link_error', 'stopped'];

    /**
     * @param ?PlaidActionMemo     $memo       the link's `statements` memo
     * @param ?PlaidProductRefusal $keysRefusal the owner's refusal row for the keys; only an explicit `statements` one counts
     * @param ?Carbon              $lastStoredAt the newest `stored_at` of the link's statements
     *
     * @return array{state: string, reason: ?string, message: ?string, checked_at: ?string, last_stored_at: ?string, next_check_at: ?string, downloading: bool, consent_offered: bool}
     */
    public static function view(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidStatementCheck $check,
        ?PlaidActionMemo $memo,
        ?PlaidConsentStep $step,
        bool $hasSecret,
        bool $keysChanged,
        bool $hasStatementAccounts,
        bool $hasOpenStatementAccounts,
        ?PlaidProductRefusal $keysRefusal,
        ?PlaidInstitution $institution,
        ?Carbon $lastStoredAt,
        Carbon $now,
    ): array {
        [$status, $message, $reason, $nextCheckAt, $offered] = self::decide(
            $item, $state, $check, $memo, $step, $hasSecret, $keysChanged, $hasStatementAccounts, $hasOpenStatementAccounts, $keysRefusal, $institution, $now
        );

        return [
            'state'           => $status,
            'reason'          => $reason,
            'message'         => $message,
            'checked_at'      => ItemResource::iso($check?->completed_at),
            'last_stored_at'  => ItemResource::iso($lastStoredAt),
            'next_check_at'   => $nextCheckAt,
            'downloading'     => self::downloading($check, $now),
            'consent_offered' => $offered,
        ];
    }

    /** A download attempt is in progress while its claim is set and within its own bound, read strictly. */
    private static function downloading(?PlaidStatementCheck $check, Carbon $now): bool
    {
        $startedAt = $check?->download_started_at;

        return $check !== null
            && $check->download_attempt_id !== null
            && $startedAt !== null
            && $now->getTimestamp() < $startedAt->getTimestamp() + StatementDownloadClaims::inProgressBound();
    }

    /** @return array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: bool} state, message, reason, next_check_at, consent_offered */
    private static function decide(
        PlaidItem $item,
        ?PlaidItemSyncState $state,
        ?PlaidStatementCheck $check,
        ?PlaidActionMemo $memo,
        ?PlaidConsentStep $step,
        bool $hasSecret,
        bool $keysChanged,
        bool $hasAccounts,
        bool $hasOpenAccounts,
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

        $consented = $item->hasConsented(self::PRODUCT);

        // Row 4.
        if (!$hasAccounts || (!$consented && !$hasOpenAccounts)) {
            return [self::STATE_NOT_APPLICABLE, null, null, null, false];
        }

        // Row 5.
        if ($base === RecurringEligibility::WAITING) {
            return [self::STATE_WAITING, self::WAITING_HISTORY_MESSAGE, null, null, false];
        }

        // Another product's memo never changes a statements answer.
        if ($memo !== null && $memo->action !== OnDemandCatalog::ACTION_STATEMENTS) {
            $memo = null;
        }

        $grantedAt = ($step !== null && $step->outcome === 'granted') ? $step->confirmed_at : null;
        $live = ConsentAvailability::liveMemo($memo, $grantedAt, $now);

        // Only an explicit refusal counts; the ladder's inferred one never hides the consent action.
        $refusalLive = $keysRefusal !== null
            && $keysRefusal->product === self::PRODUCT
            && $keysRefusal->retry_at !== null
            && $keysRefusal->retry_at->getTimestamp() > $now->getTimestamp();

        // Row 6.
        if ($live?->kind === OnDemandCatalog::REASON_PLAN) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::PLAN_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS], OnDemandCatalog::REASON_PLAN, ItemResource::iso($live->retry_at), false];
        }
        if (!$consented && $refusalLive) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::PLAN_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS], OnDemandCatalog::REASON_PLAN, ItemResource::iso($keysRefusal->retry_at), false];
        }

        // Row 7.
        if ($live?->kind === OnDemandCatalog::REASON_INSTITUTION) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS], OnDemandCatalog::REASON_INSTITUTION, ItemResource::iso($live->retry_at), false];
        }
        if (!$consented && ProductAccounts::institutionOffers(self::PRODUCT, $institution) === false) {
            return [self::STATE_UNAVAILABLE, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS], OnDemandCatalog::REASON_INSTITUTION, null, false];
        }

        // Rows 8 and 8a. The step is offered only while the link has an open statement account,
        // the same input the offer rule reads.
        $consentMemo = $live?->kind === OnDemandCatalog::REASON_CONSENT;
        if (!$consented || ($consentMemo && $hasOpenAccounts)) {
            $message = $consentMemo
                ? OnDemandCatalog::CONSENT_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS]
                : self::NOT_CONSENTED_MESSAGE;

            return [self::STATE_NOT_CONSENTED, $message, null, null, true];
        }

        // Row 9: storage full stops every download, so it outranks the transient states.
        if ($check?->storage_full_at !== null) {
            return [self::STATE_STORAGE_FULL, self::STORAGE_FULL_MESSAGE, null, null, false];
        }

        $outcome = $check?->outcome;
        $sentence = in_array($outcome, self::FAILURE_OUTCOMES, true) ? $check->message : null;

        // Row 10: a check in progress, within the claim's own bound, read from its last progress.
        $progressAt = $check?->progress_at ?? $check?->requested_at;
        if ($check !== null && $check->state === 'requesting' && $progressAt !== null
            && $now->getTimestamp() < $progressAt->getTimestamp() + StatementCheckClaims::inProgressBound()) {
            return [self::STATE_CHECKING, $sentence, null, null, false];
        }

        // Row 11: no outcome has ever been recorded on this node.
        if ($check === null || $outcome === null) {
            return [self::STATE_WAITING, self::WAITING_FIRST_MESSAGE, null, null, false];
        }

        // Row 12.
        if ($outcome === 'not_ready') {
            return [self::STATE_NOT_READY, OnDemandCatalog::NOT_READY_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS_LIST], null, null, false];
        }

        // Row 13: a failure, which a first check can be as well as a later one. A check that was
        // stopped before it asked shows its earlier failure only if there was one.
        if (in_array($outcome, ['failed', 'link_error'], true) || ($outcome === 'stopped' && $check->message !== null)) {
            return [self::STATE_FAILED, $check->message ?? OnDemandCatalog::PLAIN_MESSAGES[OnDemandCatalog::ACTION_STATEMENTS_LIST], null, null, false];
        }

        // A check that was stopped or answered "unavailable" before any success has produced nothing yet.
        if ($check->completed_at === null && $outcome !== 'ok') {
            return [self::STATE_WAITING, self::WAITING_FIRST_MESSAGE, null, null, false];
        }

        // Row 14.
        $refreshUnavailable = $check->refresh_unavailable_until !== null
            && $check->refresh_unavailable_until->getTimestamp() > $now->getTimestamp();

        return [self::STATE_CURRENT, $refreshUnavailable ? self::REFRESH_UNAVAILABLE_MESSAGE : null, null, null, false];
    }
}
