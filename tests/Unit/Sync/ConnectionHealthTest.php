<?php

namespace Tests\Unit\Sync;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\ConnectionHealth;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The pure derivations of a link's connection health: consent state,
 * renewal, staleness, the bank's latest outcome and the institution outage.
 *
 * Every function reads only the row, its stored status (the `syncState`
 * relation) and `now`, so the items here are built in memory and never
 * saved. Each boundary is probed one second either side.
 */
class ConnectionHealthTest extends TestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-06 12:00:00', 'UTC');
        Carbon::setTestNow($this->now);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $modifier): CarbonImmutable
    {
        return $this->now->modify($modifier);
    }

    private function item(array $attributes = [], string $status = PlaidItemSyncState::STATUS_ACTIVE): PlaidItem
    {
        $item = new PlaidItem();
        $item->forceFill($attributes + [
            'consent_expires_at'   => null,
            'bank_last_success_at' => null,
            'bank_last_failure_at' => null,
            'health_checked_at'    => null,
            'repaired_at'          => null,
            'disconnected_at'      => null,
        ]);
        $item->setRelation('syncState', (new PlaidItemSyncState())->forceFill(['status' => $status]));

        return $item;
    }

    private function institution(?string $health, ?CarbonInterface $checkedAt): PlaidInstitution
    {
        $institution = new PlaidInstitution();
        $institution->forceFill(['health' => $health, 'health_checked_at' => $checkedAt]);

        return $institution;
    }

    // ---- consentState --------------------------------------------------

    #[Test]
    public function consent_state_is_null_without_an_expiry(): void
    {
        $this->assertNull(ConnectionHealth::consentState($this->item(), $this->now));
    }

    #[Test]
    public function consent_state_is_null_for_removing_and_disconnected_links(): void
    {
        $expired = ['consent_expires_at' => $this->at('-1 day')];

        $this->assertNull(ConnectionHealth::consentState(
            $this->item($expired, PlaidItemSyncState::STATUS_REMOVING), $this->now
        ));
        $this->assertNull(ConnectionHealth::consentState(
            $this->item($expired, PlaidItemSyncState::STATUS_DISCONNECTED), $this->now
        ));
        $this->assertNull(ConnectionHealth::consentState(
            $this->item($expired + ['disconnected_at' => $this->at('-1 hour')]), $this->now
        ));
        $this->assertSame('expired', ConnectionHealth::consentState($this->item($expired), $this->now), 'premise: the same row on an active link is expired');
    }

    #[Test]
    public function an_expiry_at_exactly_now_or_before_is_expired(): void
    {
        $this->assertSame('expired', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->now]), $this->now
        ));
        $this->assertSame('expired', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('-1 second')]), $this->now
        ));
        $this->assertSame('expired', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('-30 days')]), $this->now
        ));
        $this->assertSame('expiring_soon', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+1 second')]), $this->now
        ));
    }

    #[Test]
    public function the_seven_day_warning_window_is_inclusive(): void
    {
        $this->assertSame('expiring_soon', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+5 days')]), $this->now
        ));
        $this->assertSame('expiring_soon', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+7 days')]), $this->now
        ), 'exactly seven days is still expiring soon');
        $this->assertSame('ok', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+7 days +1 second')]), $this->now
        ));
        $this->assertSame('ok', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+20 days')]), $this->now
        ));
    }

    #[Test]
    public function a_stored_failed_or_needs_attention_status_does_not_change_the_consent_state(): void
    {
        foreach ([PlaidItemSyncState::STATUS_FAILED, PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_SYNCING_HISTORY] as $status) {
            $this->assertSame('expiring_soon', ConnectionHealth::consentState(
                $this->item(['consent_expires_at' => $this->at('+3 days')], $status), $this->now
            ), $status);
        }
    }

    #[Test]
    public function a_repair_awaiting_its_first_check_is_awaiting_check(): void
    {
        $repaired = $this->at('-10 minutes');

        // No check yet, expiry in the past (the date the repair has not yet refreshed).
        $this->assertSame('awaiting_check', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('-1 day'),
            'repaired_at'        => $repaired,
            'health_checked_at'  => null,
        ]), $this->now));

        // A check older than the repair counts as no check since.
        $this->assertSame('awaiting_check', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('+2 days'),
            'repaired_at'        => $repaired,
            'health_checked_at'  => $this->at('-3 hours'),
        ]), $this->now));
    }

    #[Test]
    public function awaiting_check_applies_only_while_the_expiry_is_inside_the_window(): void
    {
        $repaired = $this->at('-10 minutes');

        $this->assertSame('awaiting_check', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('+7 days'),
            'repaired_at'        => $repaired,
        ]), $this->now), 'exactly seven days is inside the window');

        $this->assertSame('ok', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('+7 days +1 second'),
            'repaired_at'        => $repaired,
        ]), $this->now), 'outside the window the plain state applies');

        $this->assertSame('ok', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('+60 days'),
            'repaired_at'        => $repaired,
        ]), $this->now));
    }

    #[Test]
    public function awaiting_check_lapses_thirteen_hours_after_the_repair(): void
    {
        $item = fn (string $expiry, string $repaired) => $this->item([
            'consent_expires_at' => $this->at($expiry),
            'repaired_at'        => $this->at($repaired),
            'health_checked_at'  => null,
        ]);

        $this->assertSame('awaiting_check', ConnectionHealth::consentState($item('-1 day', '-13 hours +1 second'), $this->now), 'one second before 13 h');

        // Exactly 13 hours after the repair the last reported date applies again.
        $this->assertSame('expired', ConnectionHealth::consentState($item('-1 day', '-13 hours'), $this->now), 'at 13 h, an expiry in the past');
        $this->assertSame('expiring_soon', ConnectionHealth::consentState($item('+3 days', '-13 hours'), $this->now), 'at 13 h, an expiry 3 days ahead');
    }

    #[Test]
    public function a_check_after_the_repair_ends_awaiting_check(): void
    {
        $this->assertSame('ok', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('+90 days'),
            'repaired_at'        => $this->at('-20 minutes'),
            'health_checked_at'  => $this->at('-10 minutes'),
        ]), $this->now));

        $this->assertSame('expiring_soon', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('+3 days'),
            'repaired_at'        => $this->at('-20 minutes'),
            'health_checked_at'  => $this->at('-1 second'),
        ]), $this->now), 'a check after the repair shows the real date');

        $this->assertSame('expired', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('-1 day'),
            'repaired_at'        => $this->at('-20 minutes'),
            'health_checked_at'  => $this->at('-10 minutes'),
        ]), $this->now));
    }

    #[Test]
    public function awaiting_check_never_applies_to_removing_or_disconnected_links(): void
    {
        $attributes = [
            'consent_expires_at' => $this->at('-1 day'),
            'repaired_at'        => $this->at('-10 minutes'),
        ];

        $this->assertNull(ConnectionHealth::consentState(
            $this->item($attributes, PlaidItemSyncState::STATUS_REMOVING), $this->now
        ));
        $this->assertNull(ConnectionHealth::consentState(
            $this->item($attributes + ['disconnected_at' => $this->at('-1 minute')]), $this->now
        ));
    }

    #[Test]
    public function the_consent_windows_follow_their_config_keys(): void
    {
        config(['plaid-integration.consent_warning_days' => 14]);
        $this->assertSame('expiring_soon', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+14 days')]), $this->now
        ));
        $this->assertSame('ok', ConnectionHealth::consentState(
            $this->item(['consent_expires_at' => $this->at('+14 days +1 second')]), $this->now
        ));

        config(['plaid-integration.consent_warning_days' => 7, 'plaid-integration.consent_awaiting_check_hours' => 20]);
        $this->assertSame('awaiting_check', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('-1 day'),
            'repaired_at'        => $this->at('-19 hours'),
        ]), $this->now));
        $this->assertSame('expired', ConnectionHealth::consentState($this->item([
            'consent_expires_at' => $this->at('-1 day'),
            'repaired_at'        => $this->at('-20 hours'),
        ]), $this->now));
    }

    // ---- needsRenewal --------------------------------------------------

    #[Test]
    public function renewal_is_needed_from_seven_days_before_expiry_and_after(): void
    {
        $this->assertFalse(ConnectionHealth::needsRenewal($this->item(), $this->now), 'no expiry');
        $this->assertTrue(ConnectionHealth::needsRenewal($this->item(['consent_expires_at' => $this->at('-3 days')]), $this->now), 'past');
        $this->assertTrue(ConnectionHealth::needsRenewal($this->item(['consent_expires_at' => $this->now]), $this->now), 'now');
        $this->assertTrue(ConnectionHealth::needsRenewal($this->item(['consent_expires_at' => $this->at('+7 days')]), $this->now), 'exactly 7 days');
        $this->assertFalse(ConnectionHealth::needsRenewal($this->item(['consent_expires_at' => $this->at('+7 days +1 second')]), $this->now), 'one second after');
        $this->assertFalse(ConnectionHealth::needsRenewal($this->item(['consent_expires_at' => $this->at('+30 days')]), $this->now), 'later');
    }

    #[Test]
    public function renewal_ignores_awaiting_check(): void
    {
        $item = $this->item([
            'consent_expires_at' => $this->at('-1 day'),
            'repaired_at'        => $this->at('-10 minutes'),
        ]);

        $this->assertSame('awaiting_check', ConnectionHealth::consentState($item, $this->now), 'premise');
        $this->assertTrue(ConnectionHealth::needsRenewal($item, $this->now));
    }

    // ---- isStale -------------------------------------------------------

    #[Test]
    public function staleness_is_unknown_without_bank_times_or_for_removing_and_disconnected_links(): void
    {
        $this->assertNull(ConnectionHealth::isStale($this->item(), $this->now));

        $times = ['bank_last_success_at' => $this->at('-100 hours'), 'bank_last_failure_at' => $this->at('-1 hour')];
        $this->assertNull(ConnectionHealth::isStale($this->item($times, PlaidItemSyncState::STATUS_REMOVING), $this->now));
        $this->assertNull(ConnectionHealth::isStale($this->item($times, PlaidItemSyncState::STATUS_DISCONNECTED), $this->now));
        $this->assertNull(ConnectionHealth::isStale($this->item($times + ['disconnected_at' => $this->at('-1 hour')]), $this->now));
        $this->assertTrue(ConnectionHealth::isStale($this->item($times), $this->now), 'premise: the same times on an active link are stale');
    }

    #[Test]
    public function a_failure_with_no_success_is_stale(): void
    {
        $this->assertTrue(ConnectionHealth::isStale(
            $this->item(['bank_last_failure_at' => $this->at('-1 hour')]), $this->now
        ));
    }

    #[Test]
    public function a_success_older_than_forty_eight_hours_is_stale(): void
    {
        $this->assertTrue(ConnectionHealth::isStale(
            $this->item(['bank_last_success_at' => $this->at('-48 hours -1 second')]), $this->now
        ));
        $this->assertFalse(ConnectionHealth::isStale(
            $this->item(['bank_last_success_at' => $this->at('-48 hours')]), $this->now
        ), 'exactly 48 h is not yet stale');
        $this->assertFalse(ConnectionHealth::isStale(
            $this->item(['bank_last_success_at' => $this->at('-1 hour')]), $this->now
        ));
    }

    #[Test]
    public function a_failure_after_the_last_success_is_stale_even_when_recent(): void
    {
        $this->assertTrue(ConnectionHealth::isStale($this->item([
            'bank_last_success_at' => $this->at('-3 hours'),
            'bank_last_failure_at' => $this->at('-1 hour'),
        ]), $this->now));

        $this->assertFalse(ConnectionHealth::isStale($this->item([
            'bank_last_success_at' => $this->at('-1 hour'),
            'bank_last_failure_at' => $this->at('-3 hours'),
        ]), $this->now), 'a success after the failure is not stale');
    }

    #[Test]
    public function the_stale_window_follows_its_config_key(): void
    {
        config(['plaid-integration.bank_stale_hours' => 6]);

        $this->assertTrue(ConnectionHealth::isStale($this->item(['bank_last_success_at' => $this->at('-6 hours -1 second')]), $this->now));
        $this->assertFalse(ConnectionHealth::isStale($this->item(['bank_last_success_at' => $this->at('-6 hours')]), $this->now));
    }

    // ---- bankLatestFailed ----------------------------------------------

    #[Test]
    public function the_bank_latest_outcome_is_unknown_when_neither_time_is_known(): void
    {
        $this->assertNull(ConnectionHealth::bankLatestFailed($this->item()));
    }

    #[Test]
    public function the_bank_latest_outcome_follows_the_later_of_the_two_times(): void
    {
        $this->assertTrue(ConnectionHealth::bankLatestFailed($this->item(['bank_last_failure_at' => $this->at('-1 hour')])), 'failure only');
        $this->assertFalse(ConnectionHealth::bankLatestFailed($this->item(['bank_last_success_at' => $this->at('-1 hour')])), 'success only');
        $this->assertTrue(ConnectionHealth::bankLatestFailed($this->item([
            'bank_last_success_at' => $this->at('-3 hours'),
            'bank_last_failure_at' => $this->at('-1 hour'),
        ])));
        $this->assertFalse(ConnectionHealth::bankLatestFailed($this->item([
            'bank_last_success_at' => $this->at('-1 hour'),
            'bank_last_failure_at' => $this->at('-3 hours'),
        ])));
        $this->assertFalse(ConnectionHealth::bankLatestFailed($this->item([
            'bank_last_success_at' => $this->at('-1 hour'),
            'bank_last_failure_at' => $this->at('-1 hour'),
        ])), 'a tie is not a failure: the failure must be strictly later');
    }

    // ---- outageApplies -------------------------------------------------

    #[Test]
    public function an_outage_applies_to_a_failed_link_with_a_fresh_unhealthy_institution(): void
    {
        $failed = $this->item([], PlaidItemSyncState::STATUS_FAILED);

        foreach (['degraded', 'down'] as $health) {
            $this->assertTrue(ConnectionHealth::outageApplies(
                $failed, $this->institution($health, $this->at('-25 hours')), $this->now
            ), $health.' at 25 h');
        }
    }

    #[Test]
    public function the_outage_freshness_bound_is_twenty_six_hours(): void
    {
        $failed = $this->item([], PlaidItemSyncState::STATUS_FAILED);

        $this->assertTrue(ConnectionHealth::outageApplies($failed, $this->institution('down', $this->at('-26 hours')), $this->now), 'exactly 26 h');
        $this->assertFalse(ConnectionHealth::outageApplies($failed, $this->institution('down', $this->at('-26 hours -1 second')), $this->now), '26 h and one second');
        $this->assertFalse(ConnectionHealth::outageApplies($failed, $this->institution('down', null), $this->now), 'never checked');
    }

    #[Test]
    public function an_outage_does_not_apply_without_a_failed_link_and_an_unhealthy_institution(): void
    {
        $fresh = $this->at('-1 hour');

        $this->assertFalse(ConnectionHealth::outageApplies($this->item([], PlaidItemSyncState::STATUS_FAILED), $this->institution('healthy', $fresh), $this->now), 'healthy');
        $this->assertFalse(ConnectionHealth::outageApplies($this->item([], PlaidItemSyncState::STATUS_FAILED), $this->institution(null, $fresh), $this->now), 'no health');
        $this->assertFalse(ConnectionHealth::outageApplies($this->item([], PlaidItemSyncState::STATUS_FAILED), null, $this->now), 'no institution');

        foreach ([
            PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
            PlaidItemSyncState::STATUS_ACTIVE,
            PlaidItemSyncState::STATUS_SYNCING_HISTORY,
            PlaidItemSyncState::STATUS_REMOVING,
            PlaidItemSyncState::STATUS_DISCONNECTED,
        ] as $status) {
            $this->assertFalse(ConnectionHealth::outageApplies(
                $this->item([], $status), $this->institution('down', $fresh), $this->now
            ), "stored status {$status}");
        }
    }

    #[Test]
    public function the_outage_freshness_follows_its_config_key(): void
    {
        config(['plaid-integration.institution_health_fresh_hours' => 30]);
        $failed = $this->item([], PlaidItemSyncState::STATUS_FAILED);

        $this->assertTrue(ConnectionHealth::outageApplies($failed, $this->institution('down', $this->at('-30 hours')), $this->now));
        $this->assertFalse(ConnectionHealth::outageApplies($failed, $this->institution('down', $this->at('-30 hours -1 second')), $this->now));
    }
}
