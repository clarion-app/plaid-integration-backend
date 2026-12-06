<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What the holdings of a brokerage, a 401k and a crypto account show after
 * the first check, from a link made the way a user makes it (POST /items and
 * its queued first download), asked for by the real `plaid:check-investments`
 * and read through the real routes. Plaid is
 * scripted at the HTTP transport; an unreachable Plaid is a refused local
 * port under the real client.
 */
class InvestmentJourneyTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private const ACCOUNT_KEYS = [
        'id', 'item_id', 'name', 'mask', 'type', 'subtype', 'current_balance', 'available_balance', 'currency_code', 'currency_is_official',
        'holdings_received_at', 'transactions_received_at', 'holdings_truncated', 'holdings', 'link_removed',
    ];

    private const HOLDING_KEYS = ['security', 'quantity', 'price', 'price_as_of', 'value', 'cost_basis', 'currency_code', 'currency_is_official'];

    private const SECURITY_KEYS = ['id', 'name', 'ticker_symbol', 'type', 'currency_code', 'currency_is_official'];

    private const BLOCK_KEYS = [
        'state', 'reason', 'failed_part', 'message', 'holdings_received_at', 'transactions_received_at', 'checked_at', 'next_check_at', 'consent_offered',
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

    /** The link with its history complete, consent recorded by a health check, the answer scripted. */
    private function consentedLink(): string
    {
        $itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $this->answerInvestmentEntries($this->plaid, fn () => []);

        return $itemId;
    }

    private function holdingsRequests(): array
    {
        return $this->investmentRequests($this->plaid, self::HOLDINGS_PATH);
    }

    #[Test]
    public function nothing_is_asked_before_the_history_completes_and_one_request_follows_once_it_has(): void
    {
        $itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid, historyComplete: false);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $this->answerInvestmentEntries($this->plaid, fn () => []);
        $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the record names the product');

        $this->runInvestmentCheck();
        $this->assertSame([], $this->investmentRequests($this->plaid), 'no investment request while the first history is still downloading');
        $this->assertSame(0, DB::table('plaid_investment_accounts')->count(), 'and nothing stored');

        $block = $this->investmentLinkOf($this->owner, $itemId)['investments'];
        $this->assertSame('waiting', $block['state'], 'the screen says the details wait for the history');

        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-inv-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], PlaidResponses::investmentAccountList());
        $this->runInvestmentCheck();

        $this->assertCount(1, $this->holdingsRequests(), 'exactly one holdings request once the history completed');
        $this->assertCount(1, $this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH), 'and one page of investment transactions, the window being empty');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function the_first_check_stores_every_account_set_with_its_own_receipt_and_the_holding_row_has_no_time(): void
    {
        $itemId = $this->consentedLink();
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->holdingsRequests(), 'premise: one request');

        $snapshot = $this->investmentSnapshot($itemId, allowEmpty: true); // no transactions part to select yet; the other parts are asserted below
        $this->assertCount(3, $snapshot['accounts'], 'brokerage, 401k and crypto: one holdings row each');
        $this->assertCount(3, $snapshot['receipts'], 'and one receipt row each');
        $this->assertCount(3, $snapshot['securities'], 'the owner\'s securities: the fund, the cash position and the coin');
        $this->assertSame(1, DB::table('plaid_investment_owner_locks')->where('user_id', $this->owner->id)->count(), 'premise: the owner\'s lock row exists');
        foreach ($snapshot['receipts'] as $receipt) {
            $this->assertNotNull($receipt['holdings_received_at'], 'every receipt carries the time the holdings were read');
            $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse($receipt['holdings_received_at'])->toDateTimeString());
            $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse((string) $receipt['transactions_received_at'])->toDateTimeString(), 'and, the empty window having been read completely, the transaction time');
        }

        $columns = Schema::getColumnListing('plaid_investment_accounts');
        $this->assertNotEmpty($columns, 'premise: the table has columns');
        $this->assertNotContains('holdings_received_at', $columns, 'the holdings row carries no time column: its time is the receipt\'s');
        foreach ($snapshot['accounts'] as $row) {
            $decoded = json_decode((string) $row['holdings'], true);
            $this->assertIsArray($decoded, 'the set is a JSON list');
        }
        $brokerage = DB::table('plaid_accounts')->where('plaid_account_id', 'acc-brokerage')->value('id');
        $stored = collect($snapshot['accounts'])->firstWhere('plaid_account_id', $brokerage);
        $this->assertNotNull($stored, 'premise: the brokerage account\'s row');
        $this->assertSame(4, (int) $stored['holdings_count'], 'four holdings of the brokerage, duplicate lot included');
    }

    #[Test]
    public function the_list_serves_each_account_with_its_holdings_in_plaids_order_as_exact_decimal_strings_and_no_total(): void
    {
        $itemId = $this->consentedLink();
        $this->runInvestmentCheck();
        $now = Carbon::now()->toIso8601ZuluString();

        $json = $this->listInvestments($this->owner);

        $this->assertSame(['data', 'links'], array_keys($json), 'exactly data and links');
        $ids = array_column($json['data'], 'id');
        sort($ids);
        $expected = array_map(fn (string $p) => DeterministicId::account((string) $this->owner->id, $p), ['acc-brokerage', 'acc-401k', 'acc-crypto']);
        sort($expected);
        $this->assertSame($expected, $ids, 'the brokerage, the 401k and the crypto account; never the checking account or the card');

        $brokerage = $this->investmentAccountIn($json, $this->owner, 'acc-brokerage');
        $this->assertEqualsCanonicalizing(self::ACCOUNT_KEYS, array_keys($brokerage), 'exactly the keys of InvestmentAccount');
        $this->assertSame($itemId, $brokerage['item_id']);
        $this->assertSame(['Fixture Brokerage', '8801', 'investment', 'brokerage'], [$brokerage['name'], $brokerage['mask'], $brokerage['type'], $brokerage['subtype']]);
        $this->assertSame('25000.5000', $brokerage['current_balance'], 'the balance the Links screen shows, scale 4');
        $this->assertNull($brokerage['available_balance']);
        $this->assertSame(['USD', true], [$brokerage['currency_code'], $brokerage['currency_is_official']]);
        $this->assertSame($now, $brokerage['holdings_received_at'], 'the receipt time');
        $this->assertSame($now, $brokerage['transactions_received_at'], 'the empty window was read completely');
        $this->assertFalse($brokerage['holdings_truncated']);
        $this->assertFalse($brokerage['link_removed']);

        $holdings = $brokerage['holdings'];
        $this->assertCount(4, $holdings, 'duplicate lots kept, one entry per holding');
        foreach ($holdings as $holding) {
            $this->assertEqualsCanonicalizing(self::HOLDING_KEYS, array_keys($holding), 'exactly the keys of Holding');
        }
        $this->assertSame(['10.0000000000', '100.0000000000', '2026-12-04', '1000.000000', '800.000000', 'USD', true], [
            $holdings[0]['quantity'], $holdings[0]['price'], $holdings[0]['price_as_of'], $holdings[0]['value'], $holdings[0]['cost_basis'], $holdings[0]['currency_code'], $holdings[0]['currency_is_official'],
        ], 'the first lot, in Plaid\'s order');
        $this->assertSame(['2.5000000000', '101.0000000000', '252.500000', '200.000000'], [$holdings[1]['quantity'], $holdings[1]['price'], $holdings[1]['value'], $holdings[1]['cost_basis']], 'the second lot of the same security');
        $this->assertSame($holdings[0]['security']['id'], $holdings[1]['security']['id'], 'both lots name the one security');

        $this->assertArrayHasKey('cost_basis', $holdings[2]);
        $this->assertNull($holdings[2]['cost_basis'], 'an unknown cost basis is null, never "0"');
        $this->assertArrayHasKey('price_as_of', $holdings[2]);
        $this->assertNull($holdings[2]['price_as_of'], 'an unknown price date is null');
        $this->assertSame(['500.0000000000', '1.0000000000', '500.000000'], [$holdings[2]['quantity'], $holdings[2]['price'], $holdings[2]['value']]);

        $this->assertArrayHasKey('security', $holdings[3]);
        $this->assertNull($holdings[3]['security'], 'a holding Plaid gave no security for has none');
        $this->assertSame('5.000000', $holdings[3]['value']);
        $this->assertSame('4.000000', $holdings[3]['cost_basis']);

        $fund = $holdings[0]['security'];
        $this->assertEqualsCanonicalizing(self::SECURITY_KEYS, array_keys($fund), 'exactly the keys of Security');
        $this->assertSame(DeterministicId::security((string) $this->owner->id, 'sec-fund'), $fund['id']);
        $this->assertSame(['Fixture Index Fund', 'FIXF', 'etf', 'USD', true], [$fund['name'], $fund['ticker_symbol'], $fund['type'], $fund['currency_code'], $fund['currency_is_official']]);

        $crypto = $this->investmentAccountIn($json, $this->owner, 'acc-crypto');
        $this->assertCount(1, $crypto['holdings']);
        $coin = $crypto['holdings'][0];
        $this->assertSame(['0.0004120000', '90000.0000000000', '37.080000'], [$coin['quantity'], $coin['price'], $coin['value']], 'a small amount keeps its scale');
        $this->assertNull($coin['cost_basis']);
        $this->assertSame(['BTC', false], [$coin['currency_code'], $coin['currency_is_official']], 'the crypto holding is not an official currency');
        $this->assertSame(['BTC', false], [$crypto['currency_code'], $crypto['currency_is_official']], 'nor is the account\'s');

        $retirement = $this->investmentAccountIn($json, $this->owner, 'acc-401k');
        $this->assertSame('4000.000000', $retirement['holdings'][0]['value']);
        $this->assertSame('3000.500000', $retirement['holdings'][0]['cost_basis']);

        foreach (['total', 'sum', 'net_worth', 'total_value', 'portfolio_value'] as $word) {
            $this->assertNotContains($word, $this->everyKeyIn($json), "no {$word} anywhere in the answer");
        }
        foreach ($this->everyKeyIn($json) as $key) {
            $this->assertStringNotContainsString('total', $key, 'no key that sums');
        }
        $this->assertStringNotContainsString('SENTINEL', json_encode($json), 'no licensed or sensitive value is served');
        foreach ($json['data'] as $account) {
            foreach (['current_balance', 'available_balance'] as $key) {
                $this->assertTrue($account[$key] === null || is_string($account[$key]), "{$key} is a decimal string or null");
            }
            foreach ($account['holdings'] as $holding) {
                foreach (['quantity', 'price', 'value', 'cost_basis'] as $key) {
                    $this->assertTrue($holding[$key] === null || is_string($holding[$key]), "{$key} is a decimal string or null, never a JSON number");
                }
            }
        }
    }

    #[Test]
    public function the_links_block_is_the_items_block_with_the_link_and_its_institution(): void
    {
        $itemId = $this->consentedLink();
        $this->runInvestmentCheck();
        $now = Carbon::now()->toIso8601ZuluString();

        $json = $this->listInvestments($this->owner);
        $this->assertCount(1, $json['links'], 'one link entry');
        $entry = $json['links'][0];
        $block = $this->investmentLinkOf($this->owner, $itemId)['investments'];

        $this->assertEqualsCanonicalizing(self::BLOCK_KEYS, array_keys($block), 'the Item\'s block has exactly the documented keys');
        $this->assertSame('current', $block['state'], 'after the check the link is current');
        $this->assertSame($now, $block['holdings_received_at']);
        $this->assertSame($now, $block['checked_at']);
        $this->assertSame($now, $block['transactions_received_at'], 'the empty window was read completely');
        $this->assertNull($block['failed_part']);

        $this->assertArrayHasKey('item_id', $entry);
        $this->assertArrayHasKey('institution_name', $entry);
        $this->assertSame($itemId, $entry['item_id']);
        $this->assertSame('First Platypus Bank', $entry['institution_name']);
        $this->assertSame($block, array_diff_key($entry, ['item_id' => 1, 'institution_name' => 1]), 'the very block GET /items serves, built by the same view');
    }

    #[Test]
    public function the_filters_narrow_by_link_and_by_account_and_a_malformed_value_is_a_422(): void
    {
        $first = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $second = $this->linkInvestmentsLink($this->owner, $this->plaid, 'second');
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->plaid->routeAlways(self::HOLDINGS_PATH, fn ($request) => $this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? '')) === 'second'
            ? $this->brokerageHoldingsFor('second')
            : $this->fullHoldingsAnswer());
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->holdingsRequests(), 'premise: both links were asked');

        $all = $this->listInvestments($this->owner);
        $this->assertCount(4, $all['data'], 'three accounts of the first link and one of the second');
        $this->assertCount(2, $all['links']);

        $byLink = $this->listInvestments($this->owner, ['item_id' => $second]);
        $this->assertSame([$second], array_unique(array_column($byLink['data'], 'item_id')), 'only the second link\'s accounts');
        $this->assertSame([$second], array_column($byLink['links'], 'item_id'), 'and only its link entry');

        $byAccount = $this->listInvestments($this->owner, ['account_id' => DeterministicId::account((string) $this->owner->id, 'acc-401k')]);
        $this->assertCount(1, $byAccount['data']);
        $this->assertSame($first, $byAccount['data'][0]['item_id']);
        $this->assertSame([$first], array_column($byAccount['links'], 'item_id'), 'the account\'s link is in links');

        foreach (['item_id' => 'not-a-uuid', 'account_id' => '12345'] as $name => $value) {
            $this->actingAs($this->owner, 'api')->getJson($this->api('/investments').'?'.$name.'='.$value)->assertStatus(422);
        }
    }

    #[Test]
    public function stored_values_stay_as_they_were_while_plaid_is_unreachable_whatever_state_the_link_is_in(): void
    {
        $ids = [];
        foreach (['failed', 'attention', 'kept'] as $key) {
            $ids[$key] = $this->linkInvestmentsLink($this->owner, $this->plaid, $key);
        }
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->plaid->routeAlways(self::HOLDINGS_PATH, fn ($request) => $this->brokerageHoldingsFor($this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''))));
        $this->runInvestmentCheck();
        $this->assertCount(3, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: the three links were asked');
        $before = $this->listInvestments($this->owner);
        $this->assertCount(3, $before['data'], 'premise: three accounts');
        foreach ($before['data'] as $account) {
            $this->assertCount(1, $account['holdings'], 'premise: one holding each');
            $this->assertFalse($account['link_removed']);
        }

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['attention'])->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$ids['kept'].'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        PlaidStandInServer::bindRefused($this->app);
        $after = $this->listInvestments($this->owner);

        $this->assertCount(3, $after['data'], 'every account is still listed');
        $byItem = [];
        foreach ($after['data'] as $account) {
            $byItem[$account['item_id']] = $account;
        }
        foreach (['failed', 'attention', 'kept'] as $key) {
            $was = collect($before['data'])->firstWhere('item_id', $ids[$key]);
            $now = $byItem[$ids[$key]];
            $this->assertSame($was['holdings'], $now['holdings'], "{$key}: the stored holdings are unchanged");
            $this->assertSame($was['holdings_received_at'], $now['holdings_received_at'], "{$key}: with their own time");
        }
        $this->assertTrue($byItem[$ids['kept']]['link_removed'], 'a link removed with its data kept says so');
        $this->assertFalse($byItem[$ids['failed']]['link_removed']);
        $this->assertFalse($byItem[$ids['attention']]['link_removed']);
    }

    #[Test]
    public function the_items_carry_an_investments_block_on_every_item_and_no_holding_security_or_transaction_key(): void
    {
        $itemId = $this->consentedLink();
        $plain = $this->linkPollable($this->owner, $this->plaid, 'plain');
        $this->runInvestmentCheck();

        $items = $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $this->assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertArrayHasKey('investments', $item, 'every item carries the block');
            $this->assertEqualsCanonicalizing(self::BLOCK_KEYS, array_keys($item['investments']));
        }
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $itemId)['investments']['state']);
        $this->assertSame('not_applicable', $this->investmentLinkOf($this->owner, $plain)['investments']['state'], 'a link without an investment account');

        $show = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->json();
        $this->assertSame('current', $show['data']['investments']['state']);
        $forbidden = ['holdings', 'holding', 'securities', 'security', 'ticker_symbol', 'quantity', 'price', 'cost_basis', 'investment_transactions', 'plaid_security_id'];
        foreach ([$items, $show] as $answer) {
            $keys = $this->everyKeyIn($answer);
            $this->assertNotEmpty($keys, 'premise: the answer has keys');
            foreach ($forbidden as $key) {
                $this->assertNotContains($key, $keys, "no {$key} key in an Item or Account answer");
            }
        }
    }

    #[Test]
    public function a_completed_link_is_asked_again_a_day_later_and_not_before_and_never_twice_in_the_hour(): void
    {
        $this->consentedLink();
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->holdingsRequests(), 'premise: the first check');
        $completedAt = Carbon::parse((string) DB::table('plaid_investment_checks')->value('completed_at'));
        $this->assertSame(Carbon::now()->getTimestamp(), $completedAt->getTimestamp(), 'premise: completed now');

        $this->travelTo($completedAt->copy()->addHours(23));
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->holdingsRequests(), 'at +23 h nothing is owed');

        $this->travelTo($completedAt->copy()->addHours(24)->addMinutes(5));
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->holdingsRequests(), 'at +24 h 5 min one more request (rule d)');

        $this->travelTo($completedAt->copy()->addHours(24)->addMinutes(35));
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->holdingsRequests(), 'and none inside the hour after it');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    // ------------------------------------------------------------------ transactions

    private const TX_KEYS = [
        'id', 'account_id', 'item_id', 'date', 'type', 'subtype', 'security', 'description', 'quantity', 'price', 'amount', 'fees', 'currency_code', 'currency_is_official',
    ];

    private const TODAY = '2026-12-06';

    /**
     * 120 brokerage entries, two a day counting back from today, with one more
     * of every kind of gap: no security, no description, no quantity, no
     * price, no fee, no type. Plaid's answer, not Clarion's.
     *
     * @return list<array>
     */
    private function brokerageEntries(): array
    {
        $entries = [];
        for ($i = 1; $i <= 120; $i++) {
            $entries[] = PlaidResponses::investmentTransaction('itx-'.$i, 'acc-brokerage', 'sec-fund', Carbon::parse(self::TODAY)->subDays(intdiv($i - 1, 2))->toDateString(), ['amount' => 252.5 + $i]);
        }
        $entries[] = PlaidResponses::investmentTransaction('itx-bare', 'acc-brokerage', null, '2025-01-15', [
            'name' => null, 'quantity' => null, 'price' => null, 'amount' => null, 'fees' => null, 'type' => null, 'subtype' => null,
        ]);
        $entries[] = PlaidResponses::investmentTransaction('itx-small', 'acc-401k', 'sec-cash', '2025-02-01', ['quantity' => 0.000412, 'price' => 90000, 'amount' => -37.08, 'fees' => 0, 'iso_currency_code' => null, 'unofficial_currency_code' => 'BTC']);

        return $entries;
    }

    /** The link, consent recorded, its holdings and its 122 transactions answered, and one check made. */
    private function linkWithTransactions(array $entries): string
    {
        $itemId = $this->consentedLink();
        $this->answerInvestmentEntries($this->plaid, fn () => $entries);
        $this->runInvestmentCheck();

        return $itemId;
    }

    private function accountId(string $plaidAccountId): string
    {
        return DeterministicId::account((string) $this->owner->id, $plaidAccountId);
    }

    #[Test]
    public function after_the_first_check_every_transaction_of_the_window_is_listed_newest_first_with_every_value(): void
    {
        $itemId = $this->linkWithTransactions($this->brokerageEntries());

        $json = $this->listInvestmentTransactions($this->owner, $this->accountId('acc-brokerage'), ['per_page' => 100]);

        $this->assertSame(['data', 'meta'], array_keys($json));
        $this->assertSame(['page' => 1, 'per_page' => 100, 'total' => 121], $json['meta'], 'the brokerage\'s 121 entries, none of the 401k\'s');
        $this->assertCount(100, $json['data']);
        foreach ($json['data'] as $row) {
            $this->assertEqualsCanonicalizing(self::TX_KEYS, array_keys($row), 'exactly the keys of InvestmentTransaction');
            $this->assertSame($itemId, $row['item_id']);
            $this->assertSame($this->accountId('acc-brokerage'), $row['account_id']);
        }
        for ($i = 1; $i < count($json['data']); $i++) {
            $a = $json['data'][$i - 1];
            $b = $json['data'][$i];
            $this->assertTrue(
                $a['date'] > $b['date'] || ($a['date'] === $b['date'] && strcmp($a['id'], $b['id']) < 0),
                'date descending, then id ascending, at row '.$i
            );
        }

        $first = collect($json['data'])->firstWhere('id', DeterministicId::investmentTransaction((string) $this->owner->id, 'itx-1'));
        $this->assertNotNull($first, 'premise: the newest entry is on the first page');
        $this->assertSame(self::TODAY, $first['date']);
        $this->assertSame(['buy', 'buy', 'BUY Fixture Index Fund'], [$first['type'], $first['subtype'], $first['description']]);
        $this->assertSame(['2.5000000000', '101.0000000000', '253.500000', '0.000000'], [$first['quantity'], $first['price'], $first['amount'], $first['fees']], 'numbers are strings at their scale');
        $this->assertSame(['USD', true], [$first['currency_code'], $first['currency_is_official']]);
        $this->assertSame(['Fixture Index Fund', 'FIXF', 'etf'], [$first['security']['name'], $first['security']['ticker_symbol'], $first['security']['type']]);
        $this->assertSame(DeterministicId::security((string) $this->owner->id, 'sec-fund'), $first['security']['id']);
        foreach ($json['data'] as $row) {
            foreach (['quantity', 'price', 'amount', 'fees'] as $key) {
                $this->assertTrue($row[$key] === null || is_string($row[$key]), "{$key} is a decimal string or null, never a JSON number");
            }
        }
        $this->assertStringNotContainsString('SENTINEL', json_encode($json), 'no licensed or sensitive value is served');
        $this->assertStringNotContainsString('itx-', json_encode($json), 'Plaid\'s own id is not served');
    }

    #[Test]
    public function an_entry_with_nothing_known_lists_null_for_each_gap_and_the_small_crypto_amount_keeps_its_scale(): void
    {
        $this->linkWithTransactions($this->brokerageEntries());

        $bare = $this->listInvestmentTransactions($this->owner, $this->accountId('acc-brokerage'), ['from' => '2025-01-15', 'to' => '2025-01-15']);
        $this->assertSame(1, $bare['meta']['total']);
        $row = $bare['data'][0];
        foreach (['type', 'subtype', 'security', 'description', 'quantity', 'price', 'amount', 'fees'] as $key) {
            $this->assertArrayHasKey($key, $row, "{$key} is present");
            $this->assertNull($row[$key], "{$key} stays null: never \"0\", never an empty string");
        }

        $small = $this->listInvestmentTransactions($this->owner, $this->accountId('acc-401k'))['data'];
        $this->assertCount(1, $small);
        $this->assertSame(['0.0004120000', '90000.0000000000', '-37.080000', '0.000000'], [$small[0]['quantity'], $small[0]['price'], $small[0]['amount'], $small[0]['fees']]);
        $this->assertSame(['BTC', false], [$small[0]['currency_code'], $small[0]['currency_is_official']], 'an unofficial currency says so');
    }

    #[Test]
    public function the_pages_cover_every_row_once_and_the_range_is_inclusive(): void
    {
        $this->linkWithTransactions($this->brokerageEntries());
        $account = $this->accountId('acc-brokerage');

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $json = $this->listInvestmentTransactions($this->owner, $account, ['page' => $page]);
            $this->assertSame(['page' => $page, 'per_page' => 50, 'total' => 121], $json['meta'], 'default page size 50');
            array_push($seen, ...array_column($json['data'], 'id'));
        }
        $this->assertCount(121, $seen, '50 + 50 + 21 rows');
        $this->assertCount(121, array_unique($seen), 'no row twice across the pages');
        $beyond = $this->listInvestmentTransactions($this->owner, $account, ['page' => 4], allowEmpty: true);
        $this->assertSame([], $beyond['data'], 'a page past the end is empty');

        $one = Carbon::parse(self::TODAY)->subDays(3)->toDateString();
        $two = Carbon::parse(self::TODAY)->subDays(1)->toDateString();
        $inclusive = $this->listInvestmentTransactions($this->owner, $account, ['from' => $one, 'to' => $two]);
        $this->assertSame(6, $inclusive['meta']['total'], 'three days, two entries each, both ends included');
        $this->assertSame([$one, $two], [min(array_column($inclusive['data'], 'date')), max(array_column($inclusive['data'], 'date'))]);
        $fromOnly = $this->listInvestmentTransactions($this->owner, $account, ['from' => self::TODAY]);
        $this->assertSame(2, $fromOnly['meta']['total'], 'from alone: today\'s two');
        $toOnly = $this->listInvestmentTransactions($this->owner, $account, ['to' => '2025-01-15']);
        $this->assertSame(1, $toOnly['meta']['total'], 'to alone: the one older entry');
    }

    #[Test]
    public function the_query_is_validated_and_another_owners_account_is_not_found(): void
    {
        $this->consentedLink();
        $account = $this->accountId('acc-brokerage');
        $get = fn (array $query) => $this->actingAs($this->owner, 'api')->getJson($this->api('/investments/transactions').'?'.http_build_query($query));

        $get(['account_id' => $account, 'from' => '2026-12-05', 'to' => '2026-12-04'])->assertStatus(422);
        $get(['account_id' => $account, 'from' => '2026-12-05', 'to' => '2026-12-05'])->assertOk();
        $get([])->assertStatus(422);
        $get(['account_id' => 'not-a-uuid'])->assertStatus(422);
        $get(['account_id' => $account, 'per_page' => 0])->assertStatus(422);
        $get(['account_id' => $account, 'per_page' => 101])->assertStatus(422);
        $get(['account_id' => $account, 'page' => 0])->assertStatus(422);
        $get(['account_id' => $account, 'from' => '12/05/2026'])->assertStatus(422);
        $get(['account_id' => $account, 'per_page' => 100])->assertOk();
        $get(['account_id' => $account, 'per_page' => 1, 'page' => 2])->assertOk();

        $stranger = $this->makeUser();
        $this->actingAs($stranger, 'api')->getJson($this->api('/investments/transactions').'?account_id='.$account)->assertStatus(404);
        $this->actingAs($this->owner, 'api')->getJson($this->api('/investments/transactions').'?account_id='.\Illuminate\Support\Str::uuid())->assertStatus(404);
    }

    #[Test]
    public function a_complete_read_sets_the_transaction_time_on_each_covered_receipt_and_creates_one_for_an_account_with_no_holdings_row(): void
    {
        $itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $holdings = $this->fullHoldingsAnswer();
        $holdings['body']['holdings'] = array_values(array_filter($holdings['body']['holdings'], fn (array $h) => $h['account_id'] !== 'acc-crypto'));
        $holdings['body']['accounts'] = array_slice($holdings['body']['accounts'], 0, 2);
        $this->answerHoldings($this->plaid, $holdings);
        $entries = [
            PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-fund', self::TODAY),
            PlaidResponses::investmentTransaction('itx-2', 'acc-crypto', 'sec-fund', self::TODAY),
        ];
        $this->answerInvestmentEntries($this->plaid, fn () => $entries);

        $this->runInvestmentCheck();

        $crypto = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-crypto')->value('id');
        $this->assertNotNull($crypto, 'premise: the crypto account');
        $this->assertSame(0, DB::table('plaid_investment_accounts')->where('plaid_account_id', $crypto)->count(), 'premise: no holdings row for it');
        $receipts = DB::table('plaid_investment_receipts')->where('plaid_item_id', $itemId)->get()->keyBy('plaid_account_id');
        $this->assertCount(3, $receipts, 'a receipt for each covered account, the crypto one created by the transactions part');
        $now = Carbon::now()->toDateTimeString();
        foreach ($receipts as $accountId => $receipt) {
            $this->assertNotNull($receipt->transactions_received_at, "account {$accountId}: the transactions time is set");
            $this->assertSame($now, Carbon::parse($receipt->transactions_received_at)->toDateTimeString());
        }
        $this->assertNull($receipts[$crypto]->holdings_received_at, 'the crypto account\'s holdings were never read');

        $json = $this->listInvestments($this->owner);
        $this->assertSame(Carbon::now()->toIso8601ZuluString(), $this->investmentAccountIn($json, $this->owner, 'acc-brokerage')['transactions_received_at']);
        $this->assertSame(Carbon::now()->toIso8601ZuluString(), $this->investmentLinkOf($this->owner, $itemId)['investments']['transactions_received_at']);
    }

    #[Test]
    public function investment_transactions_never_appear_on_the_bank_transaction_list_its_filters_or_totals_and_no_bank_row_changes(): void
    {
        $itemId = $this->consentedLink();
        $bank = fn () => DB::table('plaid_transactions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $list = fn (array $query = []) => $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions').($query === [] ? '' : '?'.http_build_query($query)))->assertOk()->json();
        $bankBefore = $bank();
        $this->assertNotEmpty($bankBefore, 'premise: the link downloaded a bank transaction');
        $listBefore = $list();
        $this->assertNotEmpty($listBefore['data'], 'premise: the bank list has a row');

        $this->answerInvestmentEntries($this->plaid, fn () => $this->brokerageEntries());
        $this->runInvestmentCheck();
        $this->assertGreaterThan(0, DB::table('plaid_investment_transactions')->count(), 'premise: investment transactions were stored');

        $this->assertSame($bankBefore, $bank(), 'no bank transaction changed');
        $this->assertSame($listBefore, $list(), 'the list, with its total, is the same as before the investment read');
        foreach ([
            ['account_id' => $this->accountId('acc-brokerage')],
            ['q' => 'Fixture Index Fund'],
            ['min_amount' => '250', 'max_amount' => '400'],
            ['from' => '2025-01-01', 'to' => '2026-12-06'],
        ] as $filters) {
            $answer = $list($filters);
            $ids = array_column($answer['data'], 'id');
            $this->assertSame([], array_values(array_intersect($ids, DB::table('plaid_investment_transactions')->pluck('id')->all())), 'no investment transaction under '.json_encode($filters));
            $this->assertSame(count($answer['data']), $answer['meta']['total'], 'and the total counts only what is listed');
        }
        $this->assertSame(0, $list(['account_id' => $this->accountId('acc-brokerage')])['meta']['total'], 'an investment account has no bank transactions');
        $this->assertSame($itemId, $this->investmentLinkOf($this->owner, $itemId)['id']);
    }
}
