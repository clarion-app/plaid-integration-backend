<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T058 — GET /transactions filters and search (contracts/api.md
 * §GET /transactions; FR-014..FR-019).
 *
 * State is built by the real link-and-sync path (POST /items, then the queued
 * SyncPlaidItemJob on a real worker); only Plaid's HTTP answers are scripted.
 * Every filter is checked against the exact set of rows it must return and
 * against meta.total, for user A while user B holds look-alike rows.
 */
class TransactionFilterTest extends TestCase
{
    use LinksInstitutions;

    private User $a;
    private User $b;

    private function accounts(): array
    {
        return [
            PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '0000', type: 'depository', subtype: 'checking'),
            PlaidResponses::account('acc-2', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card'),
            PlaidResponses::account('acc-3', name: 'Fixture Savings', mask: '7777', type: 'depository', subtype: 'savings'),
        ];
    }

    private function tx(string $id, string $account, float $amount, string $date, string $name, ?string $merchant): array
    {
        return PlaidResponses::transaction($id, $account, amount: $amount, date: $date, name: $name, merchantName: $merchant);
    }

    /**
     * A: one link, three accounts, twelve transactions. B: one link whose
     * rows look like A's (same Plaid account id, matching text, amount and
     * date), so any missing user scope shows up in every filter.
     */
    private function seedTwoUsers(): void
    {
        $this->a = $this->makeUser();
        $this->b = $this->makeUser();
        $this->sentinelCredentials($this->a);
        $this->sentinelCredentials($this->b);
        $plaid = $this->scriptPlaidRoutes();

        $this->linkAndSync($this->a, $plaid, [
            $this->tx('t-coffee-upper', 'acc-1', 30.00, '2026-11-01', 'STARBUCKS COFFEE #123', 'Starbucks'),
            $this->tx('t-refund', 'acc-1', -30.00, '2026-11-02', 'Refund Hardware Store', 'Ace'),
            $this->tx('t-small', 'acc-1', 19.99, '2026-11-03', 'Corner Market', null),
            $this->tx('t-fifty', 'acc-2', 50.00, '2026-11-04', 'Fifty Dollar Shop', 'Fifty Co'),
            $this->tx('t-over', 'acc-2', 50.01, '2026-11-05', 'Just Over Shop', null),
            $this->tx('t-neg-fifty', 'acc-2', -50.00, '2026-11-06', 'Payment Thank You', null),
            $this->tx('t-merchant-only', 'acc-3', 12.00, '2026-11-07', 'POS 4411 DEBIT', 'Blue Bottle Coffee'),
            $this->tx('t-pct', 'acc-3', 7.00, '2026-11-08', 'Save 50% Outlet', null),
            $this->tx('t-500', 'acc-3', 8.00, '2026-11-09', 'Save 500 Outlet', null),
            $this->tx('t-underscore', 'acc-3', 9.00, '2026-11-10', 'a_b Supplies', null),
            $this->tx('t-axb', 'acc-3', 10.00, '2026-11-11', 'axb Supplies', null),
            $this->tx('t-twenty', 'acc-1', -20.00, '2026-11-12', 'Transfer In', null),
        ], $this->accounts());

        $this->linkAndSync($this->b, $plaid, [
            $this->tx('b-coffee', 'acc-1', 30.00, '2026-11-02', 'STARBUCKS COFFEE B', 'Starbucks'),
            $this->tx('b-refund', 'acc-1', -30.00, '2026-11-02', 'Refund B', 'Ace'),
        ], [PlaidResponses::account('acc-1', name: 'B Checking')], plaidItemId: 'item-fixture-b');

        $this->assertSame(12, PlaidTransaction::where('user_id', $this->a->id)->count(), 'premise: A has twelve rows');
        $this->assertSame(2, PlaidTransaction::where('user_id', $this->b->id)->count(), 'premise: B has two rows');
    }

    private function accountId(User $user, string $plaidAccountId): string
    {
        return DeterministicId::account($user->id, $plaidAccountId);
    }

    private function list(User $user, array $query): TestResponse
    {
        return $this->actingAs($user, 'api')->getJson($this->api('/transactions').'?'.http_build_query($query));
    }

    /**
     * The Plaid transaction ids of the rows returned, mapped back through
     * DeterministicId for $user, sorted. A row that is not one of $user's
     * shows up as "foreign:<uuid>".
     *
     * @return list<string>
     */
    private function plaidIds(TestResponse $response, User $user): array
    {
        $byUuid = PlaidTransaction::withTrashed()->where('user_id', $user->id)->pluck('plaid_transaction_id', 'id')->all();
        $out = [];
        foreach ((array) $response->json('data') as $row) {
            $out[] = $byUuid[$row['id']] ?? 'foreign:'.$row['id'];
        }
        sort($out);

        return $out;
    }

    /** 200, exactly $expected rows (as Plaid ids), and meta.total equal to their count. */
    private function assertReturns(User $user, array $query, array $expected, string $message = ''): TestResponse
    {
        $response = $this->list($user, $query);
        $response->assertOk();
        sort($expected);
        $label = $message !== '' ? $message : 'GET /transactions?'.http_build_query($query);
        $this->assertSame($expected, $this->plaidIds($response, $user), $label);
        $this->assertSame(count($expected), $response->json('meta.total'), $label.' — meta.total');

        return $response;
    }

    #[Test]
    public function account_id_returns_only_that_accounts_rows_and_never_another_users(): void
    {
        $this->seedTwoUsers();

        $this->assertReturns($this->a, ['account_id' => $this->accountId($this->a, 'acc-2')],
            ['t-fifty', 't-neg-fifty', 't-over']);
        $this->assertReturns($this->a, ['account_id' => $this->accountId($this->a, 'acc-3')],
            ['t-500', 't-axb', 't-merchant-only', 't-pct', 't-underscore']);

        // B asks for A's account: an empty list, never A's rows.
        $response = $this->list($this->b, ['account_id' => $this->accountId($this->a, 'acc-1')])->assertOk();
        $response->assertJsonPath('data', []);
        $response->assertJsonPath('meta.total', 0);

        // And A asking for B's account gets nothing of B's.
        $response = $this->list($this->a, ['account_id' => $this->accountId($this->b, 'acc-1')])->assertOk();
        $response->assertJsonPath('data', []);
        $response->assertJsonPath('meta.total', 0);
    }

    #[Test]
    public function from_and_to_are_inclusive(): void
    {
        $this->seedTwoUsers();

        $this->assertReturns($this->a, ['from' => '2026-11-02', 'to' => '2026-11-04'],
            ['t-fifty', 't-refund', 't-small'], 'both bounds are included');
        $this->assertReturns($this->a, ['from' => '2026-11-11'], ['t-axb', 't-twenty'], 'from alone');
        $this->assertReturns($this->a, ['to' => '2026-11-01'], ['t-coffee-upper'], 'to alone');
        $this->assertReturns($this->a, ['from' => '2026-11-06', 'to' => '2026-11-06'], ['t-neg-fifty'], 'a single day');
    }

    #[Test]
    public function amount_bounds_compare_absolute_values_so_charges_and_refunds_both_match(): void
    {
        $this->seedTwoUsers();

        // FR-015: "between 20 and 50" matches a 30 charge and a 30 refund; the bounds are inclusive.
        $this->assertReturns($this->a, ['min_amount' => '20', 'max_amount' => '50'],
            ['t-coffee-upper', 't-fifty', 't-neg-fifty', 't-refund', 't-twenty']);
        $this->assertReturns($this->a, ['min_amount' => '50'], ['t-fifty', 't-neg-fifty', 't-over'], 'min alone');
        $this->assertReturns($this->a, ['max_amount' => '9'], ['t-500', 't-pct', 't-underscore'], 'max alone');
        $this->assertReturns($this->a, ['min_amount' => '19.99', 'max_amount' => '19.99'], ['t-small'], 'cents count');
        $this->assertReturns($this->a, ['min_amount' => '50.005'], ['t-over'], 'a bound between two cents');
    }

    #[Test]
    public function q_is_a_case_insensitive_substring_of_name_or_merchant(): void
    {
        $this->seedTwoUsers();

        $this->assertReturns($this->a, ['q' => 'starbucks'], ['t-coffee-upper'], 'lower case finds upper case');
        $this->assertReturns($this->a, ['q' => 'cOfFeE'], ['t-coffee-upper', 't-merchant-only'],
            'matches the name of one row and only the merchant of the other');
        $this->assertReturns($this->a, ['q' => 'blue bottle'], ['t-merchant-only'], 'merchant only');
        $this->assertReturns($this->a, ['q' => 'hardware'], ['t-refund'], 'a substring in the middle of the name');
    }

    #[Test]
    public function percent_and_underscore_in_q_are_matched_literally(): void
    {
        $this->seedTwoUsers();

        $this->assertReturns($this->a, ['q' => '50%'], ['t-pct'], '% is not a wildcard ("Save 500 Outlet" must not match)');
        $this->assertReturns($this->a, ['q' => 'a_b'], ['t-underscore'], '_ is not a wildcard ("axb Supplies" must not match)');
        $this->assertReturns($this->a, ['q' => '%'], ['t-pct'], 'a lone % matches only rows containing %');
    }

    #[Test]
    public function all_filters_combine(): void
    {
        $this->seedTwoUsers();

        $base = [
            'account_id' => $this->accountId($this->a, 'acc-1'),
            'from'       => '2026-11-02',
            'to'         => '2026-11-12',
            'min_amount' => '20',
            'max_amount' => '50',
        ];

        // acc-1 in the window with |amount| in 20..50: the refund and the transfer
        // (the coffee row is before `from`, the 19.99 row below `min_amount`).
        $this->assertReturns($this->a, $base, ['t-refund', 't-twenty']);
        $this->assertReturns($this->a, $base + ['q' => 'REFUND'], ['t-refund'], 'and the search narrows it further');

        // B has a matching row on every criterion except the owner.
        $this->assertReturns($this->b, ['account_id' => $this->accountId($this->b, 'acc-1')] + array_slice($base, 1, null, true) + ['q' => 'refund'],
            ['b-refund'], 'B gets only B\'s row under the same filters');
    }

    #[Test]
    public function per_page_is_capped_at_100(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $rows = [];
        for ($i = 1; $i <= 130; $i++) {
            $rows[] = $this->tx("t-{$i}", 'acc-1', $i + 0.5, '2026-11-01', "Fixture Shop {$i}", null);
        }
        $this->linkAndSync($user, $plaid, $rows, [PlaidResponses::account('acc-1')]);

        $capped = $this->list($user, ['per_page' => 500])->assertOk();
        $this->assertSame(['page' => 1, 'per_page' => 100, 'total' => 130], $capped->json('meta'), 'per_page above 100 is capped, not refused');
        $this->assertCount(100, $capped->json('data'));

        $max = $this->list($user, ['per_page' => 100])->assertOk();
        $this->assertCount(100, $max->json('data'));

        $filtered = $this->list($user, ['per_page' => 1000, 'q' => 'Fixture Shop 1'])->assertOk();
        // "Fixture Shop 1", 10..19, 100..130: 1 + 10 + 31 = 42 rows.
        $this->assertSame(['page' => 1, 'per_page' => 100, 'total' => 42], $filtered->json('meta'), 'the cap also applies with filters');
        $this->assertCount(42, $filtered->json('data'));
    }

    public static function badQueries(): array
    {
        return [
            'month 13'              => [['from' => '2026-13-01'], ['from']],
            'not a date'            => [['to' => 'not-a-date'], ['to']],
            'no such day'           => [['from' => '2026-11-31'], ['from']],
            'wrong date format'     => [['from' => '11/04/2026'], ['from']],
            'from after to'         => [['from' => '2026-11-05', 'to' => '2026-11-04'], ['from', 'to']],
            'non-numeric min'       => [['min_amount' => 'abc'], ['min_amount']],
            'non-numeric max'       => [['max_amount' => '12abc'], ['max_amount']],
        ];
    }

    /** @param list<string> $fields the error is reported on (one of) these fields */
    #[Test]
    #[DataProvider('badQueries')]
    public function malformed_input_is_422(array $query, array $fields): void
    {
        $this->seedTwoUsers();

        $response = $this->list($this->a, $query);
        $response->assertStatus(422);
        $errors = array_keys((array) $response->json('errors'));
        $this->assertNotSame([], array_intersect($fields, $errors),
            'the error names '.implode(' or ', $fields).'; got: '.implode(', ', $errors));
        $this->assertNull($response->json('data'), 'a refused query returns no rows');
    }

    #[Test]
    public function an_empty_result_is_200_with_an_empty_list(): void
    {
        $this->seedTwoUsers();

        $response = $this->list($this->a, ['q' => 'nothing-matches-this-zz'])->assertOk();
        $response->assertJsonPath('data', []);
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 0], $response->json('meta'));

        $response = $this->list($this->a, ['account_id' => $this->accountId($this->a, 'acc-3'), 'from' => '2027-01-01'])->assertOk();
        $response->assertJsonPath('data', []);
        $response->assertJsonPath('meta.total', 0);
    }

    #[Test]
    public function browsing_and_filtering_never_call_plaid(): void
    {
        $this->seedTwoUsers();

        // A fresh transport with nothing scripted: MockHandler throws on any call.
        $plaid = $this->scriptPlaid();

        // Correctness of each filter is covered above; this case is only about
        // where the answer comes from.
        $this->list($this->a, [])->assertOk();
        $this->list($this->a, ['q' => 'coffee'])->assertOk();
        $this->list($this->a, [
            'account_id' => $this->accountId($this->a, 'acc-2'),
            'from'       => '2026-11-01',
            'to'         => '2026-11-30',
            'min_amount' => '1',
            'max_amount' => '100',
            'page'       => 1,
            'per_page'   => 10,
        ])->assertOk();

        $this->assertSame(0, $plaid->requestCount(), 'FR-018: reads use only the local database');
    }

    /**
     * A: three channels plus rows with no recorded channel, across two accounts;
     * B: look-alike online rows.
     */
    private function seedChannels(): void
    {
        $this->a = $this->makeUser();
        $this->b = $this->makeUser();
        $this->sentinelCredentials($this->a);
        $this->sentinelCredentials($this->b);
        $plaid = $this->scriptPlaidRoutes();

        $withChannel = function (array $tx, ?string $channel): array {
            if ($channel === null) {
                unset($tx['payment_channel']);
            } else {
                $tx['payment_channel'] = $channel;
            }

            return $tx;
        };

        $this->linkAndSync($this->a, $plaid, [
            $withChannel($this->tx('c-on-1', 'acc-1', 30.00, '2026-11-02', 'Online Coffee Shop', 'Beans'), 'online'),
            $withChannel($this->tx('c-on-2', 'acc-2', 80.00, '2026-11-20', 'Online Gadget', null), 'online'),
            $withChannel($this->tx('c-store-1', 'acc-1', 25.00, '2026-11-03', 'Store Coffee Bar', 'Beans'), 'in store'),
            $withChannel($this->tx('c-store-2', 'acc-2', 45.00, '2026-11-21', 'Store Hardware', null), 'in store'),
            $withChannel($this->tx('c-other-1', 'acc-1', 12.00, '2026-11-04', 'Other Transfer', null), 'other'),
            $withChannel($this->tx('c-none-1', 'acc-1', 28.00, '2026-11-05', 'Unknown Coffee', 'Beans'), null),
            $withChannel($this->tx('c-none-2', 'acc-2', 60.00, '2026-11-22', 'Unknown Thing', null), null),
        ], $this->accounts());

        $this->linkAndSync($this->b, $plaid, [
            $withChannel($this->tx('b-on', 'acc-1', 30.00, '2026-11-02', 'Online Coffee B', 'Beans'), 'online'),
        ], [PlaidResponses::account('acc-1', name: 'B Checking')], plaidItemId: 'item-fixture-b');

        $this->assertSame(7, PlaidTransaction::where('user_id', $this->a->id)->count(), 'premise: A has seven rows');
        $this->assertSame(2, PlaidTransaction::where('user_id', $this->a->id)->where('payment_channel', 'in_store')->count(), 'premise: "in store" is stored as in_store');
        $this->assertSame(2, PlaidTransaction::where('user_id', $this->a->id)->whereNull('payment_channel')->count(), 'premise: two rows have no channel');
    }

    #[Test]
    public function each_payment_channel_alone_returns_exactly_its_rows(): void
    {
        $this->seedChannels();

        $this->assertReturns($this->a, ['payment_channel' => 'online'], ['c-on-1', 'c-on-2']);
        $this->assertReturns($this->a, ['payment_channel' => 'in_store'], ['c-store-1', 'c-store-2']);
        $this->assertReturns($this->a, ['payment_channel' => 'other'], ['c-other-1']);
    }

    #[Test]
    public function a_row_with_no_channel_never_matches_a_channel_and_is_included_without_one(): void
    {
        $this->seedChannels();

        $all = ['c-none-1', 'c-none-2', 'c-on-1', 'c-on-2', 'c-other-1', 'c-store-1', 'c-store-2'];
        $this->assertReturns($this->a, [], $all, 'no channel filter includes the rows with no channel');

        foreach (['online', 'in_store', 'other'] as $channel) {
            $response = $this->list($this->a, ['payment_channel' => $channel])->assertOk();
            $this->assertNotContains('c-none-1', $this->plaidIds($response, $this->a), "{$channel} excludes the null-channel row");
            $this->assertNotContains('c-none-2', $this->plaidIds($response, $this->a), "{$channel} excludes the null-channel row");
        }
    }

    #[Test]
    public function the_channel_combines_with_account_dates_amounts_and_text(): void
    {
        $this->seedChannels();

        $this->assertReturns($this->a, ['payment_channel' => 'online', 'account_id' => $this->accountId($this->a, 'acc-1')], ['c-on-1'], 'channel + account');
        $this->assertReturns($this->a, ['payment_channel' => 'in_store', 'from' => '2026-11-10', 'to' => '2026-11-30'], ['c-store-2'], 'channel + dates');
        $this->assertReturns($this->a, ['payment_channel' => 'online', 'min_amount' => '50', 'max_amount' => '100'], ['c-on-2'], 'channel + amount range');
        $this->assertReturns($this->a, ['payment_channel' => 'in_store', 'q' => 'coffee'], ['c-store-1'], 'channel + q');

        $this->assertReturns($this->a, [
            'payment_channel' => 'online',
            'account_id'      => $this->accountId($this->a, 'acc-1'),
            'from'            => '2026-11-01',
            'to'              => '2026-11-10',
            'min_amount'      => '20',
            'max_amount'      => '40',
            'q'               => 'COFFEE',
        ], ['c-on-1'], 'every filter together');

        $this->assertReturns($this->a, [
            'payment_channel' => 'other',
            'account_id'      => $this->accountId($this->a, 'acc-2'),
        ], [], 'a combination that matches nothing');
    }

    public static function badChannels(): array
    {
        return [
            'with a space'   => ['in store'],
            'upper case'     => ['ONLINE'],
            'unknown value'  => ['foo'],
            'an array'       => [['online', 'other']],
        ];
    }

    #[Test]
    #[DataProvider('badChannels')]
    public function an_invalid_payment_channel_is_422_with_the_contract_message(string|array $value): void
    {
        $this->seedChannels();

        $response = $this->list($this->a, ['payment_channel' => $value]);
        $response->assertStatus(422);
        $this->assertSame(['The selected payment channel is invalid.'], $response->json('errors.payment_channel'));
        $this->assertNull($response->json('data'), 'a refused query returns no rows');
    }

    #[Test]
    public function another_users_channel_filter_never_returns_the_owners_rows(): void
    {
        $this->seedChannels();

        $this->assertReturns($this->b, ['payment_channel' => 'online'], ['b-on']);
        $this->assertReturns($this->b, ['payment_channel' => 'in_store'], []);
        $this->assertReturns($this->a, ['payment_channel' => 'online'], ['c-on-1', 'c-on-2']);
    }

    #[Test]
    public function filtering_by_channel_never_calls_plaid(): void
    {
        $this->seedChannels();

        $plaid = $this->scriptPlaid();
        $this->list($this->a, ['payment_channel' => 'online'])->assertOk();
        $this->list($this->a, ['payment_channel' => 'other', 'q' => 'transfer'])->assertOk();

        $this->assertSame(0, $plaid->requestCount(), 'reads use only the local database');
    }
}
