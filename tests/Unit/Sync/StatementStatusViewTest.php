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
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Sync\ConsentAvailability;
use ClarionApp\PlaidIntegration\Sync\InvestmentAccounts;
use ClarionApp\PlaidIntegration\Sync\LiabilityAccounts;
use ClarionApp\PlaidIntegration\Sync\LiabilityEligibility;
use ClarionApp\PlaidIntegration\Sync\ProductAccounts;
use ClarionApp\PlaidIntegration\Sync\RecurringEligibility;
use ClarionApp\PlaidIntegration\Sync\StatementAccounts;
use ClarionApp\PlaidIntegration\Sync\StatementEligibility;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The account definitions, the eligibility table, the offer inputs and what
 * the screen says per link, for statements. Every class here is pure: each
 * row is a model built in memory and never saved, so no query runs.
 *
 * StatementEligibility::refusal() gives removed | other_node | paused |
 * waiting | not_consented | no_accounts | null. StatementStatus::view() gives
 * exactly VIEW_KEYS.
 */
class StatementStatusViewTest extends TestCase
{
    private const VIEW_KEYS = ['state', 'reason', 'message', 'checked_at', 'last_stored_at', 'next_check_at', 'downloading', 'consent_offered'];

    private const REMOVED = 'Statements are no longer updated because the link was removed.';
    private const OTHER_NODE = 'Statements are checked and downloaded, and can be added, on the node where this link was made.';
    private const PAUSED_LINK = 'Statements are not updated while this link cannot download. They will be checked again after it is repaired.';
    private const PAUSED_KEYS = 'Statements are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    private const WAITING_HISTORY = "Statements will appear after this link's transactions have downloaded.";
    private const PLAN = 'Your Plaid account does not include statements. Ask Plaid to enable it.';
    private const INSTITUTION = 'This institution does not offer statements through Plaid.';
    private const NOT_CONSENTED = "Add statements to keep this link's bank statements on this node.";
    private const CONSENT = 'This link has not granted statements. Use Add statements to grant them.';
    private const STORAGE_FULL = 'Storage for statements on this node is full. Waiting statements will be downloaded once there is room.';
    private const WAITING_FIRST = 'Statements will appear in a few minutes.';
    private const NOT_READY = "Plaid is still collecting this link's statements. Clarion will check again later.";
    private const LIST_FAILED = 'Statements could not be updated. Clarion will try again later.';
    private const KEYS_LIST = 'Plaid did not accept your Plaid keys, so statements could not be updated. Check your keys in Plaid settings.';
    private const REFRESH_UNAVAILABLE = 'Plaid does not collect new statements for this link automatically, so statements issued after it was linked may not appear.';

    private const COMPLETE = 'HISTORICAL_UPDATE_COMPLETE';
    private const WITH = 'statements,transactions';
    private const WITHOUT = 'transactions';

    /** statements_list_timeout_seconds (30) + statements_refresh_timeout_seconds (30) + connect (10) + 60 s. */
    private const CHECK_BOUND = 130;

    /** statements_download_timeout_seconds (90) + connect (10) + 60 s. */
    private const DOWNLOAD_BOUND = 160;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        config([
            'plaid-integration.statements_list_timeout_seconds'      => 30,
            'plaid-integration.statements_refresh_timeout_seconds'   => 30,
            'plaid-integration.statements_download_timeout_seconds'  => 90,
            'plaid-integration.statements_http_connect_timeout_seconds' => 10,
            'plaid-integration.consent_awaiting_check_hours'         => 13,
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
            'id'                 => '3c0f5a52-6c86-4d6e-9a53-146000000001',
            'user_id'            => '8a6f2c1e-0d4b-4f7a-9c3e-146000000042',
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

    private function check(array $attributes = []): PlaidStatementCheck
    {
        return (new PlaidStatementCheck())->forceFill($attributes + [
            'state'                     => 'idle',
            'attempt_id'                => 'f1c3a6de-0000-4000-8000-146000000009',
            'requested_at'              => $this->at('-30 minutes'),
            'progress_at'               => $this->at('-30 minutes'),
            'completed_at'              => $this->at('-30 minutes'),
            'first_listed_at'           => $this->at('-30 minutes'),
            'outcome'                   => 'ok',
            'message'                   => null,
            'refresh_unavailable_until' => null,
            'download_attempt_id'       => null,
            'download_started_at'       => null,
            'storage_full_at'           => null,
        ]);
    }

    private function memo(string $kind, ?CarbonImmutable $retryAt = null, ?CarbonImmutable $answeredAt = null, string $action = 'statements'): PlaidActionMemo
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
            'product'            => 'statements',
            'state'              => 'idle',
            'outcome'            => 'granted',
            'confirmed_at'       => $confirmedAt,
            'confirm_attempt_id' => 'f1c3a6de-0000-4000-8000-146000000011',
            'last_error_code'    => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function refusalRow(CarbonImmutable $retryAt, string $product = 'statements'): PlaidProductRefusal
    {
        return (new PlaidProductRefusal())->forceFill([
            'product'         => $product,
            'retry_at'        => $retryAt,
            'last_error_code' => 'SENTINEL_ERROR_CODE',
        ]);
    }

    private function institution(?bool $statements, ?bool $investments = null): PlaidInstitution
    {
        return (new PlaidInstitution())->forceFill([
            'institution_id' => 'ins_fixture_1', 'supports_statements' => $statements, 'supports_investments' => $investments,
        ]);
    }

    /** The view of a healthy, consented, eligible link, with $overrides for the inputs under test. */
    private function viewOf(array $overrides = []): array
    {
        $in = $overrides + [
            'item'          => $this->item(),
            'state'         => $this->state(),
            'check'         => $this->check(),
            'memo'          => null,
            'step'          => null,
            'hasSecret'     => true,
            'keysChanged'   => false,
            'hasAccounts'   => true,
            'hasOpen'       => null,
            'keysRefusal'   => null,
            'institution'   => null,
            'lastStoredAt'  => $this->at('-3 hours'),
        ];
        $hasOpen = $in['hasOpen'] ?? $in['hasAccounts'];

        return StatementStatus::view(
            $in['item'], $in['state'], $in['check'], $in['memo'], $in['step'], $in['hasSecret'], $in['keysChanged'],
            $in['hasAccounts'], $hasOpen, $in['keysRefusal'], $in['institution'],
            $in['lastStoredAt'] === null ? null : Carbon::instance($in['lastStoredAt']),
            $this->nowCarbon()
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
        return StatementEligibility::refusal($item, $state, $keysChanged, $hasSecret, $hasAccounts, $this->nowCarbon());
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
            $in['item'], $in['state'], 'statements', $in['keysChanged'], $in['hasSecret'], $in['hasAccounts'],
            $in['memo'], $in['grantedAt'] === null ? null : Carbon::instance($in['grantedAt']), $in['keysRefusalLive'], $in['institutionOffers'], $this->nowCarbon()
        );
    }

    private function account(array $attributes): PlaidAccount
    {
        return (new PlaidAccount())->forceFill($attributes + ['type' => 'depository', 'subtype' => 'checking', 'closed_at' => null, 'deleted_at' => null]);
    }

    // ---- StatementAccounts, ProductAccounts ------------------------------------

    #[Test]
    public function a_statement_account_is_a_depository_account_that_is_not_trashed_and_closing_does_not_change_that(): void
    {
        foreach ([['depository', 'checking'], ['depository', 'savings'], ['depository', null], ['depository', 'cd']] as [$type, $subtype]) {
            $this->assertTrue(StatementAccounts::isStatementAccount($this->account(['type' => $type, 'subtype' => $subtype])), "{$type}/{$subtype}");
        }
        foreach ([['credit', 'credit card'], ['investment', 'brokerage'], ['loan', 'student'], ['other', 'other'], [null, null]] as [$type, $subtype]) {
            $this->assertFalse(StatementAccounts::isStatementAccount($this->account(['type' => $type, 'subtype' => $subtype])), "{$type}/{$subtype}");
        }

        $closed = $this->account(['closed_at' => $this->at('-1 day')]);
        $trashed = $this->account(['deleted_at' => $this->at('-1 day')]);
        $this->assertTrue(StatementAccounts::isStatementAccount($closed), 'a closed checking still has final statements to keep');
        $this->assertFalse(StatementAccounts::isStatementAccount($trashed), 'a trashed one is not');
    }

    #[Test]
    public function an_open_statement_account_is_a_statement_account_that_is_not_closed(): void
    {
        $this->assertTrue(StatementAccounts::isOpenStatementAccount($this->account([])));
        $this->assertFalse(StatementAccounts::isOpenStatementAccount($this->account(['closed_at' => $this->at('-1 day')])), 'closed');
        $this->assertFalse(StatementAccounts::isOpenStatementAccount($this->account(['deleted_at' => $this->at('-1 day')])), 'trashed');
        $this->assertFalse(StatementAccounts::isOpenStatementAccount($this->account(['type' => 'credit', 'subtype' => 'credit card'])), 'a card');
    }

    #[Test]
    public function a_held_account_is_any_account_of_any_type_that_is_not_trashed(): void
    {
        foreach ([['depository', 'checking'], ['credit', 'credit card'], ['investment', 'brokerage'], ['loan', 'student'], ['other', 'other']] as [$type, $subtype]) {
            $this->assertTrue(StatementAccounts::isHeldAccount($this->account(['type' => $type, 'subtype' => $subtype])), "{$type}/{$subtype}");
            $this->assertTrue(StatementAccounts::isHeldAccount($this->account(['type' => $type, 'subtype' => $subtype, 'closed_at' => $this->at('-1 day')])), "closed {$type}");
        }
        $this->assertFalse(StatementAccounts::isHeldAccount($this->account(['deleted_at' => $this->at('-1 day')])), 'trashed');
    }

    #[Test]
    public function has_any_and_has_any_open_look_for_one_of_each_kind(): void
    {
        $closed = $this->account(['closed_at' => $this->at('-1 day')]);
        $card = $this->account(['type' => 'credit', 'subtype' => 'credit card']);
        $open = $this->account(['subtype' => 'savings']);

        $this->assertFalse(StatementAccounts::hasAny([]));
        $this->assertFalse(StatementAccounts::hasAny([$card]));
        $this->assertTrue(StatementAccounts::hasAny([$card, $closed]), 'a closed checking counts for hasAny');
        $this->assertFalse(StatementAccounts::hasAnyOpen([$card, $closed]), 'but not for hasAnyOpen');
        $this->assertTrue(StatementAccounts::hasAnyOpen([$closed, $card, $open]));
    }

    #[Test]
    public function the_product_dispatch_for_statements_asks_for_an_open_statement_account_and_the_other_arms_are_unchanged(): void
    {
        $parts = [
            'card'      => $this->account(['type' => 'credit', 'subtype' => 'credit card']),
            'student'   => $this->account(['type' => 'loan', 'subtype' => 'student']),
            'brokerage' => $this->account(['type' => 'investment', 'subtype' => 'brokerage']),
            'closed'    => $this->account(['closed_at' => $this->at('-1 day')]),
            'checking'  => $this->account([]),
        ];

        $mixes = [[]];
        foreach ($parts as $key => $account) {
            foreach ($mixes as $mix) {
                $mixes[] = array_merge($mix, [$key => $account]);
            }
        }

        $sawClosedOnly = $sawCardOnly = false;
        foreach ($mixes as $mix) {
            $accounts = array_values($mix);
            $label = implode(',', array_keys($mix)) ?: 'none';
            $this->assertSame(StatementAccounts::hasAnyOpen($accounts), ProductAccounts::hasAny('statements', $accounts), "statements: {$label}");
            $this->assertSame(LiabilityAccounts::hasAny($accounts), ProductAccounts::hasAny('liabilities', $accounts), "liabilities: {$label}");
            $this->assertSame(InvestmentAccounts::hasAny($accounts), ProductAccounts::hasAny('investments', $accounts), "investments: {$label}");
            $sawClosedOnly = $sawClosedOnly || (array_keys($mix) === ['closed'] && !ProductAccounts::hasAny('statements', $accounts));
            $sawCardOnly = $sawCardOnly || (array_keys($mix) === ['card'] && !ProductAccounts::hasAny('statements', $accounts));
        }
        $this->assertTrue($sawClosedOnly && $sawCardOnly, 'premise: a link whose only checking is closed, and a card-only link, offer nothing');
    }

    #[Test]
    public function the_institution_flag_for_statements_is_read_and_an_unknown_product_still_throws(): void
    {
        $this->assertTrue(ProductAccounts::institutionOffers('statements', $this->institution(true)));
        $this->assertFalse(ProductAccounts::institutionOffers('statements', $this->institution(false)));
        $this->assertNull(ProductAccounts::institutionOffers('statements', $this->institution(null, true)), 'not known');
        $this->assertNull(ProductAccounts::institutionOffers('statements', null));
        $this->assertTrue(ProductAccounts::institutionOffers('investments', $this->institution(false, true)), 'the investments flag is its own');

        foreach ([fn () => ProductAccounts::hasAny('transactions', []), fn () => ProductAccounts::institutionOffers('assets', $this->institution(true))] as $call) {
            $thrown = null;
            try {
                $call();
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'an unknown product must throw');
        }
    }

    // ---- StatementEligibility::refusal, in order ---------------------------------

    #[Test]
    public function rows_one_to_six_are_the_recurring_rows_for_the_same_inputs(): void
    {
        $removed = $this->item(['disconnected_at' => $this->at('-1 hour')]);
        $cases = [
            'removed'                    => [$removed, $this->state(), false, true],
            'a peer'                     => [$this->item(), null, false, false],
            'needs attention'            => [$this->item(), $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION), false, true],
            'removing'                   => [$this->item(), $this->state(PlaidItemSyncState::STATUS_REMOVING), false, true],
            'changed keys'               => [$this->item(), $this->state(), true, true],
            'no secret'                  => [$this->item(), $this->state(), false, false],
            'history not complete'       => [$this->item(), $this->state(PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY'), false, true],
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
    public function a_link_with_statements_and_a_checking_account_but_no_card_loan_or_investment_account_is_eligible(): void
    {
        $item = $this->item(['consented_products' => 'statements,transactions']);

        $this->assertNull($this->eligibility($item, $this->state(), false, true, true), 'eligible for statements');
        $this->assertSame(
            'not_consented',
            LiabilityEligibility::refusal($item, $this->state(), false, true, false, $this->nowCarbon()),
            'premise: the liability rule, fed the same link, would refuse it'
        );
    }

    #[Test]
    public function row_7_a_link_without_the_whole_token_statements_is_not_consented(): void
    {
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'transactions']), $this->state()));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'liabilities,transactions']), $this->state()));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'investments,transactions']), $this->state()));
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'statements_extra,transactions']), $this->state()), 'a whole-token match, not a prefix');
        $this->assertNull($this->eligibility($this->item(['consented_products' => 'statements,transactions']), $this->state()));
        $this->assertNull($this->eligibility($this->item(['consented_products' => 'liabilities,investments,statements,transactions']), $this->state()));
    }

    #[Test]
    public function row_8_a_link_with_no_statement_account_has_no_accounts_after_the_consent_row(): void
    {
        $this->assertSame('no_accounts', $this->eligibility($this->item(), $this->state(), false, true, false), 'only brokerage and loan accounts, or only a card');
        $this->assertSame('not_consented', $this->eligibility($this->item(['consented_products' => 'transactions']), $this->state(), false, true, false), 'row 7 precedes row 8');
    }

    #[Test]
    public function a_consented_link_whose_only_checking_account_is_closed_is_eligible_for_its_final_statements(): void
    {
        $accounts = [$this->account(['closed_at' => $this->at('-3 days')])];

        $this->assertTrue(StatementAccounts::hasAny($accounts), 'premise: the closed checking is a statement account');
        $this->assertNull($this->eligibility($this->item(), $this->state(), false, true, StatementAccounts::hasAny($accounts)));
    }

    // ---- views, rows 1 to 8a -------------------------------------------------------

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
        $this->assertSame(ItemResource::iso($this->at('-3 hours')), $view['last_stored_at'], 'the replicated time shows on a peer');
        $this->assertNull($view['checked_at'], 'a peer has no check row');
    }

    #[Test]
    public function row_3_a_link_that_cannot_download_or_whose_permission_expired_is_paused_and_missing_keys_have_their_own_sentence(): void
    {
        foreach ([PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED] as $status) {
            $this->assertView($this->viewOf(['state' => $this->state($status)]), 'paused', self::PAUSED_LINK, label: $status);
        }
        $this->assertView($this->viewOf(['item' => $this->item(['consent_expires_at' => $this->at('-1 second')])]), 'paused', self::PAUSED_LINK, label: 'the consent_expired overlay');
        $this->assertView($this->viewOf(['keysChanged' => true]), 'paused', self::PAUSED_KEYS, label: 'changed keys');
        $this->assertView($this->viewOf(['keysChanged' => true, 'state' => $this->state(PlaidItemSyncState::STATUS_NEEDS_ATTENTION)]), 'paused', self::PAUSED_LINK, label: 'the link sentence wins over the keys sentence');
    }

    #[Test]
    public function row_4_a_link_with_no_statement_account_or_no_open_one_and_no_consent_is_not_applicable_with_no_sentence(): void
    {
        $this->assertView($this->viewOf(['hasAccounts' => false]), 'not_applicable', null, label: 'consented, no statement account');
        $this->assertView($this->viewOf(['hasAccounts' => false, 'item' => $this->item(['consented_products' => self::WITHOUT])]), 'not_applicable', null, label: 'not consented, no statement account');
        $this->assertView($this->viewOf(['hasAccounts' => false, 'memo' => $this->memo('plan')]), 'not_applicable', null, label: 'with a memo');

        $notConsentedClosedOnly = $this->viewOf(['hasAccounts' => true, 'hasOpen' => false, 'item' => $this->item(['consented_products' => self::WITHOUT])]);
        $this->assertView($notConsentedClosedOnly, 'not_applicable', null, label: 'not consented and only a closed statement account');
        $consentedClosedOnly = $this->viewOf(['hasAccounts' => true, 'hasOpen' => false]);
        $this->assertNotSame('not_applicable', $consentedClosedOnly['state'], 'a consented link keeps its closed account\'s final statements');
        $this->assertSame('current', $consentedClosedOnly['state']);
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
        $this->assertView($this->viewOf(['memo' => $this->memo('plan', $retry)]), 'unavailable', self::PLAN, 'plan', ItemResource::iso($retry), label: 'a live plan memo');
        $this->assertView(
            $this->viewOf(['memo' => $this->memo('plan', $retry), 'item' => $this->item(['consented_products' => self::WITHOUT])]),
            'unavailable', self::PLAN, 'plan', ItemResource::iso($retry), label: 'a plan memo on a link that has not consented'
        );

        $refusal = $this->at('+5 hours');
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'keysRefusal' => $this->refusalRow($refusal)]),
            'unavailable', self::PLAN, 'plan', ItemResource::iso($refusal), label: 'a live explicit keys refusal while the record lacks statements'
        );
        $this->assertView($this->viewOf(['keysRefusal' => $this->refusalRow($refusal)]), 'current', null, label: 'ignored once the record includes statements');
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'keysRefusal' => $this->refusalRow($this->at('-1 second'))]),
            'not_consented', self::NOT_CONSENTED, offered: true, label: 'a lapsed refusal'
        );
        $this->assertView($this->viewOf(['memo' => $this->memo('plan', $this->at('-1 second'))]), 'current', null, label: 'a lapsed memo');
    }

    #[Test]
    public function an_inferred_ladder_refusal_never_gives_row_6_and_never_hides_the_consent_action(): void
    {
        $withoutRecord = $this->item(['consented_products' => self::WITHOUT]);
        $view = $this->viewOf(['item' => $withoutRecord, 'keysRefusal' => $this->refusalRow($this->at('+5 hours'), 'statements:inferred')]);

        $this->assertView($view, 'not_consented', self::NOT_CONSENTED, offered: true, label: 'inferred refusal');
        $this->assertNull($this->offer(['item' => $withoutRecord, 'keysRefusalLive' => false]), 'premise: the offer rule offers it');
    }

    #[Test]
    public function row_7_a_live_institution_memo_or_an_institution_that_lacks_statements_is_unavailable_for_the_institution(): void
    {
        $retry = $this->at('+6 days');
        $this->assertView($this->viewOf(['memo' => $this->memo('institution', $retry)]), 'unavailable', self::INSTITUTION, 'institution', ItemResource::iso($retry), label: 'a live institution memo');
        $this->assertView(
            $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'institution' => $this->institution(false)]),
            'unavailable', self::INSTITUTION, 'institution', null, label: 'supports_statements false while the record lacks statements: no next_check_at'
        );
        $this->assertView($this->viewOf(['institution' => $this->institution(false)]), 'current', null, label: 'ignored once the record includes statements');
        foreach ([null, true] as $flag) {
            $this->assertView(
                $this->viewOf(['item' => $this->item(['consented_products' => self::WITHOUT]), 'institution' => $this->institution($flag)]),
                'not_consented', self::NOT_CONSENTED, offered: true, label: 'flag '.var_export($flag, true)
            );
        }
    }

    #[Test]
    public function rows_8_and_8a_a_link_that_has_not_granted_statements_is_offered_the_step(): void
    {
        $without = $this->item(['consented_products' => self::WITHOUT]);

        $this->assertView($this->viewOf(['item' => $without]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'row 8');
        $this->assertView($this->viewOf(['item' => $without, 'memo' => $this->memo('consent')]), 'not_consented', self::CONSENT, offered: true, label: 'row 8 with a consent memo');
        $this->assertView($this->viewOf(['memo' => $this->memo('consent')]), 'not_consented', self::CONSENT, offered: true, label: 'row 8a: consented, and Plaid asked for it again');
        $this->assertView($this->viewOf(['item' => $without, 'check' => null, 'lastStoredAt' => null]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'no check row yet');
    }

    #[Test]
    public function a_memo_older_than_a_granted_consent_no_longer_gives_rows_6_to_8a(): void
    {
        $step = $this->granted($this->at('-1 hour'));

        foreach (['plan', 'institution', 'consent'] as $kind) {
            $this->assertView($this->viewOf(['memo' => $this->memo($kind, answeredAt: $this->at('-3 hours')), 'step' => $step]), 'current', null, label: $kind.' memo older than the granted step');
        }
        $this->assertSame('unavailable', $this->viewOf(['memo' => $this->memo('plan', answeredAt: $this->at('-30 minutes')), 'step' => $step])['state'], 'a memo later than the grant still holds');
    }

    #[Test]
    public function another_products_facts_never_change_a_statements_answer(): void
    {
        $without = $this->item(['consented_products' => self::WITHOUT]);

        foreach (['liabilities', 'investments'] as $other) {
            $this->assertView($this->viewOf(['item' => $without, 'memo' => $this->memo('plan', action: $other)]), 'not_consented', self::NOT_CONSENTED, offered: true, label: "a {$other} memo");
            $this->assertView($this->viewOf(['item' => $without, 'keysRefusal' => $this->refusalRow($this->at('+5 hours'), $other)]), 'not_consented', self::NOT_CONSENTED, offered: true, label: "a {$other} keys refusal");
        }
        $this->assertView($this->viewOf(['item' => $without, 'institution' => $this->institution(null, false)]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'supports_investments false');
        $this->assertView($this->viewOf(['item' => $this->item(['consented_products' => 'liabilities,investments,transactions'])]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'a record with the other two products');
    }

    // ---- views, rows 9 to 14 ---------------------------------------------------------

    #[Test]
    public function row_9_storage_full_outranks_checking_a_missing_outcome_not_ready_and_failed(): void
    {
        $full = ['storage_full_at' => $this->at('-5 minutes')];

        $this->assertView($this->viewOf(['check' => $this->check($full)]), 'storage_full', self::STORAGE_FULL, label: 'current with storage full');
        $this->assertView($this->viewOf(['check' => $this->check($full + ['state' => 'requesting', 'progress_at' => $this->at('-5 seconds')])]), 'storage_full', self::STORAGE_FULL, label: 'checking');
        $this->assertView($this->viewOf(['check' => $this->check($full + ['outcome' => 'not_ready'])]), 'storage_full', self::STORAGE_FULL, label: 'not ready');
        $this->assertView($this->viewOf(['check' => $this->check($full + ['outcome' => 'failed', 'message' => self::LIST_FAILED])]), 'storage_full', self::STORAGE_FULL, label: 'failed');
        $this->assertView($this->viewOf(['check' => $this->check($full + ['outcome' => null, 'completed_at' => null])]), 'storage_full', self::STORAGE_FULL, label: 'no outcome');

        $this->assertView($this->viewOf(['check' => $this->check($full), 'item' => $this->item(['consented_products' => self::WITHOUT])]), 'not_consented', self::NOT_CONSENTED, offered: true, label: 'an owner action (not consented) outranks storage full');
        $this->assertView($this->viewOf(['check' => $this->check($full), 'memo' => $this->memo('plan')]), 'unavailable', self::PLAN, 'plan', ItemResource::iso($this->at('+20 hours')), label: 'a plan memo outranks storage full');
        $this->assertView($this->viewOf(['check' => $this->check($full), 'keysChanged' => true]), 'paused', self::PAUSED_KEYS, label: 'paused outranks storage full');
    }

    #[Test]
    public function row_10_a_request_in_progress_is_checking_with_the_bound_read_strictly_from_the_last_progress(): void
    {
        $requesting = fn (string $progress, ?string $message = self::LIST_FAILED, string $outcome = 'failed') => $this->viewOf(['check' => $this->check([
            'state' => 'requesting', 'requested_at' => $this->at('-1 hour'), 'progress_at' => $this->at($progress), 'outcome' => $outcome, 'message' => $message,
        ])]);
        $inside = '-'.(self::CHECK_BOUND - 1).' seconds';
        $at = '-'.self::CHECK_BOUND.' seconds';
        $past = '-'.(self::CHECK_BOUND + 1).' seconds';

        $this->assertView($requesting($inside), 'checking', self::LIST_FAILED, label: 'inside the bound, the previous sentence kept');
        $this->assertView($requesting('-1 second', null, 'ok'), 'checking', null, label: 'no earlier sentence');

        $atBound = $requesting($at);
        $this->assertNotSame('checking', $atBound['state'], 'at exactly 130 s it is no longer checking');
        $this->assertView($atBound, 'failed', self::LIST_FAILED, label: 'a stale requesting row reads as its last outcome');
        $this->assertView($requesting($past, null, 'ok'), 'current', null, label: 'stale after ok');

        config(['plaid-integration.statements_list_timeout_seconds' => 40, 'plaid-integration.statements_refresh_timeout_seconds' => 40, 'plaid-integration.statements_http_connect_timeout_seconds' => 20]);
        $this->assertView($requesting($past, null, 'ok'), 'checking', null, label: 'the bound follows the configured timeouts (160 s)');
    }

    #[Test]
    public function row_11_no_outcome_recorded_on_this_node_is_waiting_and_a_first_check_that_failed_is_failed(): void
    {
        $this->assertView($this->viewOf(['check' => null, 'lastStoredAt' => null]), 'waiting', self::WAITING_FIRST, label: 'no check row');
        $this->assertView($this->viewOf(['check' => $this->check(['completed_at' => null, 'requested_at' => null, 'progress_at' => null, 'outcome' => null]), 'lastStoredAt' => null]), 'waiting', self::WAITING_FIRST, label: 'a row with no outcome');

        $first = $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::KEYS_LIST, 'completed_at' => null]), 'lastStoredAt' => null]);
        $this->assertView($first, 'failed', self::KEYS_LIST, label: 'a first check that failed shows its failure, not waiting');
        $this->assertNull($first['checked_at'], 'never completed');
        $this->assertNull($first['last_stored_at']);
    }

    #[Test]
    public function row_12_a_not_ready_outcome_says_plaid_is_still_collecting(): void
    {
        $this->assertView($this->viewOf(['check' => $this->check(['outcome' => 'not_ready', 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]), 'not_ready', self::NOT_READY, label: 'not_ready');
    }

    #[Test]
    public function row_13_a_failed_link_error_or_stopped_outcome_after_a_failure_shows_the_stored_sentence(): void
    {
        foreach (['failed', 'link_error'] as $outcome) {
            $this->assertView($this->viewOf(['check' => $this->check(['outcome' => $outcome, 'message' => self::LIST_FAILED])]), 'failed', self::LIST_FAILED, label: $outcome);
        }

        $view = $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::KEYS_LIST, 'completed_at' => $this->at('-2 days')])]);
        $this->assertView($view, 'failed', self::KEYS_LIST, label: 'failed after an earlier success');
        $this->assertSame(ItemResource::iso($this->at('-2 days')), $view['checked_at'], 'a failed check leaves checked_at at the last successful one');
    }

    #[Test]
    public function row_14_otherwise_is_current_with_no_sentence_and_checked_at_is_the_last_successful_completion(): void
    {
        foreach (['ok'] as $outcome) {
            $view = $this->viewOf(['check' => $this->check(['outcome' => $outcome, 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]);
            $this->assertView($view, 'current', null, label: $outcome);
            $this->assertSame(ItemResource::iso($this->at('-30 minutes')), $view['checked_at'], "{$outcome}: checked_at is this node's completed_at");
        }
        $this->assertSame(ItemResource::iso($this->at('-3 hours')), $this->viewOf()['last_stored_at'], 'last_stored_at is the time given');
    }

    #[Test]
    public function row_14_gives_the_refresh_sentence_only_while_the_refresh_is_remembered_as_unavailable_strictly(): void
    {
        $this->assertView($this->viewOf(['check' => $this->check(['refresh_unavailable_until' => $this->at('+1 second')])]), 'current', self::REFRESH_UNAVAILABLE, label: 'one second to go');
        $this->assertView($this->viewOf(['check' => $this->check(['refresh_unavailable_until' => $this->at('+0 seconds')])]), 'current', null, label: 'at equality no sentence');
        $this->assertView($this->viewOf(['check' => $this->check(['refresh_unavailable_until' => $this->at('-1 second')])]), 'current', null, label: 'lapsed');
    }

    #[Test]
    public function downloading_is_true_only_while_a_download_attempt_is_within_its_bound_strictly(): void
    {
        $downloading = fn (?string $startedAt, ?string $attempt = 'f1c3a6de-0000-4000-8000-146000000021') => $this->viewOf(['check' => $this->check([
            'download_attempt_id' => $attempt, 'download_started_at' => $startedAt === null ? null : $this->at($startedAt),
        ])])['downloading'];

        $this->assertTrue($downloading('-'.(self::DOWNLOAD_BOUND - 1).' seconds'));
        $this->assertFalse($downloading('-'.self::DOWNLOAD_BOUND.' seconds'), 'at exactly the bound it is not downloading');
        $this->assertFalse($downloading('-'.(self::DOWNLOAD_BOUND + 1).' seconds'));
        $this->assertFalse($downloading('-1 second', null), 'no attempt id');
        $this->assertFalse($this->viewOf(['check' => null])['downloading']);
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

        $this->assertNull($this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::LIST_FAILED])])['next_check_at']);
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
            $this->viewOf(['check' => $this->check(['storage_full_at' => $this->at('-1 minute')])]),
            $this->viewOf(['check' => null]),
            $this->viewOf(['check' => $this->check(['outcome' => 'not_ready'])]),
            $this->viewOf(['check' => $this->check(['refresh_unavailable_until' => $this->at('+1 day')])]),
        ];

        foreach ($views as $view) {
            $this->assertNotNull($view['message']);
            $this->assertLessThanOrEqual(255, strlen((string) $view['message']), (string) $view['message']);
        }
    }

    #[Test]
    public function the_view_never_carries_plaid_text_an_attempt_id_a_file_name_or_an_error_code(): void
    {
        $views = [
            $this->viewOf(['memo' => $this->memo('plan')]),
            $this->viewOf(['memo' => $this->memo('consent')]),
            $this->viewOf(['check' => $this->check(['outcome' => 'failed', 'message' => self::LIST_FAILED])]),
            $this->viewOf(['check' => $this->check(['state' => 'requesting', 'requested_at' => $this->at('-5 seconds'), 'progress_at' => $this->at('-5 seconds'), 'download_attempt_id' => 'f1c3a6de-0000-4000-8000-146000000021', 'download_started_at' => $this->at('-5 seconds')])]),
            $this->viewOf(['step' => $this->granted($this->at('-1 hour'))]),
            $this->viewOf(['check' => $this->check(['outcome' => 'not_ready', 'message' => 'SENTINEL-STORED-CHECK-TEXT'])]),
        ];

        foreach ($views as $view) {
            $text = json_encode($view);
            $this->assertSame(self::VIEW_KEYS, array_keys($view));
            foreach (['SENTINEL', 'attempt_id', 'f1c3a6de', 'last_error_code', '.cps', 'file_name'] as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$needle} stays out of the view");
            }
        }
    }

    // ---- agreement -----------------------------------------------------------------

    #[Test]
    public function the_offer_flag_agrees_with_the_offer_rule_a_first_failed_check_is_failed_and_storage_full_wins_over_the_transient_states(): void
    {
        $eligibilityStates = ['removed', 'other_node', 'paused', 'not_applicable', 'waiting', 'unavailable', 'not_consented'];
        $states = [
            'active, complete'          => [PlaidItemSyncState::STATUS_ACTIVE, self::COMPLETE],
            'active, history running'   => [PlaidItemSyncState::STATUS_ACTIVE, 'NOT_READY'],
            'needs attention, complete' => [PlaidItemSyncState::STATUS_NEEDS_ATTENTION, self::COMPLETE],
        ];
        // [has the secret, the keys changed]
        $holders = ['here' => [true, false], 'a peer' => [false, false], 'keys changed' => [true, true]];
        $records = ['transactions', 'statements,transactions', 'liabilities,investments,statements,transactions'];
        // [has a statement account, has an open one]
        $accountMixes = ['none, or a card or brokerage only' => [false, false], 'checking' => [true, true], 'closed checking only' => [true, false]];
        $memos = [
            'none'          => [null, null],
            'plan live'     => [$this->memo('plan'), null],
            'plan lapsed'   => [$this->memo('plan', $this->at('-1 second')), null],
            'institution'   => [$this->memo('institution'), null],
            'consent live'  => [$this->memo('consent'), null],
            'consent older' => [$this->memo('consent', answeredAt: $this->at('-3 hours')), $this->granted($this->at('-1 hour'))],
        ];
        // [statements refusal row, whether the offer rule is told of a live explicit refusal]
        $refusals = [
            'none'     => [null, false],
            'explicit' => [$this->refusalRow($this->at('+5 hours')), true],
            'inferred' => [$this->refusalRow($this->at('+5 hours'), 'statements:inferred'), false],
        ];
        $checks = [
            'no row'          => null,
            'no outcome'      => $this->check(['outcome' => null, 'completed_at' => null]),
            'first failed'    => $this->check(['outcome' => 'failed', 'completed_at' => null, 'message' => self::LIST_FAILED]),
            'not ready'       => $this->check(['outcome' => 'not_ready']),
            'ok'              => $this->check(),
            'requesting'      => $this->check(['state' => 'requesting', 'progress_at' => $this->at('-5 seconds'), 'requested_at' => $this->at('-5 seconds')]),
        ];

        $checked = 0;
        foreach ($states as $stateLabel => [$status, $history]) {
            foreach ($records as $record) {
                foreach ($accountMixes as $accountLabel => [$hasAccounts, $hasOpen]) {
                    foreach ($memos as $memoLabel => [$memo, $step]) {
                        foreach ($refusals as $refusalLabel => [$refusal, $refusalLive]) {
                            foreach ([null, true, false] as $flag) {
                                foreach ($checks as $checkLabel => $check) {
                                    foreach ([null, $this->at('-1 minute')] as $storageFull) {
                                        foreach ($holders as $holderLabel => [$secret, $keysChanged]) {
                                            $item = $this->item(['consented_products' => $record, 'consent_expires_at' => null]);
                                            $state = $this->state($status, $history);
                                            $row = $check === null ? null : (clone $check)->forceFill($storageFull === null ? [] : ['storage_full_at' => $storageFull]);
                                            $label = "{$stateLabel} {$record} accounts={$accountLabel} memo={$memoLabel} refusal={$refusalLabel} flag=".var_export($flag, true)
                                                ." check={$checkLabel} full=".var_export($storageFull !== null, true)." holder={$holderLabel}";

                                            $view = $this->viewOf([
                                                'item' => $item, 'state' => $state, 'check' => $row, 'memo' => $memo, 'step' => $step, 'hasSecret' => $secret, 'keysChanged' => $keysChanged,
                                                'hasAccounts' => $hasAccounts, 'hasOpen' => $hasOpen, 'keysRefusal' => $refusal, 'institution' => $this->institution($flag),
                                            ]);
                                            $grantedAt = $step?->confirmed_at;
                                            $offer = ConsentAvailability::refusal(
                                                $item, $state, 'statements', $keysChanged, $secret, $hasOpen, $memo,
                                                $grantedAt === null ? null : Carbon::instance($grantedAt), $refusalLive, $flag, $this->nowCarbon()
                                            );
                                            $eligibility = StatementEligibility::refusal($item, $state, $keysChanged, $secret, $hasAccounts, $this->nowCarbon());

                                            $this->assertSame($offer === null, $view['consent_offered'], $label.' (offer: '.var_export($offer, true).', state: '.$view['state'].')');
                                            if ($eligibility !== null) {
                                                $this->assertContains($view['state'], $eligibilityStates, $label.' (eligibility: '.$eligibility.')');
                                            }
                                            if ($eligibility === null && !in_array($view['state'], ['unavailable', 'not_consented'], true)) {
                                                if ($checkLabel === 'first failed' && $storageFull === null) {
                                                    $this->assertSame('failed', $view['state'], $label.' (a first check that failed is failed, never waiting)');
                                                }
                                                if ($storageFull !== null && in_array($checkLabel, ['no outcome', 'first failed', 'not ready', 'requesting'], true)) {
                                                    $this->assertSame('storage_full', $view['state'], $label.' (storage full outranks the transient states)');
                                                }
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

        $this->assertGreaterThan(10000, $checked, 'the grid covers every combination');
    }
}
