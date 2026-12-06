<?php

namespace Tests\Unit\Sync;

use Carbon\CarbonImmutable;
use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentCheck;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Sync\ConsentAvailability;
use ClarionApp\PlaidIntegration\Sync\InvestmentAccounts;
use ClarionApp\PlaidIntegration\Sync\InvestmentEligibility;
use ClarionApp\PlaidIntegration\Sync\InvestmentStatus;
use ClarionApp\PlaidIntegration\Sync\LiabilityAccounts;
use ClarionApp\PlaidIntegration\Sync\LiabilityEligibility;
use ClarionApp\PlaidIntegration\Sync\ProductAccounts;
use ClarionApp\PlaidIntegration\Sync\RecurringEligibility;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The eligibility table, the offer inputs and what the screen says per link,
 * for investments. Every class here is pure: each row is a model built in
 * memory and never saved, so no query runs.
 *
 * InvestmentEligibility::refusal() gives removed | other_node | paused |
 * waiting | not_consented | no_accounts | null. InvestmentStatus::view() gives
 * exactly VIEW_KEYS.
 */
class InvestmentStatusViewTest extends TestCase
{
    private const VIEW_KEYS = ['state', 'reason', 'failed_part', 'message', 'holdings_received_at', 'transactions_received_at', 'checked_at', 'next_check_at', 'consent_offered'];

    private const REMOVED = 'Investment details are no longer updated because the link was removed.';
    private const OTHER_NODE = 'Investment details are checked, and can be added, on the node where this link was made.';
    private const PAUSED_LINK = 'Investment details are not updated while this link cannot download. They will be checked again after it is repaired.';
    private const PAUSED_KEYS = 'Investment details are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    private const WAITING_HISTORY = "Investment details will appear after this link's transactions have downloaded.";
    private const PLAN = 'Your Plaid account does not include investment details. Ask Plaid to enable it.';
    private const INSTITUTION = 'This institution does not offer investment details.';
    private const NOT_CONSENTED = "Add investment details to see the holdings and activity of this link's investment accounts.";
    private const CONSENT = 'This link has not granted investment details. Use Add investment details to grant them.';
    private const WAITING_FIRST = 'Investment details will appear in a few minutes.';
    private const NOT_READY = "Plaid is still preparing this link's investment history. Clarion will check again later.";
    private const DOWNLOADING = 'Investment transactions are still being downloaded. Clarion will continue shortly.';
    private const GAP = 'Some investment transactions may be missing; Clarion will re-read them next month.';
    private const HOLDINGS_FAILED = 'Holdings could not be updated. Clarion will try again later.';
    private const TRANSACTIONS_FAILED = 'Investment transactions could not be updated. Clarion will try again later.';
    private const KEYS_HOLDINGS = 'Plaid did not accept your Plaid keys, so holdings could not be updated. Check your keys in Plaid settings.';

    private const COMPLETE = 'HISTORICAL_UPDATE_COMPLETE';
    private const WITH = 'investments,transactions';
    private const WITHOUT = 'transactions';

    /** investments_transactions_timeout_seconds (150) + connect (10) + the 60 s margin. */
    private const BOUND = 220;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        config([
            'plaid-integration.investments_transactions_timeout_seconds' => 150,
            'plaid-integration.investments_http_connect_timeout_seconds' => 10,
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
            'id'                 => '3c0f5a52-6c86-4d6e-9a53-145000000001',
            'user_id'            => '8a6f2c1e-0d4b-4f7a-9c3e-145000000042',
            'institution_name'   => 'First Platypus Bank',
            'institution_id'     => 'ins_fixture_1',
            'disconnected_at'    => null,
            'consented_products' => self::WITH,
            'consent_expires_at' => null,
            'repaired_at'        => null,
            'health_checked_at'  => null,
        ]);

        return $item;
    }

    private function state(string $status = PlaidItemSyncState::STATUS_ACTIVE, ?string $updateStatus = self::COMPLETE): PlaidItemSyncState
    {
        return (new PlaidItemSyncState())->forceFill(['status' => $status, 'update_status' => $updateStatus]);
    }

    private function check(array $attributes = []): PlaidInvestmentCheck
    {
        return (new PlaidInvestmentCheck())->forceFill($attributes + [
            'state'               => 'idle',
            'attempt_id'          => 'f1c3a6de-0000-4000-8000-145000000009',
            'requested_at'        => $this->at('-30 minutes'),
            'progress_at'         => $this->at('-30 minutes'),
            'completed_at'        => $this->at('-30 minutes'),
            'outcome'             => 'ok',
            'holdings_outcome'    => 'ok',
            'transactions_outcome' => 'ok',
            'failed_part'         => null,
            'message'             => null,
            'gap_noted_at'        => null,
            'last_error_code'     => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function memo(string $kind, ?CarbonImmutable $retryAt = null, ?CarbonImmutable $answeredAt = null, string $action = 'investments'): PlaidActionMemo
    {
        return (new PlaidActionMemo())->forceFill([
            'action'          => $action,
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
            'product'            => 'investments',
            'state'              => 'idle',
            'outcome'            => 'granted',
            'confirmed_at'       => $confirmedAt,
            'confirm_attempt_id' => 'f1c3a6de-0000-4000-8000-145000000011',
            'last_error_code'    => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function refusalRow(CarbonImmutable $retryAt, string $product = 'investments'): PlaidProductRefusal
    {
        return (new PlaidProductRefusal())->forceFill([
            'product'         => $product,
            'retry_at'        => $retryAt,
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function institution(?bool $investments, ?bool $liabilities = null): PlaidInstitution
    {
        return (new PlaidInstitution())->forceFill([
            'institution_id' => 'ins_fixture_1', 'supports_investments' => $investments, 'supports_liabilities' => $liabilities,
        ]);
    }

    /** The view of a healthy, consented, eligible link, with $overrides for the inputs under test. */
    private function viewOf(array $overrides = []): array
    {
        $in = $overrides + [
            'item'         => $this->item(),
            'state'        => $this->state(),
            'check'        => $this->check(),
            'memo'         => null,
            'step'         => null,
            'hasSecret'    => true,
            'keysChanged'  => false,
            'hasAccounts'  => true,
            'keysRefusal'  => null,
            'institution'  => null,
            'holdingsAt'   => $this->at('-30 minutes'),
            'transactionsAt' => $this->at('-30 minutes'),
        ];

        return InvestmentStatus::view(
            $in['item'], $in['state'], $in['check'], $in['memo'], $in['step'], $in['hasSecret'], $in['keysChanged'],
            $in['hasAccounts'], $in['keysRefusal'], $in['institution'],
            $in['holdingsAt'] === null ? null : Carbon::instance($in['holdingsAt']),
            $in['transactionsAt'] === null ? null : Carbon::instance($in['transactionsAt']),
            $this->nowCarbon()
        );
    }

    private function assertView(array $view, string $state, ?string $message, ?string $reason = null, ?string $nextCheckAt = null, bool $offered = false, ?string $failedPart = null, string $label = ''): void
    {
        $this->assertSame(self::VIEW_KEYS, array_keys($view), $label.' (the output keys, in order)');
        $this->assertSame($state, $view['state'], $label.' state');
        $this->assertSame($message, $view['message'], $label.' message');
        $this->assertSame($reason, $view['reason'], $label.' reason');
        $this->assertSame($failedPart, $view['failed_part'], $label.' failed_part');
        $this->assertSame($nextCheckAt, $view['next_check_at'], $label.' next_check_at');
        $this->assertSame($offered, $view['consent_offered'], $label.' consent_offered');
    }

    private function eligibility(PlaidItem $item, ?PlaidItemSyncState $state, bool $keysChanged = false, bool $hasSecret = true, bool $hasAccounts = true): ?string
    {
        return InvestmentEligibility::refusal($item, $state, $keysChanged, $hasSecret, $hasAccounts, $this->nowCarbon());
    }

    private function offer(array $overrides = []): ?string
    {
        $in = $overrides + [
            'item'              => $this->item(['consented_products' => self::WITHOUT]),
            'state'             => $this->state(),
            'keysChanged'       => false,
            'hasSecret'         => true,
            'hasAccounts'       => true,
            'memo'              => null,
            'grantedAt'         => null,
            'keysRefusalLive'   => false,
            'institutionOffers' => null,
        ];

        return ConsentAvailability::refusal(
            $in['item'], $in['state'], 'investments', $in['keysChanged'], $in['hasSecret'], $in['hasAccounts'],
            $in['memo'], $in['grantedAt'] === null ? null : Carbon::instance($in['grantedAt']), $in['keysRefusalLive'], $in['institutionOffers'], $this->nowCarbon()
        );
    }

    private function account(array $attributes): PlaidAccount
    {
        return (new PlaidAccount())->forceFill($attributes + ['type' => 'depository', 'subtype' => 'checking', 'closed_at' => null, 'deleted_at' => null]);
    }

    // ---- InvestmentAccounts, ProductAccounts ---------------------------

    #[Test]
    public function an_account_of_type_investment_is_an_investment_account_whatever_its_subtype(): void
    {
        foreach (['brokerage', '401k', 'ira', 'crypto exchange', 'other', null] as $subtype) {
            $this->assertTrue(InvestmentAccounts::isInvestmentAccount($this->account(['type' => 'investment', 'subtype' => $subtype])), (string) $subtype);
        }
        foreach ([['depository', 'checking'], ['credit', 'credit card'], ['loan', 'mortgage'], ['loan', 'student'], ['brokerage', 'brokerage']] as [$type, $subtype]) {
            $this->assertFalse(InvestmentAccounts::isInvestmentAccount($this->account(['type' => $type, 'subtype' => $subtype])), "{$type}/{$subtype}");
        }
    }

    #[Test]
    public function a_closed_or_trashed_account_is_not_an_investment_account_and_has_any_looks_for_one_that_is(): void
    {
        $closed = $this->account(['type' => 'investment', 'subtype' => 'brokerage', 'closed_at' => $this->at('-1 day')]);
        $trashed = $this->account(['type' => 'investment', 'subtype' => 'brokerage', 'deleted_at' => $this->at('-1 day')]);
        $live = $this->account(['type' => 'investment', 'subtype' => '401k']);
        $deposit = $this->account([]);

        $this->assertFalse(InvestmentAccounts::isInvestmentAccount($closed), 'closed');
        $this->assertFalse(InvestmentAccounts::isInvestmentAccount($trashed), 'trashed');
        $this->assertFalse(InvestmentAccounts::hasAny([$closed, $trashed, $deposit]));
        $this->assertTrue(InvestmentAccounts::hasAny([$closed, $deposit, $live]));
        $this->assertFalse(InvestmentAccounts::hasAny([]));
    }

    #[Test]
    public function the_product_dispatch_agrees_with_each_products_own_rule_on_every_account_mix(): void
    {
        $parts = [
            'card'       => $this->account(['type' => 'credit', 'subtype' => 'credit card']),
            'student'    => $this->account(['type' => 'loan', 'subtype' => 'student']),
            'brokerage'  => $this->account(['type' => 'investment', 'subtype' => 'brokerage']),
            'closed'     => $this->account(['type' => 'investment', 'subtype' => 'brokerage', 'closed_at' => $this->at('-1 day')]),
            'checking'   => $this->account([]),
        ];

        $mixes = [[]];
        foreach ($parts as $key => $account) {
            foreach ($mixes as $mix) {
                $mixes[] = array_merge($mix, [$key => $account]);
            }
        }

        $sawLiabilityOnly = $sawInvestmentOnly = false;
        foreach ($mixes as $mix) {
            $accounts = array_values($mix);
            $label = implode(',', array_keys($mix)) ?: 'none';
            $this->assertSame(LiabilityAccounts::hasAny($accounts), ProductAccounts::hasAny('liabilities', $accounts), "liabilities: {$label}");
            $this->assertSame(InvestmentAccounts::hasAny($accounts), ProductAccounts::hasAny('investments', $accounts), "investments: {$label}");
            $sawLiabilityOnly = $sawLiabilityOnly || (ProductAccounts::hasAny('liabilities', $accounts) && !ProductAccounts::hasAny('investments', $accounts));
            $sawInvestmentOnly = $sawInvestmentOnly || (!ProductAccounts::hasAny('liabilities', $accounts) && ProductAccounts::hasAny('investments', $accounts));
        }
        $this->assertTrue($sawLiabilityOnly && $sawInvestmentOnly, 'premise: the mixes include each product alone, so the two rules differ somewhere');
    }

    #[Test]
    public function the_institution_flag_is_read_per_product_and_an_unknown_product_throws(): void
    {
        $institution = $this->institution(investments: true, liabilities: false);

        $this->assertTrue(ProductAccounts::institutionOffers('investments', $institution));
        $this->assertFalse(ProductAccounts::institutionOffers('liabilities', $institution));
        $this->assertNull(ProductAccounts::institutionOffers('investments', $this->institution(null, true)), 'not known');
        $this->assertTrue(ProductAccounts::institutionOffers('liabilities', $this->institution(null, true)));
        $this->assertNull(ProductAccounts::institutionOffers('investments', null));
        $this->assertNull(ProductAccounts::institutionOffers('liabilities', null));

        foreach ([fn () => ProductAccounts::hasAny('transactions', []), fn () => ProductAccounts::institutionOffers('transactions', $institution)] as $call) {
            $thrown = null;
            try {
                $call();
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'an unknown product must throw');
        }
    }

    // ---- InvestmentEligibility::refusal, in order ---------------------

    #[Test]
    public function rows_one_to_six_are_the_recurring_rows_for_the_same_inputs(): void
    {
        $removed = $this->item(['disconnected_at' => $this->at('-1 hour')]);
        $cases = [
            'removed'              => [$removed, $this->state(), false, true],
            'a peer'               => [$this->item(), null, false, false],
            'needs attention'      => [$this->item(), $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION), false, true],
            'removing'             => [$this->item(), $this->state(PlaidItemSyncState::STATUS_REMOVING), false, true],
            'changed keys'         => [$this->item(), $this->state(), true, true],
            'no secret'            => [$this->item(), $this->state(), false, false],
            'history not complete' => [$this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY'), false, true],
            'needs attention, no secret' => [$this->item(), $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION), false, false],
        ];

        $seen = [];
        foreach ($cases as $label => [$item, $state, $keysChanged, $hasSecret]) {
            $expected = RecurringEligibility::refusal($item, $state, $keysChanged, $hasSecret);
            $this->assertNotNull($expected, "premise: {$label} is refused by the recurring rows");
            $this->assertSame($expected, $this->eligibility($item, $state, $keysChanged, $hasSecret), $label);
            $seen[$expected] = true;
        }
        $this->assertEqualsCanonicalizing(['removed', 'other_node', 'paused', 'waiting'], array_keys($seen), 'premise: the cases reach every recurring refusal');
    }

    #[Test]
    public function row_6a_a_link_whose_bank_permission_expired_is_paused_by_the_liability_expiry_rule(): void
    {
        $expired = $this->item(['consent_expires_at' => $this->at('-1 second')]);
        $this->assertTrue(LiabilityEligibility::consentExpired($expired, $this->state(), $this->nowCarbon()), 'premise');
        $this->assertSame('paused', $this->eligibility($expired, $this->state()));
        $this->assertSame('paused', $this->eligibility($expired, $this->state(PlaidItemSyncState::STATUS_FAILED)));

        $later = $this->item(['consent_expires_at' => $this->at('+1 second')]);
        $this->assertNull($this->eligibility($later, $this->state()), 'one second after now is not expired');
    }

    #[Test]
    public function a_link_with_investments_and_an_investment_account_but_no_card_or_loan_is_eligible(): void
    {
        $item = $this->item(['consented_products' => 'investments,transactions']);

        $this->assertNull($this->eligibility($item, $this->state(), false, true, true), 'eligible for investments');
        $this->assertSame(
            'not_consented',
            LiabilityEligibility::refusal($item, $this->state(), false, true, false, $this->nowCarbon()),
            'premise: the liability rule, fed the same link, would refuse it (it has not consented to liabilities)'
        );
    }

    #[Test]
    public function row_7_a_link_without_the_whole_token_investments_is_not_consented(): void
    {
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'transactions']), $this->state()));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'liabilities,transactions']), $this->state()), 'the other product does not count');
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'investments_extra,transactions']), $this->state()), 'a whole-token match, not a prefix');
        $this->assertNull($this->eligibility($this->item(['consented_products' => 'investments,transactions']), $this->state()));
        $this->assertNull($this->eligibility($this->item(['consented_products' => 'investments,liabilities,transactions']), $this->state()));
    }

    #[Test]
    public function row_8_a_link_with_no_investment_account_has_no_accounts_after_the_consent_row(): void
    {
        $this->assertSame('no_accounts', $this->eligibility($this->item(), $this->state(), false, true, false));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'transactions']), $this->state(), false, true, false), 'row 7 precedes row 8');
    }

    // ---- views, rows 1 to 8a ----------------------------------------------

    #[Test]
    public function row_1_a_removed_link_is_removed_and_ignores_its_memo_check_and_record(): void
    {
        $removed = $this->item(['disconnected_at' => $this->at('-1 hour')]);

        $this->assertView($this->viewOf(['item' => $removed, 'memo' => $this->memo('plan')]), 'removed', self::REMOVED, label: 'removed with a memo');
        $removedWithout = $this->item(['consented_products' => self::WITHOUT, 'disconnected_at' => $this->at('-1 hour')]);
        $this->assertView($this->viewOf(['item' => $removedWithout, 'check' => null]), 'removed', self::REMOVED, label: 'removed, not consented');
    }

    #[Test]
    public function row_2_a_node_without_the_token_says_where_the_link_is_checked(): void
    {
        $view = $this->viewOf(['state' => null, 'hasSecret' => false, 'check' => null]);

        $this->assertView($view, 'other_node', self::OTHER_NODE, label: 'peer');
        $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['holdings_received_at'], 'the replicated times show on a peer');
        $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['transactions_received_at']);
        $this->assertNull($view['checked_at'], 'a peer has no check row');
    }

    #[Test]
    public function row_3_a_link_that_cannot_download_or_whose_permission_expired_is_paused_with_the_link_sentence_and_missing_keys_have_their_own(): void
    {
        foreach ([PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED] as $status) {
            $this->assertView($this->viewOf(['state' => $this->state($status)]), 'paused', self::PAUSED_LINK, label: $status);
        }
        $this->assertView($this->viewOf(['item' => $this->item(['consent_expires_at' => $this->at('-1 second')])]), 'paused', self::PAUSED_LINK, label: 'the consent_expired overlay');
        $this->assertView($this->viewOf(['keysChanged' => true]), 'paused', self::PAUSED_KEYS, label: 'changed keys');
        $this->assertView($this->viewOf(['keysChanged' => true, 'state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION)]), 'paused', self::PAUSED_LINK, label: 'the link sentence wins over the keys sentence');
    }

    #[Test]
    public function row_4_a_link_with_no_investment_account_is_not_applicable_with_no_sentence(): void
    {
        $this->assertView($this->viewOf(['hasAccounts' => false]), 'not_applicable', null, label: 'consented');
        $this->assertView($this->viewOf(['hasAccounts' => false, 'item' => $this->item(['consented_products' => self::WITHOUT])]), 'not_applicable', null, label: 'not consented');
        $this->assertView($this->viewOf(['hasAccounts' => false, 'memo' => $this->memo('plan')]), 'not_applicable', null, label: 'with a memo');
    }

    #[Test]
    public function row_5_a_link_whose_history_is_downloading_is_waiting(): void
    {
        $this->assertView($this->viewOf(['state' => $this->state(PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY')]), 'waiting', self::WAITING_HISTORY, label: 'not ready');
        $this->assertView($this->viewOf(['state' => $this->state(PlaidItemSyncState::STATUS_SYNCING_HISTORY, null)]), 'waiting', self::WAITING_HISTORY, label: 'no update status yet');
    }

    #[Test]
    public function row_6_a_live_plan_memo_or_a_live_explicit_keys_refusal_is_unavailable_for_the_plan(): void
    {
        $retry = $this->at('+20 hours');
        $this->assertView(
            $this->viewOf(['memo' => $this->memo('plan', $retry)]),
            'unavailable', self::PLAN, 'plan', ItemResource::iso($retry), label: 'a live plan memo'
        );
        $this->assertView(
            $this->viewOf(['memo' => $this->memo('plan', $retry), 'item' => $this->item(['consented_products' => self::WITHOUT])]),
            'unavailable', self::PLAN, 'plan', ItemResource::iso($retry), label: 'a plan memo on a link that has not consented'
        );

        $refusal = $this->at('+5 hours');
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'keysRefusal' => $this->refusalRow($refusal)]),
            'unavailable', self::PLAN, 'plan', ItemResource::iso($refusal), label: 'a live explicit keys refusal while the record lacks investments'
        );
        $this->assertView(
            $this->viewOf(['keysRefusal' => $this->refusalRow($refusal)]),
            'current', null, label: 'ignored once the record includes investments'
        );
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'keysRefusal' => $this->refusalRow($this->at('-1 second'))]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'a lapsed refusal'
        );
        $this->assertView(
            $this->viewOf(['memo' => $this->memo('plan', $this->at('-1 second'))]),
            'current', null, label: 'a lapsed memo'
        );
    }

    #[Test]
    public function an_inferred_ladder_refusal_never_gives_row_6_and_never_hides_the_consent_action(): void
    {
        $withoutRecord = $this->item(['consented_products' => self::WITHOUT]);
        $view = $this->viewOf(['item' => $withoutRecord, 'keysRefusal' => $this->refusalRow($this->at('+5 hours'), 'investments:inferred')]);

        $this->assertView($view, 'not_consented', self::NOT_CONSENTED, offered: true, label: 'inferred refusal');
        $this->assertNull($this->offer(['item' => $withoutRecord, 'keysRefusalLive' => false]), 'premise: the offer rule offers it (the caller passes only explicit refusals)');
    }

    #[Test]
    public function row_7_a_live_institution_memo_or_an_institution_that_lacks_the_product_is_unavailable_for_the_institution(): void
    {
        $retry = $this->at('+6 days');
        $this->assertView(
            $this->viewOf(['memo' => $this->memo('institution', $retry)]),
            'unavailable', self::INSTITUTION, 'institution', ItemResource::iso($retry), label: 'a live institution memo'
        );
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'institution' => $this->institution(false)]),
            'unavailable', self::INSTITUTION, 'institution', null, label: 'supports_investments false while the record lacks investments'
        );
        $this->assertView(
            $this->viewOf(['institution' => $this->institution(false)]),
            'current', null, label: 'ignored once the record includes investments'
        );
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'institution' => $this->institution(null)]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'not known'
        );
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'institution' => $this->institution(true)]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'offered by the institution'
        );
    }

    #[Test]
    public function rows_8_and_8a_a_link_that_has_not_granted_the_product_is_offered_the_step(): void
    {
        $without = $this->item(['consented_products' => self::WITHOUT]);

        $this->assertView($this->viewOf(['item' => $without]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'row 8');
        $this->assertView($this->viewOf(['item' => $without, 'memo' => $this->memo('consent')]), 'not_consented', self::CONSENT, offered: true, label: 'row 8 with a consent memo');
        $this->assertView($this->viewOf(['memo' => $this->memo('consent')]), 'not_consented', self::CONSENT, offered: true, label: 'row 8a: consented, and Plaid asked for it again');
        $this->assertView($this->viewOf(['item' => $without, 'check' => null, 'holdingsAt' => null, 'transactionsAt' => null]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'no check row yet');
    }

    #[Test]
    public function a_memo_older_than_a_granted_consent_no_longer_gives_rows_6_to_8a(): void
    {
        $step = $this->granted($this->at('-1 hour'));

        foreach (['plan', 'institution', 'consent'] as $kind) {
            $view = $this->viewOf(['memo' => $this->memo($kind, answeredAt: $this->at('-3 hours')), 'step' => $step]);
            $this->assertView($view, 'current', null, label: $kind.' memo older than the granted step');
        }
        $this->assertSame('unavailable', $this->viewOf(['memo' => $this->memo('plan', answeredAt: $this->at('-30 minutes')), 'step' => $step])['state'], 'a memo later than the grant still holds');
    }

    #[Test]
    public function another_products_facts_never_change_an_investments_answer(): void
    {
        $without = $this->item(['consented_products' => self::WITHOUT]);

        $this->assertView(
            $this->viewOf(['item' => $without, 'memo' => $this->memo('plan', action: 'liabilities')]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'a liabilities memo'
        );
        $this->assertView(
            $this->viewOf(['item' => $without, 'keysRefusal' => $this->refusalRow($this->at('+5 hours'), 'liabilities')]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'a liabilities keys refusal'
        );
        $this->assertView(
            $this->viewOf(['item' => $without, 'institution' => $this->institution(null, false)]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'supports_liabilities false'
        );
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => 'liabilities,transactions'])]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'a record with liabilities but not investments'
        );
    }

    // ---- views, rows 9 to 14 -----------------------------------------------

    #[Test]
    public function row_9_a_request_in_progress_is_checking_with_the_bound_read_strictly_from_the_last_progress(): void
    {
        $requesting = fn (string $progress, ?string $message = self::HOLDINGS_FAILED, string $outcome = 'failed', string $requested = '-1 hour') => $this->viewOf(['check' => $this->check([
            'state' => 'requesting', 'requested_at' => $this->at($requested), 'progress_at' => $this->at($progress), 'outcome' => $outcome, 'message' => $message,
            'failed_part' => $outcome === 'failed' ? 'holdings' : null,
        ])]);
        $inside = '-'.(self::BOUND - 1).' seconds';
        $at = '-'.self::BOUND.' seconds';
        $past = '-'.(self::BOUND + 1).' seconds';

        $this->assertView($requesting($inside), 'checking', self::HOLDINGS_FAILED, label: 'inside the bound, previous sentence kept');
        $this->assertView($requesting('-1 second', null, 'ok'), 'checking', null, label: 'no earlier sentence');
        $this->assertView($requesting($inside, requested: '-2 hours'), 'checking', self::HOLDINGS_FAILED, label: 'a check that began long ago but is still moving');

        $atBound = $requesting($at);
        $this->assertNotSame('checking', $atBound['state'], 'at exactly the bound it is no longer checking');
        $this->assertView($atBound, 'failed', self::HOLDINGS_FAILED, failedPart: 'holdings', label: 'a stale requesting row reads as its last outcome');
        $this->assertView($requesting($past, null, 'ok'), 'current', null, label: 'stale after ok');

        config(['plaid-integration.investments_transactions_timeout_seconds' => 200, 'plaid-integration.investments_http_connect_timeout_seconds' => 20]);
        $this->assertView($requesting($past, null, 'ok'), 'checking', null, label: 'the bound follows the configured timeouts (280 s)');
    }

    #[Test]
    public function row_10_no_check_ever_answered_is_waiting_for_a_few_minutes(): void
    {
        $this->assertView($this->viewOf(['check' => null, 'holdingsAt' => null, 'transactionsAt' => null]), 'waiting', self::WAITING_FIRST, label: 'no check row');
        $this->assertView($this->viewOf(['check' => $this->check(['completed_at' => null, 'requested_at' => null, 'progress_at' => null, 'outcome' => null, 'holdings_outcome' => null, 'transactions_outcome' => null]), 'holdingsAt' => null, 'transactionsAt' => null]), 'waiting', self::WAITING_FIRST, label: 'a row with no outcome');
    }

    #[Test]
    public function row_11_a_not_ready_outcome_says_plaid_is_still_preparing(): void
    {
        $view = $this->viewOf(['check' => $this->check(['outcome' => 'not_ready', 'holdings_outcome' => 'ok', 'transactions_outcome' => 'not_ready', 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]);

        $this->assertView($view, 'not_ready', self::NOT_READY, label: 'not_ready');
    }

    #[Test]
    public function row_12_a_failed_outcome_names_the_part_and_shows_the_stored_sentence(): void
    {
        $failed = fn (array $attributes) => $this->viewOf(['check' => $this->check($attributes)]);

        $this->assertView($failed(['outcome' => 'failed', 'holdings_outcome' => 'failed', 'transactions_outcome' => 'skipped', 'failed_part' => 'holdings', 'message' => self::KEYS_HOLDINGS]), 'failed', self::KEYS_HOLDINGS, failedPart: 'holdings', label: 'keys, holdings');
        $this->assertView($failed(['outcome' => 'failed', 'failed_part' => 'both', 'message' => self::HOLDINGS_FAILED]), 'failed', self::HOLDINGS_FAILED, failedPart: 'both', label: 'both parts');
        $this->assertView($failed(['outcome' => 'link_error', 'failed_part' => 'holdings', 'message' => 'Sign in again at your institution.']), 'failed', 'Sign in again at your institution.', failedPart: 'holdings', label: 'link_error is shown as failed');
        $this->assertView($failed(['outcome' => 'partial', 'holdings_outcome' => 'ok', 'transactions_outcome' => 'failed', 'failed_part' => 'transactions', 'message' => self::TRANSACTIONS_FAILED]), 'failed', self::TRANSACTIONS_FAILED, failedPart: 'transactions', label: 'partial from a transactions failure');
        $this->assertView($failed(['outcome' => 'partial', 'holdings_outcome' => 'failed', 'transactions_outcome' => 'ok', 'failed_part' => 'holdings', 'message' => self::HOLDINGS_FAILED]), 'failed', self::HOLDINGS_FAILED, failedPart: 'holdings', label: 'partial from a holdings failure');

        $first = $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'failed_part' => 'holdings', 'message' => self::HOLDINGS_FAILED, 'completed_at' => null]), 'holdingsAt' => null, 'transactionsAt' => null]);
        $this->assertView($first, 'failed', self::HOLDINGS_FAILED, failedPart: 'holdings', label: 'a first check that failed is failed, not waiting');
        $this->assertArrayHasKey('holdings_received_at', $first);
        $this->assertNull($first['holdings_received_at'], 'never received');
        $this->assertNull($first['checked_at'], 'no check completed');
    }

    #[Test]
    public function row_13_a_read_cut_short_by_the_page_cap_or_a_shift_is_downloading(): void
    {
        foreach (['capped', 'shifted'] as $how) {
            $view = $this->viewOf(['check' => $this->check(['outcome' => 'partial', 'holdings_outcome' => 'ok', 'transactions_outcome' => $how, 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]);
            $this->assertView($view, 'downloading', self::DOWNLOADING, label: $how);
        }
    }

    #[Test]
    public function row_14_ok_no_accounts_stopped_or_lapsed_unavailable_is_current_with_no_sentence(): void
    {
        foreach (['ok', 'no_accounts', 'stopped', 'unavailable'] as $outcome) {
            $view = $this->viewOf(['check' => $this->check(['outcome' => $outcome, 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]);
            $this->assertView($view, 'current', null, label: $outcome);
            $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['checked_at'], "{$outcome}: checked_at");
        }
    }

    #[Test]
    public function row_14_gives_the_gap_sentence_while_a_read_was_accepted_as_possibly_incomplete(): void
    {
        $gap = $this->viewOf(['check' => $this->check(['gap_noted_at' => $this->at('-2 days')])]);
        $this->assertView($gap, 'current', self::GAP, label: 'gap noted');

        $this->assertView($this->viewOf(['check' => $this->check(['gap_noted_at' => null])]), 'current', null, label: 'cleared');
        $this->assertSame('failed', $this->viewOf(['check' => $this->check(['gap_noted_at' => $this->at('-2 days'), 'outcome' => 'failed', 'failed_part' => 'holdings', 'message' => self::HOLDINGS_FAILED])])['state'], 'a failure outranks the gap sentence');
    }

    #[Test]
    public function the_two_received_times_and_checked_at_come_from_their_own_inputs(): void
    {
        $view = $this->viewOf(['holdingsAt' => $this->at('-3 hours'), 'transactionsAt' => $this->at('-5 days'), 'check' => $this->check(['completed_at' => $this->at('-20 minutes')])]);

        $this->assertSame(ItemResource::iso($this->at('-3 hours')), $view['holdings_received_at']);
        $this->assertSame(ItemResource::iso($this->at('-5 days')), $view['transactions_received_at']);
        $this->assertSame(ItemResource::iso($this->at('-20 minutes')), $view['checked_at'], 'this node\'s completed_at');

        $none = $this->viewOf(['holdingsAt' => null, 'transactionsAt' => null, 'check' => null, 'item' => $this->item(['consented_products' => self::WITHOUT])]);
        $this->assertNull($none['holdings_received_at']);
        $this->assertNull($none['transactions_received_at']);
        $this->assertNull($none['checked_at']);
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

        $this->assertNull($this->viewOf(['check' => $this->check(['outcome' => 'failed', 'failed_part' => 'both', 'message' => self::HOLDINGS_FAILED])])['next_check_at']);
        $this->assertNull($this->viewOf(['check' => $this->check(['outcome' => 'not_ready'])])['next_check_at']);
    }

    #[Test]
    public function every_sentence_is_a_constant_of_at_most_255_characters(): void
    {
        $views = [
            $this->viewOf(['item' => $this->item(['disconnected_at' => $this->at('-1 hour')])]),
            $this->viewOf(['hasSecret' => false]),
            $this->viewOf(['state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION)]),
            $this->viewOf(['keysChanged' => true]),
            $this->viewOf(['state' => $this->state(PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY')]),
            $this->viewOf(['memo' => $this->memo('plan')]),
            $this->viewOf(['memo' => $this->memo('institution')]),
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT])]),
            $this->viewOf(['memo' => $this->memo('consent')]),
            $this->viewOf(['check' => null]),
            $this->viewOf(['check' => $this->check(['outcome' => 'not_ready'])]),
            $this->viewOf(['check' => $this->check(['outcome' => 'partial', 'transactions_outcome' => 'capped'])]),
            $this->viewOf(['check' => $this->check(['gap_noted_at' => $this->at('-1 day')])]),
        ];

        foreach ($views as $view) {
            $this->assertNotNull($view['message']);
            $this->assertLessThanOrEqual(255, strlen((string) $view['message']), (string) $view['message']);
        }
    }

    #[Test]
    public function the_view_never_carries_plaid_text_an_attempt_id_or_an_error_code(): void
    {
        $views = [
            $this->viewOf(['memo' => $this->memo('plan')]),
            $this->viewOf(['memo' => $this->memo('consent')]),
            $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'failed_part' => 'holdings', 'message' => self::HOLDINGS_FAILED])]),
            $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-5 seconds'), 'progress_at' => $this->at('-5 seconds')])]),
            $this->viewOf(['step' => $this->granted($this->at('-1 hour'))]),
            $this->viewOf(['check' => $this->check(['outcome' => 'not_ready', 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]),
        ];

        foreach ($views as $view) {
            $text = json_encode($view);
            $this->assertSame(self::VIEW_KEYS, array_keys($view));
            foreach (['SENTINEL', 'attempt_id', 'f1c3a6de', 'last_error_code'] as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$needle} stays out of the view");
            }
        }
    }

    // ---- agreement ---------------------------------------------------------

    #[Test]
    public function the_offer_flag_of_the_view_agrees_with_the_offer_rule_over_every_combination(): void
    {
        $eligibilityStates = ['removed', 'other_node', 'paused', 'not_applicable', 'waiting', 'unavailable', 'not_consented'];
        $statuses = [PlaidItemSyncState::STATUS_ACTIVE, PlaidItemSyncState::STATUS_SYNCING_HISTORY, PlaidItemSyncState::STATUS_NEEDS_ATTENTION];
        $records = ['transactions', 'investments,transactions', 'investments,liabilities,transactions'];
        $accountMixes = ['none' => [false, false], 'card only' => [false, false], 'investment' => [true, false]];
        $memos = [
            'none'          => [null, null],
            'plan live'     => [$this->memo('plan'), null],
            'plan lapsed'   => [$this->memo('plan', $this->at('-1 second')), null],
            'institution'   => [$this->memo('institution'), null],
            'consent live'  => [$this->memo('consent'), null],
            'consent older' => [$this->memo('consent', answeredAt: $this->at('-3 hours')), $this->granted($this->at('-1 hour'))],
            'plan older'    => [$this->memo('plan', answeredAt: $this->at('-3 hours')), $this->granted($this->at('-1 hour'))],
        ];
        // [investments refusal row, whether the offer rule is told of a live explicit refusal]
        $refusals = [
            'none'     => [null, false],
            'explicit' => [$this->refusalRow($this->at('+5 hours')), true],
            'inferred' => [$this->refusalRow($this->at('+5 hours'), 'investments:inferred'), false],
            'lapsed'   => [$this->refusalRow($this->at('-1 second')), false],
        ];

        $checked = 0;
        foreach ($statuses as $status) {
            foreach ([self::COMPLETE, 'NOT_READY'] as $history) {
                foreach ($records as $record) {
                    foreach ($accountMixes as $accountLabel => [$hasInvestmentAccounts]) {
                        foreach ($memos as $memoLabel => [$memo, $step]) {
                            foreach ($refusals as $refusalLabel => [$refusal, $refusalLive]) {
                                foreach ([null, true, false] as $flag) {
                                    foreach ([null, false] as $liabilitiesFlag) {
                                        foreach ([false, true] as $overlay) {
                                            foreach ([true, false] as $secret) {
                                                foreach ([false, true] as $keysChanged) {
                                                    $item = $this->item(['consented_products' => $record, 'consent_expires_at' => $overlay ? $this->at('-1 second') : null]);
                                                    $state = $this->state($status, $history);
                                                    $grantedAt = $step?->confirmed_at;
                                                    $label = "{$status} {$history} {$record} accounts={$accountLabel} memo={$memoLabel} refusal={$refusalLabel} flag=".var_export($flag, true).' liabilities flag='.var_export($liabilitiesFlag, true)
                                                        .' overlay='.var_export($overlay, true).' secret='.var_export($secret, true).' keys='.var_export($keysChanged, true);

                                                    $view = $this->viewOf([
                                                        'item' => $item, 'state' => $state, 'memo' => $memo, 'step' => $step, 'hasSecret' => $secret, 'keysChanged' => $keysChanged,
                                                        'hasAccounts' => $hasInvestmentAccounts, 'keysRefusal' => $refusal, 'institution' => $this->institution($flag, $liabilitiesFlag),
                                                    ]);
                                                    $offer = ConsentAvailability::refusal(
                                                        $item, $state, 'investments', $keysChanged, $secret, $hasInvestmentAccounts, $memo,
                                                        $grantedAt === null ? null : Carbon::instance($grantedAt), $refusalLive, $flag, $this->nowCarbon()
                                                    );
                                                    $eligibility = InvestmentEligibility::refusal($item, $state, $keysChanged, $secret, $hasInvestmentAccounts, $this->nowCarbon());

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
        }

        $this->assertGreaterThan(10000, $checked, 'the grid covers every combination');
    }
}
