<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What a card, a student loan and a mortgage show after the first check, from
 * a link made the way a user makes it (POST /items and its queued first
 * download), asked for by the real `plaid:check-liabilities` and read through
 * the real endpoints (spec 144 G1, G10, SC-001, FR-001 to FR-006, FR-015 first
 * clause, US1 scenarios 1 to 7, QS section 6). Plaid is scripted at the HTTP
 * transport; nothing under test is replaced.
 */
class LiabilityJourneyTest extends TestCase
{
    use ChecksLiabilities;

    private const T0 = '2026-12-06 09:00:00';

    /** Exactly the keys of API's Account `liability` example. */
    private const LIABILITY_KEYS = [
        'kind', 'received_at', 'is_overdue',
        'last_payment_amount', 'last_payment_date', 'last_statement_balance', 'last_statement_issue_date',
        'minimum_payment_amount', 'next_payment_due_date', 'aprs',
        'interest_rate_percentage', 'interest_rate_type', 'origination_principal_amount', 'origination_date',
        'outstanding_interest_amount', 'expected_payoff_date', 'loan_name', 'loan_status_type', 'loan_status_end_date',
        'repayment_plan_type', 'repayment_plan_description',
        'maturity_date', 'next_monthly_payment', 'past_due_amount', 'current_late_fee', 'escrow_balance',
        'loan_type_description', 'loan_term',
    ];

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** The answer for the four-account link: a card with three APRs, a student loan, a mortgage. */
    private function fullAnswer(): array
    {
        return PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-card')],
            student: [PlaidResponses::studentLiability('acc-student')],
            mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')],
        );
    }

    /** The link with its history complete, consent recorded by a health check, the answer scripted. */
    private function consentedLink(?array $answer = null): string
    {
        $itemId = $this->linkWithLiabilityAccounts($this->owner, $this->plaid);
        $this->grantByHealthCheck($this->plaid);
        $this->answerLiabilities($this->plaid, $answer ?? $this->fullAnswer());

        return $itemId;
    }

    /** @return array<string, mixed> every liability the link serves, keyed by Plaid account id */
    private function liabilitiesOf(string $itemId): array
    {
        $item = $this->listedItem($this->owner, $itemId);
        $out = [];
        foreach (['acc-card', 'acc-student', 'acc-mortgage', 'acc-checking'] as $plaidId) {
            $out[$plaidId] = $this->accountOf($item, $this->owner, $plaidId)['liability'];
        }

        return $out;
    }

    private function assertLiability(array $expected, array $actual, string $label): void
    {
        $this->assertEqualsCanonicalizing(self::LIABILITY_KEYS, array_keys($actual), "{$label}: exactly the keys of API's Account example");
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $actual, "{$label}: {$key} is present");
            $this->assertSame($value, $actual[$key], "{$label}: {$key}");
        }
        foreach (array_diff(self::LIABILITY_KEYS, array_keys($expected), ['received_at']) as $key) {
            $this->assertArrayHasKey($key, $actual);
            $this->assertSame($key === 'aprs' ? [] : null, $actual[$key], "{$label}: {$key} belongs to another kind and is null");
        }
    }

    /** @return list<string> every object key anywhere in $data */
    private function allKeys(mixed $data): array
    {
        $keys = [];
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $keys[] = $key;
                }
                $keys = array_merge($keys, $this->allKeys($value));
            }
        }

        return $keys;
    }

    private function plaidDown(bool $allowRemoval = false): ScriptedPlaidTransport
    {
        $plaid = $this->scriptPlaidRoutes();
        $paths = ['/liabilities/get', '/transactions/sync', '/accounts/get', '/item/get', '/institutions/get_by_id', '/link/token/create', '/transactions/refresh', '/accounts/balance/get'];
        if (!$allowRemoval) {
            $paths[] = '/item/remove';
        }
        foreach ($paths as $path) {
            $plaid->routeAlways($path, fn () => new ConnectException('Connection refused', new Request('POST', $path)));
        }

        return $plaid;
    }

    #[Test]
    public function before_history_completes_and_while_the_record_is_transactions_only_nothing_is_asked_and_no_account_has_detail(): void
    {
        // Consent recorded, history still downloading.
        $first = $this->linkWithLiabilityAccounts($this->owner, $this->plaid, historyComplete: false);
        $this->grantByHealthCheck($this->plaid);
        $this->answerLiabilities($this->plaid, $this->fullAnswer());

        $this->assertSame(['liabilities', 'transactions'], $this->listedItem($this->owner, $first)['consented_products'], 'premise: consent is recorded');
        $this->runLiabilityCheck();
        $this->travel(2)->hours();
        $this->runLiabilityCheck();
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'no request during the first history download');
        $item = $this->listedItem($this->owner, $first);
        foreach ($item['accounts'] as $account) {
            $this->assertArrayHasKey('liability', $account);
            $this->assertNull($account['liability']);
        }

        // History completes, the record is still transactions only (a second link, made after).
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $second = $this->linkCardLink($other, $this->plaid, 'plain');
        $this->runLiabilityCheck();
        $this->travel(2)->hours();
        $this->runLiabilityCheck();

        $this->assertSame([], $this->liabilityRequests($this->plaid), 'history complete but the record is transactions: nothing is asked');
        $item = $this->listedItem($other, $second);
        $this->assertSame(['transactions'], $item['consented_products']);
        $this->assertArrayHasKey('consented_products_at', $item);
        $this->assertNull($item['consented_products_at']);
        $this->assertCount(1, $item['accounts']);
        foreach ($item['accounts'] as $account) {
            $this->assertArrayHasKey('liability', $account);
            $this->assertNull($account['liability']);
        }
    }

    #[Test]
    public function the_first_check_after_history_and_consent_asks_exactly_once_and_stores_every_value_of_all_three_kinds(): void
    {
        $itemId = $this->consentedLink();
        $this->assertSame([], $this->liabilityRequests($this->plaid), 'premise: granting asked nothing');
        $this->assertSame([null, null, null, null], array_values($this->liabilitiesOf($itemId)), 'premise: no detail before the first check');

        $this->runLiabilityCheck();
        $now = Carbon::now();

        $requests = $this->liabilityRequests($this->plaid);
        $this->assertCount(1, $requests, 'exactly one request');
        $this->assertEqualsCanonicalizing(['client_id', 'secret', 'access_token'], array_keys($requests[0]), 'the body has no options');
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $requests[0]['access_token']);
        $this->assertSame(self::SENTINEL_CLIENT_ID, $requests[0]['client_id']);
        $this->assertSame(self::SENTINEL_SECRET, $requests[0]['secret']);

        $show = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->json('data');
        $received = $now->copy()->startOfSecond()->toIso8601ZuluString();

        $card = $this->accountOf($show, $this->owner, 'acc-card');
        $this->assertLiability([
            'kind'                      => 'credit',
            'received_at'               => $received,
            'is_overdue'                => false,
            'last_payment_amount'       => '120.0000',
            'last_payment_date'         => '2026-11-20',
            'last_statement_balance'    => '1542.3300',
            'last_statement_issue_date' => '2026-11-28',
            'minimum_payment_amount'    => '35.0000',
            'next_payment_due_date'     => '2026-12-23',
            'aprs'                      => [
                ['type' => 'purchase_apr', 'percentage' => '15.240000', 'balance_subject_to_apr' => '1200.0000', 'interest_charge_amount' => '15.2100'],
                ['type' => 'special', 'percentage' => '0.000000', 'balance_subject_to_apr' => '300.5000', 'interest_charge_amount' => '0.0000'],
                ['type' => 'special', 'percentage' => '9.990000', 'balance_subject_to_apr' => '80.0000', 'interest_charge_amount' => '0.6600'],
            ],
        ], $card['liability'], 'card');
        $this->assertSame('USD', $card['currency_code']);

        $student = $this->accountOf($show, $this->owner, 'acc-student');
        $this->assertLiability([
            'kind'                         => 'student',
            'received_at'                  => $received,
            'is_overdue'                   => false,
            'interest_rate_percentage'     => '5.250000',
            'outstanding_interest_amount'  => '310.7500',
            'origination_principal_amount' => '20000.0000',
            'origination_date'             => '2024-09-01',
            'expected_payoff_date'         => '2034-06-30',
            'minimum_payment_amount'       => '250.0000',
            'next_payment_due_date'        => '2026-12-15',
            'last_payment_amount'          => '250.0000',
            'last_payment_date'            => '2026-11-15',
            'last_statement_balance'       => '18250.4000',
            'last_statement_issue_date'    => '2026-11-01',
            'loan_name'                    => 'Fixture Direct Loan',
            'loan_status_type'             => 'repayment',
            'loan_status_end_date'         => '2034-06-30',
            'repayment_plan_type'          => 'standard',
            'repayment_plan_description'   => 'Standard repayment',
        ], $student['liability'], 'student loan');
        $this->assertSame('USD', $student['currency_code']);

        $mortgage = $this->accountOf($show, $this->owner, 'acc-mortgage');
        $this->assertLiability([
            'kind'                         => 'mortgage',
            'received_at'                  => $received,
            'interest_rate_percentage'     => '3.875000',
            'interest_rate_type'           => 'fixed',
            'origination_principal_amount' => '350000.0000',
            'origination_date'             => '2021-01-01',
            'escrow_balance'               => '2450.1000',
            'maturity_date'                => '2051-01-01',
            'next_monthly_payment'         => '1850.0000',
            'next_payment_due_date'        => '2027-01-01',
            'past_due_amount'              => '0.0000',
            'current_late_fee'             => '0.0000',
            'last_payment_amount'          => '1850.0000',
            'last_payment_date'            => '2026-12-01',
            'loan_type_description'        => 'conventional',
            'loan_term'                    => '30 year',
        ], $mortgage['liability'], 'mortgage');
        $this->assertSame('CAD', $mortgage['currency_code'], 'the account\'s own currency, nothing converted');

        $checking = $this->accountOf($show, $this->owner, 'acc-checking');
        $this->assertArrayHasKey('liability', $checking);
        $this->assertNull($checking['liability'], 'US1.7: a deposit account has no liability');

        // The stored rows carry a received_at and no Plaid text beyond the kept values.
        $this->assertSame(3, DB::table('plaid_liabilities')->count());
        $this->assertSame(3, DB::table('plaid_liabilities')->whereNotNull('received_at')->count());

        // FR-005: nothing sums amounts, in any currency.
        foreach ($this->allKeys($show) as $key) {
            $this->assertSame([], array_intersect(explode('_', $key), ['total', 'sum', 'combined', 'net', 'overall', 'aggregate']), "no key adds figures: {$key}");
        }

        // The link's status and the record.
        $this->assertSame([
            'state'           => 'current',
            'reason'          => null,
            'message'         => null,
            'received_at'     => $received,
            'checked_at'      => $received,
            'next_check_at'   => null,
            'consent_offered' => false,
        ], $show['liabilities']);
        $this->assertSame(['liabilities', 'transactions'], $show['consented_products']);
        $this->assertNotNull($show['consented_products_at']);
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function a_value_plaid_does_not_send_is_null_while_the_accounts_other_values_are_served(): void
    {
        $card = PlaidResponses::creditLiability('acc-card');
        unset($card['minimum_payment_amount']);
        $student = PlaidResponses::studentLiability('acc-student');
        unset($student['expected_payoff_date']);
        $itemId = $this->consentedLink(PlaidResponses::liabilitiesGet(credit: [$card], student: [$student], mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')]));

        $this->runLiabilityCheck();
        $liabilities = $this->liabilitiesOf($itemId);

        $this->assertNotNull($liabilities['acc-card'], 'premise: the card has detail');
        $this->assertNull($liabilities['acc-card']['minimum_payment_amount']);
        $this->assertSame('1542.3300', $liabilities['acc-card']['last_statement_balance']);
        $this->assertSame('2026-12-23', $liabilities['acc-card']['next_payment_due_date']);
        $this->assertCount(3, $liabilities['acc-card']['aprs']);

        $this->assertNotNull($liabilities['acc-student'], 'premise: the student loan has detail');
        $this->assertNull($liabilities['acc-student']['expected_payoff_date']);
        $this->assertSame('250.0000', $liabilities['acc-student']['minimum_payment_amount']);
        $this->assertSame('5.250000', $liabilities['acc-student']['interest_rate_percentage']);
    }

    #[Test]
    public function stored_values_are_served_byte_for_byte_with_plaid_unreachable_and_for_a_failed_a_needs_attention_and_a_kept_removed_link(): void
    {
        $itemId = $this->consentedLink();
        $this->runLiabilityCheck();
        $baseline = $this->liabilitiesOf($itemId);
        $this->assertNotNull($baseline['acc-card'], 'premise: the card has detail');
        $this->assertNotNull($baseline['acc-mortgage'], 'premise: the mortgage has detail');
        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise: one request');

        // Plaid unreachable on every route.
        $down = $this->plaidDown();
        $this->assertSame($baseline, $this->liabilitiesOf($itemId), 'Plaid unreachable');
        $this->assertSame(0, $down->requestCount(), 'reading made no Plaid call');

        // A failed link.
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => 'failed']);
        $this->assertSame($baseline, $this->liabilitiesOf($itemId), 'a failed link');

        // A link that needs attention.
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $this->assertSame($baseline, $this->liabilitiesOf($itemId), 'a link that needs attention');
        $this->assertSame('needs_attention', $this->listedItem($this->owner, $itemId)['status'], 'premise');

        // Removed with the data kept: the real removal request and its job.
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => 'active', 'attention_reason' => null]);
        $removal = $this->plaidDown(allowRemoval: true);
        $removal->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('disconnected', DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('status'), 'premise: removed, data kept');

        $this->assertSame($baseline, $this->liabilitiesOf($itemId), 'removed with the data kept');
        $this->assertSame(['/item/remove'], $removal->paths(), 'only the removal itself reached Plaid');
    }

    #[Test]
    public function a_run_right_after_the_first_asks_nothing_and_reading_the_screens_makes_no_plaid_call(): void
    {
        $itemId = $this->consentedLink();
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise');
        $before = $this->plaid->requestCount();

        $this->runLiabilityCheck();
        $this->travel(5)->minutes();
        $this->runLiabilityCheck();
        $this->travel(2)->hours();
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'the interval and rule a: nothing more is due');

        $this->listItems($this->owner);
        $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
        $this->assertSame($before, $this->plaid->requestCount(), 'GET /items and GET /items/{id} make no Plaid call of any kind');
        $this->assertSame(0, DB::table('jobs')->count(), 'and queue nothing');
    }

    #[Test]
    public function a_link_with_a_bank_fetch_memo_and_a_liabilities_memo_serves_each_block_from_its_own_memo(): void
    {
        $itemId = $this->consentedLink();

        // A real bank-fetch memo: Plaid says the product is not on the plan.
        $this->plaid->route('/transactions/refresh', PlaidResponses::error('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'));
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$itemId.'/bank-fetch'));
        $this->assertSame(1, DB::table('plaid_action_memos')->where('action', 'bank_fetch')->count(), 'premise: a bank-fetch memo exists');
        $bankFetchOnly = $this->listedItem($this->owner, $itemId)['bank_fetch'];
        $this->assertNotNull($bankFetchOnly);

        $this->runLiabilityCheck();
        $this->assertSame($bankFetchOnly, $this->listedItem($this->owner, $itemId)['bank_fetch'], 'a liability answer does not move the bank-fetch block');

        // A liabilities memo beside it (Plaid's plan answer to the liability request).
        $retryAt = Carbon::now()->addDay();
        DB::table('plaid_action_memos')->insert([
            'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $this->owner->id, 'action' => 'liabilities',
            'kind' => 'plan', 'message' => OnDemandCatalog::PLAN_MESSAGES['liabilities'], 'answered_at' => Carbon::now(),
            'retry_at' => $retryAt, 'last_error_code' => 'PRODUCT_NOT_ENABLED', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        $item = $this->listedItem($this->owner, $itemId);
        $this->assertSame($bankFetchOnly, $item['bank_fetch'], 'the bank-fetch block is exactly as with the bank-fetch memo alone');
        $this->assertSame('unavailable', $item['liabilities']['state'], 'the liabilities block comes from the liabilities memo');
        $this->assertSame('plan', $item['liabilities']['reason']);
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['liabilities'], $item['liabilities']['message']);
        $this->assertSame($retryAt->copy()->startOfSecond()->toIso8601ZuluString(), $item['liabilities']['next_check_at']);

        $show = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->json('data');
        $this->assertSame($bankFetchOnly, $show['bank_fetch']);
        $this->assertSame('unavailable', $show['liabilities']['state']);
    }

    #[Test]
    public function get_items_adds_no_per_link_query_for_liabilities(): void
    {
        $this->answerCardOfEachLink($this->plaid);
        $this->linkCardLink($this->owner, $this->plaid, 'k1');

        $reads = function (): array {
            $queries = [];
            DB::listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });
            $this->listItems($this->owner);
            $count = fn (string $table) => count(array_filter($queries, fn (string $sql) => str_contains($sql, '"'.$table.'"')));

            return [
                'plaid_liabilities'        => $count('plaid_liabilities'),
                'plaid_liability_checks'   => $count('plaid_liability_checks'),
                'plaid_consent_steps'      => $count('plaid_consent_steps'),
                'plaid_action_memos'       => $count('plaid_action_memos'),
                'plaid_product_refusals'   => $count('plaid_product_refusals'),
                'plaid_credentials'        => $count('plaid_credentials'),
                // The per-link "has any transaction" probe (no_transactions_reported)
                // joins plaid_accounts and is not this feature's: only the accounts read counts.
                'plaid_accounts'           => count(array_filter($queries, fn (string $sql) => str_contains($sql, '"plaid_accounts"') && !str_contains($sql, '"plaid_transactions"'))),
            ];
        };

        $seed = function (string $itemId): void {
            DB::table('plaid_consent_steps')->insert([
                'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $this->owner->id, 'product' => 'liabilities',
                'state' => 'idle', 'confirm_attempts' => 0, 'outcome' => 'granted', 'confirmed_at' => Carbon::now(),
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
            DB::table('plaid_action_memos')->insert([
                'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $this->owner->id, 'action' => 'liabilities',
                'kind' => 'plan', 'message' => 'x', 'answered_at' => Carbon::now()->subDays(3), 'retry_at' => Carbon::now()->subDay(),
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
        };

        $this->grantByHealthCheck($this->plaid);
        $this->runLiabilityCheck();
        $seed((string) DB::table('plaid_items')->value('id'));
        $one = $reads();
        $this->assertGreaterThan(0, DB::table('plaid_liabilities')->count(), 'premise: the link has a liability row');

        foreach (['k2', 'k3', 'k4'] as $key) {
            $id = $this->linkCardLink($this->owner, $this->plaid, $key);
            $seed($id);
        }
        $this->grantByHealthCheck($this->plaid);
        $this->assertSame(4, DB::table('plaid_items')->where('consented_products', 'liabilities,transactions')->count(), 'premise: every link records the product');
        $this->runLiabilityCheck();
        $this->assertSame(4, DB::table('plaid_liabilities')->count(), 'premise: four links have liability rows');
        $four = $reads();

        $this->assertSame($one, $four, 'GET /items reads each of these tables as often for four links as for one');
        $this->assertSame(1, $four['plaid_product_refusals'], 'the owner\'s keys refusal is read once per request');
        $this->assertLessThanOrEqual(1, $four['plaid_credentials'], 'the fingerprint is read once per request');
        $this->assertSame(1, $four['plaid_liability_checks']);
        $this->assertSame(1, $four['plaid_liabilities']);
    }
}
