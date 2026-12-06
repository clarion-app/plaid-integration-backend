<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What a second check does with what the first one stored, from a link made
 * through POST /items: nothing, when nothing changed at Plaid; one row in
 * place, when one value did. Plaid's answers are scripted at the HTTP
 * transport (the same security described the same way in the holdings answer
 * and in the transactions answer, as Plaid describes it), the command is the
 * real `plaid:check-investments` and the bridge records what is published.
 */
class InvestmentIdempotenceTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';

    private const TODAY = '2026-12-06';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private RecordingMultiChain $bridge;

    /** @var list<array> Plaid's investment transactions at this moment */
    private array $entries = [];

    /** @var array<string, mixed> how Plaid describes sec-fund at this moment */
    private array $fund = ['name' => 'Fixture Index Fund', 'ticker_symbol' => 'FIXF', 'type' => 'etf'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->bridge = $this->enableRecordingBridge();
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** The link, consent recorded, five entries and the holdings answered; nothing checked yet. */
    private function linkWithFiveEntries(): string
    {
        $itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->entries = [
            PlaidResponses::investmentTransaction('itx-a', 'acc-brokerage', 'sec-fund', self::TODAY, ['amount' => 252.5, 'fees' => 0.5, 'price' => 101.0]),
            PlaidResponses::investmentTransaction('itx-b', 'acc-brokerage', 'sec-fund', '2026-12-05', ['amount' => 100.0]),
            PlaidResponses::investmentTransaction('itx-c', 'acc-brokerage', 'sec-cash', '2026-12-04', ['type' => 'cash', 'subtype' => 'dividend', 'amount' => -12.25, 'quantity' => 12.25, 'price' => 1.0]),
            PlaidResponses::investmentTransaction('itx-d', 'acc-401k', 'sec-fund', '2026-12-03'),
            PlaidResponses::investmentTransaction('itx-e', 'acc-401k', null, '2026-12-02', ['type' => 'fee', 'subtype' => 'management fee', 'amount' => 3.0, 'quantity' => null, 'price' => null]),
        ];
        $this->answerWhatPlaidSays();

        return $itemId;
    }

    /** Both answers describe the securities as $this->fund and $this->entries say. */
    private function answerWhatPlaidSays(): void
    {
        $holdings = $this->fullHoldingsAnswer();
        $holdings['body']['securities'][0] = PlaidResponses::investmentSecurity('sec-fund', $this->fund);
        $this->answerHoldings($this->plaid, $holdings);
        $this->answerInvestmentEntries(
            $this->plaid,
            fn () => $this->entries,
            fn () => [
                PlaidResponses::investmentSecurity('sec-fund', $this->fund),
                PlaidResponses::investmentSecurity('sec-cash', ['name' => 'U S Dollar', 'ticker_symbol' => 'CUR:USD', 'type' => 'cash']),
            ],
        );
    }

    private function nextDay(): void
    {
        $this->travelTo(Carbon::now()->addDay());
    }

    /** @return array<string, int> publishes per stream since the last reset, only the streams a check could touch */
    private function publishes(): array
    {
        $count = [];
        foreach (['plaid_investment_transactions', 'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts'] as $stream) {
            $count[$stream] = count($this->bridge->payloadsFor($stream));
        }

        return $count;
    }

    private function row(string $table, string $column, string $value): array
    {
        $row = DB::table($table)->where($column, $value)->first();
        $this->assertNotNull($row, "premise: {$table} has a row with {$column} = {$value}");

        return (array) $row;
    }

    #[Test]
    public function a_second_check_with_nothing_changed_at_plaid_saves_and_publishes_no_transaction_security_or_holdings_row(): void
    {
        $this->linkWithFiveEntries();
        $this->runInvestmentCheck();
        $this->assertCount(5, DB::table('plaid_investment_transactions')->get(), 'premise: five transactions stored');
        $first = $this->publishes();
        $this->assertGreaterThan(0, $first['plaid_investment_transactions'], 'premise: the first check published them');
        $this->assertGreaterThan(0, $first['plaid_securities']);
        $this->assertGreaterThan(0, $first['plaid_investment_accounts']);
        $stamps = [
            'transactions' => DB::table('plaid_investment_transactions')->orderBy('id')->pluck('updated_at', 'id')->all(),
            'securities'   => DB::table('plaid_securities')->orderBy('id')->get(['id', 'updated_at', 'described_at'])->map(fn ($r) => (array) $r)->all(),
            'accounts'     => DB::table('plaid_investment_accounts')->orderBy('id')->pluck('updated_at', 'id')->all(),
        ];
        $this->assertNotEmpty($stamps['securities'], 'premise: securities are stored');
        $this->assertNotEmpty(array_filter(array_column($stamps['securities'], 'described_at')), 'premise: securities carry a described_at');
        $this->bridge->reset();
        $requests = count($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH));
        $this->assertGreaterThan(0, $requests, 'premise: the first check read the transactions');

        $this->nextDay();
        $this->runInvestmentCheck();

        $this->assertGreaterThan($requests, count($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH)), 'premise: the second check read them again');
        $after = $this->publishes();
        $this->assertSame(0, $after['plaid_investment_transactions'], 'no transaction published');
        $this->assertSame(0, $after['plaid_securities'], 'no security published');
        $this->assertSame(0, $after['plaid_investment_accounts'], 'no holdings row published');
        $this->assertGreaterThan(0, $after['plaid_investment_receipts'], 'only the receipt rows carry the new times');
        $this->assertSame($stamps['transactions'], DB::table('plaid_investment_transactions')->orderBy('id')->pluck('updated_at', 'id')->all(), 'no transaction saved');
        $this->assertSame($stamps['securities'], DB::table('plaid_securities')->orderBy('id')->get(['id', 'updated_at', 'described_at'])->map(fn ($r) => (array) $r)->all(), 'no security saved, described_at unchanged');
        $this->assertSame($stamps['accounts'], DB::table('plaid_investment_accounts')->orderBy('id')->pluck('updated_at', 'id')->all(), 'no holdings row saved');
    }

    #[Test]
    public function a_changed_amount_or_fee_updates_the_row_in_place_and_a_value_plaid_no_longer_gives_becomes_null(): void
    {
        $this->linkWithFiveEntries();
        $this->runInvestmentCheck();
        $before = $this->row('plaid_investment_transactions', 'plaid_investment_transaction_id', 'itx-a');
        $model = PlaidInvestmentTransaction::find($before['id']);
        $this->assertNotNull($model, 'premise: the row reads back through its model');
        $this->assertSame(['252.500000', '0.500000', '101.0000000000'], [$model->amount, $model->fees, $model->price]);
        $others = DB::table('plaid_investment_transactions')->where('plaid_investment_transaction_id', '<>', 'itx-a')->orderBy('id')->pluck('updated_at', 'id')->all();
        $this->assertCount(4, $others, 'premise: four other rows');
        $this->bridge->reset();

        $this->entries[0] = PlaidResponses::investmentTransaction('itx-a', 'acc-brokerage', 'sec-fund', self::TODAY, ['amount' => 300.25, 'fees' => 1.5, 'price' => null]);
        $this->nextDay();
        $this->runInvestmentCheck();

        $after = $this->row('plaid_investment_transactions', 'plaid_investment_transaction_id', 'itx-a');
        $this->assertSame($before['id'], $after['id'], 'the same row, in place');
        $this->assertSame(DeterministicId::investmentTransaction((string) $this->owner->id, 'itx-a'), $after['id']);
        $changed = PlaidInvestmentTransaction::find($after['id']);
        $this->assertNotNull($changed, 'premise: the row reads back through its model');
        $this->assertSame('300.250000', $changed->amount, 'the changed amount');
        $this->assertSame('1.500000', $changed->fees, 'the changed fee');
        $this->assertArrayHasKey('price', $after);
        $this->assertNull($after['price'], 'a value Plaid no longer gives is null');
        $this->assertCount(5, DB::table('plaid_investment_transactions')->get(), 'no new row');
        $this->assertSame($others, DB::table('plaid_investment_transactions')->where('plaid_investment_transaction_id', '<>', 'itx-a')->orderBy('id')->pluck('updated_at', 'id')->all(), 'the other four were not saved');
        $published = $this->bridge->payloadsFor('plaid_investment_transactions');
        $this->assertCount(1, $published, 'one publish, for the changed row');
        $this->assertSame($before['id'], $published[0]['tableData']['id']);
        $this->assertSame(0, $this->publishes()['plaid_securities'], 'no security published');
    }

    #[Test]
    public function a_security_that_changed_is_updated_once_and_every_holding_and_transaction_of_it_shows_the_new_values(): void
    {
        $this->linkWithFiveEntries();
        $this->runInvestmentCheck();
        $fundId = DeterministicId::security((string) $this->owner->id, 'sec-fund');
        $cashId = DeterministicId::security((string) $this->owner->id, 'sec-cash');
        $before = $this->row('plaid_securities', 'id', $fundId);
        $cash = $this->row('plaid_securities', 'id', $cashId);
        $this->bridge->reset();

        $this->fund = ['name' => 'Renamed Index Fund', 'ticker_symbol' => 'RIF', 'type' => 'equity'];
        $this->answerWhatPlaidSays();
        $this->travelTo(Carbon::now()->addDays(2));
        $this->runInvestmentCheck();

        $after = $this->row('plaid_securities', 'id', $fundId);
        $this->assertSame(['Renamed Index Fund', 'RIF', 'equity'], [$after['name'], $after['ticker_symbol'], $after['type']]);
        $this->assertNotSame($before['described_at'], $after['described_at'], 'described_at moved with the description');
        $this->assertSame($cash['described_at'], $this->row('plaid_securities', 'id', $cashId)['described_at'], 'the other security is untouched');
        $published = $this->bridge->payloadsFor('plaid_securities');
        $this->assertCount(1, $published, 'updated once, not once per answer');
        $this->assertSame($fundId, $published[0]['tableData']['id']);
        $this->assertSame(0, $this->publishes()['plaid_investment_transactions'], 'no transaction row changed');

        $brokerage = $this->investmentAccountIn($this->listInvestments($this->owner), $this->owner, 'acc-brokerage');
        $fundHoldings = array_values(array_filter($brokerage['holdings'], fn (array $h) => ($h['security']['id'] ?? null) === $fundId));
        $this->assertCount(2, $fundHoldings, 'premise: the two lots of the fund');
        foreach ($fundHoldings as $holding) {
            $this->assertSame(['Renamed Index Fund', 'RIF', 'equity'], [$holding['security']['name'], $holding['security']['ticker_symbol'], $holding['security']['type']], 'every holding shows the new values');
        }

        $listed = $this->listInvestmentTransactions($this->owner, DeterministicId::account((string) $this->owner->id, 'acc-brokerage'));
        $withFund = array_values(array_filter($listed['data'], fn (array $t) => ($t['security']['id'] ?? null) === $fundId));
        $this->assertNotEmpty($withFund, 'premise: brokerage transactions of the fund');
        foreach ($withFund as $transaction) {
            $this->assertSame(['Renamed Index Fund', 'RIF'], [$transaction['security']['name'], $transaction['security']['ticker_symbol']], 'every transaction shows the new values');
        }
    }

    #[Test]
    public function every_transaction_has_the_deterministic_id_of_its_owner_and_plaid_id_so_a_peer_derives_the_same_row(): void
    {
        $this->linkWithFiveEntries();
        $this->runInvestmentCheck();

        $rows = DB::table('plaid_investment_transactions')->get();
        $this->assertCount(5, $rows, 'premise: five transactions');
        foreach ($rows as $row) {
            $this->assertSame(DeterministicId::investmentTransaction((string) $this->owner->id, (string) $row->plaid_investment_transaction_id), $row->id);
        }
        $this->assertNotSame(
            DeterministicId::investmentTransaction((string) $this->owner->id, 'itx-a'),
            DeterministicId::investmentTransaction((string) $this->makeUser()->id, 'itx-a'),
            'another owner derives another id for the same Plaid id'
        );
    }
}
