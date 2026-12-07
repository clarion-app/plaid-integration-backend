<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\InvestmentCases;
use Tests\Support\PlaidStandInServer;

/**
 * The text, id, number, date and size bounds of investment detail, and of
 * every other column this feature writes from a value Plaid or another
 * feature supplies, on strict MariaDB (G6, G7, FR-027, FR-035, SC-012;
 * the pattern of LiabilityLengthTest). SQLite never enforces a length; the
 * production engine refuses an over-long string and an out-of-range decimal,
 * so only a real write through the real command proves the writer stays
 * inside every column.
 *
 * Plaid's answers, failures included, come from the package's real Guzzle
 * client against the local stand-in: Plaid-shaped bodies carrying 600
 * character multibyte text, over-long ids, odd numbers and errors with a 300
 * character display_message.
 */
#[Group('real-db')]
class InvestmentLengthTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institution_polls',
        'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    private const HOLDINGS_PATH = '/investments/holdings/get';
    private const TRANSACTIONS_PATH = '/investments/transactions/get';

    private ?PlaidStandInServer $server = null;
    private string $itemId = '';
    private Carbon $now;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    /** An owner with keys and a consented link with a brokerage, a 401k, a crypto and a checking account, history complete, never asked. */
    private function setUpLink(): void
    {
        $this->assertReady();
        $this->now = Carbon::parse('2026-12-06 10:00:00');
        $this->travelTo($this->now);
        $this->ownerWithKeys();
        $this->itemId = $this->makeLink('len', 'ins_len');
        PlaidItemSyncState::where('plaid_item_id', $this->itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'cursor' => null]);
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'investments,transactions', 'consented_products_at' => $this->now]);
        foreach ([['acc-brokerage', 'investment', 'brokerage'], ['acc-401k', 'investment', '401k'], ['acc-crypto', 'investment', 'crypto exchange'], ['acc-checking', 'depository', 'checking']] as [$plaidId, $type, $subtype]) {
            $this->account($plaidId, $type, $subtype);
        }
        $this->server = PlaidStandInServer::start();
        $this->server->bind($this->app);
    }

    private function account(string $plaidId, string $type, string $subtype): void
    {
        $account = new PlaidAccount();
        $account->forceFill([
            'id'                   => DeterministicId::account($this->userId, $plaidId),
            'user_id'              => $this->userId,
            'plaid_item_id'        => $this->itemId,
            'plaid_account_id'     => $plaidId,
            'name'                 => 'Fixture '.substr($plaidId, 0, 12),
            'mask'                 => '0001',
            'type'                 => $type,
            'subtype'              => $subtype,
            'currency_code'        => 'USD',
            'currency_is_official' => true,
        ])->save();
    }

    private function standIn(array $holdings, ?array $transactions = null): void
    {
        $this->server->scriptFor(self::HOLDINGS_PATH, $holdings);
        $this->server->scriptFor(self::TRANSACTIONS_PATH, $transactions ?? ['mode' => 'investment_transactions', 'anchor' => '2026-12-06']);
        $this->server->bind($this->app);
    }

    /** Forget the previous request's rows, so the next one is a first request (no interval, no memo). */
    private function forgetChecks(): void
    {
        foreach (['plaid_investment_checks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals'] as $table) {
            DB::table($table)->delete();
        }
    }

    /** Forget everything the previous request stored too. */
    private function forgetRows(): void
    {
        $this->forgetChecks();
        foreach (['plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function ask(): void
    {
        $this->assertSame(0, Artisan::call('plaid:check-investments'), 'the command exits 0');
    }

    private function check(): object
    {
        return DB::table('plaid_investment_checks')->where('plaid_item_id', $this->itemId)->sole();
    }

    private function holdingsOf(string $plaidAccountId): object
    {
        return DB::table('plaid_investment_accounts')->where('plaid_account_id', DeterministicId::account($this->userId, $plaidAccountId))->sole();
    }

    private function transactionOf(string $plaidTransactionId): object
    {
        return DB::table('plaid_investment_transactions')->where('plaid_investment_transaction_id', $plaidTransactionId)->sole();
    }

    /** @return array<string, mixed> the body of the last answer the stand-in gave for $path */
    private function lastAnswer(string $path): array
    {
        $answers = array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === $path));
        $this->assertNotEmpty($answers, "premise: the stand-in answered {$path}");

        return json_decode((string) end($answers)['response'], true);
    }

    private function assertWithin(string $table, array $columns): void
    {
        $this->assertNotSame(0, DB::table($table)->count(), "premise: {$table} has rows to check");
        foreach (DB::table($table)->get() as $row) {
            foreach ($columns as $column => $max) {
                $value = $row->{$column};
                if ($value !== null) {
                    $this->assertLessThanOrEqual($max, mb_strlen((string) $value, 'UTF-8'), "{$table}.{$column} within {$max} characters");
                    $this->assertTrue(mb_check_encoding((string) $value, 'UTF-8'), "{$table}.{$column} is valid UTF-8");
                }
            }
        }
    }

    private function assertEveryBound(): void
    {
        $this->assertWithin('plaid_securities', ['plaid_security_id' => 64, 'name' => 255, 'ticker_symbol' => 32, 'type' => 32, 'currency_code' => 16]);
        $this->assertWithin('plaid_investment_checks', ['state' => 16, 'outcome' => 24, 'holdings_outcome' => 16, 'transactions_outcome' => 16, 'failed_part' => 16, 'message' => 255, 'last_error_code' => 64, 'recent_requests' => 64]);
        $this->assertWithin('plaid_items', ['consented_products' => 255]);
        if (DB::table('plaid_investment_transactions')->count() > 0) {
            $this->assertWithin('plaid_investment_transactions', ['plaid_investment_transaction_id' => 64, 'type' => 16, 'subtype' => 48, 'name' => 255, 'currency_code' => 16]);
        }
        foreach (['plaid_action_memos' => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64]] as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                foreach ($columns as $column => $max) {
                    $this->assertLessThanOrEqual($max, mb_strlen((string) $row->{$column}, 'UTF-8'), "{$table}.{$column} within {$max}");
                }
            }
        }
        foreach (DB::table('plaid_item_sync_states')->get() as $row) {
            foreach (['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255] as $column => $max) {
                $this->assertLessThanOrEqual($max, mb_strlen((string) $row->{$column}, 'UTF-8'), "plaid_item_sync_states.{$column} within {$max}");
            }
        }
    }

    private function everyStoredText(): string
    {
        $text = '';
        foreach (['plaid_investment_checks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_item_sync_states', 'plaid_items'] as $table) {
            $text .= (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
        }

        return $text;
    }

    #[Test]
    public function six_hundred_multibyte_characters_are_cut_at_each_bound_and_stored(): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'investment_holdings', 'long_text' => true], ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'long_text' => true]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'the write succeeded on strict MariaDB');
        $name = null;
        foreach ($this->lastAnswer(self::HOLDINGS_PATH)['securities'] as $security) {
            if ($security['security_id'] === 'sec-fund') {
                $name = $security;
            }
        }
        $this->assertNotNull($name, 'premise: the answer described the index fund');
        $this->assertSame(600, mb_strlen((string) $name['name']), 'premise: the answer\'s name is 600 characters');
        $stored = DB::table('plaid_securities')->where('plaid_security_id', 'sec-fund')->sole();
        $this->assertSame(mb_substr($name['name'], 0, 255), $stored->name, 'the security name is cut at 255 characters');
        $this->assertSame(mb_substr($name['ticker_symbol'], 0, 32), $stored->ticker_symbol, 'the ticker at 32');
        $this->assertSame(mb_substr($name['type'], 0, 32), $stored->type, 'the type at 32');
        $entry = $this->lastAnswer(self::TRANSACTIONS_PATH)['investment_transactions'][0];
        $row = $this->transactionOf($entry['investment_transaction_id']);
        $this->assertGreaterThan(48, mb_strlen($entry['subtype']), 'premise: the answer\'s subtype is longer than its column');
        $this->assertSame(mb_substr($entry['type'], 0, 16), $row->type, 'the transaction type at 16');
        $this->assertSame(mb_substr($entry['subtype'], 0, 48), $row->subtype, 'the subtype at 48');
        $this->assertSame(mb_substr($entry['name'], 0, 255), $row->name, 'the name at 255');
        $this->assertEveryBound();
    }

    #[Test]
    public function an_over_long_security_account_and_transaction_id_is_skipped_and_the_64_character_ones_are_kept(): void
    {
        $this->setUpLink();
        $long = str_repeat('s', 65);
        $accounts = [PlaidResponses::account('acc-brokerage', name: 'Fixture Brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1.0, available: null)];
        $this->standIn(
            ['mode' => 'ok_json', 'body' => PlaidResponses::investmentHoldings(
                $accounts,
                [
                    PlaidResponses::investmentHolding(str_repeat('b', 65), 'sec-64'),
                    PlaidResponses::investmentHolding('acc-brokerage', str_repeat('a', 64)),
                    PlaidResponses::investmentHolding('acc-brokerage', $long),
                ],
                [PlaidResponses::investmentSecurity(str_repeat('a', 64), ['name' => 'Sixty-four']), PlaidResponses::investmentSecurity($long, ['name' => 'Sixty-five'])],
            )['body']],
            ['mode' => 'ok_json', 'body' => PlaidResponses::investmentTransactions(
                [
                    PlaidResponses::investmentTransaction(str_repeat('t', 65), 'acc-brokerage', str_repeat('a', 64), '2026-12-05'),
                    PlaidResponses::investmentTransaction(str_repeat('t', 64), 'acc-brokerage', str_repeat('a', 64), '2026-12-05'),
                ],
                2,
                $accounts,
                [PlaidResponses::investmentSecurity(str_repeat('a', 64), ['name' => 'Sixty-four'])],
            )['body']],
        );

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'the run continued');
        $this->assertSame([str_repeat('a', 64)], DB::table('plaid_securities')->pluck('plaid_security_id')->all(), 'only the 64-character security is stored');
        $holdings = json_decode((string) $this->holdingsOf('acc-brokerage')->holdings, true);
        $this->assertCount(2, $holdings, 'the holding of the 65-character security is kept without a security; the one of the 65-character account is skipped');
        $this->assertNotNull($holdings[0]['security_id'], 'the 64-character security is referenced');
        $this->assertNull($holdings[1]['security_id'], 'the unreadable security id is kept as none');
        $this->assertSame([str_repeat('t', 64)], DB::table('plaid_investment_transactions')->pluck('plaid_investment_transaction_id')->all(), 'the 65-character transaction id is skipped, the 64-character one kept');
        $this->assertEveryBound();
    }

    #[Test]
    public function numbers_and_dates_are_exact_or_null_never_an_error(): void
    {
        $this->setUpLink();
        $odd = ['odd_numbers' => true, 'tiny_numbers' => true];
        $this->standIn(['mode' => 'investment_holdings', 'bad_dates' => true] + $odd, ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'total' => 20] + $odd);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'every write was accepted by strict MariaDB');
        $holdings = json_decode((string) $this->holdingsOf('acc-brokerage')->holdings, true);
        $this->assertSame(['0.0000000000', '0.1234567890', '-12.500000'], [$holdings[0]['quantity'], $holdings[0]['price'], $holdings[0]['value']], 'zero, an 11-decimal price rounded at 10, a negative');
        $this->assertSame([null, '0.0000001000', null], [$holdings[1]['quantity'], $holdings[1]['price'], $holdings[1]['value']], 'a 23-digit quantity and the carry 999999999999999999.9999995 are null, an exponent form is read');
        $this->assertSame([null, null, null], [$holdings[2]['quantity'], $holdings[2]['price'], $holdings[2]['cost_basis']], 'an array and a boolean are null');
        $this->assertSame(['0.0000000092', '0.0000000092', '0.000412', '0.000412'], [$holdings[3]['quantity'], $holdings[3]['price'], $holdings[3]['value'], $holdings[3]['cost_basis']], 'tiny values are kept');
        $this->assertNull($holdings[0]['price_as_of'], 'an impossible date is null');
        $this->assertNull($holdings[1]['price_as_of'], 'a date before 1900 is null');
        $this->assertNull($holdings[2]['price_as_of'], 'a date after 2199 is null');
        $this->assertNull($holdings[3]['price_as_of'], 'a word is null');
        $this->assertSame('2026-12-04', $holdings[4]['price_as_of'], 'the next holding\'s date is saved');

        $this->assertSame(['0.0000000000', '0.1234567890', '-12.500000', '0.000000'], $this->numbersOf($this->transactionOf('itx-1')), 'the first entry: zero, 11 decimals rounded at 10, a negative, 1e-7 as money');
        $this->assertSame([null, '0.0000001000', null], array_slice($this->numbersOf($this->transactionOf('itx-2')), 0, 3), 'a 23-digit quantity and the carry are null');
        $this->assertSame([null, null], [$this->transactionOf('itx-3')->quantity, $this->transactionOf('itx-3')->price], 'an array and a boolean are null');
        $tiny = $this->transactionOf('itx-4');
        $this->assertSame(['0.0000000092', '0.000412'], [$tiny->price, $tiny->amount], 'a 0.0000000092 price and a 0.000412 amount are kept');
        $this->assertEveryBound();
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} quantity, price, amount, fees as stored */
    private function numbersOf(object $row): array
    {
        return [$row->quantity, $row->price, $row->amount, $row->fees];
    }

    #[Test]
    public function a_forty_character_currency_code_is_cut_to_sixteen_on_securities_holdings_and_transactions(): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'investment_holdings', 'long_currency' => true], ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'long_currency' => true]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'the write succeeded on strict MariaDB');
        $cut = mb_substr(str_repeat('€漢', 20), 0, 16);
        $this->assertSame(40, mb_strlen(str_repeat('€漢', 20)));
        $official = DB::table('plaid_securities')->where('currency_is_official', true)->pluck('currency_code');
        $this->assertNotEmpty($official, 'premise: a security carries an official currency');
        foreach ($official as $code) {
            $this->assertSame($cut, $code, 'a security\'s currency is cut at 16');
        }
        $holdings = json_decode((string) $this->holdingsOf('acc-brokerage')->holdings, true);
        $this->assertNotEmpty($holdings);
        foreach ($holdings as $entry) {
            $this->assertSame($cut, $entry['currency_code'], 'a holding\'s currency is cut at 16');
        }
        $this->assertSame(0, DB::table('plaid_investment_transactions')->where('currency_code', '!=', $cut)->count(), 'every transaction\'s currency is cut at 16');
        $this->assertSame($cut, DB::table('plaid_investment_transactions')->first()->currency_code, 'a transaction\'s currency is cut at 16');
        $this->assertEveryBound();
    }

    public static function malformedTotals(): array
    {
        return InvestmentCases::malformedTotals();
    }

    #[DataProvider('malformedTotals')]
    #[Test]
    public function a_total_that_is_not_an_integer_in_range_is_recorded_failed_with_nothing_written(mixed $total): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'investment_holdings'], ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'total' => 20, 'total_raw' => $total]);

        $this->ask();

        $check = $this->check();
        $this->assertSame(['idle', 'failed', 'transactions'], [$check->state, $check->outcome, $check->failed_part], 'the outcome fits its column and says what failed');
        $this->assertSame(0, DB::table('plaid_investment_transactions')->count(), 'nothing of the malformed page is written');
        $this->assertNotSame(0, DB::table('plaid_investment_accounts')->count(), 'the holdings that arrived are kept');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_2001_entry_list_is_cut_at_2000_with_the_flag_and_600_kib_of_wide_entries_at_the_byte_bound(): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'investment_holdings', 'count' => 2001], ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'total' => 1]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome);
        $row = $this->holdingsOf('acc-brokerage');
        $this->assertSame([2000, 1], [(int) $row->holdings_count, (int) $row->holdings_truncated], 'the first 2000, flagged');
        $this->assertCount(2000, json_decode((string) $row->holdings, true));
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen((string) $row->holdings));

        // 2,000 wide entries are more than 600 KiB of text: the byte bound binds first.
        $this->forgetRows();
        $this->standIn(['mode' => 'investment_holdings', 'wide_count' => 2000], ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'total' => 1]);
        $this->travel(2)->days();
        $this->ask();
        $wide = $this->holdingsOf('acc-brokerage');
        $this->assertSame('ok', $this->check()->outcome);
        $this->assertGreaterThan(600 * 1024, strlen((string) json_encode($this->lastAnswer(self::HOLDINGS_PATH)['holdings'])), 'premise: the answer\'s list is over 600 KiB');
        $this->assertSame([1669, 1], [(int) $wide->holdings_count, (int) $wide->holdings_truncated], 'cut where the stored text would pass the bound');
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen((string) $wide->holdings));

        // 1,669 of them at maximum ASCII width are stored whole and within the bound (B1).
        $this->forgetRows();
        $this->standIn(['mode' => 'investment_holdings', 'wide_count' => 1669], ['mode' => 'investment_transactions', 'anchor' => '2026-12-06', 'total' => 1]);
        $this->travel(2)->days();
        $this->ask();
        $whole = $this->holdingsOf('acc-brokerage');
        $this->assertSame([1669, 0], [(int) $whole->holdings_count, (int) $whole->holdings_truncated], 'stored whole');
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen((string) $whole->holdings));
        $this->assertCount(1669, json_decode((string) $whole->holdings, true));
    }

    #[Test]
    public function every_catalogue_sentence_is_stored_whole_for_each_part_in_the_check_row_and_the_memo_and_a_link_error_in_the_sync_state(): void
    {
        $this->setUpLink();
        $written = 0;
        $sentences = [];

        foreach (['holdings', 'transactions'] as $part) {
            foreach (InvestmentCases::table() as $name => $case) {
                if ($case['kind'] === 'link' || $case['behaviour'] === null || isset($case['timeout']) || $case['kind'] === 'no_accounts') {
                    continue;
                }
                $this->forgetChecks();
                $this->standIn(
                    $part === 'holdings' ? $case['behaviour'] : ['mode' => 'investment_holdings'],
                    $part === 'holdings' ? null : $case['behaviour'],
                );
                $this->ask();

                $check = $this->check();
                $expected = $case['sentence'][$part === 'holdings' ? 0 : 1];
                $this->assertSame($expected, $check->message, "the sentence of {$name} on {$part} is stored whole");
                $this->assertLessThanOrEqual(255, mb_strlen((string) $check->message));
                $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'investments')->first();
                if ($case['memo'] !== null) {
                    $this->assertNotNull($memo, "the memo for {$name} on {$part}");
                    $this->assertSame($expected, $memo->message, 'the memo holds the same sentence whole');
                    $this->assertSame($case['memo'], $memo->kind);
                } else {
                    $this->assertNull($memo, "no memo for {$name} on {$part}");
                }
                $sentences[(string) $expected] = true;
                $written++;
                $this->travel(8)->days();
            }
        }

        $this->assertGreaterThanOrEqual(30, $written, 'premise: every non-link answer ran on each part');
        $this->assertGreaterThanOrEqual(14, count($sentences), 'premise: every distinct sentence was written at least once');
        $this->assertStringNotContainsString(trim(InvestmentCases::DISPLAY), $this->everyStoredText());

        // A no-accounts answer is a success with no sentence.
        $this->forgetChecks();
        $this->standIn(InvestmentCases::table()['no accounts NO_INVESTMENT_ACCOUNTS']['behaviour']);
        $this->ask();
        $this->assertSame(['no_accounts', null], [$this->check()->outcome, $this->check()->message]);

        // A link error writes the link's own sentence into the sync state and the check row, and stops the link.
        $this->travel(8)->days();
        $this->forgetChecks();
        $this->standIn(InvestmentCases::table()['link ITEM_LOGIN_REQUIRED']['behaviour']);
        $this->ask();
        $check = $this->check();
        $this->assertSame('link_error', $check->outcome, 'a link_error outcome fits its column');
        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('needs_attention', $state->status);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $state->last_error_message));
        $this->assertSame($state->last_error_message, $check->message, 'the link\'s own sentence');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_300_character_multibyte_display_message_and_an_over_long_error_code_never_reach_a_column(): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'API_ERROR', 'error_code' => str_repeat('E', 70),
            'display_message' => str_repeat('é', 300), 'error_message' => str_repeat('😀', 300)]);

        $this->ask();

        $check = $this->check();
        $this->assertNotSame('requesting', $check->state);
        $this->assertSame('partial', $check->outcome, 'the write succeeded on strict MariaDB: a temporary holdings failure with the transactions read');
        $this->assertSame(InvestmentCases::PLAIN['holdings'], $check->message, 'the sentence, never Plaid\'s text');
        $this->assertLessThanOrEqual(64, mb_strlen((string) $check->last_error_code), 'the over-long code is dropped or cut, never stored whole');
        $this->assertStringNotContainsString(str_repeat('E', 65), (string) $check->last_error_code);
        $this->assertStringNotContainsString('é', $this->everyStoredText(), 'none of Plaid\'s display_message is stored');
        $this->assertStringNotContainsString('😀', $this->everyStoredText(), 'nor its error_message');
        $this->assertEveryBound();
    }

    #[Test]
    public function an_institutions_supports_investments_is_written_true_false_and_left_null_by_a_health_check(): void
    {
        $this->setUpLink();
        $cases = [
            'ins_yes'     => [PlaidResponses::institution('ins_yes', products: ['investments', 'transactions'])['body'], 1],
            'ins_no'      => [PlaidResponses::institution('ins_no', products: ['transactions'])['body'], 0],
            'ins_unknown' => [PlaidResponses::institution('ins_unknown', omit: ['institution.products'])['body'], null],
        ];

        foreach ($cases as $institutionId => [$body, $expected]) {
            DB::table('plaid_item_health_polls')->delete();
            DB::table('plaid_institution_polls')->delete();
            DB::table('plaid_items')->where('id', $this->itemId)->update(['institution_id' => $institutionId]);
            $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['transactions']]);
            $this->server->scriptFor('/institutions/get_by_id', ['mode' => 'ok_json', 'body' => $body]);
            $this->server->bind($this->app);

            $this->assertSame(0, Artisan::call('plaid:check-health'), "{$institutionId}: every write succeeded");

            $row = DB::table('plaid_institutions')->where('user_id', $this->userId)->where('institution_id', $institutionId)->first();
            $this->assertNotNull($row, "{$institutionId}: the institution was written");
            $this->assertSame($expected, $row->supports_investments === null ? null : (int) $row->supports_investments, "{$institutionId}: supports_investments");
            $this->travel(2)->days();
        }
    }
}
