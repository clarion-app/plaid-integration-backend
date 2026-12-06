<?php

namespace Tests\Unit\Sync;

use Carbon\CarbonImmutable;
use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use ClarionApp\PlaidIntegration\Sync\RecurringEligibility;
use ClarionApp\PlaidIntegration\Sync\RecurringStatus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Research R4 (the eligibility table) and R9 (what the screen says per link),
 * contracts/api.md §RecurringLink, G20, FR-006. Both classes are pure: every
 * row here is a model built in memory and never saved, so no query runs.
 *
 * RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret) gives
 * removed | other_node | paused | waiting | null, first match wins in R4's
 * order. RecurringStatus::view($item, $state, $check, $memo, $hasSecret,
 * $keysChanged, $now) gives exactly VIEW_KEYS.
 */
class RecurringStatusViewTest extends TestCase
{
    private const VIEW_KEYS = ['item_id', 'institution_name', 'state', 'reason', 'message', 'received_at', 'next_check_at'];

    private const REMOVED = 'These recurring payments are no longer updated because the link was removed.';
    private const OTHER_NODE = 'Recurring payments are checked on the node where this link was made.';
    private const PAUSED_LINK = 'Recurring payments are not updated while this link cannot download. They will be checked again after it is repaired.';
    private const PAUSED_KEYS = 'Recurring payments are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    private const NOT_YET = "Recurring payments are not available yet. They will appear after this link's transactions have downloaded.";
    private const KEYS_REJECTED = 'Plaid did not accept your Plaid keys, so recurring payments could not be updated. Check your keys in Plaid settings.';
    private const PLAN = 'Your Plaid account does not include recurring transactions. Ask Plaid to enable it.';
    private const INSTITUTION = 'This institution does not support recurring transactions.';
    private const SLOW_DOWN = 'Plaid asked Clarion to slow down, so recurring payments could not be updated. Clarion will try again later.';

    private const COMPLETE = 'HISTORICAL_UPDATE_COMPLETE';

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        config([
            'plaid-integration.recurring_http_timeout_seconds'         => 30,
            'plaid-integration.recurring_http_connect_timeout_seconds' => 10,
        ]);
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

    private function nowCarbon(): Carbon
    {
        return Carbon::instance($this->now);
    }

    private function item(array $attributes = []): PlaidItem
    {
        $item = new PlaidItem();
        $item->forceFill($attributes + [
            'id'                    => '3c0f5a52-6c86-4d6e-9a53-143000000001',
            'user_id'               => '8a6f2c1e-0d4b-4f7a-9c3e-143000000042',
            'institution_name'      => 'First Platypus Bank',
            'disconnected_at'       => null,
            'recurring_received_at' => null,
        ]);

        return $item;
    }

    private function state(string $status = PlaidItemSyncState::STATUS_ACTIVE, ?string $updateStatus = self::COMPLETE): PlaidItemSyncState
    {
        return (new PlaidItemSyncState())->forceFill(['status' => $status, 'update_status' => $updateStatus]);
    }

    private function check(array $attributes = []): PlaidRecurringCheck
    {
        return (new PlaidRecurringCheck())->forceFill($attributes + [
            'state'           => 'idle',
            'attempt_id'      => 'f1c3a6de-0000-4000-8000-143000000009',
            'requested_at'    => $this->at('-30 minutes'),
            'received_at'     => $this->at('-30 minutes'),
            'outcome'         => 'ok',
            'message'         => null,
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function memo(string $kind, string $message, CarbonImmutable $retryAt): PlaidActionMemo
    {
        return (new PlaidActionMemo())->forceFill([
            'action'          => 'recurring_streams',
            'kind'            => $kind,
            'message'         => $message,
            'answered_at'     => $this->at('-1 hour'),
            'retry_at'        => $retryAt,
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    /** The view of a healthy, eligible link, with $overrides for the inputs under test. */
    private function viewOf(array $overrides = []): array
    {
        $in = $overrides + [
            'item'        => $this->item(),
            'state'       => $this->state(),
            'check'       => $this->check(),
            'memo'        => null,
            'hasSecret'   => true,
            'keysChanged' => false,
        ];

        return RecurringStatus::view($in['item'], $in['state'], $in['check'], $in['memo'], $in['hasSecret'], $in['keysChanged'], $this->nowCarbon());
    }

    private function assertView(array $view, string $state, ?string $message, ?string $reason = null, ?string $nextCheckAt = null, string $label = ''): void
    {
        $this->assertSame(self::VIEW_KEYS, array_keys($view), $label.' (the output keys, in order)');
        $this->assertSame($state, $view['state'], $label.' state');
        $this->assertSame($message, $view['message'], $label.' message');
        $this->assertSame($reason, $view['reason'], $label.' reason');
        $this->assertSame($nextCheckAt, $view['next_check_at'], $label.' next_check_at');
    }

    private function refusal(PlaidItem $item, ?PlaidItemSyncState $state, bool $keysChanged, bool $hasSecret): ?string
    {
        return RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret);
    }

    // ---- RecurringEligibility::refusal (R4, in order) -------------------

    #[Test]
    public function row_1_a_soft_deleted_or_disconnected_link_is_removed_whatever_else_is_true(): void
    {
        $trashed = $this->item(['deleted_at' => $this->at('-1 hour')]);
        $disconnected = $this->item(['disconnected_at' => $this->at('-1 hour')]);

        foreach (['soft-deleted' => $trashed, 'disconnected' => $disconnected] as $label => $item) {
            $this->assertSame('removed', $this->refusal($item, $this->state(), false, true), "{$label}, otherwise fully eligible");
            $this->assertSame('removed', $this->refusal($item, null, true, false), "{$label}: before the peer row, the keys row and every other");
            $this->assertSame('removed', $this->refusal($item, $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION), true, false), "{$label}: before paused");
        }
        $this->assertNull($this->refusal($this->item(), $this->state(), false, true), 'premise: the same inputs on a live link are eligible');
    }

    #[Test]
    public function row_2_a_node_with_neither_a_sync_state_nor_a_secret_is_a_peer(): void
    {
        $this->assertSame('other_node', $this->refusal($this->item(), null, false, false));
        $this->assertSame('other_node', $this->refusal($this->item(), null, true, false), 'before the keys row: a peer has no keys to compare');
        $this->assertNull($this->refusal($this->item(), $this->state(), false, true), 'premise');
    }

    #[Test]
    public function row_3_a_link_that_cannot_download_is_paused_and_precedes_the_no_secret_row(): void
    {
        foreach ([PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED] as $status) {
            $this->assertSame('paused', $this->refusal($this->item(), $this->state($status), false, true), $status);
            $this->assertSame('paused', $this->refusal($this->item(), $this->state($status), false, false), "{$status} without a secret reaches row 3, not row 5");
            $this->assertSame('paused', $this->refusal($this->item(), $this->state($status, 'SOMETHING_LATER'), false, true), "{$status} with history incomplete: before waiting");
        }
    }

    #[Test]
    public function row_4_missing_or_changed_keys_pause_the_link(): void
    {
        $this->assertSame('paused', $this->refusal($this->item(), $this->state(), true, true));
        $this->assertSame('paused', $this->refusal($this->item(), $this->state(), true, false), 'before row 5: a state without a secret and changed keys is paused');
        $this->assertSame('paused', $this->refusal($this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, null), true, true), 'before waiting');
    }

    #[Test]
    public function row_5_no_secret_beside_a_sync_state_and_a_secret_without_one_are_other_node(): void
    {
        $this->assertSame('other_node', $this->refusal($this->item(), $this->state(), false, false), 'this node made the link but holds no token');
        $this->assertSame('other_node', $this->refusal($this->item(), null, false, true), 'a secret with no sync state is refused, not guessed');
        $this->assertSame('other_node', $this->refusal($this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, null), false, false), 'before waiting');
    }

    #[Test]
    public function row_6_a_link_whose_first_history_is_still_downloading_is_waiting(): void
    {
        foreach ([null, '', 'NOT_READY', 'INITIAL_UPDATE_COMPLETE', 'historical_update_complete'] as $updateStatus) {
            $this->assertSame('waiting', $this->refusal($this->item(), $this->state(PlaidItemSyncState::STATUS_SYNCING_HISTORY, $updateStatus), false, true), var_export($updateStatus, true));
            $this->assertSame('waiting', $this->refusal($this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, $updateStatus), false, true), 'active, '.var_export($updateStatus, true));
        }
    }

    #[Test]
    public function a_link_that_can_download_with_its_history_complete_is_eligible_in_every_such_state(): void
    {
        foreach ([PlaidItemSyncState::STATUS_SYNCING_HISTORY, PlaidItemSyncState::STATUS_ACTIVE, PlaidItemSyncState::STATUS_FAILED] as $status) {
            $this->assertNull($this->refusal($this->item(), $this->state($status), false, true), "{$status} can download (FR-014)");
        }

        // The first match wins: one input per row, each also true of every later row.
        $order = [
            'removed'    => $this->refusal($this->item(['disconnected_at' => $this->at('-1 day')]), null, true, false),
            'other_node' => $this->refusal($this->item(), null, true, false),
            'paused'     => $this->refusal($this->item(), $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION, null), true, false),
            'waiting'    => $this->refusal($this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, null), false, true),
        ];
        $this->assertSame(['removed' => 'removed', 'other_node' => 'other_node', 'paused' => 'paused', 'waiting' => 'waiting'], $order);
    }

    // ---- RecurringStatus::view (R9, in order) --------------------------

    #[Test]
    public function row_1_a_link_removed_with_its_data_kept_is_removed_and_ignores_its_memo_and_check(): void
    {
        $item = $this->item(['disconnected_at' => $this->at('-1 day'), 'recurring_received_at' => $this->at('-2 days')]);

        $view = $this->viewOf([
            'item'  => $item,
            'state' => null,
            'check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-10 seconds')]),
            'memo'  => $this->memo('plan', self::PLAN, $this->at('+1 day')),
        ]);

        $this->assertView($view, 'removed', self::REMOVED, label: 'removed');
        $this->assertSame(ItemResource::iso($this->at('-2 days')), $view['received_at'], 'what was received stays shown');
        $this->assertSame('First Platypus Bank', $view['institution_name']);
        $this->assertSame($item->id, $view['item_id']);
    }

    #[Test]
    public function row_2_a_peer_shows_where_the_link_is_checked_and_still_its_received_time(): void
    {
        $view = $this->viewOf([
            'item'      => $this->item(['recurring_received_at' => $this->at('-3 hours')]),
            'state'     => null,
            'check'     => null,
            'hasSecret' => false,
        ]);

        $this->assertView($view, 'other_node', self::OTHER_NODE, label: 'peer');
        $this->assertSame(ItemResource::iso($this->at('-3 hours')), $view['received_at'], 'the bridged recurring_received_at shows on every node');
    }

    #[Test]
    public function row_3a_a_link_that_cannot_download_is_paused_with_the_link_sentence(): void
    {
        foreach ([PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED] as $status) {
            $view = $this->viewOf([
                'state' => $this->state($status),
                'memo'  => $this->memo('plan', self::PLAN, $this->at('+1 day')),
            ]);

            $this->assertView($view, 'paused', self::PAUSED_LINK, label: $status.' (a live memo does not outrank it)');
        }
    }

    #[Test]
    public function row_3b_missing_or_changed_keys_have_their_own_keys_sentence(): void
    {
        $view = $this->viewOf(['keysChanged' => true]);

        $this->assertView($view, 'paused', self::PAUSED_KEYS, label: 'keys');
        $this->assertNotSame(self::PAUSED_LINK, $view['message'], 'distinct from the link sentence of row 3a');
        $this->assertNotSame(self::KEYS_REJECTED, $view['message'], 'distinct from the rejection sentence of R7 row 4a');
        $this->assertStringNotContainsString('remove this link', (string) $view['message'], 'the keys advice without its removal option');

        $this->assertView(
            $this->viewOf(['keysChanged' => true, 'hasSecret' => false]),
            'paused',
            self::PAUSED_KEYS,
            label: 'changed keys without a secret reach row 4, not row 5'
        );
    }

    #[Test]
    public function row_3c_a_secret_without_a_sync_state_or_a_state_without_a_secret_is_other_node(): void
    {
        $this->assertView($this->viewOf(['hasSecret' => false]), 'other_node', self::OTHER_NODE, label: 'state, no secret');
        $this->assertView($this->viewOf(['state' => null]), 'other_node', self::OTHER_NODE, label: 'secret, no state');
    }

    #[Test]
    public function row_4_a_live_memo_is_unavailable_with_its_reason_sentence_and_the_next_check_time(): void
    {
        $retryAt = $this->at('+20 hours');

        $plan = $this->viewOf(['memo' => $this->memo('plan', self::PLAN, $retryAt)]);
        $this->assertView($plan, 'unavailable', self::PLAN, 'plan', ItemResource::iso($retryAt), 'plan');

        $institution = $this->viewOf(['memo' => $this->memo('institution', self::INSTITUTION, $retryAt)]);
        $this->assertView($institution, 'unavailable', self::INSTITUTION, 'institution', ItemResource::iso($retryAt), 'institution');

        $busy = $this->viewOf([
            'memo'  => $this->memo('plan', self::PLAN, $retryAt),
            'check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-5 seconds')]),
        ]);
        $this->assertView($busy, 'unavailable', self::PLAN, 'plan', ItemResource::iso($retryAt), 'a live memo outranks a request in progress');
    }

    #[Test]
    public function a_memo_whose_retry_time_has_come_is_not_live_and_next_check_at_is_only_for_unavailable(): void
    {
        foreach (['exactly now' => $this->now, 'a second ago' => $this->at('-1 second')] as $label => $retryAt) {
            $view = $this->viewOf(['memo' => $this->memo('plan', self::PLAN, $retryAt)]);

            $this->assertView($view, 'current', null, label: $label.': the earlier outcome shows');
        }

        $this->assertView($this->viewOf(['memo' => $this->memo('plan', self::PLAN, $this->at('+1 second'))]), 'unavailable', self::PLAN, 'plan', ItemResource::iso($this->at('+1 second')), 'one second to go');
    }

    #[Test]
    public function row_5_a_request_in_progress_is_checking_and_keeps_the_previous_sentence(): void
    {
        $withSentence = $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-60 seconds'), 'outcome' => 'failed', 'message' => self::SLOW_DOWN])]);
        $this->assertView($withSentence, 'checking', self::SLOW_DOWN, label: 'with the previous sentence');

        $without = $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-1 second')])]);
        $this->assertView($without, 'checking', null, label: 'with no earlier sentence');

        $first = $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-1 second'), 'received_at' => null, 'outcome' => null])]);
        $this->assertView($first, 'checking', null, label: 'a first request, nothing received yet');
    }

    #[Test]
    public function a_requesting_row_older_than_timeout_plus_connect_plus_sixty_seconds_is_read_as_its_last_outcome(): void
    {
        $stale = fn (string $outcome, ?string $message) => $this->viewOf(['check' => $this->check([
            'state' => 'requesting', 'requested_at' => $this->at('-101 seconds'), 'outcome' => $outcome, 'message' => $message,
        ])]);

        $this->assertView($stale('ok', null), 'current', null, label: 'stale after ok');
        $this->assertView($stale('failed', self::SLOW_DOWN), 'failed', self::SLOW_DOWN, label: 'stale after failed');
        $this->assertView($stale('not_ready', self::NOT_YET), 'not_ready', self::NOT_YET, label: 'stale after not_ready');

        $this->assertView($this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-99 seconds')])]), 'checking', null, label: 'still inside the bound');

        config([
            'plaid-integration.recurring_http_timeout_seconds'         => 60,
            'plaid-integration.recurring_http_connect_timeout_seconds' => 20,
        ]);
        $this->assertView($stale('ok', null), 'checking', null, label: 'the bound follows the configured timeouts (140 s)');
    }

    #[Test]
    public function row_6_a_link_that_never_received_streams_is_waiting_while_history_downloads_or_nothing_was_asked(): void
    {
        $never = ['received_at' => null, 'requested_at' => null, 'outcome' => null];

        $noRow = $this->viewOf(['check' => null]);
        $this->assertView($noRow, 'waiting', self::NOT_YET, label: 'no check row yet');

        $this->assertView($this->viewOf(['check' => $this->check($never)]), 'waiting', self::NOT_YET, label: 'a row, nothing asked');

        $downloading = $this->viewOf([
            'state' => $this->state(PlaidItemSyncState::STATUS_SYNCING_HISTORY, 'NOT_READY'),
            'check' => null,
        ]);
        $this->assertView($downloading, 'waiting', self::NOT_YET, label: 'first history still downloading');
    }

    #[Test]
    public function row_7_a_not_ready_answer_is_not_ready_with_the_not_yet_sentence(): void
    {
        $view = $this->viewOf(['check' => $this->check(['received_at' => null, 'outcome' => 'not_ready', 'message' => self::NOT_YET])]);

        $this->assertView($view, 'not_ready', self::NOT_YET, label: 'not_ready');
    }

    #[Test]
    public function row_8_a_failed_or_link_error_outcome_shows_the_stored_sentence(): void
    {
        $failed = $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::SLOW_DOWN]), 'item' => $this->item(['recurring_received_at' => $this->at('-2 days')])]);
        $this->assertView($failed, 'failed', self::SLOW_DOWN, label: 'failed');
        $this->assertSame(ItemResource::iso($this->at('-2 days')), $failed['received_at'], 'the last time streams were received still shows');

        $link = $this->viewOf(['check' => $this->check(['outcome' => 'link_error', 'message' => 'Sign in again at your institution.'])]);
        $this->assertView($link, 'failed', 'Sign in again at your institution.', label: 'link_error is shown as failed');

        $neverReceived = $this->viewOf(['check' => $this->check(['received_at' => null, 'outcome' => 'failed', 'message' => self::SLOW_DOWN])]);
        $this->assertView($neverReceived, 'failed', self::SLOW_DOWN, label: 'a first request that failed is failed, not waiting');
    }

    #[Test]
    public function row_9_a_link_whose_last_outcome_is_ok_is_current_with_no_sentence(): void
    {
        $view = $this->viewOf(['item' => $this->item(['recurring_received_at' => $this->at('-30 minutes')])]);

        $this->assertView($view, 'current', null, label: 'current');
        $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['received_at']);
        $this->assertNull($view['next_check_at']);
        $this->assertNull($view['reason']);
    }

    #[Test]
    public function a_stopped_outcome_on_a_removed_or_removing_link_shows_removed_or_paused_never_a_sentence_of_its_own(): void
    {
        $stopped = $this->check(['outcome' => 'stopped', 'message' => self::SLOW_DOWN]);

        $removed = $this->viewOf(['item' => $this->item(['disconnected_at' => $this->at('-1 minute')]), 'check' => $stopped]);
        $this->assertView($removed, 'removed', self::REMOVED, label: 'removed with data kept');

        $removing = $this->viewOf(['state' => $this->state(PlaidItemSyncState::STATUS_REMOVING), 'check' => $stopped]);
        $this->assertView($removing, 'paused', self::PAUSED_LINK, label: 'removing');

        $gone = $this->viewOf(['state' => null, 'hasSecret' => false, 'check' => $stopped]);
        $this->assertView($gone, 'other_node', self::OTHER_NODE, label: 'the sync-state row alone is gone');
    }

    #[Test]
    public function the_view_serves_only_its_seven_keys_and_never_plaid_text_an_attempt_id_or_an_error_code(): void
    {
        $views = [
            $this->viewOf(),
            $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::SLOW_DOWN])]),
            $this->viewOf(['memo' => $this->memo('plan', self::PLAN, $this->at('+1 hour'))]),
            $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-1 second')])]),
        ];

        foreach ($views as $i => $view) {
            $this->assertSame(self::VIEW_KEYS, array_keys($view), "view {$i}");
            $json = json_encode($view);
            $this->assertStringNotContainsString('SENTINEL_ERROR_CODE', $json, "view {$i}: no last_error_code");
            $this->assertStringNotContainsString('f1c3a6de-0000-4000-8000-143000000009', $json, "view {$i}: no attempt_id");
        }
        $this->assertSame(self::VIEW_KEYS, array_keys($this->viewOf()), 'premise: the view was built');
    }

    #[Test]
    public function every_sentence_the_view_gives_is_a_constant_within_255_characters(): void
    {
        $sentences = [
            $this->viewOf(['item' => $this->item(['disconnected_at' => $this->at('-1 day')])])['message'],
            $this->viewOf(['state' => null, 'hasSecret' => false])['message'],
            $this->viewOf(['state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION)])['message'],
            $this->viewOf(['keysChanged' => true])['message'],
            $this->viewOf(['check' => null])['message'],
        ];

        foreach ($sentences as $sentence) {
            $this->assertIsString($sentence);
            $this->assertLessThanOrEqual(255, mb_strlen($sentence), $sentence);
            $this->assertStringNotContainsString('{', $sentence, 'no placeholder');
        }
        $this->assertCount(5, array_unique($sentences), 'five different situations, five different sentences');
    }
}
