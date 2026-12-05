<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Carbon\CarbonInterface;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;

/**
 * The pure derivations of a link's connection health. Each is a function of
 * the stored row, its stored status (the `syncState` relation) and `now`; none
 * is stored. The windows come from config.
 */
final class ConnectionHealth
{
    public const CONSENT_AWAITING_CHECK = 'awaiting_check';
    public const CONSENT_EXPIRED = 'expired';
    public const CONSENT_EXPIRING_SOON = 'expiring_soon';
    public const CONSENT_OK = 'ok';

    public static function consentState(PlaidItem $item, CarbonInterface $now): ?string
    {
        if (self::isEnding($item) || $item->consent_expires_at === null) {
            return null;
        }

        $expires = $item->consent_expires_at;
        $inWindow = $expires->lessThanOrEqualTo($now->copy()->addDays(self::warningDays()));

        // A check in the repair's own second is not counted as following it:
        // stored times are whole seconds. The claim keeps the recheck then.
        $repaired = $item->repaired_at;
        if (
            $repaired !== null
            && ($item->health_checked_at === null || $repaired->greaterThanOrEqualTo($item->health_checked_at))
            && $inWindow
            && $now->lessThan($repaired->copy()->addHours((int) config('plaid-integration.consent_awaiting_check_hours', 13)))
        ) {
            return self::CONSENT_AWAITING_CHECK;
        }

        if ($expires->lessThanOrEqualTo($now)) {
            return self::CONSENT_EXPIRED;
        }

        return $inWindow ? self::CONSENT_EXPIRING_SOON : self::CONSENT_OK;
    }

    public static function needsRenewal(PlaidItem $item, CarbonInterface $now): bool
    {
        return $item->consent_expires_at !== null
            && $item->consent_expires_at->lessThanOrEqualTo($now->copy()->addDays(self::warningDays()));
    }

    public static function isStale(PlaidItem $item, CarbonInterface $now): ?bool
    {
        $success = $item->bank_last_success_at;
        $failure = $item->bank_last_failure_at;

        if (self::isEnding($item) || ($success === null && $failure === null)) {
            return null;
        }

        if ($success === null) {
            return true;
        }

        if ($success->lessThan($now->copy()->subHours((int) config('plaid-integration.bank_stale_hours', 48)))) {
            return true;
        }

        return $failure !== null && $failure->greaterThan($success);
    }

    public static function bankLatestFailed(PlaidItem $item): ?bool
    {
        $success = $item->bank_last_success_at;
        $failure = $item->bank_last_failure_at;

        if ($success === null && $failure === null) {
            return null;
        }

        return $failure !== null && ($success === null || $failure->greaterThan($success));
    }

    public static function outageApplies(PlaidItem $item, ?PlaidInstitution $institution, CarbonInterface $now): bool
    {
        if ($institution === null
            || $item->syncState?->status !== PlaidItemSyncState::STATUS_FAILED
            || !in_array($institution->health, ['degraded', 'down'], true)
            || $institution->health_checked_at === null
        ) {
            return false;
        }

        $fresh = (int) config('plaid-integration.institution_health_fresh_hours', 26);

        return $institution->health_checked_at->greaterThanOrEqualTo($now->copy()->subHours($fresh));
    }

    /** Removing or disconnected: no health is reported for the link. */
    private static function isEnding(PlaidItem $item): bool
    {
        return $item->disconnected_at !== null
            || in_array($item->syncState?->status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true);
    }

    private static function warningDays(): int
    {
        return (int) config('plaid-integration.consent_warning_days', 7);
    }
}
