<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Which accounts a holdings answer is written for:
 * Plaid lists holdings for the checking account and for a closed brokerage
 * account too, and names both in `accounts[]`, but only open accounts of type
 * `investment` are covered. The answer comes from the local Plaid stand-in
 * (`investment_holdings` with `other_type_holdings`) through the real client;
 * the link itself is made through POST /items.
 */
class InvestmentCoverageTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** @return list<array> the five (or fewer) accounts of the link as /accounts/get lists them */
    private function accountList(bool $withClosed): array
    {
        $list = [
            PlaidResponses::account('acc-brokerage', name: 'Fixture Brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 25000.5, available: null),
            PlaidResponses::account('acc-401k', name: 'Fixture 401k', mask: '8802', type: 'investment', subtype: '401k', current: 98000.0, available: null),
            PlaidResponses::account('acc-crypto', name: 'Fixture Crypto', mask: '8803', type: 'investment', subtype: 'crypto exchange', current: 0.5, available: null, isoCurrencyCode: null, unofficialCurrencyCode: 'BTC'),
            PlaidResponses::account('acc-checking', name: 'Fixture Checking', mask: '7777'),
        ];
        if ($withClosed) {
            $list[] = PlaidResponses::account('acc-closed', name: 'Fixture Closed Brokerage', mask: '8804', type: 'investment', subtype: 'brokerage', current: 0.0, available: null);
        }

        return $list;
    }

    /** A link with the five accounts, history complete, consent recorded; the stand-in is not bound yet. */
    private function linkWithClosedCandidate(): string
    {
        $specs = [];
        foreach ($this->accountList(true) as $account) {
            $specs[] = ['id' => $account['account_id'], 'mask' => $account['mask'], 'type' => $account['type'], 'subtype' => $account['subtype']];
        }
        $response = $this->postItem($this->owner, $this->plaid, $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', $specs));
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-cov-1', 'acc-checking')], nextCursor: 'cursor-cov-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $this->accountList(true));
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->assertSame(5, DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->count(), 'premise: five accounts');

        return $itemId;
    }

    private function closeTheClosedBrokerage(string $itemId): void
    {
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-cov-2')], $this->accountList(false));
        $this->assertNotNull(DB::table('plaid_accounts')->where('plaid_account_id', 'acc-closed')->value('closed_at'), 'premise: the account is closed');
    }

    private function bindHoldingsStandIn(): void
    {
        $this->server = $this->startPlaidStandIn();
        $this->server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings', 'other_type_holdings' => true]);
        $this->server->scriptFor(self::INVESTMENT_TRANSACTIONS_PATH, ['mode' => 'investment_transactions', 'total' => 0]);
        // The downloads that run while the stand-in is bound keep the history complete and list the open accounts only.
        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-cov-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet($this->accountList(false))['body']]);
        $this->server->bind($this->app);
    }

    private function plaidAccountId(string $plaidAccountId): string
    {
        return (string) DB::table('plaid_accounts')->where('plaid_account_id', $plaidAccountId)->value('id');
    }

    #[Test]
    public function an_answer_that_lists_the_checking_and_a_closed_account_writes_only_the_three_open_investment_accounts(): void
    {
        $itemId = $this->linkWithClosedCandidate();
        $this->closeTheClosedBrokerage($itemId);
        $this->bindHoldingsStandIn();

        $this->runInvestmentCheck();

        $requests = $this->investmentRequests($this->server, self::HOLDINGS_PATH);
        $this->assertCount(1, $requests, 'premise: one request');
        $holdingsAnswers = array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::HOLDINGS_PATH));
        $this->assertNotEmpty($holdingsAnswers, 'premise: the stand-in answered the holdings request');
        $answer = json_decode((string) end($holdingsAnswers)['response'], true);
        $this->assertContains('acc-checking', array_column($answer['accounts'], 'account_id'), 'premise: Plaid\'s answer names the checking account');
        $this->assertContains('acc-closed', array_column($answer['accounts'], 'account_id'), 'premise: and the closed one');
        $this->assertContains('acc-closed', array_column($answer['holdings'], 'account_id'), 'premise: with holdings for it');

        $snapshot = $this->investmentSnapshot($itemId, allowEmpty: true); // no transactions part to select yet
        $this->assertNotEmpty($snapshot['securities'], 'premise: the owner\'s securities were written');
        $this->assertCount(3, $snapshot['accounts'], 'exactly three holdings rows');
        $this->assertCount(3, $snapshot['receipts'], 'and three receipts');
        $expected = array_map(fn (string $p) => $this->plaidAccountId($p), ['acc-brokerage', 'acc-401k', 'acc-crypto']);
        sort($expected);
        foreach (['accounts', 'receipts'] as $part) {
            $ids = array_column($snapshot[$part], 'plaid_account_id');
            sort($ids);
            $this->assertSame($expected, $ids, "{$part}: the brokerage, the 401k and the crypto account");
        }
        foreach (['acc-checking', 'acc-closed'] as $skipped) {
            foreach (['plaid_investment_accounts', 'plaid_investment_receipts'] as $table) {
                $this->assertSame(0, DB::table($table)->where('plaid_account_id', $this->plaidAccountId($skipped))->count(), "nothing in {$table} for {$skipped}");
            }
        }

        $json = $this->listInvestments($this->owner);
        $this->assertCount(3, $json['data'], 'GET /investments lists the three');
        $names = array_column($json['data'], 'name');
        sort($names);
        $this->assertSame(['Fixture 401k', 'Fixture Brokerage', 'Fixture Crypto'], $names);
    }

    #[Test]
    public function an_account_that_closed_after_it_had_stored_data_keeps_its_old_set_and_time_and_is_never_updated(): void
    {
        $itemId = $this->linkWithClosedCandidate();
        $this->bindHoldingsStandIn();

        $this->runInvestmentCheck();
        $closedId = $this->plaidAccountId('acc-closed');
        $first = DB::table('plaid_investment_receipts')->where('plaid_account_id', $closedId)->first();
        $this->assertNotNull($first, 'premise: while it was open the account got a receipt');
        $oldSet = (string) DB::table('plaid_investment_accounts')->where('plaid_account_id', $closedId)->value('holdings');
        $this->assertCount(1, json_decode($oldSet, true), 'premise: and its one holding');

        $this->closeTheClosedBrokerage($itemId);
        $this->server->bind($this->app);
        $this->travel(25)->hours();
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->investmentRequests($this->server, self::HOLDINGS_PATH), 'premise: the daily check asked again');

        $receipt = DB::table('plaid_investment_receipts')->where('plaid_account_id', $closedId)->first();
        $this->assertSame($first->holdings_received_at, $receipt->holdings_received_at, 'its time never moved after it closed');
        $this->assertSame($oldSet, (string) DB::table('plaid_investment_accounts')->where('plaid_account_id', $closedId)->value('holdings'), 'nor did its set');
        $brokerage = DB::table('plaid_investment_receipts')->where('plaid_account_id', $this->plaidAccountId('acc-brokerage'))->first();
        $this->assertNotSame($first->holdings_received_at, $brokerage->holdings_received_at, 'while an open account\'s time did');

        $json = $this->listInvestments($this->owner);
        $this->assertCount(4, $json['data'], 'the closed account is still listed, because it has stored data');
        $listed = $this->investmentAccountIn($json, $this->owner, 'acc-closed');
        $this->assertCount(1, $listed['holdings'], 'with its old set');
        $this->assertSame(Carbon::parse($first->holdings_received_at)->toIso8601ZuluString(), $listed['holdings_received_at'], 'and its old time');
    }

    #[Test]
    public function a_link_whose_only_investment_account_is_closed_is_not_asked_and_has_no_accounts_to_show(): void
    {
        $specs = [
            ['id' => 'acc-closed', 'mask' => '8804', 'type' => 'investment', 'subtype' => 'brokerage'],
            ['id' => 'acc-checking', 'mask' => '7777', 'type' => 'depository', 'subtype' => 'checking'],
        ];
        $response = $this->postItem($this->owner, $this->plaid, $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', $specs));
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');
        $both = [
            PlaidResponses::account('acc-closed', name: 'Fixture Closed Brokerage', mask: '8804', type: 'investment', subtype: 'brokerage', current: 0.0, available: null),
            PlaidResponses::account('acc-checking', name: 'Fixture Checking', mask: '7777'),
        ];
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-only-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $both);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-only-2')], [$both[1]]);
        $this->assertNotNull(DB::table('plaid_accounts')->where('plaid_account_id', 'acc-closed')->value('closed_at'), 'premise: the only investment account is closed');
        $this->bindHoldingsStandIn();

        $this->runInvestmentCheck();

        $this->assertSame([], $this->investmentRequests($this->server), 'no request: the link has no open investment account');
        $block = $this->investmentLinkOf($this->owner, $itemId)['investments'];
        $this->assertSame('not_applicable', $block['state'], 'the screen says there is nothing to check');
        $this->assertSame([], $this->listInvestments($this->owner, allowEmpty: true)['data'], 'and nothing to list');
    }
}
