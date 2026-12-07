<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Sync\ProductRefusals;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AsksForNewLinkTokens;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What a new link's token asks Plaid for when statements is the third
 * optional product, how a refusal is narrowed down (every branch of the
 * ladder for three products, at most six calls on the first refused click),
 * what Plaid's refusal of the statements date object does, and what the link
 * shows afterwards. The token comes from `POST /link-token` with no link
 * named. Every answer to the token request, refusals included, comes from the
 * local stand-in through the real Guzzle client; links are made through
 * `POST /items` and their queued download with the other Plaid calls scripted
 * at the HTTP transport.
 *
 * The suite baseline has every new-link switch of the newer products off, so
 * each test names the switches it needs.
 *
 * Ladder notation: a set of products is written with the letters l
 * (liabilities), i (investments) and s (statements) in that order, '' for
 * transactions only. An answer string has one letter per call: P refused for
 * the plan, N the institution lacks the product, O accepted, V refused with
 * INVALID_REQUEST / INVALID_FIELD, W with INVALID_REQUEST / UNKNOWN_FIELDS,
 * X with INVALID_INPUT / INVALID_FIELD.
 */
class NewLinkStatementsTest extends TestCase
{
    use AsksForNewLinkTokens, ChecksStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;
    private string $fingerprint;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->fingerprint = (string) $this->sentinelCredentials($this->owner)->key_fingerprint;
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
        $this->useHours();
    }

    // ---- helpers -----------------------------------------------------

    private const LETTERS = ['l' => 'liabilities', 'i' => 'investments', 's' => 'statements'];

    /** @return list<string> */
    private static function setOf(string $letters): array
    {
        return array_map(fn (string $letter) => self::LETTERS[$letter], $letters === '' ? [] : str_split($letters));
    }

    private static function failureOf(string $letter): array
    {
        return match ($letter) {
            'V' => ['INVALID_REQUEST', 'INVALID_FIELD'],
            'W' => ['INVALID_REQUEST', 'UNKNOWN_FIELDS'],
            'X' => ['INVALID_INPUT', 'INVALID_FIELD'],
        };
    }

    /** @return list<array> the stand-in's behaviours for an answer string */
    private function answersOf(string $answers): array
    {
        $behaviours = [];
        foreach (str_split($answers) as $position => $letter) {
            $behaviours[] = match ($letter) {
                'P' => $this->planRefusal(),
                'N' => $this->notSupported(),
                'O' => $this->okToken('link-sandbox-ok-'.($position + 1)),
                default => $this->refusal(...self::failureOf($letter)),
            };
        }

        return $behaviours;
    }

    private function seedRefusal(string $product, int $hours = 5): void
    {
        ProductRefusals::remember((string) $this->owner->id, $this->fingerprint, $product, 'INVALID_PRODUCT', Carbon::now());
        DB::table('plaid_product_refusals')->where('product', $product)->update(['retry_at' => Carbon::now()->addHours($hours)]);
    }

    /** @param list<string> $calls the sets each call must have asked for, as letters */
    private function assertCalls(array $calls, string $why = ''): void
    {
        $seen = $this->tokenCalls();
        $this->assertCount(count($calls), $seen, $why.' the number of calls');
        $this->assertLessThanOrEqual(6, count($seen), 'never more than six calls on one click');
        foreach ($calls as $n => $letters) {
            $this->assertAsked($seen[$n], self::setOf($letters), $why.' call '.($n + 1));
        }
    }

    /**
     * The refusals the click left, apart from the ones the test seeded.
     *
     * @param list<string> $keys
     */
    private function assertRemembered(array $keys, ?string $dropCode, array $seeded = []): void
    {
        sort($keys);
        $this->assertSame($keys, $this->refusalKeys(), 'the remembered refusals');
        foreach ($this->refusalsByProduct() as $key => $row) {
            if (in_array($key, $seeded, true)) {
                continue;
            }
            $this->assertSame($this->afterHoursOf($key), $this->retryAtOf($row), "{$key}: now + its own hours + 1 s");
            $this->assertSame($this->owner->id, $row['user_id']);
            $this->assertSame($this->fingerprint, $row['key_fingerprint']);
            $expectedCode = $key === 'statements:inferred' && $dropCode !== null ? self::failureOf($dropCode)[1] : 'INVALID_PRODUCT';
            $this->assertSame($expectedCode, $row['last_error_code'], "{$key}: the code that taught it");
        }
    }

    private function statementsOf(string $itemId): array
    {
        $link = $this->statementLinkOf($this->owner, $itemId);
        $this->assertArrayHasKey('statements', $link, 'the link carries a statements block');

        return $link['statements'];
    }

    /** A link of the owner made the way a user makes one (POST /items, queued download), with a checking account. */
    private function newCheckingLink(string $key = 'k1'): string
    {
        $this->plaid->bind($this->app);
        $id = $this->linkStatementsLink($this->owner, $this->plaid, $key);
        $this->server->bind($this->app);

        return $id;
    }

    // ---- what the token asks for ----------------------------------------

    public static function switchSettings(): array
    {
        return [
            'all three on'          => [true, true, true, 'lis'],
            'statements off'        => [true, true, false, 'li'],
            'investments off'       => [true, false, true, 'ls'],
            'liabilities off'       => [false, true, true, 'is'],
            'only statements'       => [false, false, true, 's'],
            'only investments'      => [false, true, false, 'i'],
            'only liabilities'      => [true, false, false, 'l'],
            'all three off'         => [false, false, false, ''],
        ];
    }

    #[Test]
    #[DataProvider('switchSettings')]
    public function the_token_asks_for_each_enabled_product_as_an_optional_one_in_a_single_call(bool $l, bool $i, bool $s, string $expected): void
    {
        $this->switches($l, $i, $s);
        $this->tokenAnswers($this->okToken('link-sandbox-first'));

        $response = $this->click();

        $response->assertOk()->assertExactJson(['link_token' => 'link-sandbox-first', 'expiration' => '2026-12-04T14:00:00Z']);
        $this->assertCalls([$expected]);
        $this->assertSame([], $this->refusalsByProduct(), 'asking leaves no refusal behind');
    }

    #[Test]
    public function the_first_call_carries_the_three_products_the_statements_object_and_nothing_else_new(): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers($this->okToken());

        $this->click()->assertOk();

        $body = $this->tokenCalls()[0]['body'];
        $this->assertSame(['liabilities', 'investments', 'statements'], $body['optional_products'] ?? null);
        $this->assertSame(['start_date' => '2024-12-05', 'end_date' => '2026-12-05'], $body['statements'] ?? null, 'ends yesterday, starts 730 days earlier');
        $this->assertEqualsCanonicalizing(
            ['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'products', 'transactions', 'optional_products', 'statements'],
            array_keys($body),
            'only the statements object is new',
        );
        $this->assertSame(['transactions'], $body['products']);
    }

    #[Test]
    public function with_the_statements_switch_off_the_body_is_the_two_product_body_without_the_object(): void
    {
        $this->switches(true, true, false);
        $this->tokenAnswers($this->okToken());

        $this->click()->assertOk();

        $body = $this->tokenCalls()[0]['body'];
        $this->assertSame(['liabilities', 'investments'], $body['optional_products'] ?? null);
        $this->assertEqualsCanonicalizing(
            ['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'products', 'transactions', 'optional_products'],
            array_keys($body),
            'what main sends',
        );
    }

    #[Test]
    public function with_only_statements_enabled_the_token_asks_for_statements_and_its_object(): void
    {
        $this->switches(false, false, true);
        $this->tokenAnswers($this->okToken());

        $this->click()->assertOk();

        $body = $this->tokenCalls()[0]['body'];
        $this->assertSame(['statements'], $body['optional_products'] ?? null);
        $this->assertArrayHasKey('statements', $body);
        $this->assertEqualsCanonicalizing(
            ['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'products', 'transactions', 'optional_products', 'statements'],
            array_keys($body),
        );
    }

    public static function ranges(): array
    {
        return [
            'the default 24 months'                       => ['2026-12-06 09:00:00', 24, '2024-12-05', '2026-12-05'],
            'a month less than a year'                    => ['2026-12-06 09:00:00', 3, '2026-09-05', '2026-12-05'],
            'more than two years is cut to 730 days'      => ['2026-12-06 09:00:00', 60, '2024-12-05', '2026-12-05'],
            'yesterday in UTC just after midnight'        => ['2026-03-01 00:10:00', 24, '2024-02-29', '2026-02-28'],
            'the cut across a leap day'                   => ['2028-03-02 12:00:00', 24, '2026-03-02', '2028-03-01'],
        ];
    }

    #[Test]
    #[DataProvider('ranges')]
    public function the_statements_range_ends_yesterday_in_utc_and_is_never_over_730_days(string $now, int $months, string $start, string $end): void
    {
        $this->travelTo(Carbon::parse($now, 'UTC'));
        config(['plaid-integration.statements_history_months' => $months]);
        $this->switches(false, false, true);
        $this->tokenAnswers($this->okToken());

        $this->click()->assertOk();

        $this->assertSame(['start_date' => $start, 'end_date' => $end], $this->tokenCalls()[0]['body']['statements'] ?? null);
    }

    // ---- the ladder for three products -------------------------------------

    /** answers => [calls, remembered, token, next set] */
    public static function plainLadder(): array
    {
        return [
            'accepted at once'                                   => ['O',      ['lis'], [], 1, 'lis'],
            'plan: li accepted, statements inferred'             => ['PO',     ['lis', 'li'], ['statements:inferred'], 2, 'li'],
            'li, l accepted, then ls accepted'                   => ['PPOO',   ['lis', 'li', 'l', 'ls'], ['investments:inferred'], 4, 'ls'],
            'li, l accepted, ls refused for the plan'            => ['PPOP',   ['lis', 'li', 'l', 'ls'], ['investments:inferred', 'statements:inferred'], 3, 'l'],
            'li, l accepted, ls lacks the institution'           => ['PPON',   ['lis', 'li', 'l', 'ls'], ['investments:inferred'], 3, 'ls'],
            'l not supported, s alone accepted'                  => ['PPNO',   ['lis', 'li', 'l', 's'], [], 4, 'lis'],
            'l not supported, s alone refused for the plan'      => ['PPNPO',  ['lis', 'li', 'l', 's', ''], ['statements'], 5, 'li'],
            'l not supported, s alone not supported'             => ['PPNNO',  ['lis', 'li', 'l', 's', ''], [], 5, 'lis'],
            'l refused, i accepted, then is accepted'            => ['PPPOO',  ['lis', 'li', 'l', 'i', 'is'], ['liabilities'], 5, 'is'],
            'l refused, i accepted, is refused for the plan'     => ['PPPOP',  ['lis', 'li', 'l', 'i', 'is'], ['liabilities', 'statements:inferred'], 4, 'i'],
            'l refused, i accepted, is not supported'            => ['PPPON',  ['lis', 'li', 'l', 'i', 'is'], ['liabilities'], 4, 'is'],
            'l and i refused, s alone accepted'                  => ['PPPPO',  ['lis', 'li', 'l', 'i', 's'], ['liabilities', 'investments'], 5, 's'],
            'all three refused, transactions only'               => ['PPPPPO', ['lis', 'li', 'l', 'i', 's', ''], ['liabilities', 'investments', 'statements'], 6, ''],
            'l and i refused, s not supported'                   => ['PPPPNO', ['lis', 'li', 'l', 'i', 's', ''], ['liabilities', 'investments'], 6, 's'],
            'l refused, i not supported, s alone accepted'       => ['PPPNO',  ['lis', 'li', 'l', 'i', 's'], ['liabilities'], 5, 'is'],
            'l refused, i and s not supported'                   => ['PPPNNO', ['lis', 'li', 'l', 'i', 's', ''], ['liabilities'], 6, 'is'],
            'li not supported, transactions only'                => ['PNO',    ['lis', 'li', ''], [], 3, 'lis'],
            'lis not supported, transactions only'               => ['NO',     ['lis', ''], [], 2, 'lis'],
        ];
    }

    /** @param list<string> $calls @param list<string> $remembered */
    #[Test]
    #[DataProvider('plainLadder')]
    public function every_branch_of_the_ladder_asks_what_it_must_remembers_what_it_learned_and_costs_one_call_next_time(
        string $answers, array $calls, array $remembered, int $token, string $next,
    ): void {
        $this->runLadder($answers, $calls, $remembered, $token, $next, null);
    }

    /** answers with a V in place of the refusal of the statements object, same notation */
    public static function dropLadder(): array
    {
        return [
            'the first call is refused, li accepted'                         => ['VO',     ['lis', 'li'], ['statements:inferred'], 2, 'li'],
            'the first call is refused, then the whole two-product ladder'   => ['VPPPO',  ['lis', 'li', 'l', 'i', ''], ['investments', 'liabilities', 'statements:inferred'], 5, ''],
            'the first call is refused, li refused, l accepted'              => ['VPO',    ['lis', 'li', 'l'], ['investments:inferred', 'statements:inferred'], 3, 'l'],
            'the first call is refused, l refused, i accepted'               => ['VPPO',   ['lis', 'li', 'l', 'i'], ['liabilities', 'statements:inferred'], 4, 'i'],
            'the first call is refused, li not supported'                    => ['VNO',    ['lis', 'li', ''], ['statements:inferred'], 3, 'li'],
            'ls is refused after l was accepted alone'                       => ['PPOV',   ['lis', 'li', 'l', 'ls'], ['investments:inferred', 'statements:inferred'], 3, 'l'],
            'is is refused after i was accepted alone'                       => ['PPPOV',  ['lis', 'li', 'l', 'i', 'is'], ['liabilities', 'statements:inferred'], 4, 'i'],
            's alone is refused after l was not supported'                   => ['PPNVO',  ['lis', 'li', 'l', 's', ''], ['statements:inferred'], 5, 'li'],
            's alone is refused after l and i were refused'                  => ['PPPPVO', ['lis', 'li', 'l', 'i', 's', ''], ['liabilities', 'investments', 'statements:inferred'], 6, ''],
            's alone is refused after i was not supported'                   => ['PPPNVO', ['lis', 'li', 'l', 'i', 's', ''], ['liabilities', 'statements:inferred'], 6, 'i'],
        ];
    }

    public static function dropLadderForEachCode(): array
    {
        $cases = [];
        foreach (self::dropLadder() as $label => $case) {
            foreach (['V', 'W', 'X'] as $code) {
                $cases["{$label} ({$code})"] = [str_replace('V', $code, $case[0]), $case[1], $case[2], $case[3], $case[4], $code];
            }
        }

        return $cases;
    }

    /** @param list<string> $calls @param list<string> $remembered */
    #[Test]
    #[DataProvider('dropLadderForEachCode')]
    public function a_refused_statements_date_object_drops_statements_remembers_it_inferred_and_never_blocks_linking(
        string $answers, array $calls, array $remembered, int $token, string $next, string $code,
    ): void {
        $this->runLadder($answers, $calls, $remembered, $token, $next, $code);
    }

    /** @param list<string> $calls @param list<string> $remembered */
    private function runLadder(string $answers, array $calls, array $remembered, int $token, string $next, ?string $dropCode): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers(...$this->answersOf($answers));

        $response = $this->click();

        $response->assertOk()->assertExactJson(['link_token' => 'link-sandbox-ok-'.$token, 'expiration' => '2026-12-04T14:00:00Z']);
        $this->assertCalls($calls, 'first click');
        $this->assertSame(strlen($answers), count($this->tokenCalls()), 'premise: every scripted answer was used');
        $this->assertRemembered($remembered, $dropCode);

        $this->tokenAnswers($this->okToken('link-sandbox-next'));
        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-next']);
        $this->assertCount(count($calls) + 1, $this->tokenCalls(), 'the next click costs exactly one call');
        $this->assertAsked($this->tokenCalls()[count($calls)], self::setOf($next), 'the next click asks for the exact remaining set');
    }

    // ---- the drop at each first-call set ------------------------------------

    /** seeded explicit refusals, switches, answers => calls, remembered, next */
    public static function firstCallSets(): array
    {
        return [
            'lis'                                        => [[], [true, true, true], 'VO', ['lis', 'li'], ['statements:inferred'], 'li'],
            'ls (investments refused for the keys)'       => [['investments'], [true, true, true], 'VO', ['ls', 'l'], ['investments', 'statements:inferred'], 'l'],
            'is (liabilities refused for the keys)'       => [['liabilities'], [true, true, true], 'VO', ['is', 'i'], ['liabilities', 'statements:inferred'], 'i'],
            's alone (the other two refused)'             => [['liabilities', 'investments'], [true, true, true], 'VO', ['s', ''], ['liabilities', 'investments', 'statements:inferred'], ''],
            's alone (the other switches off)'            => [[], [false, false, true], 'VO', ['s', ''], ['statements:inferred'], ''],
            'ls (investments switch off)'                 => [[], [true, false, true], 'VO', ['ls', 'l'], ['statements:inferred'], 'l'],
        ];
    }

    public static function firstCallSetsForEachCode(): array
    {
        $cases = [];
        foreach (self::firstCallSets() as $label => [$seeded, $switches, $answers, $calls, $remembered, $next]) {
            foreach (['V', 'W', 'X'] as $code) {
                $cases["{$label} ({$code})"] = [$seeded, $switches, str_replace('V', $code, $answers), $calls, $remembered, $next, $code];
            }
        }

        return $cases;
    }

    /** @param list<string> $seeded @param list<bool> $switches @param list<string> $calls @param list<string> $remembered */
    #[Test]
    #[DataProvider('firstCallSetsForEachCode')]
    public function the_drop_works_at_each_set_the_first_call_can_hold_statements_in(
        array $seeded, array $switches, string $answers, array $calls, array $remembered, string $next, string $code,
    ): void {
        $this->switches(...$switches);
        foreach ($seeded as $product) {
            $this->seedRefusal($product);
        }
        $this->tokenAnswers(...$this->answersOf($answers));

        $response = $this->click();

        $response->assertOk();
        $this->assertCalls($calls, 'first click');
        $this->assertRemembered($remembered, $code, $seeded);
        $this->assertArrayNotHasKey('statements', $this->refusalsByProduct(), 'no explicit refusal');
        $inferred = $this->refusalsByProduct()['statements:inferred'] ?? null;
        $this->assertNotNull($inferred, 'the drop is remembered as an inferred refusal');
        $this->assertSame($this->afterHoursOf('statements'), $this->retryAtOf($inferred), 'now + statements_plan_unavailable_hours + 1 s');

        $this->tokenAnswers($this->okToken('link-sandbox-next'));
        $this->click()->assertOk();
        $this->assertCount(count($calls) + 1, $this->tokenCalls(), 'the next click costs one call');
        $this->assertAsked($this->tokenCalls()[count($calls)], self::setOf($next), 'without statements');
    }

    #[Test]
    #[DataProvider('invalidCodes')]
    public function a_refusal_of_a_set_without_statements_is_still_the_existing_502(string $code): void
    {
        $this->switches(true, true, false);
        $this->tokenAnswers(...$this->answersOf($code));

        $this->click()->assertStatus(502)->assertExactJson([
            'error'   => 'plaid_unavailable',
            'message' => 'Plaid could not be reached. Please try again in a few minutes.',
        ]);

        $this->assertCalls(['li']);
        $this->assertSame([], $this->refusalsByProduct(), 'nothing is remembered');
    }

    public static function invalidCodes(): array
    {
        return ['INVALID_FIELD' => ['V'], 'another INVALID_REQUEST code' => ['W'], 'INVALID_FIELD of another type' => ['X']];
    }

    public static function setsWithoutStatementsAfterTheDrop(): array
    {
        $cases = [];
        foreach (['V', 'W', 'X'] as $code) {
            $cases["li after a plan refusal ({$code})"] = ['P'.$code, ['lis', 'li'], []];
            $cases["l alone after two plan refusals ({$code})"] = ['PP'.$code, ['lis', 'li', 'l'], []];
            $cases["i alone after three plan refusals ({$code})"] = ['PPP'.$code, ['lis', 'li', 'l', 'i'], ['liabilities']];
            $cases["li after the first call was dropped ({$code})"] = [$code.$code, ['lis', 'li'], ['statements:inferred']];
        }

        return $cases;
    }

    /** @param list<string> $calls @param list<string> $remembered */
    #[Test]
    #[DataProvider('setsWithoutStatementsAfterTheDrop')]
    public function the_same_refusal_to_a_set_without_statements_in_the_ladder_is_still_a_502_with_no_further_call(string $answers, array $calls, array $remembered): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers(...$this->answersOf($answers));

        $this->click()->assertStatus(502)->assertExactJson([
            'error'   => 'plaid_unavailable',
            'message' => 'Plaid could not be reached. Please try again in a few minutes.',
        ]);

        $this->assertCalls($calls);
        $this->assertSame($remembered, $this->refusalKeys(), 'only what was learned before the failure');
    }

    // ---- failures and the institution -------------------------------------

    public static function failuresAtStep(): array
    {
        $failures = [
            'a 500'            => ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR'],
            'a rate limit'     => ['mode' => 'rate_limited'],
            'bad keys'         => ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_API_KEYS'],
            'institution down' => ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'INSTITUTION_DOWN'],
            'an HTML 502'      => ['mode' => 'html_502'],
        ];
        // The path of plan refusals that reaches each step of the ladder, the set it asks for and what it has learned by then.
        $steps = [
            1 => ['',      'lis', []],
            2 => ['P',     'li', []],
            3 => ['PP',    'l', []],
            4 => ['PPP',   'i', ['liabilities']],
            5 => ['PPPP',  's', ['investments', 'liabilities']],
            6 => ['PPPPP', '', ['investments', 'liabilities', 'statements']],
        ];
        $cases = [];
        foreach ($failures as $label => $failure) {
            foreach ($steps as $step => [$path, $set, $learned]) {
                $cases["{$label} at step {$step}"] = [$failure, $path, $step, $learned];
            }
        }

        return $cases;
    }

    /** @param list<string> $learned */
    #[Test]
    #[DataProvider('failuresAtStep')]
    public function any_other_failure_at_any_step_is_the_existing_502_with_no_further_call(array $failure, string $path, int $step, array $learned): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers(...$this->answersOf($path), ...[$failure]);

        $response = $this->click();

        $response->assertStatus(502)->assertExactJson([
            'error'   => 'plaid_unavailable',
            'message' => 'Plaid could not be reached. Please try again in a few minutes.',
        ]);
        $this->assertCount($step, $this->tokenCalls(), 'no call after the failing one');
        $this->assertAsked($this->tokenCalls()[0], ['liabilities', 'investments', 'statements'], 'first call');
        $this->assertSame($learned, $this->refusalKeys(), 'a refusal learned for a product refused alone stays; nothing is inferred from a failed ladder');
    }

    public static function notSupportedEarly(): array
    {
        return [
            'at the first call'  => ['N', ['lis', '']],
            'at the second call' => ['PN', ['lis', 'li', '']],
        ];
    }

    /** @param list<string> $calls */
    #[Test]
    #[DataProvider('notSupportedEarly')]
    public function products_not_supported_gives_one_transactions_only_call_and_remembers_nothing(string $answers, array $calls): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers(...$this->answersOf($answers), ...[$this->okToken('link-sandbox-last')]);

        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-last']);

        $this->assertCalls($calls);
        $this->assertSame([], $this->refusalsByProduct(), 'an institution fact is never remembered');
    }

    #[Test]
    public function with_only_statements_enabled_a_plan_refusal_is_retried_once_without_it_and_remembered_explicitly(): void
    {
        $this->switches(false, false, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));

        $this->click()->assertOk()->assertJson(['link_token' => 'link-sandbox-second']);

        $this->assertCalls(['s', '']);
        $rows = $this->refusalsByProduct();
        $this->assertSame(['statements'], array_keys($rows), 'an explicit refusal, never an inferred one');
        $this->assertSame($this->afterHoursOf('statements'), $this->retryAtOf($rows['statements']));
    }

    #[Test]
    public function saving_different_keys_makes_an_inferred_statements_refusal_inapplicable(): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $this->assertSame(['statements:inferred'], $this->refusalKeys(), 'premise');

        $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => 'ANOTHER-CLIENT-ID',
            'secret'       => 'ANOTHER-SECRET-VALUE',
            'redirect_uri' => null,
        ])->assertOk();
        $this->tokenAnswers($this->okToken('link-sandbox-third'));
        $this->click()->assertOk();

        $this->assertCalls(['lis', 'li', 'lis'], 'with the new keys');
    }

    #[Test]
    public function an_inferred_statements_refusal_lapses_at_its_retry_time(): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-second'));
        $this->click()->assertOk();
        $retryAt = Carbon::createFromTimestamp($this->afterHoursOf('statements'));
        $this->assertSame(['statements:inferred'], $this->refusalKeys(), 'premise');

        $this->tokenAnswers($this->okToken('link-sandbox-third'), $this->okToken('link-sandbox-fourth'));
        $this->travelTo($retryAt->copy()->subSecond());
        $this->click()->assertOk();
        $this->assertAsked($this->tokenCalls()[2], ['liabilities', 'investments'], 'one second before the retry time');

        $this->travelTo($retryAt);
        $this->click()->assertOk();
        $this->assertCount(4, $this->tokenCalls());
        $this->assertAsked($this->tokenCalls()[3], ['liabilities', 'investments', 'statements'], 'at the retry time', $retryAt->copy()->utc()->format('Y-m-d H:i:s'));
    }

    // ---- the link made afterwards -----------------------------------------

    public static function inferredScenes(): array
    {
        return [
            'inferred after the plan refusal of lis' => ['PO'],
            'inferred after a refused date object'   => ['VO'],
        ];
    }

    #[Test]
    #[DataProvider('inferredScenes')]
    public function an_inferred_statements_refusal_never_hides_the_action_and_gives_no_plan_sentence(string $answers): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers(...$this->answersOf($answers));
        $this->click()->assertOk();
        $this->assertSame(['statements:inferred'], $this->refusalKeys(), 'premise: only the inferred refusal');

        $itemId = $this->newCheckingLink();

        $block = $this->statementsOf($itemId);
        $this->assertSame('not_consented', $block['state']);
        $this->assertNotSame('plan', $block['reason'] ?? null, 'no plan sentence');
        $this->assertTrue($block['consent_offered'], 'Add statements is still offered');
        $this->assertSame(['statements:inferred'], $this->refusalKeys(), 'and the row is unchanged');
    }

    #[Test]
    public function completing_a_new_link_at_an_institution_without_statements_records_none_and_downloads_transactions_as_before(): void
    {
        $this->switches(true, true, true);
        $this->tokenAnswers($this->okToken('link-sandbox-journey'));
        $this->click()->assertOk();
        $this->assertAsked($this->tokenCalls()[0], ['liabilities', 'investments', 'statements'], 'premise: the token the user\'s Link opens with asked for statements');

        $itemId = $this->newCheckingLink();
        $this->plaid->bind($this->app);
        $this->grantStatementsByHealthCheck($this->plaid, ['transactions'], ['transactions']);
        $this->server->bind($this->app);

        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'no statements recorded');
        $this->assertFalse((bool) DB::table('plaid_institutions')->where('user_id', (string) $this->owner->id)->value('supports_statements'), 'premise: the institution check says no');
        $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', (string) $this->owner->id)->count(), 'transactions were downloaded as before');
        $block = $this->statementsOf($itemId);
        $this->assertSame('unavailable', $block['state']);
        $this->assertSame('institution', $block['reason']);
        $this->assertFalse($block['consent_offered']);
        $this->assertSame(0, DB::table('plaid_statements')->count(), 'no statement was listed');
    }
}
