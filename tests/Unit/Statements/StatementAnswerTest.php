<?php

namespace Tests\Unit\Statements;

use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Statements\StatementAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * StatementAnswer is pure. Every body here is built by PlaidResponses and
 * decoded through the real PlaidClient decoding path, so a number arrives as
 * the type Plaid sent it.
 *
 * parse($body) gives a map of Plaid account id to the list of that account's
 * statements, each {plaid_statement_id, period_year, period_month, posted_on},
 * in Plaid's order, or null when the answer is malformed.
 */
class StatementAnswerTest extends TestCase
{
    private const ENTRY_KEYS = ['plaid_statement_id', 'period_year', 'period_month', 'posted_on'];

    /** Values that are never stored, whatever Plaid sends (R1, FR-032). */
    private const NEVER_KEPT = [
        'SENTINEL-FULL-NUMBER-123456789012', 'SENTINEL-STATEMENT-INSTITUTION-NAME', 'Fixture Checking', 'Fixture Savings',
        'item-fixture-0001', 'ins_fixture_1', 'credit card', 'account_official_name', 'account_mask',
    ];

    // ---- helpers ---------------------------------------------------------

    /** The body as post() hands it over: the response JSON through the client's own decode(). */
    private function decoded(array $body): array
    {
        $decoded = (new ReflectionMethod(PlaidClient::class, 'decode'))->invoke(null, (string) json_encode($body));
        $this->assertIsArray($decoded, 'premise: the real decoding path returns the body');

        return $decoded;
    }

    /** @param list<array> $accounts statementAccount() results */
    private function parse(array $accounts): ?array
    {
        return StatementAnswer::parse($this->decoded(PlaidResponses::statementsList($accounts)['body']));
    }

    /** The statements of one account of a parsed answer, asserting the account is there. */
    private function statementsOf(?array $parsed, string $accountId): array
    {
        $this->assertNotNull($parsed, 'premise: the answer parses');
        $this->assertArrayHasKey($accountId, $parsed, "the parsed answer has account {$accountId}");

        return $parsed[$accountId];
    }

    /** Every statement id anywhere in a parsed answer. */
    private function allIds(array $parsed): array
    {
        $ids = [];
        foreach ($parsed as $statements) {
            foreach ($statements as $entry) {
                $ids[] = $entry['plaid_statement_id'];
            }
        }

        return $ids;
    }

    private function one(array $statementOverrides = [], array $statement = ['stmt-1', 3, 2026, '2026-04-01']): ?array
    {
        $entry = PlaidResponses::statement(...$statement);

        return $this->parse([PlaidResponses::statementAccount('acc-checking', [array_replace($entry, $statementOverrides)])]);
    }

    // ---- the happy answer ----------------------------------------------------

    #[Test]
    public function statements_come_out_keyed_by_plaid_account_id_in_plaids_order_with_only_the_four_kept_values(): void
    {
        $parsed = $this->parse([
            PlaidResponses::statementAccount('acc-checking', [
                PlaidResponses::statement('stmt-b', 3, 2026, '2026-04-01'),
                PlaidResponses::statement('stmt-a', 2, 2026, '2026-03-01'),
            ]),
            PlaidResponses::statementAccount('acc-savings', [PlaidResponses::statement('stmt-c', 12, 2025, '2026-01-01')], ['account_name' => 'Fixture Savings', 'account_subtype' => 'savings']),
        ]);

        $this->assertSame(['acc-checking', 'acc-savings'], array_keys($parsed));
        $checking = $this->statementsOf($parsed, 'acc-checking');
        $this->assertSame(['stmt-b', 'stmt-a'], array_column($checking, 'plaid_statement_id'), "Plaid's order is kept");
        foreach ($checking as $entry) {
            $this->assertSame(self::ENTRY_KEYS, array_keys($entry));
        }
        $this->assertSame(['plaid_statement_id' => 'stmt-b', 'period_year' => 2026, 'period_month' => 3, 'posted_on' => '2026-04-01'], $checking[0]);
        $this->assertSame(['plaid_statement_id' => 'stmt-c', 'period_year' => 2025, 'period_month' => 12, 'posted_on' => '2026-01-01'], $this->statementsOf($parsed, 'acc-savings')[0]);
    }

    #[Test]
    public function the_names_masks_types_institution_and_item_never_come_out(): void
    {
        $parsed = $this->parse([PlaidResponses::statementAccount('acc-checking', [PlaidResponses::statement('stmt-1', 3, 2026, '2026-04-01')])]);

        $text = json_encode($parsed);
        foreach (self::NEVER_KEPT as $needle) {
            $this->assertStringNotContainsString($needle, (string) $text, "{$needle} is never kept");
        }
        foreach (['account_name', 'account_official_name', 'account_mask', 'account_type', 'account_subtype', 'institution_name', 'item_id', 'request_id'] as $key) {
            $this->assertStringNotContainsString($key, (string) $text, $key);
        }
    }

    #[Test]
    public function two_statements_for_one_period_are_both_kept_in_plaids_order(): void
    {
        $parsed = $this->parse([PlaidResponses::statementAccount('acc-checking', [
            PlaidResponses::statement('stmt-first', 3, 2026, '2026-04-01'),
            PlaidResponses::statement('stmt-second', 3, 2026, '2026-04-02'),
        ])]);

        $this->assertSame(['stmt-first', 'stmt-second'], array_column($this->statementsOf($parsed, 'acc-checking'), 'plaid_statement_id'));
    }

    #[Test]
    public function an_answer_with_no_accounts_or_accounts_with_no_statements_is_valid_and_empty(): void
    {
        $none = $this->parse([]);
        $this->assertSame([], $none, 'accounts: [] is a valid answer with nothing in it');

        $empty = $this->parse([
            PlaidResponses::statementAccount('acc-checking', []),
            PlaidResponses::statementAccount('acc-savings', []),
        ]);
        $this->assertIsArray($empty, 'accounts with statements: [] are valid');
        $this->assertSame([], $this->allIds($empty));
    }

    // ---- ids -----------------------------------------------------------------

    /** @return array<string, array{0: mixed}> */
    public static function badAccountIds(): array
    {
        return [
            'a 65-character id'   => [str_repeat('a', 65)],
            'a non-ASCII id'      => ['acc-é'],
            'an empty id'         => [''],
            'an id with a space'  => ['acc 1'],
            'an id with a slash'  => ['acc/1'],
            'an id that is a number' => [12345],
            'an id that is null'  => [null],
        ];
    }

    #[Test]
    #[DataProvider('badAccountIds')]
    public function an_account_id_that_fails_the_pattern_skips_every_statement_under_it_and_the_rest_is_kept(mixed $badId): void
    {
        $parsed = $this->parse([
            PlaidResponses::statementAccount('acc-ok', [PlaidResponses::statement('stmt-ok', 3, 2026, '2026-04-01')]),
            PlaidResponses::statementAccount('acc-bad', [PlaidResponses::statement('stmt-under-bad', 3, 2026, '2026-04-01')], ['account_id' => $badId]),
        ]);

        $this->assertNotNull($parsed, 'the answer is still processed');
        $this->assertSame(['stmt-ok'], $this->allIds($parsed), 'the statement under the bad account is skipped, the other kept');
    }

    #[Test]
    public function an_account_id_of_64_characters_is_kept(): void
    {
        $id = str_repeat('a', 64);
        $parsed = $this->parse([PlaidResponses::statementAccount($id, [PlaidResponses::statement('stmt-1', 3, 2026, '2026-04-01')])]);

        $this->assertSame(['stmt-1'], array_column($this->statementsOf($parsed, $id), 'plaid_statement_id'));
    }

    /** @return array<string, array{0: mixed}> */
    public static function badStatementIds(): array
    {
        return [
            'a 129-character id' => [str_repeat('a', 129)],
            'a non-ASCII id'     => ['statement-é-id'],
            'an empty id'        => [''],
            'an id with a dot'   => ['stmt.1'],
            'an id with a space' => ['stmt 1'],
            'an id that is a number' => [12345],
            'an id that is null' => [null],
            'an id that is a list' => [['stmt-1']],
        ];
    }

    #[Test]
    #[DataProvider('badStatementIds')]
    public function a_statement_id_that_fails_the_pattern_skips_the_entry_and_is_never_cut(mixed $badId): void
    {
        $parsed = $this->parse([PlaidResponses::statementAccount('acc-checking', [
            PlaidResponses::statement('stmt-before', 3, 2026, '2026-04-01'),
            PlaidResponses::statement('x', 3, 2026, '2026-04-01', ['statement_id' => $badId]),
            PlaidResponses::statement('stmt-after', 4, 2026, '2026-05-01'),
        ])]);

        $this->assertSame(['stmt-before', 'stmt-after'], array_column($this->statementsOf($parsed, 'acc-checking'), 'plaid_statement_id'));
        if (is_string($badId) && $badId !== '') {
            $this->assertStringNotContainsString(substr($badId, 0, 64), (string) json_encode($parsed), 'no cut piece of the bad id survives');
        }
    }

    #[Test]
    public function a_statement_id_of_128_characters_is_kept_whole_and_the_allowed_characters_pass(): void
    {
        $long = str_repeat('a', 128);
        $mixed = 'AZaz09_-';
        $parsed = $this->parse([PlaidResponses::statementAccount('acc-checking', [
            PlaidResponses::statement($long, 3, 2026, '2026-04-01'),
            PlaidResponses::statement($mixed, 4, 2026, '2026-05-01'),
        ])]);

        $this->assertSame([$long, $mixed], array_column($this->statementsOf($parsed, 'acc-checking'), 'plaid_statement_id'));
    }

    // ---- period --------------------------------------------------------------

    /** @return array<string, array{0: mixed, 1: mixed}> year, month */
    public static function badPeriods(): array
    {
        return [
            'month 13'          => [2026, 13],
            'month 0'           => [2026, 0],
            'year as a string'  => ['2026', 3],
            'month as a string' => [2026, '3'],
            'year 1899'         => [1899, 3],
            'year 2200'         => [2200, 3],
            'year null'         => [null, 3],
            'month null'        => [2026, null],
            'a fractional year' => [2026.5, 3],
        ];
    }

    #[Test]
    #[DataProvider('badPeriods')]
    public function an_unusable_year_or_month_makes_both_null_and_keeps_the_statement(mixed $year, mixed $month): void
    {
        $parsed = $this->one(['year' => $year, 'month' => $month]);
        $entry = $this->statementsOf($parsed, 'acc-checking')[0];

        $this->assertSame('stmt-1', $entry['plaid_statement_id'], 'the statement is kept');
        $this->assertArrayHasKey('period_year', $entry);
        $this->assertArrayHasKey('period_month', $entry);
        $this->assertNull($entry['period_year'], 'both are null together');
        $this->assertNull($entry['period_month'], 'both are null together');
        $this->assertSame('2026-04-01', $entry['posted_on'], 'the posted date is judged on its own');
    }

    #[Test]
    public function the_period_boundaries_are_kept(): void
    {
        foreach ([[1900, 1], [2199, 12], [2026, 1], [2026, 12]] as [$year, $month]) {
            $entry = $this->statementsOf($this->one(['year' => $year, 'month' => $month]), 'acc-checking')[0];
            $this->assertSame($year, $entry['period_year'], "{$year}-{$month}");
            $this->assertSame($month, $entry['period_month'], "{$year}-{$month}");
        }
    }

    // ---- posted date ---------------------------------------------------------

    /** @return array<string, array{0: mixed}> */
    public static function badPostedDates(): array
    {
        return [
            'a day that does not exist' => ['2026-02-30'],
            'null'                      => [null],
            'a word'                    => ['soon'],
            'no zero padding'           => ['2026-1-5'],
            'a datetime'                => ['2026-04-01T00:00:00Z'],
            'year 1899'                 => ['1899-12-31'],
            'year 2200'                 => ['2200-01-01'],
            'a number'                  => [20260401],
        ];
    }

    #[Test]
    #[DataProvider('badPostedDates')]
    public function an_unusable_posted_date_is_null_and_the_statement_and_its_period_are_kept(mixed $posted): void
    {
        $entry = $this->statementsOf($this->one(['date_posted' => $posted]), 'acc-checking')[0];

        $this->assertArrayHasKey('posted_on', $entry);
        $this->assertNull($entry['posted_on']);
        $this->assertSame(2026, $entry['period_year']);
        $this->assertSame(3, $entry['period_month']);
    }

    #[Test]
    public function a_leap_day_and_the_boundary_years_are_valid_posted_dates(): void
    {
        foreach (['2024-02-29', '1900-01-01', '2199-12-31'] as $date) {
            $this->assertSame($date, $this->statementsOf($this->one(['date_posted' => $date]), 'acc-checking')[0]['posted_on'], $date);
        }
        $this->assertNull($this->statementsOf($this->one(['date_posted' => '2025-02-29']), 'acc-checking')[0]['posted_on'], '2025 is not a leap year');
    }

    // ---- malformed shapes ----------------------------------------------------

    #[Test]
    public function an_answer_whose_accounts_is_not_a_list_is_malformed(): void
    {
        foreach ([null, 'none', 5, ['acc-checking' => ['statements' => []]]] as $accounts) {
            $body = PlaidResponses::statementsList([])['body'];
            $body['accounts'] = $accounts;

            $this->assertNull(StatementAnswer::parse($this->decoded($body)), 'accounts: '.json_encode($accounts));
        }

        $body = PlaidResponses::statementsList([])['body'];
        unset($body['accounts']);
        $this->assertNull(StatementAnswer::parse($this->decoded($body)), 'no accounts key');
        $this->assertNull(StatementAnswer::parse([]), 'an empty body');
    }

    #[Test]
    public function an_account_or_statement_entry_that_is_not_an_object_is_skipped(): void
    {
        $body = PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [
                PlaidResponses::statement('stmt-1', 3, 2026, '2026-04-01'),
                'not an object',
                7,
                null,
                PlaidResponses::statement('stmt-2', 4, 2026, '2026-05-01'),
            ]),
            PlaidResponses::statementAccount('acc-savings', [PlaidResponses::statement('stmt-3', 3, 2026, '2026-04-01')]),
        ])['body'];
        array_splice($body['accounts'], 1, 0, ['a string account', 12, null]);

        $parsed = StatementAnswer::parse($this->decoded($body));

        $this->assertNotNull($parsed);
        $this->assertSame(['stmt-1', 'stmt-2', 'stmt-3'], $this->allIds($parsed));
    }

    #[Test]
    public function an_account_whose_statements_is_not_a_list_gives_no_statements_and_does_not_fail_the_answer(): void
    {
        $body = PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [], ['statements' => 'none']),
            PlaidResponses::statementAccount('acc-savings', [PlaidResponses::statement('stmt-1', 3, 2026, '2026-04-01')]),
        ])['body'];

        $parsed = StatementAnswer::parse($this->decoded($body));

        $this->assertNotNull($parsed);
        $this->assertSame(['stmt-1'], $this->allIds($parsed));
    }

    #[Test]
    public function the_parser_does_not_decide_which_accounts_clarion_holds(): void
    {
        $parsed = $this->parse([
            PlaidResponses::statementAccount('acc-unknown-to-clarion', [PlaidResponses::statement('stmt-1', 3, 2026, '2026-04-01')]),
            PlaidResponses::statementAccount('acc-card', [PlaidResponses::statement('stmt-2', 3, 2026, '2026-04-01')], ['account_type' => 'credit']),
        ]);

        $this->assertSame(['acc-unknown-to-clarion', 'acc-card'], array_keys($parsed), 'every well-formed account is returned; the writer filters by held accounts');
    }
}
