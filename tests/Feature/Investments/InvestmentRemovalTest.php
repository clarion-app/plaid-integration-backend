<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\Artisan;
use ClarionApp\PlaidIntegration\Sync\InvestmentStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Removal and investment data: a link removed with its data soft-deletes its
 * investment accounts, receipts and transactions through the models (each
 * published as a delete) and every security of the owner that no remaining
 * row refers to, and keeps a security another link of the same owner still
 * holds or traded; a link removed with its data kept serves the rows labelled
 * as no longer updated and is never asked again; a security removed with a
 * link is restored by the next holding or transaction that refers to it. The
 * checks are the real `plaid:check-investments`; every removal is a DELETE
 * over the HTTP kernel run by the queue worker, and the in-flight cases make
 * it from inside the transport while Plaid is answering.
 *
 * Owner links: "a" holds sec-only-a and sec-shared and traded sec-only-a;
 * "b" holds sec-shared and traded sec-b-trade. Another user's "c" holds
 * sec-shared too, under their own description.
 */
class InvestmentRemovalTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private User $other;
    private ScriptedPlaidTransport $plaid;

    /** @var array<string, string> key => link id */
    private array $links = [];

    /** @var array<string, list<array{0: string, 1: float}>> link key => [security, quantity] of its brokerage */
    private array $held = [];

    /** @var array<string, list<array{0: string, 1: string}>> link key => [transaction id, security] it traded */
    private array $traded = [];

    /** @var ?\Closure(string): void called with the link key when its holdings are asked */
    private ?\Closure $onHoldings = null;

    /** @var ?\Closure(string): void called with the link key when its transactions are asked */
    private ?\Closure $onTransactions = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->sentinelCredentials($this->other);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());
        $this->links['a'] = $this->linkInvestmentsLink($this->owner, $this->plaid, 'a');
        $this->links['b'] = $this->linkInvestmentsLink($this->owner, $this->plaid, 'b');
        $this->links['c'] = $this->linkInvestmentsLink($this->other, $this->plaid, 'c');
        $this->recordInvestmentConsent(array_values($this->links));

        $this->held = ['a' => [['sec-only-a', 1.0], ['sec-shared', 2.0]], 'b' => [['sec-shared', 3.0]], 'c' => [['sec-shared', 4.0]]];
        $this->traded = ['a' => [['itx-a1', 'sec-only-a']], 'b' => [['itx-b1', 'sec-b-trade']], 'c' => [['itx-c1', 'sec-shared']]];
        $this->answerWhatEachLinkHolds();
    }

    private function describe(string $securityId, string $key): array
    {
        $names = ['sec-only-a' => 'Only A Fund', 'sec-shared' => $key === 'c' ? 'Other Description Fund' : 'Shared Fund', 'sec-b-trade' => 'B Traded Fund', 'sec-p-only' => 'Only P Fund', 'sec-pq-shared' => 'P And Q Fund', 'sec-q-trade' => 'Q Traded Fund', 'sec-d-only' => 'D Fund'];

        return PlaidResponses::investmentSecurity($securityId, ['name' => $names[$securityId], 'ticker_symbol' => strtoupper(substr($securityId, 4, 6))]);
    }

    private function answerWhatEachLinkHolds(): void
    {
        $this->plaid->routeAlways(self::HOLDINGS_PATH, function ($request) {
            $this->investmentRequestLog[] = ['path' => self::HOLDINGS_PATH, 'at' => Carbon::now()->getTimestamp()];
            $key = $this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $account = 'acc-'.$key.'-brokerage';
            if ($this->onHoldings !== null) {
                ($this->onHoldings)($key);
            }
            $holdings = array_map(
                fn (array $h) => PlaidResponses::investmentHolding($account, $h[0], ['quantity' => $h[1], 'institution_price' => 10.0, 'institution_value' => $h[1] * 10.0, 'cost_basis' => $h[1] * 8.0]),
                $this->held[$key],
            );

            return PlaidResponses::investmentHoldings(
                [PlaidResponses::account($account, name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                $holdings,
                array_map(fn (array $h) => $this->describe($h[0], $key), $this->held[$key]),
            );
        });
        $this->answerInvestmentTransactions($this->plaid, function (array $body) {
            $key = $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));
            $account = 'acc-'.$key.'-brokerage';
            if ($this->onTransactions !== null) {
                ($this->onTransactions)($key);
            }
            $rows = array_map(
                fn (array $t) => PlaidResponses::investmentTransaction($t[0], $account, $t[1], '2026-12-01'),
                $this->traded[$key],
            );
            $securities = array_values(array_unique(array_merge(array_column($this->traded[$key], 1), array_column($this->held[$key], 0))));

            return PlaidResponses::investmentTransactions(
                $rows,
                count($rows),
                [PlaidResponses::account($account, name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                array_map(fn (string $id) => $this->describe($id, $key), $securities),
            );
        });
    }

    private function securityId(User $user, string $plaidSecurityId): string
    {
        return DeterministicId::security((string) $user->id, $plaidSecurityId);
    }

    /** The owner's securities by Plaid id, each row asserted to exist, with whether it is soft-deleted. */
    private function securityStates(User $user): array
    {
        $rows = DB::table('plaid_securities')->where('user_id', (string) $user->id)->get();
        $this->assertGreaterThan(0, $rows->count(), 'securityStates: the user has securities');

        return $rows->mapWithKeys(fn ($row) => [$row->plaid_security_id => $row->deleted_at !== null])->all();
    }

    /** @return array<string, array{live: int, trashed: int}> */
    private function investmentRowsOf(string $itemId): array
    {
        $counts = [];
        foreach (['plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions'] as $table) {
            $counts[$table] = [
                'live'    => DB::table($table)->where('plaid_item_id', $itemId)->whereNull('deleted_at')->count(),
                'trashed' => DB::table($table)->where('plaid_item_id', $itemId)->whereNotNull('deleted_at')->count(),
            ];
        }

        return $counts;
    }

    /** All three links asked once, and their rows stored. */
    private function checkEveryLink(): void
    {
        $this->runInvestmentCheck();
        $this->assertCount(3, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: the three links were asked');
        foreach ($this->links as $key => $id) {
            $rows = $this->investmentRowsOf($id);
            $this->assertSame([1, 1, 1], [$rows['plaid_investment_accounts']['live'], $rows['plaid_investment_receipts']['live'], $rows['plaid_investment_transactions']['live']], "premise: link {$key} stored its account, receipt and one transaction");
        }
    }

    private function remove(string $key, bool $keepData, ?User $as = null, ?string $id = null): void
    {
        $user = $as ?? ($key === 'c' ? $this->other : $this->owner);
        $this->actingAs($user, 'api')->deleteJson($this->api('/items/'.($id ?? $this->links[$key]).'?keep_data='.($keepData ? 'true' : 'false')))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /** @return list<string> the ids of the rows of $stream published as a delete */
    private function deletesPublished(RecordingMultiChain $bridge, string $stream): array
    {
        $ids = [];
        foreach ($bridge->payloadsFor($stream) as $entry) {
            if (($entry['tableData']['deleted_at'] ?? null) !== null) {
                $ids[] = (string) $entry['tableData']['id'];
            }
        }
        sort($ids);

        return $ids;
    }

    #[Test]
    public function removing_with_the_data_soft_deletes_the_links_investment_rows_and_only_the_securities_nothing_else_refers_to_and_publishes_each_delete_once(): void
    {
        $this->checkEveryLink();
        $this->assertSame(['sec-b-trade' => false, 'sec-only-a' => false, 'sec-shared' => false], $this->sorted($this->securityStates($this->owner)), 'premise: three securities of the owner');
        $this->assertSame(['sec-shared' => false], $this->securityStates($this->other), 'premise: the other user holds the same Plaid security');
        $aRows = [
            'plaid_investment_accounts'     => DB::table('plaid_investment_accounts')->where('plaid_item_id', $this->links['a'])->pluck('id')->all(),
            'plaid_investment_receipts'     => DB::table('plaid_investment_receipts')->where('plaid_item_id', $this->links['a'])->pluck('id')->all(),
            'plaid_investment_transactions' => DB::table('plaid_investment_transactions')->where('plaid_item_id', $this->links['a'])->pluck('id')->all(),
        ];
        $bridge = $this->enableRecordingBridge();
        $bridge->reset();

        $this->remove('a', keepData: false);

        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->links['a'])->trashed(), 'the link is gone');
        foreach ($aRows as $table => $ids) {
            $this->assertCount(1, $ids, "premise: {$table} had one row");
            $rows = $this->investmentRowsOf($this->links['a'])[$table];
            $this->assertSame([0, 1], [$rows['live'], $rows['trashed']], "{$table}: soft-deleted, not removed");
            sort($ids);
            $this->assertSame($ids, $this->deletesPublished($bridge, $table), "{$table}: each row published as a delete exactly once");
        }

        $this->assertSame(['sec-b-trade' => false, 'sec-only-a' => true, 'sec-shared' => false], $this->sorted($this->securityStates($this->owner)), 'only the security nothing refers to any more is deleted: the shared one is still held by b, the other still traded by b');
        $this->assertSame([$this->securityId($this->owner, 'sec-only-a')], $this->deletesPublished($bridge, 'plaid_securities'), 'and its delete is published once');
        $this->assertSame(['sec-shared' => false], $this->securityStates($this->other), 'another owner\'s security of the same Plaid id is untouched');
        $this->assertSame('Other Description Fund', DB::table('plaid_securities')->where('user_id', (string) $this->other->id)->value('name'));

        $rowsOfB = $this->investmentRowsOf($this->links['b']);
        $this->assertSame([1, 1, 1], [$rowsOfB['plaid_investment_accounts']['live'], $rowsOfB['plaid_investment_receipts']['live'], $rowsOfB['plaid_investment_transactions']['live']], 'link b keeps all it had');
        $this->assertSame(0, $rowsOfB['plaid_investment_accounts']['trashed'] + $rowsOfB['plaid_investment_transactions']['trashed']);

        $listed = $this->listInvestments($this->owner);
        $this->assertSame([$this->links['b']], array_column($listed['data'], 'item_id'), 'only b\'s account is listed');
        $this->assertSame('Shared Fund', $listed['data'][0]['holdings'][0]['security']['name']);
        $this->assertStringNotContainsString('Only A Fund', json_encode($listed));
        $this->assertSame([$this->links['b']], array_column($listed['links'], 'item_id'));
    }

    /** Sort by key so a comparison does not depend on the order the rows come back in. */
    private function sorted(array $byKey): array
    {
        ksort($byKey);

        return $byKey;
    }

    #[Test]
    public function removing_the_last_link_that_refers_to_a_security_deletes_it_and_a_security_nothing_ever_referred_to_is_deleted_too(): void
    {
        $this->checkEveryLink();
        DB::table('plaid_securities')->insert([
            'id' => $this->securityId($this->owner, 'sec-orphan'), 'user_id' => (string) $this->owner->id, 'plaid_security_id' => 'sec-orphan',
            'name' => 'Orphan', 'ticker_symbol' => 'ORPH', 'type' => 'etf', 'currency_code' => 'USD', 'currency_is_official' => 1,
            'described_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        $this->remove('a', keepData: false);
        $this->remove('b', keepData: false);

        $this->assertSame(['sec-b-trade' => true, 'sec-only-a' => true, 'sec-orphan' => true, 'sec-shared' => true], $this->sorted($this->securityStates($this->owner)), 'with no link left, none of the owner\'s securities is referred to');
        $this->assertSame(['sec-shared' => false], $this->securityStates($this->other), 'the other user is untouched');
        $this->assertSame([], $this->listInvestments($this->owner, allowEmpty: true)['data']);
    }

    #[Test]
    public function removing_and_keeping_the_data_serves_it_labelled_as_no_longer_updated_deletes_and_restores_nothing_and_never_asks_again(): void
    {
        $this->checkEveryLink();
        $before = $this->listInvestments($this->owner);
        $accountA = DeterministicId::account((string) $this->owner->id, 'acc-a-brokerage');
        $held = $this->investmentAccountIn($before, $this->owner, 'acc-a-brokerage')['holdings'];
        $this->assertCount(2, $held, 'premise: a holds two positions');
        $bridge = $this->enableRecordingBridge();
        $bridge->reset();
        $securitiesBefore = DB::table('plaid_securities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->remove('a', keepData: true);

        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $this->links['a'])->sole()->status, 'premise: the removal finished');
        $rows = $this->investmentRowsOf($this->links['a']);
        $this->assertSame([[1, 0], [1, 0], [1, 0]], array_values(array_map(fn (array $r) => [$r['live'], $r['trashed']], $rows)), 'no investment row was deleted');
        $this->assertSame($securitiesBefore, DB::table('plaid_securities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'no security was deleted or touched');
        foreach (['plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions', 'plaid_securities'] as $stream) {
            $this->assertSame([], $bridge->payloadsFor($stream), "{$stream}: nothing published by the removal");
        }

        $after = $this->listInvestments($this->owner);
        $account = $this->investmentAccountIn($after, $this->owner, 'acc-a-brokerage');
        $this->assertSame($accountA, $account['id']);
        $this->assertTrue($account['link_removed'], 'the account says its link was removed');
        $this->assertSame($held, $account['holdings'], 'with the holdings it had');
        $link = collect($after['links'])->firstWhere('item_id', $this->links['a']);
        $this->assertNotNull($link, 'the link is listed');
        $this->assertSame(InvestmentStatus::STATE_REMOVED, $link['state']);
        $this->assertSame(InvestmentStatus::REMOVED_MESSAGE, $link['message'], 'the removed sentence');
        $this->assertFalse($link['consent_offered']);
        $this->assertNull($link['next_check_at'], 'no further check is promised');
        $transactions = $this->listInvestmentTransactions($this->owner, $accountA);
        $this->assertSame([DeterministicId::investmentTransaction((string) $this->owner->id, 'itx-a1')], array_column($transactions['data'], 'id'), 'and its transaction');

        $asked = count($this->investmentRequests($this->plaid, self::HOLDINGS_PATH));
        for ($i = 0; $i < 3; $i++) {
            $this->travel(12)->hours();
            $this->runInvestmentCheck();
            $this->runHealthCheck();
        }
        $tokens = array_count_values($this->investmentRequestTokens($this->plaid));
        $this->assertGreaterThan(1, $tokens[$this->accessTokenFor('b')] ?? 0, 'premise: the other link was asked again over those days');
        $this->assertSame(1, $tokens[$this->accessTokenFor('a')] ?? 0, 'the removed link was asked once, before the removal, and never again');
        $this->assertSame(0, count(array_filter($this->plaid->bodiesFor('/item/get'), fn (array $body) => ($body['access_token'] ?? null) === $this->accessTokenFor('a'))), 'nor any request on its token');
        $this->assertGreaterThan($asked, count($this->investmentRequests($this->plaid, self::HOLDINGS_PATH)), 'premise: the others were asked');
    }

    #[Test]
    public function a_removal_that_finishes_while_plaid_answers_the_holdings_stops_the_record_and_writes_nothing_for_the_link(): void
    {
        $during = [];
        $this->onHoldings = function (string $key) use (&$during): void {
            if ($key === 'a' && $during === []) {
                $during[] = $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['a'].'?keep_data=false'))->getStatusCode();
                $this->workQueueOnce();
            }
        };

        $this->runInvestmentCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the holdings request was in flight');
        $this->assertCount(3, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: all three were asked');
        $this->assertNoFailedJobs();
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->links['a'])->trashed(), 'the removal went through');
        $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $this->links['a'])->first();
        $this->assertNotNull($check, 'the link has its check row');
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome], 'the late record was stopped');
        foreach (['plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions'] as $table) {
            $this->assertSame(0, DB::table($table)->where('plaid_item_id', $this->links['a'])->count(), "{$table}: nothing was written for the removed link, not even a trashed row");
        }
        $this->assertArrayNotHasKey('sec-only-a', $this->securityStates($this->owner), 'and the security only it held was never stored');
        $this->assertCount(0, array_filter($this->investmentRequestTokens($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH), fn (string $t) => $t === $this->accessTokenFor('a')), 'its transactions were never asked');
    }

    #[Test]
    public function a_removal_with_the_data_that_finishes_while_plaid_answers_a_page_deletes_what_the_holdings_stored_and_the_page_writes_nothing(): void
    {
        $during = [];
        $this->onTransactions = function (string $key) use (&$during): void {
            if ($key === 'a' && $during === []) {
                $during[] = $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['a'].'?keep_data=false'))->getStatusCode();
                $this->workQueueOnce();
            }
        };

        $this->runInvestmentCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the page was in flight');
        $this->assertNoFailedJobs();
        $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $this->links['a'])->first();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome], 'the page was stopped');
        $rows = $this->investmentRowsOf($this->links['a']);
        $this->assertSame([0, 0], [$rows['plaid_investment_transactions']['live'], $rows['plaid_investment_transactions']['trashed']], 'the page wrote no transaction');
        $this->assertSame([0, 1], [$rows['plaid_investment_accounts']['live'], $rows['plaid_investment_accounts']['trashed']], 'the holdings it stored before are soft-deleted by the removal');
        $this->assertSame([0, 1], [$rows['plaid_investment_receipts']['live'], $rows['plaid_investment_receipts']['trashed']], 'and so is the receipt');
        $this->assertTrue($this->securityStates($this->owner)['sec-only-a'], 'and the security only the link held is deleted with it');
    }

    // ---- a security removed with a link comes back when something refers to it again (U8) ----

    public static function whatRefersAgain(): array
    {
        return ['a holding' => ['holding'], 'a page transaction' => ['transaction']];
    }

    #[DataProvider('whatRefersAgain')]
    #[Test]
    public function a_security_deleted_with_a_link_is_restored_once_with_its_id_by_the_next_holding_or_page_transaction_that_refers_to_it(string $via): void
    {
        $this->checkEveryLink();
        $this->remove('a', keepData: false);
        $id = $this->securityId($this->owner, 'sec-only-a');
        $this->assertTrue($this->securityStates($this->owner)['sec-only-a'], 'premise: the removal deleted it');
        $this->assertSame(1, DB::table('plaid_securities')->where('id', $id)->whereNotNull('deleted_at')->count());

        if ($via === 'holding') {
            $this->held['b'][] = ['sec-only-a', 5.0];
        } else {
            $this->traded['b'][] = ['itx-b2', 'sec-only-a'];
        }
        $bridge = $this->enableRecordingBridge();
        $bridge->reset();
        $this->travel(25)->hours();

        $this->runInvestmentCheck();

        $row = DB::table('plaid_securities')->where('id', $id)->first();
        $this->assertNotNull($row, 'the same row');
        $this->assertNull($row->deleted_at, 'it is restored');
        $this->assertSame('Only A Fund', $row->name);
        $published = array_values(array_filter($bridge->payloadsFor('plaid_securities'), fn (array $e) => $e['tableData']['id'] === $id));
        $this->assertCount(1, $published, 'one publish for it, the restore');
        $this->assertNull($published[0]['tableData']['deleted_at']);
        $names = [];
        $listed = $this->listInvestments($this->owner);
        foreach ($listed['data'][0]['holdings'] as $holding) {
            $names[] = $holding['security']['name'] ?? null;
        }
        if ($via === 'holding') {
            $this->assertContains('Only A Fund', $names, 'GET /investments shows its name on the holding');
        } else {
            $transactions = $this->listInvestmentTransactions($this->owner, DeterministicId::account((string) $this->owner->id, 'acc-b-brokerage'));
            $this->assertContains('Only A Fund', array_map(fn (array $t) => $t['security']['name'] ?? null, $transactions['data']), 'the transaction shows its name');
        }
        $this->assertSame(['sec-b-trade' => false, 'sec-only-a' => false, 'sec-shared' => false], $this->sorted($this->securityStates($this->owner)));
    }

    // ---- removal journeys on links made before the feature and then consented ----

    /**
     * Links made through POST /items and its queued download, put in the state
     * a link made before the feature is in, and given investments through the
     * real consent endpoints (the token and the confirmation come from the
     * stand-in through the real client). Returns the link ids by key.
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    private function consentedJourneyLinks(User $user, array $keys): array
    {
        $ids = [];
        foreach ($keys as $key) {
            $ids[$key] = $this->linkInvestmentsLink($user, $this->plaid, $key);
            $this->predateInvestments($ids[$key], allowEmpty: true);
            $this->assertSame('transactions', DB::table('plaid_items')->where('id', $ids[$key])->value('consented_products'), 'premise: link '.$key.' predates the product');
        }
        $server = $this->startPlaidStandIn();
        foreach ($keys as $key) {
            $server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-journey-'.$key)['body']]);
            $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['investments', 'transactions']]);
        }
        $server->bind($this->app);
        foreach ($keys as $key) {
            $this->assertSame('granted', $this->completeConsent($user, $ids[$key], 'investments')->json('consent.outcome'), 'premise: link '.$key.' consented through the steps');
        }
        $this->plaid->bind($this->app);

        return $ids;
    }

    #[Test]
    public function a_consented_link_removed_with_its_data_while_plaid_answers_a_transactions_page_writes_nothing_after_the_removal_and_leaves_the_other_links_security_live(): void
    {
        $this->held['p'] = [['sec-p-only', 1.0], ['sec-pq-shared', 2.0]];
        $this->held['q'] = [['sec-pq-shared', 3.0]];
        $this->traded['p'] = [['itx-p1', 'sec-p-only']];
        $this->traded['q'] = [['itx-q1', 'sec-q-trade']];
        $ids = $this->consentedJourneyLinks($this->owner, ['p', 'q']);
        $during = [];
        $this->onTransactions = function (string $key) use (&$during, $ids): void {
            if ($key === 'p' && $during === []) {
                $during[] = $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$ids['p'].'?keep_data=false'))->getStatusCode();
                $this->workQueueOnce();
            }
        };

        $this->runInvestmentCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the page was in flight');
        $this->assertNoFailedJobs();
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($ids['p'])->trashed(), 'the removal went through');
        $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $ids['p'])->first();
        $this->assertNotNull($check, 'premise: the link has its check row');
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome], 'the page was stopped');
        $rows = $this->investmentRowsOf($ids['p']);
        $this->assertSame([0, 0], [$rows['plaid_investment_transactions']['live'], $rows['plaid_investment_transactions']['trashed']], 'the page wrote no transaction');
        $this->assertSame(0, $rows['plaid_investment_accounts']['live'] + $rows['plaid_investment_receipts']['live'], 'no live account or receipt row of the removed link');
        $states = $this->securityStates($this->owner);
        $this->assertTrue($states['sec-p-only'], 'the security only the removed link held is deleted');
        $listed = $this->listInvestments($this->owner);
        $this->assertContains($ids['q'], array_column($listed['data'], 'item_id'), 'the other link is listed');
        $this->assertNotContains($ids['p'], array_column($listed['data'], 'item_id'), 'and the removed one is not');
        $this->assertStringNotContainsString('Only P Fund', json_encode($listed));
        $viaQ = $this->investmentAccountIn($listed, $this->owner, 'acc-q-brokerage');
        $this->assertSame(['P And Q Fund'], array_column(array_column($viaQ['holdings'], 'security'), 'name'), 'the other link still shows the security it shares');
        $this->assertFalse($states['sec-pq-shared'], 'and that security is live');
    }

    #[Test]
    public function a_consented_link_removed_with_its_data_while_another_link_of_the_owner_that_shares_a_security_is_being_recorded_leaves_the_shared_security_live_and_shown(): void
    {
        $this->held['p'] = [['sec-p-only', 1.0], ['sec-pq-shared', 2.0]];
        $this->held['q'] = [['sec-pq-shared', 3.0]];
        $this->traded['p'] = [['itx-p1', 'sec-p-only']];
        $this->traded['q'] = [['itx-q1', 'sec-q-trade']];
        $ids = $this->consentedJourneyLinks($this->owner, ['p', 'q']);
        $this->runInvestmentCheck();
        $this->assertSame(['sec-p-only' => false, 'sec-pq-shared' => false, 'sec-q-trade' => false], array_intersect_key($this->sorted($this->securityStates($this->owner)), array_flip(['sec-p-only', 'sec-pq-shared', 'sec-q-trade'])), 'premise: the three securities are stored');

        $this->travel(25)->hours();
        $during = [];
        $atRemoval = null;
        $this->onHoldings = function (string $key) use (&$during, &$atRemoval, $ids): void {
            if ($key === 'q' && $during === []) {
                $during[] = $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$ids['p'].'?keep_data=false'))->getStatusCode();
                $this->workQueueOnce();
                // Read at once, before q's own record could put anything back.
                $atRemoval = $this->listInvestments($this->owner);
            }
        };
        $this->runInvestmentCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while q\'s holdings were in flight');
        $this->assertNotNull($atRemoval, 'premise: the owner read their investments the moment the removal finished');
        $this->assertSame(['P And Q Fund'], array_column(array_column($this->investmentAccountIn($atRemoval, $this->owner, 'acc-q-brokerage')['holdings'], 'security'), 'name'), 'at that moment q still shows the security it shares, by name');
        $this->assertNoFailedJobs();
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($ids['p'])->trashed());
        $rows = $this->investmentRowsOf($ids['p']);
        $this->assertSame([0, 0, 0], [$rows['plaid_investment_accounts']['live'], $rows['plaid_investment_receipts']['live'], $rows['plaid_investment_transactions']['live']], 'nothing of the removed link is live');
        $states = $this->securityStates($this->owner);
        $this->assertTrue($states['sec-p-only'], 'the security only the removed link held is deleted');
        $this->assertFalse($states['sec-pq-shared'], 'the shared security is live');
        $this->assertFalse($states['sec-q-trade'], 'and the one the other link traded');
        $listed = $this->listInvestments($this->owner);
        $viaQ = $this->investmentAccountIn($listed, $this->owner, 'acc-q-brokerage');
        $this->assertSame(['P And Q Fund'], array_column(array_column($viaQ['holdings'], 'security'), 'name'), 'it is named on the other link\'s holding');
        $this->assertStringNotContainsString('Only P Fund', json_encode($listed));
    }

    /** @return array<string, array{0: string}> */
    public static function splitRecords(): array
    {
        return ['a transactions page' => ['page'], 'a holdings answer' => ['holdings']];
    }

    /**
     * A large answer is recorded in several record transactions, the
     * securities first. A removal of another link of the same owner that
     * finishes between two of them sees the new securities referred to by
     * nothing yet and deletes them; the later record transaction that writes
     * the holdings or transactions referring to them must bring them back.
     */
    #[Test]
    #[DataProvider('splitRecords')]
    public function a_removal_between_two_record_transactions_of_another_links_answer_never_leaves_a_security_it_refers_to_deleted(string $split): void
    {
        $this->checkEveryLink();
        $this->travel(25)->hours();

        $many = [];
        if ($split === 'page') {
            // 3 securities and 100 rows: the first record transaction writes the
            // securities and 97 rows of sec-b-trade, the second the 3 rows left,
            // two of them the only ones referring to sec-d-only.
            $this->traded['b'] = [];
            for ($i = 1; $i <= 98; $i++) {
                $this->traded['b'][] = ['itx-b-'.$i, 'sec-b-trade'];
            }
            $this->traded['b'][] = ['itx-b-late-1', 'sec-d-only'];
            $this->traded['b'][] = ['itx-b-late-2', 'sec-d-only'];
        } else {
            // 120 new securities: two record transactions of securities, then the holdings.
            for ($i = 1; $i <= 120; $i++) {
                $many[] = 'sec-many-'.$i;
            }
            $this->plaid->routeAlways(self::HOLDINGS_PATH, function ($request) use ($many) {
                $this->investmentRequestLog[] = ['path' => self::HOLDINGS_PATH, 'at' => Carbon::now()->getTimestamp()];
                $key = $this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
                $account = 'acc-'.$key.'-brokerage';
                if ($this->onHoldings !== null) {
                    ($this->onHoldings)($key);
                }
                $held = $key === 'b' ? array_map(fn (string $id) => [$id, 1.0], $many) : $this->held[$key];
                $described = $key === 'b'
                    ? array_map(fn (string $id) => PlaidResponses::investmentSecurity($id, ['name' => 'Many '.$id, 'ticker_symbol' => strtoupper(substr($id, -4))]), $many)
                    : array_map(fn (array $h) => $this->describe($h[0], $key), $held);

                return PlaidResponses::investmentHoldings(
                    [PlaidResponses::account($account, name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                    array_map(fn (array $h) => PlaidResponses::investmentHolding($account, $h[0], ['quantity' => $h[1], 'institution_price' => 10.0, 'institution_value' => $h[1] * 10.0, 'cost_basis' => $h[1] * 8.0]), $held),
                    $described,
                );
            });
        }

        // Armed when Plaid is asked for b's part; fires once, after the first record transaction that follows commits.
        $armed = false;
        $removed = [];
        $arm = function (string $key) use (&$armed): void {
            if ($key === 'b' && $armed === false) {
                $armed = true;
            }
        };
        if ($split === 'page') {
            $this->onTransactions = $arm;
        } else {
            $this->onHoldings = $arm;
        }
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function ($event) use (&$armed, &$removed): void {
            if ($armed !== true || $event->connection->transactionLevel() !== 0) {
                return;
            }
            $armed = 'fired';
            $this->remove('a', keepData: false);
            $removed[] = PlaidItem::withTrashed()->findOrFail($this->links['a'])->trashed();
        });

        $this->runInvestmentCheck();

        $this->assertSame([true], $removed, 'premise: link a was removed with its data between two record transactions of b');
        $states = $this->securityStates($this->owner);
        $this->assertTrue($states['sec-only-a'], 'premise: the removal deleted the security only a referred to');
        $this->assertNoFailedJobs();

        if ($split === 'page') {
            $this->assertSame(101, DB::table('plaid_investment_transactions')->where('plaid_item_id', $this->links['b'])->whereNull('deleted_at')->count(), 'premise: every row of b is stored (the 100 of this page and the one of the first check)');
            $this->assertFalse($states['sec-d-only'], 'the security b\'s later rows refer to is live');
            $account = (string) DB::table('plaid_accounts')->where('plaid_item_id', $this->links['b'])->where('type', 'investment')->value('id');
            $rows = $this->listInvestmentTransactions($this->owner, $account, ['per_page' => 100])['data'];
            $late = array_values(array_filter($rows, fn (array $row) => ($row['security']['name'] ?? null) === 'D Fund'));
            $this->assertCount(2, $late, 'and both rows are shown with it');
        } else {
            $deleted = array_keys(array_filter(array_intersect_key($states, array_flip($many))));
            $this->assertCount(120, array_intersect_key($states, array_flip($many)), 'premise: the 120 securities are stored');
            $this->assertSame([], $deleted, 'no security b\'s holdings refer to is deleted');
            $viaB = $this->investmentAccountIn($this->listInvestments($this->owner), $this->owner, 'acc-b-brokerage');
            $this->assertCount(120, $viaB['holdings'], 'premise: b holds the 120');
            $this->assertSame([], array_keys(array_filter($viaB['holdings'], fn (array $h) => $h['security'] === null)), 'every holding is shown with its security');
        }
    }

    private function applyBlock(string $raw): void
    {
        $block = ['vout' => [['items' => [['data' => bin2hex($raw)]]]]];
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]));
    }

    #[Test]
    public function a_consented_link_removed_with_its_data_kept_is_shown_to_a_peer_as_no_longer_updated_with_the_same_holdings_and_the_peer_asks_nobody(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $bridge = $this->enableRecordingBridge();
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $this->held['d'] = [['sec-d-only', 4.0]];
        $this->traded['d'] = [['itx-d1', 'sec-d-only']];
        $ids = $this->consentedJourneyLinks($user, ['d']);
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->listInvestmentsOf($user), 'premise: node A shows the account');
        $this->remove('d', keepData: true, as: $user, id: $ids['d']);
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $ids['d'])->sole()->status, 'premise: the removal finished');
        $nodeA = $this->listInvestments($user);
        $account = $this->investmentAccountIn($nodeA, $user, 'acc-d-brokerage');
        $this->assertTrue($account['link_removed'], 'premise: node A labels it removed');
        $this->assertNotEmpty($account['holdings'], 'premise: and keeps its positions');
        $transactions = $this->listInvestmentTransactions($user, $account['id']);
        $published = $bridge->published;
        $this->assertNotEmpty($published, 'premise: the bridge recorded what node A wrote');

        foreach (DB::select("select name from sqlite_master where type = 'table' and name like 'plaid\\_%' escape '\\'") as $table) {
            DB::table($table->name)->delete();
        }
        DB::table('jobs')->delete();
        $this->plaid = $this->scriptPlaid();
        foreach ($published as $entry) {
            $this->applyBlock($entry['raw']);
        }

        $peer = $this->listInvestments($user);
        $this->assertSame($nodeA['data'], $peer['data'], 'the peer shows the same account, holdings, securities and times');
        $this->assertSame($transactions['data'], $this->listInvestmentTransactions($user, $account['id'])['data'], 'and the same transactions');
        $link = collect($peer['links'])->firstWhere('item_id', $ids['d']);
        $this->assertNotNull($link, 'the link is listed');
        $this->assertSame(InvestmentStatus::STATE_REMOVED, $link['state'], 'as removed');
        $this->assertSame(InvestmentStatus::REMOVED_MESSAGE, $link['message']);
        $this->assertFalse($link['consent_offered']);
        $this->assertSame(0, $this->runInvestmentCheck());
        $this->assertSame(0, $this->plaid->requestCount(), 'the peer asked Plaid for nothing');
        $this->assertSame(0, DB::table('plaid_investment_checks')->count() + DB::table('plaid_consent_steps')->count(), 'and wrote no per-node row');
    }

    /** @return list<array> the owner's listed investment accounts */
    private function listInvestmentsOf(User $user): array
    {
        return $this->listInvestments($user)['data'];
    }
}
