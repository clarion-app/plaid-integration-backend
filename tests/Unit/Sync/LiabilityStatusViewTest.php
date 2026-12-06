<?php

namespace Tests\Unit\Sync;

use Carbon\CarbonImmutable;
use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Sync\ConsentAvailability;
use ClarionApp\PlaidIntegration\Sync\LiabilityAccounts;
use ClarionApp\PlaidIntegration\Sync\LiabilityEligibility;
use ClarionApp\PlaidIntegration\Sync\LiabilityStatus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The eligibility table, the offer rule and what the screen says per link.
 * All four classes are pure: every row here is a model built in
 * memory and never saved, so no query runs.
 *
 * LiabilityEligibility::refusal() gives removed | other_node | paused |
 * waiting | not_consented | no_accounts | null, first match wins in the
 * order listed. ConsentAvailability::refusal() gives the offer rule's refusal
 * or null. LiabilityStatus::view() gives exactly VIEW_KEYS.
 */
class LiabilityStatusViewTest extends TestCase
{
    private const VIEW_KEYS = ['state', 'reason', 'message', 'received_at', 'checked_at', 'next_check_at', 'consent_offered'];

    private const REMOVED = 'Liability details are no longer updated because the link was removed.';
    private const OTHER_NODE = 'Liability details are checked, and can be added, on the node where this link was made.';
    private const PAUSED_LINK = 'Liability details are not updated while this link cannot download. They will be checked again after it is repaired.';
    private const PAUSED_KEYS = 'Liability details are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    private const WAITING_HISTORY = "Liability details will appear after this link's transactions have downloaded.";
    private const PLAN = 'Your Plaid account does not include liability details. Ask Plaid to enable it.';
    private const INSTITUTION = 'This institution does not offer liability details.';
    private const NOT_CONSENTED = "Add liability details to see what you owe and when on this link's cards and loans.";
    private const CONSENT = 'This link has not granted liability details. Use Add liability details to grant them.';
    private const WAITING_FIRST = 'Liability details will appear in a few minutes.';
    private const FAILED_SENTENCE = 'Liability details could not be updated. Clarion will try again later.';

    private const COMPLETE = 'HISTORICAL_UPDATE_COMPLETE';
    private const WITH = 'liabilities,transactions';
    private const WITHOUT = 'transactions';

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        config([
            'plaid-integration.liabilities_http_timeout_seconds'         => 30,
            'plaid-integration.liabilities_http_connect_timeout_seconds' => 10,
            'plaid-integration.consent_awaiting_check_hours'             => 13,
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
            'id'                    => '3c0f5a52-6c86-4d6e-9a53-144000000001',
            'user_id'               => '8a6f2c1e-0d4b-4f7a-9c3e-144000000042',
            'institution_name'      => 'First Platypus Bank',
            'institution_id'        => 'ins_fixture_1',
            'disconnected_at'       => null,
            'consented_products'    => self::WITH,
            'consent_expires_at'    => null,
            'repaired_at'           => null,
            'health_checked_at'     => null,
        ]);

        return $item;
    }

    private function state(string $status = PlaidItemSyncState::STATUS_ACTIVE, ?string $updateStatus = self::COMPLETE): PlaidItemSyncState
    {
        return (new PlaidItemSyncState())->forceFill(['status' => $status, 'update_status' => $updateStatus]);
    }

    private function check(array $attributes = []): PlaidLiabilityCheck
    {
        return (new PlaidLiabilityCheck())->forceFill($attributes + [
            'state'           => 'idle',
            'attempt_id'      => 'f1c3a6de-0000-4000-8000-144000000009',
            'confirm_attempt_id' => 'f1c3a6de-0000-4000-8000-144000000010',
            'requested_at'    => $this->at('-30 minutes'),
            'received_at'     => $this->at('-30 minutes'),
            'outcome'         => 'ok',
            'message'         => null,
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function memo(string $kind, ?CarbonImmutable $retryAt = null, ?CarbonImmutable $answeredAt = null): PlaidActionMemo
    {
        return (new PlaidActionMemo())->forceFill([
            'action'          => 'liabilities',
            'kind'            => $kind,
            'message'         => 'SENTINEL-STORED-MEMO-TEXT',
            'answered_at'     => $answeredAt ?? $this->at('-1 hour'),
            'retry_at'        => $retryAt ?? $this->at('+20 hours'),
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function granted(CarbonImmutable $confirmedAt): PlaidConsentStep
    {
        return (new PlaidConsentStep())->forceFill([
            'product'            => 'liabilities',
            'state'              => 'idle',
            'outcome'            => 'granted',
            'confirmed_at'       => $confirmedAt,
            'confirm_attempt_id' => 'f1c3a6de-0000-4000-8000-144000000011',
            'last_error_code'    => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function refusalRow(CarbonImmutable $retryAt): PlaidProductRefusal
    {
        return (new PlaidProductRefusal())->forceFill([
            'product'         => 'liabilities',
            'retry_at'        => $retryAt,
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function institution(?bool $supports): PlaidInstitution
    {
        return (new PlaidInstitution())->forceFill(['institution_id' => 'ins_fixture_1', 'supports_liabilities' => $supports]);
    }

    /** The view of a healthy, consented, eligible link, with $overrides for the inputs under test. */
    private function viewOf(array $overrides = []): array
    {
        $in = $overrides + [
            'item'        => $this->item(),
            'state'       => $this->state(),
            'check'       => $this->check(),
            'memo'        => null,
            'step'        => null,
            'hasSecret'   => true,
            'keysChanged' => false,
            'hasAccounts' => true,
            'keysRefusal' => null,
            'institution' => null,
            'received'    => $this->at('-30 minutes'),
        ];

        return LiabilityStatus::view(
            $in['item'], $in['state'], $in['check'], $in['memo'], $in['step'], $in['hasSecret'], $in['keysChanged'],
            $in['hasAccounts'], $in['keysRefusal'], $in['institution'], $in['received'] === null ? null : Carbon::instance($in['received']), $this->nowCarbon()
        );
    }

    private function assertView(array $view, string $state, ?string $message, ?string $reason = null, ?string $nextCheckAt = null, bool $offered = false, string $label = ''): void
    {
        $this->assertSame(self::VIEW_KEYS, array_keys($view), $label.' (the output keys, in order)');
        $this->assertSame($state, $view['state'], $label.' state');
        $this->assertSame($message, $view['message'], $label.' message');
        $this->assertSame($reason, $view['reason'], $label.' reason');
        $this->assertSame($nextCheckAt, $view['next_check_at'], $label.' next_check_at');
        $this->assertSame($offered, $view['consent_offered'], $label.' consent_offered');
    }

    private function eligibility(PlaidItem $item, ?PlaidItemSyncState $state, bool $keysChanged = false, bool $hasSecret = true, bool $hasAccounts = true): ?string
    {
        return LiabilityEligibility::refusal($item, $state, $keysChanged, $hasSecret, $hasAccounts, $this->nowCarbon());
    }

    private function offer(array $overrides = []): ?string
    {
        $in = $overrides + [
            'item'             => $this->item(['consented_products' => self::WITHOUT]),
            'state'            => $this->state(),
            'keysChanged'      => false,
            'hasSecret'        => true,
            'hasAccounts'      => true,
            'memo'             => null,
            'grantedAt'        => null,
            'keysRefusalLive'  => false,
            'institutionOffers' => null,
        ];

        return ConsentAvailability::refusal(
            $in['item'], $in['state'], 'liabilities', $in['keysChanged'], $in['hasSecret'], $in['hasAccounts'],
            $in['memo'], $in['grantedAt'] === null ? null : Carbon::instance($in['grantedAt']), $in['keysRefusalLive'], $in['institutionOffers'], $this->nowCarbon()
        );
    }

    private function account(array $attributes): PlaidAccount
    {
        return (new PlaidAccount())->forceFill($attributes + ['type' => 'depository', 'subtype' => 'checking', 'closed_at' => null, 'deleted_at' => null]);
    }

    // ---- LiabilityAccounts ---------------------------------------------

    #[Test]
    public function credit_accounts_and_student_or_mortgage_loans_are_liability_accounts(): void
    {
        foreach ([
            ['credit', 'credit card'], ['credit', 'paypal'], ['credit', null],
            ['loan', 'student'], ['loan', 'mortgage'],
        ] as [$type, $subtype]) {
            $this->assertTrue(
                LiabilityAccounts::isLiabilityAccount($this->account(['type' => $type, 'subtype' => $subtype])),
                "{$type}/".var_export($subtype, true)
            );
        }
        foreach ([
            ['loan', 'auto'], ['loan', null], ['depository', 'checking'], ['depository', 'savings'], ['investment', 'ira'],
        ] as [$type, $subtype]) {
            $this->assertFalse(
                LiabilityAccounts::isLiabilityAccount($this->account(['type' => $type, 'subtype' => $subtype])),
                "{$type}/".var_export($subtype, true)
            );
        }
    }

    #[Test]
    public function a_closed_or_trashed_account_is_not_a_liability_account_and_has_any_looks_for_one_that_is(): void
    {
        $closed = $this->account(['type' => 'credit', 'subtype' => 'credit card', 'closed_at' => $this->at('-1 day')]);
        $trashed = $this->account(['type' => 'credit', 'subtype' => 'credit card', 'deleted_at' => $this->at('-1 day')]);
        $live = $this->account(['type' => 'loan', 'subtype' => 'mortgage']);
        $deposit = $this->account([]);

        $this->assertFalse(LiabilityAccounts::isLiabilityAccount($closed), 'closed');
        $this->assertFalse(LiabilityAccounts::isLiabilityAccount($trashed), 'trashed');
        $this->assertFalse(LiabilityAccounts::hasAny([$closed, $trashed, $deposit]));
        $this->assertTrue(LiabilityAccounts::hasAny([$closed, $deposit, $live]));
        $this->assertFalse(LiabilityAccounts::hasAny([]));
    }

    // ---- LiabilityEligibility::refusal, in order -----------------------

    #[Test]
    public function rows_one_to_six_are_the_recurring_rows_for_the_same_inputs(): void
    {
        $removed = $this->item(['disconnected_at' => $this->at('-1 hour')]);
        $cases = [
            'removed'               => [$removed, $this->state(), false, true, 'removed'],
            'a peer'                => [$this->item(), null, false, false, 'other_node'],
            'needs attention'       => [$this->item(), $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION), false, true, 'paused'],
            'removing'              => [$this->item(), $this->state(PlaidItemSyncState::STATUS_REMOVING), false, true, 'paused'],
            'changed keys'          => [$this->item(), $this->state(), true, true, 'paused'],
            'no secret'             => [$this->item(), $this->state(), false, false, 'other_node'],
            'history not complete'  => [$this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY'), false, true, 'waiting'],
        ];

        foreach ($cases as $label => [$item, $state, $keysChanged, $hasSecret, $expected]) {
            $this->assertSame($expected, $this->eligibility($item, $state, $keysChanged, $hasSecret), $label);
        }
    }

    #[Test]
    public function a_needs_attention_link_without_a_secret_is_paused_because_row_three_precedes_row_five(): void
    {
        $this->assertSame('paused', $this->eligibility($this->item(), $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION), false, false));
    }

    #[Test]
    public function row_6a_a_link_whose_bank_permission_expired_is_paused(): void
    {
        $expired = $this->item(['consent_expires_at' => $this->at('-1 second')]);
        $this->assertSame('paused', $this->eligibility($expired, $this->state()), 'one second before now');
        $this->assertSame('paused', $this->eligibility($expired, $this->state(PlaidItemSyncState::STATUS_FAILED)), 'failed');
        $this->assertSame('paused', $this->eligibility($expired, $this->state(PlaidItemSyncState::STATUS_SYNCING_HISTORY)), 'syncing history, complete');

        $later = $this->item(['consent_expires_at' => $this->at('+1 second')]);
        $this->assertNull($this->eligibility($later, $this->state()), 'one second after now is not expired');

        $repaired = $this->item(['consent_expires_at' => $this->at('-1 second'), 'repaired_at' => $this->at('-1 hour'), 'health_checked_at' => null]);
        $this->assertNull($this->eligibility($repaired, $this->state()), 'awaiting_check after a repair is not expired');
    }

    #[Test]
    public function row_7_a_link_without_the_whole_token_liabilities_is_not_consented(): void
    {
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'transactions']), $this->state()));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'liabilities_extra,transactions']), $this->state()), 'a whole-token match, not a prefix');
        $this->assertNull($this->eligibility($this->item(['consented_products' => 'liabilities,transactions']), $this->state()));
        $this->assertNull($this->eligibility($this->item(['consented_products' => 'investments,liabilities']), $this->state()));
    }

    #[Test]
    public function row_8_a_link_with_no_card_or_loan_account_has_no_accounts(): void
    {
        $this->assertSame('no_accounts', $this->eligibility($this->item(), $this->state(), false, true, false));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'transactions']), $this->state(), false, true, false), 'row 7 precedes row 8');
        $this->assertNull($this->eligibility($this->item(), $this->state(), false, true, true), 'premise: the same link with accounts is eligible');
    }

    // ---- ConsentAvailability::refusal, in order ------------------------

    #[Test]
    public function offer_row_1_a_link_that_is_gone_or_ending_is_link_unavailable(): void
    {
        $this->assertSame('link_unavailable', $this->offer(['item' => $this->item(['consented_products' => self::WITHOUT, 'disconnected_at' => $this->at('-1 hour')])]));
        $this->assertSame('link_unavailable', $this->offer(['item' => $this->item(['consented_products' => self::WITHOUT, 'deleted_at' => $this->at('-1 hour')])]));
        $this->assertSame('link_unavailable', $this->offer(['state' => null]));
        $this->assertSame('link_unavailable', $this->offer(['state' => $this->state(PlaidItemSyncState::STATUS_REMOVING)]));
        $this->assertSame('link_unavailable', $this->offer(['state' => $this->state(PlaidItemSyncState::STATUS_DISCONNECTED)]));
        $this->assertNull($this->offer(), 'premise: the base inputs are offered');
    }

    #[Test]
    public function offer_rows_2_to_5_in_order(): void
    {
        $this->assertSame('other_node', $this->offer(['hasSecret' => false]));
        $this->assertSame('other_node', $this->offer(['hasSecret' => false, 'keysChanged' => true]), 'row 2 before row 3');

        $this->assertSame('keys_changed', $this->offer(['keysChanged' => true]));
        $this->assertSame('keys_changed', $this->offer(['keysChanged' => true, 'state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION)]), 'row 3 before row 4');

        $this->assertSame('needs_repair', $this->offer(['state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION)]));
        $this->assertSame('needs_repair', $this->offer(['state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION, 'NOT_READY')]), 'before waiting');
        $this->assertSame('needs_repair', $this->offer(['item' => $this->item(['consented_products' => self::WITHOUT, 'consent_expires_at' => $this->at('-1 second')])]), 'the consent_expired overlay');
        $this->assertNull($this->offer(['item' => $this->item(['consented_products' => self::WITHOUT, 'consent_expires_at' => $this->at('+1 second')])]), 'not yet expired');

        $this->assertSame('waiting', $this->offer(['state' => $this->state(PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY')]));
        $this->assertSame('waiting', $this->offer(['state' => $this->state(PlaidItemSyncState::STATUS_SYNCING_HISTORY, null)]));
    }

    #[Test]
    public function offer_rows_6_and_7_already_consented_and_no_accounts(): void
    {
        $consented = $this->item(['consented_products' => self::WITH]);

        $this->assertSame('already_consented', $this->offer(['item' => $consented]));
        $this->assertSame('already_consented', $this->offer(['item' => $consented, 'hasAccounts' => false]), 'row 6 before row 7');
        $this->assertSame('no_accounts', $this->offer(['hasAccounts' => false]));
    }

    #[Test]
    public function a_live_consent_memo_does_not_refuse_and_overrides_already_consented(): void
    {
        $consented = $this->item(['consented_products' => self::WITH]);
        $consentMemo = $this->memo('consent');

        $this->assertNull($this->offer(['item' => $consented, 'memo' => $consentMemo]), 'a record with liabilities plus a live consent memo is offered');
        $this->assertNull($this->offer(['memo' => $consentMemo]), 'a link whose record lacks the product is offered as well');

        $this->assertSame(
            'already_consented',
            $this->offer(['item' => $consented, 'memo' => $this->memo('consent', answeredAt: $this->at('-3 hours')), 'grantedAt' => $this->at('-1 hour')]),
            'a memo older than the granted consent counts as not live'
        );
        $this->assertSame(
            'already_consented',
            $this->offer(['item' => $consented, 'memo' => $this->memo('consent', retryAt: $this->at('-1 second'))]),
            'a lapsed memo is not live'
        );
    }

    #[Test]
    public function offer_row_8_a_live_plan_or_institution_memo_is_product_unavailable(): void
    {
        $this->assertSame('product_unavailable', $this->offer(['memo' => $this->memo('plan')]));
        $this->assertSame('product_unavailable', $this->offer(['memo' => $this->memo('institution')]));
        $this->assertNull($this->offer(['memo' => $this->memo('plan', retryAt: $this->at('-1 second'))]), 'a lapsed memo does not refuse');
        $this->assertNull($this->offer(['memo' => $this->memo('institution', answeredAt: $this->at('-3 hours')), 'grantedAt' => $this->at('-1 hour')]), 'older than a granted consent');

        $consented = $this->item(['consented_products' => self::WITH]);
        $this->assertSame('already_consented', $this->offer(['item' => $consented, 'memo' => $this->memo('plan')]), 'row 6 precedes row 8: only a live consent memo overrides already_consented');
    }

    #[Test]
    public function offer_row_8_a_keys_refusal_or_the_institution_flag_count_only_while_the_record_lacks_the_product(): void
    {
        $this->assertSame('product_unavailable', $this->offer(['keysRefusalLive' => true]));
        $this->assertSame('product_unavailable', $this->offer(['institutionOffers' => false]));
        $this->assertNull($this->offer(['institutionOffers' => null]));
        $this->assertNull($this->offer(['institutionOffers' => true]));

        $consentedWithMemo = $this->item(['consented_products' => self::WITH]);
        $this->assertSame(
            'already_consented',
            $this->offer(['item' => $consentedWithMemo, 'keysRefusalLive' => true, 'institutionOffers' => false]),
            'both are ignored on a link whose record includes liabilities'
        );
        $this->assertNull(
            $this->offer(['item' => $consentedWithMemo, 'keysRefusalLive' => true, 'institutionOffers' => false, 'memo' => $this->memo('consent')]),
            'and they do not block the consent-memo offer either'
        );
    }

    #[Test]
    public function a_link_that_can_download_with_its_history_complete_is_offered_in_every_such_state(): void
    {
        foreach ([PlaidItemSyncState::STATUS_SYNCING_HISTORY, PlaidItemSyncState::STATUS_ACTIVE, PlaidItemSyncState::STATUS_FAILED] as $status) {
            $this->assertNull($this->offer(['state' => $this->state($status)]), $status);
        }
    }

    // ---- LiabilityStatus::view, in order -------------------------------

    #[Test]
    public function row_1_a_removed_link_is_removed_and_ignores_its_memo_check_and_record(): void
    {
        $view = $this->viewOf([
            'item'  => $this->item(['disconnected_at' => $this->at('-1 day'), 'consented_products' => self::WITHOUT]),
            'state' => null,
            'check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-10 seconds')]),
            'memo'  => $this->memo('plan'),
        ]);

        $this->assertView($view, 'removed', self::REMOVED, label: 'removed');
        $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['received_at'], 'what was received stays shown');
    }

    #[Test]
    public function row_2_a_node_without_the_token_says_where_the_link_is_checked(): void
    {
        $this->assertView($this->viewOf(['state' => null, 'check' => null, 'hasSecret' => false]), 'other_node', self::OTHER_NODE, label: 'peer');
        $this->assertView($this->viewOf(['hasSecret' => false]), 'other_node', self::OTHER_NODE, label: 'state, no secret');
        $this->assertView($this->viewOf(['state' => null]), 'other_node', self::OTHER_NODE, label: 'secret, no state');
    }

    #[Test]
    public function row_3a_a_link_that_cannot_download_or_whose_permission_expired_is_paused_with_the_link_sentence(): void
    {
        foreach ([PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED] as $status) {
            $view = $this->viewOf(['state' => $this->state($status), 'memo' => $this->memo('plan'), 'item' => $this->item(['consented_products' => self::WITHOUT])]);
            $this->assertView($view, 'paused', self::PAUSED_LINK, label: $status);
        }
    }

    #[Test]
    public function row_3a_the_computed_consent_expired_overlay_on_an_active_link_is_paused_and_not_offered(): void
    {
        $expired = $this->item(['consent_expires_at' => $this->at('-1 second'), 'consented_products' => self::WITHOUT]);

        $this->assertView($this->viewOf(['item' => $expired]), 'paused', self::PAUSED_LINK, label: 'one second expired');
        $this->assertView($this->viewOf(['item' => $expired, 'state' => $this->state(PlaidItemSyncState::STATUS_FAILED)]), 'paused', self::PAUSED_LINK, label: 'failed');

        $notYet = $this->item(['consent_expires_at' => $this->at('+1 second'), 'consented_products' => self::WITHOUT]);
        $this->assertView($this->viewOf(['item' => $notYet]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'one second left');
    }

    #[Test]
    public function row_3b_missing_or_changed_keys_have_their_own_sentence(): void
    {
        $view = $this->viewOf(['keysChanged' => true]);

        $this->assertView($view, 'paused', self::PAUSED_KEYS, label: 'keys');
        $this->assertNotSame(self::PAUSED_LINK, $view['message']);
    }

    #[Test]
    public function row_4_a_link_with_no_card_or_loan_account_is_not_applicable_with_no_sentence(): void
    {
        $this->assertView($this->viewOf(['hasAccounts' => false]), 'not_applicable', null, label: 'with the record');
        $this->assertView(
            $this->viewOf(['hasAccounts' => false, 'item' => $this->item(['consented_products' => self::WITHOUT]), 'memo' => $this->memo('plan')]),
            'not_applicable',
            null,
            label: 'before every later row'
        );
    }

    #[Test]
    public function row_5_a_link_whose_history_is_downloading_is_waiting(): void
    {
        $view = $this->viewOf([
            'state' => $this->state(PlaidItemSyncState::STATUS_SYNCING_HISTORY, 'NOT_READY'),
            'check' => null,
            'item'  => $this->item(['consented_products' => self::WITHOUT]),
        ]);

        $this->assertView($view, 'waiting', self::WAITING_HISTORY, label: 'history not complete');
    }

    #[Test]
    public function row_6_a_live_plan_memo_or_a_live_keys_refusal_is_unavailable_for_the_plan(): void
    {
        $retryAt = $this->at('+20 hours');

        $memo = $this->viewOf(['memo' => $this->memo('plan', $retryAt)]);
        $this->assertView($memo, 'unavailable', self::PLAN, 'plan', ItemResource::iso($retryAt), label: 'plan memo');

        $record = $this->item(['consented_products' => self::WITHOUT]);
        $refusal = $this->viewOf(['item' => $record, 'keysRefusal' => $this->refusalRow($this->at('+5 hours'))]);
        $this->assertView($refusal, 'unavailable', self::PLAN, 'plan', ItemResource::iso($this->at('+5 hours')), label: 'keys refusal on a link without the product');

        $ignored = $this->viewOf(['keysRefusal' => $this->refusalRow($this->at('+5 hours'))]);
        $this->assertNotSame('unavailable', $ignored['state'], 'a keys refusal never affects a link whose record includes liabilities');
        $this->assertView($ignored, 'current', null, label: 'row 12 as usual');

        $lapsed = $this->viewOf(['item' => $record, 'keysRefusal' => $this->refusalRow($this->at('-1 second'))]);
        $this->assertView($lapsed, 'not_consented', self::NOT_CONSENTED, offered: true, label: 'a lapsed refusal is not live');
        $this->assertView($this->viewOf(['memo' => $this->memo('plan', $this->at('-1 second'))]), 'current', null, label: 'a lapsed memo falls through to the earlier outcome');
    }

    #[Test]
    public function row_7_a_live_institution_memo_or_an_institution_that_lacks_the_product_is_unavailable_for_the_institution(): void
    {
        $retryAt = $this->at('+6 days');
        $memo = $this->viewOf(['memo' => $this->memo('institution', $retryAt)]);
        $this->assertView($memo, 'unavailable', self::INSTITUTION, 'institution', ItemResource::iso($retryAt), label: 'institution memo');

        $record = $this->item(['consented_products' => self::WITHOUT]);
        $flag = $this->viewOf(['item' => $record, 'institution' => $this->institution(false)]);
        $this->assertView($flag, 'unavailable', self::INSTITUTION, 'institution', null, label: 'learned from the institution: no date to promise');

        $this->assertView($this->viewOf(['item' => $record, 'institution' => $this->institution(null)]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'flag null');
        $this->assertView($this->viewOf(['item' => $record, 'institution' => $this->institution(true)]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'flag true');
        $this->assertView($this->viewOf(['institution' => $this->institution(false)]), 'current', null, label: 'a record that includes liabilities ignores the flag');
    }

    #[Test]
    public function rows_8_and_8a_a_link_that_has_not_granted_the_product_is_offered_the_step(): void
    {
        $record = $this->item(['consented_products' => self::WITHOUT]);

        $this->assertView($this->viewOf(['item' => $record, 'check' => null]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'row 8');
        $this->assertView($this->viewOf(['item' => $record, 'memo' => $this->memo('consent')]), 'not_consented', self::CONSENT, offered: true, label: 'row 8 with a live consent memo');

        $withMemo = $this->viewOf(['memo' => $this->memo('consent')]);
        $this->assertView($withMemo, 'not_consented', self::CONSENT, offered: true, label: 'row 8a: the record includes liabilities but Plaid asked for consent');

        $granted = $this->viewOf(['memo' => $this->memo('consent', answeredAt: $this->at('-3 hours')), 'step' => $this->granted($this->at('-1 hour'))]);
        $this->assertNotSame('not_consented', $granted['state'], 'a granted step later than the memo lifts row 8a');
        $this->assertView($granted, 'current', null, label: 'back to the earlier outcome');
    }

    #[Test]
    public function a_memo_older_than_a_granted_consent_no_longer_gives_rows_6_and_7(): void
    {
        $step = $this->granted($this->at('-1 hour'));
        $record = $this->item(['consented_products' => self::WITH]);

        foreach (['plan', 'institution'] as $kind) {
            $view = $this->viewOf(['item' => $record, 'memo' => $this->memo($kind, answeredAt: $this->at('-3 hours')), 'step' => $step]);
            $this->assertView($view, 'current', null, label: $kind.' memo older than the granted step');
        }
        $this->assertSame('unavailable', $this->viewOf(['item' => $record, 'memo' => $this->memo('plan', answeredAt: $this->at('-30 minutes')), 'step' => $step])['state'], 'a memo later than the grant still holds');
    }

    #[Test]
    public function row_9_a_request_in_progress_is_checking_with_the_bound_read_strictly(): void
    {
        $requesting = fn (string $at, ?string $message = self::FAILED_SENTENCE, string $outcome = 'failed') => $this->viewOf(['check' => $this->check([
            'state' => 'requesting', 'requested_at' => $this->at($at), 'outcome' => $outcome, 'message' => $message,
        ])]);

        $this->assertView($requesting('-99 seconds'), 'checking', self::FAILED_SENTENCE, label: 'inside the bound, previous sentence kept');
        $this->assertView($requesting('-1 second', null, 'ok'), 'checking', null, label: 'no earlier sentence');

        $atBound = $requesting('-100 seconds');
        $this->assertNotSame('checking', $atBound['state'], 'at exactly the bound it is no longer checking');
        $this->assertView($atBound, 'failed', self::FAILED_SENTENCE, label: 'a stale requesting row reads as its last outcome');
        $this->assertView($requesting('-101 seconds', null, 'ok'), 'current', null, label: 'stale after ok');

        config(['plaid-integration.liabilities_http_timeout_seconds' => 60, 'plaid-integration.liabilities_http_connect_timeout_seconds' => 20]);
        $this->assertView($requesting('-101 seconds', null, 'ok'), 'checking', null, label: 'the bound follows the configured timeouts (140 s)');
    }

    #[Test]
    public function row_10_no_request_ever_answered_is_waiting_for_a_few_minutes(): void
    {
        $this->assertView($this->viewOf(['check' => null, 'received' => null]), 'waiting', self::WAITING_FIRST, label: 'no check row');
        $this->assertView($this->viewOf(['check' => $this->check(['received_at' => null, 'requested_at' => null, 'outcome' => null]), 'received' => null]), 'waiting', self::WAITING_FIRST, label: 'a row with no outcome');
    }

    #[Test]
    public function row_11_a_failed_or_link_error_outcome_shows_the_stored_sentence_even_when_nothing_was_ever_received(): void
    {
        $failed = $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::FAILED_SENTENCE])]);
        $this->assertView($failed, 'failed', self::FAILED_SENTENCE, label: 'failed');
        $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $failed['received_at']);

        $linkError = $this->viewOf(['check' => $this->check(['outcome' => 'link_error', 'message' => 'Sign in again at your institution.'])]);
        $this->assertView($linkError, 'failed', 'Sign in again at your institution.', label: 'link_error is shown as failed');

        $first = $this->viewOf(['check' => $this->check(['received_at' => null, 'outcome' => 'failed', 'message' => self::FAILED_SENTENCE]), 'received' => null]);
        $this->assertView($first, 'failed', self::FAILED_SENTENCE, label: 'a first request that failed is failed, not waiting');
        $this->assertArrayHasKey('received_at', $first);
        $this->assertNull($first['received_at'], 'never received');
        $this->assertNull($first['checked_at']);
    }

    #[Test]
    public function row_12_ok_no_accounts_stopped_or_lapsed_unavailable_is_current_with_no_sentence(): void
    {
        foreach (['ok', 'no_accounts', 'stopped', 'unavailable'] as $outcome) {
            $view = $this->viewOf(['check' => $this->check(['outcome' => $outcome, 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]);
            $this->assertView($view, 'current', null, label: $outcome);
            $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['received_at'], "{$outcome}: received_at");
            $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['checked_at'], "{$outcome}: checked_at");
        }
    }

    #[Test]
    public function checked_at_is_this_nodes_check_row_and_null_without_one(): void
    {
        $this->assertSame(ItemResource::iso($this->at('-2 hours')), $this->viewOf(['check' => $this->check(['received_at' => $this->at('-2 hours')])])['checked_at']);
        $peer = $this->viewOf(['state' => null, 'hasSecret' => false, 'check' => null]);
        $this->assertArrayHasKey('checked_at', $peer);
        $this->assertNull($peer['checked_at']);
        $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $peer['received_at'], 'received_at is replicated and shows on a peer');
    }

    #[Test]
    public function next_check_at_is_set_only_for_unavailable_and_consent_is_offered_only_for_rows_8_and_8a(): void
    {
        $plain = $this->viewOf();
        $this->assertNull($plain['next_check_at']);
        $this->assertFalse($plain['consent_offered']);

        $unavailable = $this->viewOf(['memo' => $this->memo('plan', $this->at('+1 second'))]);
        $this->assertSame(ItemResource::iso($this->at('+1 second')), $unavailable['next_check_at'], 'one second to go');
        $this->assertFalse($unavailable['consent_offered']);
    }

    #[Test]
    public function the_view_never_carries_plaid_text_an_attempt_id_or_an_error_code(): void
    {
        $views = [
            $this->viewOf(['memo' => $this->memo('plan')]),
            $this->viewOf(['memo' => $this->memo('consent')]),
            $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::FAILED_SENTENCE])]),
            $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-5 seconds')])]),
            $this->viewOf(['step' => $this->granted($this->at('-1 hour'))]),
        ];

        foreach ($views as $view) {
            $text = json_encode($view);
            $this->assertSame(self::VIEW_KEYS, array_keys($view));
            foreach (['SENTINEL', 'attempt_id', 'f1c3a6de', 'last_error_code'] as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$needle} stays out of the view");
            }
        }
    }

    // ---- agreement ------------------------------------------------------

    #[Test]
    public function the_offer_flag_of_the_view_agrees_with_the_offer_rule_over_every_combination(): void
    {
        $eligibilityStates = ['removed', 'other_node', 'paused', 'not_applicable', 'waiting', 'unavailable', 'not_consented'];
        $statuses = [PlaidItemSyncState::STATUS_ACTIVE, PlaidItemSyncState::STATUS_SYNCING_HISTORY, PlaidItemSyncState::STATUS_FAILED, PlaidItemSyncState::STATUS_NEEDS_ATTENTION];
        $memos = [
            'none'            => [null, null],
            'plan live'       => [$this->memo('plan'), null],
            'plan lapsed'     => [$this->memo('plan', $this->at('-1 second')), null],
            'institution'     => [$this->memo('institution'), null],
            'consent live'    => [$this->memo('consent'), null],
            'consent older'   => [$this->memo('consent', answeredAt: $this->at('-3 hours')), $this->granted($this->at('-1 hour'))],
            'plan older'      => [$this->memo('plan', answeredAt: $this->at('-3 hours')), $this->granted($this->at('-1 hour'))],
        ];

        $checked = 0;
        foreach ($statuses as $status) {
            foreach ([self::COMPLETE, 'NOT_READY'] as $history) {
                foreach ([self::WITH, self::WITHOUT] as $record) {
                    foreach ([true, false] as $accounts) {
                        foreach ($memos as $memoLabel => [$memo, $step]) {
                            foreach ([false, true] as $refusalLive) {
                                foreach ([null, true, false] as $flag) {
                                    foreach ([false, true] as $overlay) {
                                        foreach ([true, false] as $secret) {
                                            foreach ([false, true] as $keysChanged) {
                                                $item = $this->item([
                                                    'consented_products' => $record,
                                                    'consent_expires_at' => $overlay ? $this->at('-1 second') : null,
                                                ]);
                                                $state = $this->state($status, $history);
                                                $grantedAt = $step?->confirmed_at;
                                                $label = "{$status} {$history} {$record} accounts=".var_export($accounts, true)." memo={$memoLabel} refusal=".var_export($refusalLive, true).' flag='.var_export($flag, true).' overlay='.var_export($overlay, true).' secret='.var_export($secret, true).' keys='.var_export($keysChanged, true);

                                                $view = $this->viewOf([
                                                    'item' => $item, 'state' => $state, 'memo' => $memo, 'step' => $step, 'hasSecret' => $secret,
                                                    'keysChanged' => $keysChanged, 'hasAccounts' => $accounts,
                                                    'keysRefusal' => $refusalLive ? $this->refusalRow($this->at('+5 hours')) : null,
                                                    'institution' => $this->institution($flag),
                                                ]);
                                                $offer = ConsentAvailability::refusal(
                                                    $item, $state, 'liabilities', $keysChanged, $secret, $accounts, $memo,
                                                    $grantedAt === null ? null : Carbon::instance($grantedAt), $refusalLive, $flag, $this->nowCarbon()
                                                );
                                                $eligibility = LiabilityEligibility::refusal($item, $state, $keysChanged, $secret, $accounts, $this->nowCarbon());

                                                $this->assertSame($offer === null, $view['consent_offered'], $label.' (offer: '.var_export($offer, true).', state: '.$view['state'].')');
                                                if ($eligibility !== null) {
                                                    $this->assertContains($view['state'], $eligibilityStates, $label.' (eligibility: '.$eligibility.')');
                                                }
                                                $checked++;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(10000, $checked, 'the grid covers every combination');
    }
}
