<?php

namespace Tests\Unit\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\InvestmentAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * InvestmentAnswer is pure. Every body here is built by PlaidResponses and
 * decoded through the real PlaidClient decoding path with
 * InvestmentAnswer::EXACT_KEYS, so every number arrives as the exact string
 * Plaid sent.
 *
 * holdings($body, $userId) gives {covered: list<plaid account id>,
 * holdings: map<plaid account id, list<entry>>, encoded: map<plaid account id,
 * {json, count, truncated}>, securities: map<plaid security id, values>} or
 * null. An entry is {security_id, quantity, price, price_as_of, value,
 * cost_basis, currency_code, currency_is_official}.
 *
 * transactions($body, $userId) gives {total, raw_count, accounts, rows,
 * securities} or null. A row carries id, plaid_investment_transaction_id,
 * account_id (Plaid's), security_id, date, type, subtype, name, quantity,
 * price, amount, fees, currency_code and currency_is_official.
 */
class InvestmentAnswerTest extends TestCase
{
    private const USER = '8a6f2c1e-0d4b-4f7a-9c3e-145000000042';

    /** Keys and sentinel values that must never come out (FR-032). */
    private const NEVER_KEPT_KEYS = [
        'isin', 'cusip', 'sedol', 'institution_security_id', 'proxy_security_id', 'figi', 'cfi_code', 'market_identifier_code',
        'sector', 'industry', 'option_contract', 'fixed_income', 'close_price', 'tax_lots', 'vested_quantity', 'vested_value',
        'institution_price_datetime', 'transaction_datetime', 'cancel_transaction_id', 'is_investments_fallback_item',
        'is_cash_equivalent', 'update_datetime',
    ];

    private const EXPECTED_ENTRY_KEYS = ['security_id', 'quantity', 'price', 'price_as_of', 'value', 'cost_basis', 'currency_code', 'currency_is_official'];

    // ---- helpers ---------------------------------------------------------

    /**
     * The body as post() hands it over: the response JSON through the
     * client's own decode() with the investments exact keys. $rawTokens swaps
     * a quoted placeholder for the exact JSON token Plaid would send
     * ('"__RAW__"' => '1e-7').
     *
     * @param array<string, string> $rawTokens
     */
    private function decoded(array $body, array $rawTokens = []): array
    {
        return $this->decodeJson(strtr((string) json_encode($body), $rawTokens));
    }

    private function decodeJson(string $json): array
    {
        $body = (new ReflectionMethod(PlaidClient::class, 'decode'))->invoke(null, $json, InvestmentAnswer::EXACT_KEYS);
        $this->assertIsArray($body, 'premise: the real decoding path returns the body');

        return $body;
    }

    private function investmentAccounts(): array
    {
        return array_slice(PlaidResponses::investmentAccountList(), 0, 3);
    }

    /** @param array<string, string> $raw */
    private function holdings(array $holdings, ?array $accounts = null, ?array $securities = null, array $raw = []): ?array
    {
        $body = PlaidResponses::investmentHoldings(
            $accounts ?? $this->investmentAccounts(),
            $holdings,
            $securities ?? [PlaidResponses::investmentSecurity('sec-1')],
        )['body'];

        return InvestmentAnswer::holdings($this->decoded($body, $raw), self::USER);
    }

    /** The one entry of the brokerage account for one holding with $overrides. */
    private function entry(array $overrides, array $raw = []): array
    {
        $parsed = $this->holdings([PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', $overrides)], null, null, $raw);
        $this->assertNotNull($parsed, 'premise: the answer parses');
        $this->assertArrayHasKey('acc-brokerage', $parsed['holdings']);
        $this->assertCount(1, $parsed['holdings']['acc-brokerage']);

        return $parsed['holdings']['acc-brokerage'][0];
    }

    /** @param array<string, string> $raw */
    private function transactions(array $rows, int|string $total = 5, ?array $securities = null, array $raw = []): ?array
    {
        $body = PlaidResponses::investmentTransactions(
            $rows,
            is_int($total) ? $total : 0,
            array_slice(PlaidResponses::investmentAccountList(), 0, 2),
            $securities ?? [PlaidResponses::investmentSecurity('sec-1')],
        )['body'];
        if (is_string($total)) {
            $body['total_investment_transactions'] = '__RAW_TOTAL__';
            $raw['"__RAW_TOTAL__"'] = $total;
        }

        return InvestmentAnswer::transactions($this->decoded($body, $raw), self::USER);
    }

    /** The row of one Plaid transaction id, found whether rows come keyed by the deterministic id or as a list. */
    private function row(array $parsed, string $plaidId): array
    {
        $id = DeterministicId::investmentTransaction(self::USER, $plaidId);
        foreach ($parsed['rows'] as $key => $row) {
            if ($key === $id || ($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        $this->fail("no row for {$plaidId}");
    }

    private function oneRow(array $overrides, array $raw = []): array
    {
        $parsed = $this->transactions([PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-1', '2026-12-01', $overrides)], 1, null, $raw);
        $this->assertNotNull($parsed, 'premise: the answer parses');
        $this->assertCount(1, $parsed['rows']);

        return $this->row($parsed, 'itx-1');
    }

    // ---- exact keys ------------------------------------------------------

    #[Test]
    public function the_exact_keys_are_the_six_investment_number_keys(): void
    {
        $this->assertSame(['quantity', 'price', 'fees', 'institution_price', 'institution_value', 'cost_basis'], InvestmentAnswer::EXACT_KEYS);
    }

    // ---- holdings: shape and coverage -----------------------------------

    #[Test]
    public function holdings_are_keyed_by_plaid_account_id_in_plaids_order_with_duplicate_lots_kept(): void
    {
        $parsed = $this->holdings([
            PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['quantity' => 3, 'institution_price' => 10]),
            PlaidResponses::investmentHolding('acc-401k', 'sec-1', ['quantity' => 7]),
            PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['quantity' => 4, 'institution_price' => 11]),
        ]);

        $this->assertNotNull($parsed);
        $this->assertSame(['acc-brokerage', 'acc-401k', 'acc-crypto'], array_keys($parsed['holdings']), 'keyed by Plaid account id, in first appearance order, then the covered account that holds nothing');
        $this->assertSame([], $parsed['holdings']['acc-crypto'], 'a covered account with no holding is present with an empty list');
        $this->assertCount(2, $parsed['holdings']['acc-brokerage'], 'two lots of one security stay two entries');
        $this->assertSame(['3.0000000000', '4.0000000000'], array_column($parsed['holdings']['acc-brokerage'], 'quantity'), "Plaid's order");
        $this->assertSame(['10.0000000000', '11.0000000000'], array_column($parsed['holdings']['acc-brokerage'], 'price'));
        $this->assertSame(DeterministicId::security(self::USER, 'sec-1'), $parsed['holdings']['acc-brokerage'][0]['security_id'], 'the owner\'s security id, not Plaid\'s');
        $this->assertSame(self::EXPECTED_ENTRY_KEYS, array_keys($parsed['holdings']['acc-brokerage'][0]));
    }

    #[Test]
    public function an_account_is_covered_when_it_is_an_investment_account_in_the_answer_or_holds_something(): void
    {
        $accounts = PlaidResponses::investmentAccountList(); // brokerage, 401k, crypto, checking, card
        $parsed = $this->holdings(
            [PlaidResponses::investmentHolding('acc-brokerage', 'sec-1'), PlaidResponses::investmentHolding('acc-checking', 'sec-1')],
            [$accounts[0], $accounts[1], $accounts[3]],
        );

        $this->assertNotNull($parsed);
        $this->assertEqualsCanonicalizing(['acc-brokerage', 'acc-401k', 'acc-checking'], $parsed['covered'], 'investment type in accounts[], or a holding');
        $this->assertNotContains('acc-crypto', $parsed['covered'], 'an account in neither is not covered');
        $this->assertNotContains('acc-card', $parsed['covered']);
        $this->assertArrayHasKey('acc-401k', $parsed['holdings'], 'an empty covered account is present, so the writer replaces its set with none');
        $this->assertSame([], $parsed['holdings']['acc-401k'], 'with an empty list');
    }

    #[Test]
    public function an_unreadable_account_id_skips_the_holding_and_an_unreadable_security_id_keeps_it_with_none(): void
    {
        $parsed = $this->holdings([
            PlaidResponses::investmentHolding('acc brokerage!', 'sec-1'),
            PlaidResponses::investmentHolding('acc-brokerage', 'sec 1!'),
            PlaidResponses::investmentHolding('acc-brokerage', null),
            PlaidResponses::investmentHolding('acc-brokerage', str_repeat('s', 65)),
            PlaidResponses::investmentHolding('acc-brokerage', 'sec-not-described'),
        ]);

        $this->assertNotNull($parsed);
        $this->assertArrayNotHasKey('acc brokerage!', $parsed['holdings'], 'the holding without a readable account is skipped');
        $entries = $parsed['holdings']['acc-brokerage'];
        $this->assertCount(4, $entries, 'the other four are kept');
        $this->assertNull($entries[0]['security_id'], 'an unreadable security id is kept as none, never a derived one');
        $this->assertNull($entries[1]['security_id'], 'no security id at all');
        $this->assertNull($entries[2]['security_id'], 'a 65-character id is unreadable');
        $this->assertSame(DeterministicId::security(self::USER, 'sec-not-described'), $entries[3]['security_id'], 'a readable id Plaid did not describe keeps its reference');
        $this->assertArrayNotHasKey('sec-not-described', $parsed['securities'], 'and no security row is made for it');
    }

    // ---- numbers ---------------------------------------------------------

    public static function holdingNumbers(): array
    {
        // [entry key, Plaid key, token, expected]
        $cases = [];
        foreach ([['value', 'institution_value'], ['cost_basis', 'cost_basis']] as [$key, $plaid]) {
            $cases["$key kept"]              = [$key, $plaid, '0.000412', '0.000412'];
            $cases["$key zero"]              = [$key, $plaid, '0', '0.000000'];
            $cases["$key negative"]          = [$key, $plaid, '-12.5', '-12.500000'];
            $cases["$key exponent small"]    = [$key, $plaid, '1e-7', '0.000000'];
            $cases["$key exponent upper"]    = [$key, $plaid, '1.5E+3', '1500.000000'];
            $cases["$key magnitude 41"]      = [$key, $plaid, '1e41', null];
            $cases["$key rounds half up"]    = [$key, $plaid, '0.0000005', '0.000001'];
            $cases["$key 18 digits"]         = [$key, $plaid, '123456789012345678.1234564', '123456789012345678.123456'];
            $cases["$key carry"]             = [$key, $plaid, '999999999999999999.9999995', null];
            $cases["$key 19 digits"]         = [$key, $plaid, '1234567890123456789', null];
        }
        $cases['quantity tiny']              = ['quantity', 'quantity', '0.0000000092', '0.0000000092'];
        $cases['quantity negative']          = ['quantity', 'quantity', '-3', '-3.0000000000'];
        $cases['quantity minus zero']        = ['quantity', 'quantity', '-0', '0.0000000000'];
        $cases['quantity 22 digits']         = ['quantity', 'quantity', '1234567890123456789012', '1234567890123456789012.0000000000'];
        $cases['quantity 23 digits']         = ['quantity', 'quantity', '12345678901234567890123', null];
        $cases['quantity exponent']          = ['quantity', 'quantity', '1e-7', '0.0000001000'];
        $cases['price 11 decimals down']     = ['price', 'institution_price', '0.12345678904', '0.1234567890'];
        $cases['price 11 decimals up']       = ['price', 'institution_price', '0.12345678905', '0.1234567891'];
        $cases['price negative']             = ['price', 'institution_price', '-0.5', '-0.5000000000'];
        $cases['price 18 digits']            = ['price', 'institution_price', '123456789012345678', '123456789012345678.0000000000'];
        $cases['price 19 digits']            = ['price', 'institution_price', '1234567890123456789', null];
        $cases['price carry']                = ['price', 'institution_price', '999999999999999999.99999999995', null];

        return $cases;
    }

    #[Test]
    #[DataProvider('holdingNumbers')]
    public function every_holding_number_is_an_exact_string_at_its_scale_or_none(string $key, string $plaidKey, string $token, ?string $expected): void
    {
        $entry = $this->entry([$plaidKey => '__RAW__'], ['"__RAW__"' => $token]);

        $this->assertArrayHasKey($key, $entry);
        $this->assertSame($expected, $entry[$key], "{$plaidKey} = {$token}");
        $this->assertSame('USD', $entry['currency_code'], 'the rest of the holding is saved');
    }

    #[Test]
    public function a_value_that_fails_leaves_every_other_value_of_the_holding_saved(): void
    {
        $entry = $this->entry(['institution_value' => '__RAW__'], ['"__RAW__"' => '999999999999999999.9999995']);

        $this->assertNull($entry['value']);
        $this->assertSame('12.5000000000', $entry['quantity']);
        $this->assertSame('101.2500000000', $entry['price']);
        $this->assertSame('1000.000000', $entry['cost_basis']);
        $this->assertSame('2026-12-04', $entry['price_as_of']);
        $this->assertSame('USD', $entry['currency_code']);
    }

    #[Test]
    public function a_boolean_or_an_array_where_a_number_belongs_is_none(): void
    {
        $this->assertNull($this->entry(['quantity' => true])['quantity']);
        $this->assertNull($this->entry(['institution_price' => [1, 2]])['price']);
        $this->assertNull($this->entry(['cost_basis' => false])['cost_basis']);
        $this->assertNull($this->entry(['institution_value' => null])['value'], 'a null stays none, never "0"');
        $this->assertSame('12.5000000000', $this->entry(['institution_value' => true])['quantity'], 'the rest of the entry survives');
    }

    #[Test]
    public function no_number_of_an_answer_is_a_float(): void
    {
        $parsed = $this->holdings([PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['quantity' => '__RAW__'])], null, null, ['"__RAW__"' => '0.0000000092']);
        $this->assertNotNull($parsed);
        array_walk_recursive($parsed, fn ($value) => $this->assertIsNotFloat($value));
        $this->assertSame('0.0000000092', $parsed['holdings']['acc-brokerage'][0]['quantity']);

        $rows = $this->transactions([PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-1', '2026-12-01')], 1);
        $this->assertNotNull($rows);
        array_walk_recursive($rows, fn ($value) => $this->assertIsNotFloat($value));
    }

    public static function transactionNumbers(): array
    {
        return [
            'amount crypto'          => ['amount', '0.000412', '0.000412'],
            'amount seven decimals'  => ['amount', '0.0000004', '0.000000'],
            'amount half up'         => ['amount', '0.0000005', '0.000001'],
            'amount negative'        => ['amount', '-12.5', '-12.500000'],
            'amount zero'            => ['amount', '0', '0.000000'],
            'amount exponent'        => ['amount', '1e-7', '0.000000'],
            'amount carry'           => ['amount', '999999999999999999.9999995', null],
            'amount 19 digits'       => ['amount', '1234567890123456789', null],
            'fees tiny'              => ['fees', '0.000001', '0.000001'],
            'fees carry'             => ['fees', '999999999999999999.9999995', null],
            'quantity tiny'          => ['quantity', '0.0000000092', '0.0000000092'],
            'quantity negative'      => ['quantity', '-3', '-3.0000000000'],
            'quantity 23 digits'     => ['quantity', '12345678901234567890123', null],
            'price 11 decimals'      => ['price', '0.12345678905', '0.1234567891'],
            'price 19 digits'        => ['price', '1234567890123456789', null],
            'price minus zero'       => ['price', '-0', '0.0000000000'],
        ];
    }

    #[Test]
    #[DataProvider('transactionNumbers')]
    public function every_transaction_number_is_an_exact_string_at_its_scale_or_none(string $key, string $token, ?string $expected): void
    {
        $row = $this->oneRow([$key => '__RAW__'], ['"__RAW__"' => $token]);

        $this->assertArrayHasKey($key, $row);
        $this->assertSame($expected, $row[$key], "{$key} = {$token}");
        $this->assertSame('buy', $row['type'], 'the rest of the row is saved');
    }

    #[Test]
    public function a_boolean_or_an_array_in_a_transaction_number_is_none_and_the_row_is_kept(): void
    {
        $row = $this->oneRow(['quantity' => [1, 2], 'price' => true, 'fees' => false]);

        $this->assertNull($row['quantity']);
        $this->assertNull($row['price']);
        $this->assertNull($row['fees']);
        $this->assertSame('252.500000', $row['amount']);
        $this->assertSame('2026-12-01', $row['date']);
    }

    // ---- dates -------------------------------------------------------------

    public static function badDates(): array
    {
        return ['impossible' => ['2026-02-30'], 'before 1900' => ['1899-12-31'], 'after 2199' => ['2200-01-01'], 'not a date' => ['soon'], 'wrong shape' => ['2026-1-5'], 'empty' => ['']];
    }

    #[Test]
    #[DataProvider('badDates')]
    public function an_unreadable_price_date_is_none_and_an_unreadable_transaction_date_skips_the_transaction(string $date): void
    {
        $this->assertNull($this->entry(['institution_price_as_of' => $date])['price_as_of'], 'the holding is kept without its date');

        $parsed = $this->transactions([
            PlaidResponses::investmentTransaction('itx-bad', 'acc-brokerage', 'sec-1', $date),
            PlaidResponses::investmentTransaction('itx-good', 'acc-brokerage', 'sec-1', '2026-12-01'),
        ], 2);

        $this->assertNotNull($parsed);
        $this->assertCount(1, $parsed['rows'], 'the transaction without a readable date is skipped');
        $this->assertSame('2026-12-01', $this->row($parsed, 'itx-good')['date']);
        $this->assertSame(2, $parsed['raw_count'], 'but it counts as Plaid sent it');
    }

    #[Test]
    public function the_boundary_dates_are_readable(): void
    {
        $this->assertSame('1900-01-01', $this->entry(['institution_price_as_of' => '1900-01-01'])['price_as_of']);
        $this->assertSame('2199-12-31', $this->entry(['institution_price_as_of' => '2199-12-31'])['price_as_of']);
        $this->assertSame('2024-02-29', $this->entry(['institution_price_as_of' => '2024-02-29'])['price_as_of'], 'a leap day');
        $this->assertNull($this->entry(['institution_price_as_of' => '2026-02-29'])['price_as_of'], 'not a leap day');
    }

    // ---- text bounds -------------------------------------------------------

    #[Test]
    public function security_text_is_cut_at_its_bound_without_splitting_a_character(): void
    {
        $long = str_repeat("\u{1F600}", 600);
        $parsed = $this->holdings([PlaidResponses::investmentHolding('acc-brokerage', 'sec-1')], null, [
            PlaidResponses::investmentSecurity('sec-1', ['name' => $long, 'ticker_symbol' => $long, 'type' => $long, 'iso_currency_code' => $long]),
        ]);

        $this->assertNotNull($parsed);
        $security = $parsed['securities']['sec-1'];
        foreach (['name' => 255, 'ticker_symbol' => 32, 'type' => 32, 'currency_code' => 16] as $key => $max) {
            $this->assertSame($max, mb_strlen((string) $security[$key]), $key);
            $this->assertTrue(mb_check_encoding((string) $security[$key], 'UTF-8'), $key.' is still valid UTF-8');
            $this->assertSame(mb_substr($long, 0, $max), $security[$key], $key.' is the first characters, not a byte cut');
        }
    }

    #[Test]
    public function the_currency_code_is_cut_to_sixteen_characters_on_securities_holdings_and_transactions(): void
    {
        $long = str_repeat('€漢', 20);
        $expected = mb_substr($long, 0, 16);

        $holdings = $this->holdings(
            [PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['iso_currency_code' => $long])],
            null,
            [PlaidResponses::investmentSecurity('sec-1', ['iso_currency_code' => $long])],
        );
        $this->assertNotNull($holdings);
        $this->assertSame($expected, $holdings['securities']['sec-1']['currency_code']);
        $this->assertSame($expected, $holdings['holdings']['acc-brokerage'][0]['currency_code']);

        $this->assertSame($expected, $this->oneRow(['iso_currency_code' => $long])['currency_code']);
    }

    #[Test]
    public function transaction_text_is_cut_at_its_bound_and_empty_text_is_none(): void
    {
        $long = str_repeat('漢', 600);
        $row = $this->oneRow(['type' => $long, 'subtype' => $long, 'name' => $long]);

        $this->assertSame(mb_substr($long, 0, 16), $row['type']);
        $this->assertSame(mb_substr($long, 0, 48), $row['subtype']);
        $this->assertSame(mb_substr($long, 0, 255), $row['name']);

        $empty = $this->oneRow(['type' => '', 'subtype' => '', 'name' => '']);
        $this->assertNull($empty['type']);
        $this->assertNull($empty['subtype']);
        $this->assertNull($empty['name']);
    }

    #[Test]
    public function a_security_with_neither_name_nor_ticker_is_kept_and_empty_text_is_none(): void
    {
        $parsed = $this->holdings([PlaidResponses::investmentHolding('acc-brokerage', 'sec-1')], null, [
            PlaidResponses::investmentSecurity('sec-1', ['name' => null, 'ticker_symbol' => null, 'type' => '']),
        ]);

        $this->assertNotNull($parsed);
        $this->assertArrayHasKey('sec-1', $parsed['securities'], 'the security is kept');
        $this->assertNull($parsed['securities']['sec-1']['name']);
        $this->assertNull($parsed['securities']['sec-1']['ticker_symbol']);
        $this->assertNull($parsed['securities']['sec-1']['type'], 'empty is none');
    }

    #[Test]
    public function the_iso_currency_wins_else_the_unofficial_one_is_used_and_marked_unofficial(): void
    {
        $iso = $this->entry(['iso_currency_code' => 'USD', 'unofficial_currency_code' => 'BTC']);
        $this->assertSame('USD', $iso['currency_code']);
        $this->assertTrue($iso['currency_is_official']);

        $crypto = $this->entry(['iso_currency_code' => null, 'unofficial_currency_code' => 'BTC']);
        $this->assertSame('BTC', $crypto['currency_code']);
        $this->assertFalse($crypto['currency_is_official']);

        $neither = $this->entry(['iso_currency_code' => null, 'unofficial_currency_code' => null]);
        $this->assertNull($neither['currency_code']);
        $this->assertFalse($neither['currency_is_official']);

        $row = $this->oneRow(['iso_currency_code' => null, 'unofficial_currency_code' => 'BTC']);
        $this->assertSame('BTC', $row['currency_code']);
        $this->assertFalse($row['currency_is_official']);
    }

    // ---- transactions ----------------------------------------------------

    public static function totals(): array
    {
        return [
            'zero'               => ['0', 0],
            'the upper bound'    => ['1000000', 1000000],
            'a normal count'     => ['12', 12],
            'one over the bound' => ['1000001', null],
            'negative'           => ['-1', null],
            'a string'           => ['"12"', null],
            'a fraction'         => ['1.5', null],
            'an exponent'        => ['1e3', null],
            'a boolean'          => ['true', null],
            'null'               => ['null', null],
        ];
    }

    #[Test]
    #[DataProvider('totals')]
    public function the_total_is_a_whole_number_from_zero_to_one_million_or_the_answer_is_malformed(string $token, ?int $expected): void
    {
        $parsed = $this->transactions([], $token);

        if ($expected === null) {
            $this->assertNull($parsed, "total = {$token}");

            return;
        }
        $this->assertNotNull($parsed, "total = {$token}");
        $this->assertSame($expected, $parsed['total']);
    }

    #[Test]
    public function a_missing_total_or_a_list_that_is_not_a_list_is_malformed(): void
    {
        $body = PlaidResponses::investmentTransactions([], 3, [], [])['body'];

        $noTotal = $body;
        unset($noTotal['total_investment_transactions']);
        $this->assertNull(InvestmentAnswer::transactions($this->decoded($noTotal), self::USER), 'no total');

        $notList = $body;
        $notList['investment_transactions'] = ['a' => 1];
        $this->assertNull(InvestmentAnswer::transactions($this->decoded($notList), self::USER), 'not a list');

        $absent = $body;
        unset($absent['investment_transactions']);
        $this->assertNull(InvestmentAnswer::transactions($this->decoded($absent), self::USER), 'no list');

        $this->assertNotNull(InvestmentAnswer::transactions($this->decoded($body), self::USER), 'premise: the intact body parses');
    }

    #[Test]
    public function raw_count_is_what_plaid_sent_before_any_skip_and_an_unknown_account_row_is_returned_for_the_writer(): void
    {
        $parsed = $this->transactions([
            PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-1', '2026-12-05'),
            PlaidResponses::investmentTransaction('itx-2', 'acc-401k', null, '2026-12-04'),
            PlaidResponses::investmentTransaction('itx bad id!', 'acc-brokerage', 'sec-1', '2026-12-03'),
            PlaidResponses::investmentTransaction('itx-4', 'acc-brokerage', 'sec-1', 'soon'),
            PlaidResponses::investmentTransaction('itx-5', 'acc-unknown', 'sec-1', '2026-12-01'),
        ], 5);

        $this->assertNotNull($parsed);
        $this->assertSame(5, $parsed['raw_count'], 'the five entries Plaid sent');
        $this->assertSame(5, $parsed['total']);
        $this->assertCount(3, $parsed['rows'], 'two readable and the one for an unknown account');
        $this->assertSame('acc-unknown', $this->row($parsed, 'itx-5')['account_id'], 'the unknown account row carries Plaid\'s account id');
        $this->assertNull($this->row($parsed, 'itx-2')['security_id'], 'no security');
        $this->assertSame(DeterministicId::security(self::USER, 'sec-1'), $this->row($parsed, 'itx-1')['security_id']);
        $this->assertSame(DeterministicId::investmentTransaction(self::USER, 'itx-1'), $this->row($parsed, 'itx-1')['id']);
        $this->assertSame('itx-1', $this->row($parsed, 'itx-1')['plaid_investment_transaction_id']);
        $this->assertContains('acc-brokerage', $parsed['accounts']);
    }

    #[Test]
    public function a_transaction_id_of_sixty_five_characters_is_unreadable_and_sixty_four_is_not(): void
    {
        $parsed = $this->transactions([
            PlaidResponses::investmentTransaction(str_repeat('a', 64), 'acc-brokerage', 'sec-1', '2026-12-05'),
            PlaidResponses::investmentTransaction(str_repeat('b', 65), 'acc-brokerage', 'sec-1', '2026-12-05'),
        ], 2);

        $this->assertNotNull($parsed);
        $this->assertCount(1, $parsed['rows']);
        $this->assertSame(str_repeat('a', 64), array_values($parsed['rows'])[0]['plaid_investment_transaction_id']);
        $this->assertSame(2, $parsed['raw_count']);
    }

    #[Test]
    public function the_sign_of_plaids_amount_and_quantity_is_kept(): void
    {
        $sell = $this->oneRow(['type' => 'sell', 'quantity' => -2.5, 'amount' => -252.5]);

        $this->assertSame('-2.5000000000', $sell['quantity']);
        $this->assertSame('-252.500000', $sell['amount']);
    }

    // ---- FR-032 ----------------------------------------------------------

    #[Test]
    public function nothing_licensed_or_sensitive_comes_out_of_either_parse(): void
    {
        $holdings = $this->holdings(
            [PlaidResponses::investmentHolding('acc-brokerage', 'sec-1'), PlaidResponses::investmentHolding('acc-brokerage', null)],
            null,
            [PlaidResponses::investmentSecurity('sec-1')],
        );
        $transactions = $this->transactions([PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-1', '2026-12-01')], 1);
        $this->assertNotNull($holdings);
        $this->assertNotNull($transactions);

        foreach (['holdings' => $holdings, 'transactions' => $transactions] as $label => $parsed) {
            $json = (string) json_encode($parsed);
            $this->assertStringNotContainsString('SENTINEL', $json, "{$label}: no sentinel value");
            $this->assertStringNotContainsString('777.123', $json, "{$label}: no close price");
            foreach (self::NEVER_KEPT_KEYS as $key) {
                $this->assertStringNotContainsString('"'.$key.'"', $json, "{$label}: {$key}");
            }
            $this->assertStringNotContainsString('item-fixture', $json, "{$label}: nothing of the item block");
            $this->assertStringNotContainsString('req-investments', $json, "{$label}: no request id");
        }
        $this->assertEqualsCanonicalizing(['name', 'ticker_symbol', 'type', 'currency_code', 'currency_is_official'], array_diff(array_keys($holdings['securities']['sec-1']), ['id', 'plaid_security_id']), 'a security keeps only its description');
    }

    // ---- answer validity -------------------------------------------------

    #[Test]
    public function a_holdings_answer_that_is_not_a_list_is_malformed_and_an_empty_list_is_valid(): void
    {
        $body = PlaidResponses::investmentHoldings($this->investmentAccounts(), [], [])['body'];

        $empty = InvestmentAnswer::holdings($this->decoded($body), self::USER);
        $this->assertNotNull($empty, 'holdings: [] is valid');
        $this->assertEqualsCanonicalizing(['acc-brokerage', 'acc-401k', 'acc-crypto'], $empty['covered'], 'every investment account in the answer is covered with no holdings');

        $object = $body;
        $object['holdings'] = ['a' => ['account_id' => 'acc-brokerage']];
        $this->assertNull(InvestmentAnswer::holdings($this->decoded($object), self::USER), 'an object');

        $missing = $body;
        unset($missing['holdings']);
        $this->assertNull(InvestmentAnswer::holdings($this->decoded($missing), self::USER), 'absent');

        $scalar = $body;
        $scalar['holdings'] = 'none';
        $this->assertNull(InvestmentAnswer::holdings($this->decoded($scalar), self::USER), 'a string');

        $this->assertNull(InvestmentAnswer::holdings([], self::USER), 'an empty body');
    }

    // ---- the holdings list bound (D11, B1) ------------------------------

    /** A body of $count holdings built as JSON text, each with every value at its widest. */
    private function wideBody(int $count, string $currency): string
    {
        $entry = fn (int $i) => '{"account_id":"acc-brokerage","security_id":"sec-wide","quantity":-1234567890123456789012.1234567890,'
            .'"institution_price":-123456789012345678.1234567890,"institution_price_as_of":"2026-12-04",'
            .'"institution_value":-123456789012345678.123456,"cost_basis":-123456789012345678.123456,'
            .'"iso_currency_code":null,"unofficial_currency_code":'.json_encode($currency).'}';
        $list = implode(',', array_map($entry, range(1, $count)));

        return '{"accounts":[{"account_id":"acc-brokerage","type":"investment","subtype":"brokerage"}],"holdings":['.$list.'],"securities":[{"security_id":"sec-wide","name":"Wide"}]}';
    }

    #[Test]
    public function two_thousand_typical_entries_fit_and_the_two_thousand_and_first_is_dropped_with_a_flag(): void
    {
        $this->assertSame(2000, PlaidInvestmentAccount::MAX_HOLDINGS);
        $this->assertSame(524288, PlaidInvestmentAccount::MAX_HOLDINGS_BYTES);

        $make = fn (int $n) => array_map(fn (int $i) => PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['quantity' => 10 + $i, 'institution_price' => 123.45]), range(1, $n));

        $fits = $this->holdings($make(2000));
        $this->assertNotNull($fits);
        $this->assertSame(2000, $fits['encoded']['acc-brokerage']['count']);
        $this->assertFalse($fits['encoded']['acc-brokerage']['truncated']);
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen($fits['encoded']['acc-brokerage']['json']), 'typical entries stay under the byte bound');

        $over = $this->holdings($make(2001));
        $this->assertNotNull($over);
        $this->assertSame(2000, $over['encoded']['acc-brokerage']['count'], 'the first 2000 in Plaid\'s order');
        $this->assertTrue($over['encoded']['acc-brokerage']['truncated']);
        $this->assertCount(2000, $over['holdings']['acc-brokerage']);
        $decoded = json_decode($over['encoded']['acc-brokerage']['json'], true);
        $this->assertSame('11.0000000000', $decoded[0]['quantity'], 'the first entry is Plaid\'s first');
        $this->assertSame('2010.0000000000', $decoded[1999]['quantity'], 'the last kept is Plaid\'s 2000th');
    }

    #[Test]
    public function the_byte_bound_binds_at_1669_maximum_width_ascii_entries(): void
    {
        $fits = InvestmentAnswer::holdings($this->decodeJson($this->wideBody(1669, 'USD_ABCDEFGHIJKL')), self::USER);
        $this->assertNotNull($fits);
        $this->assertSame(1669, $fits['encoded']['acc-brokerage']['count'], '1,669 fit');
        $this->assertFalse($fits['encoded']['acc-brokerage']['truncated']);
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen($fits['encoded']['acc-brokerage']['json']));

        $over = InvestmentAnswer::holdings($this->decodeJson($this->wideBody(1670, 'USD_ABCDEFGHIJKL')), self::USER);
        $this->assertNotNull($over);
        $this->assertSame(1669, $over['encoded']['acc-brokerage']['count'], 'the 1,670th truncates');
        $this->assertTrue($over['encoded']['acc-brokerage']['truncated']);
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen($over['encoded']['acc-brokerage']['json']));
    }

    #[Test]
    public function the_byte_bound_binds_at_1069_worst_width_entries_with_a_currency_outside_the_bmp(): void
    {
        $currency = str_repeat("\u{1D518}", 16);

        $fits = InvestmentAnswer::holdings($this->decodeJson($this->wideBody(1069, $currency)), self::USER);
        $this->assertNotNull($fits);
        $this->assertSame(1069, $fits['encoded']['acc-brokerage']['count']);
        $this->assertFalse($fits['encoded']['acc-brokerage']['truncated']);

        $over = InvestmentAnswer::holdings($this->decodeJson($this->wideBody(1070, $currency)), self::USER);
        $this->assertNotNull($over);
        $this->assertSame(1069, $over['encoded']['acc-brokerage']['count'], 'the 1,070th truncates');
        $this->assertTrue($over['encoded']['acc-brokerage']['truncated']);
        $this->assertLessThanOrEqual(PlaidInvestmentAccount::MAX_HOLDINGS_BYTES, strlen($over['encoded']['acc-brokerage']['json']));
    }

    #[Test]
    public function the_encoded_holdings_are_pure_ascii_with_escapes_and_unescaped_slashes(): void
    {
        $parsed = $this->holdings([
            PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['iso_currency_code' => '€']),
            PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', ['iso_currency_code' => 'A/B']),
        ]);

        $this->assertNotNull($parsed);
        $json = $parsed['encoded']['acc-brokerage']['json'];
        $this->assertSame(1, preg_match('/^[\x00-\x7F]*$/', $json), 'pure ASCII');
        $this->assertSame(strlen($json), mb_strlen($json), 'bytes equal characters');
        $this->assertStringContainsString('"\u20ac"', $json, 'a euro sign is stored as its escape');
        $this->assertStringContainsString('A/B', $json, 'a slash is not escaped');
        $this->assertStringNotContainsString('A\/B', $json);
        $this->assertSame(2, $parsed['encoded']['acc-brokerage']['count']);
        $this->assertSame(self::EXPECTED_ENTRY_KEYS, array_keys(json_decode($json, true)[0]));
        foreach (json_decode($json, true) as $entry) {
            foreach (['quantity', 'price', 'value', 'cost_basis'] as $key) {
                $this->assertIsString($entry[$key], "{$key} is a string in the stored list");
            }
        }
    }

    #[Test]
    public function an_account_without_holdings_encodes_to_an_empty_list(): void
    {
        $parsed = $this->holdings([PlaidResponses::investmentHolding('acc-brokerage', 'sec-1')]);

        $this->assertNotNull($parsed);
        $this->assertSame('[]', $parsed['encoded']['acc-401k']['json']);
        $this->assertSame(0, $parsed['encoded']['acc-401k']['count']);
        $this->assertFalse($parsed['encoded']['acc-401k']['truncated']);
    }

    // ---- securities --------------------------------------------------------

    #[Test]
    public function securities_are_keyed_by_plaid_id_and_an_unreadable_id_is_not_stored(): void
    {
        $parsed = $this->holdings([PlaidResponses::investmentHolding('acc-brokerage', 'sec-1')], null, [
            PlaidResponses::investmentSecurity('sec-1', ['name' => 'Fixture Index Fund', 'ticker_symbol' => 'FIXF', 'type' => 'etf']),
            PlaidResponses::investmentSecurity('bad id!'),
            PlaidResponses::investmentSecurity(str_repeat('s', 65)),
        ]);

        $this->assertNotNull($parsed);
        $this->assertSame(['sec-1'], array_keys($parsed['securities']));
        $this->assertSame('Fixture Index Fund', $parsed['securities']['sec-1']['name']);
        $this->assertSame('FIXF', $parsed['securities']['sec-1']['ticker_symbol']);
        $this->assertSame('etf', $parsed['securities']['sec-1']['type']);
        $this->assertSame('USD', $parsed['securities']['sec-1']['currency_code']);
        $this->assertTrue($parsed['securities']['sec-1']['currency_is_official']);

        $direct = InvestmentAnswer::securities([PlaidResponses::investmentSecurity('sec-2', ['name' => 'Two'])], self::USER);
        $this->assertSame(['sec-2'], array_keys($direct), 'securities() alone gives the same map');
        $this->assertSame('Two', $direct['sec-2']['name']);
    }
}
