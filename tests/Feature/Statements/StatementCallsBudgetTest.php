<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Psr\Http\Message\RequestInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * The cost ceiling for statements list requests, in the claim's and the
 * command's first version. Every failure is Plaid's own answer from the local
 * stand-in through the real client; the command runs every minute and
 * downloads run hourly between the runs, so a bound that only holds while
 * nothing else happens would show.
 */
class StatementCallsBudgetTest extends TestCase
{
    use ChecksStatements, ChecksInvestments {
        ChecksStatements::linkSnapshot insteadof ChecksInvestments;
        ChecksStatements::advanceClockWhenAnswered insteadof ChecksInvestments;
    }

    private const T0 = '2026-12-06 09:00:00';

    private User $user;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function workDueJobs(): void
    {
        for ($guard = 0; $guard < 10; $guard++) {
            $due = DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', Carbon::now()->getTimestamp())->count();
            if ($due === 0) {
                return;
            }
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]);
        }
    }

    /** The stand-in answers each link's downloads and $behaviour for the list request. */
    private function standInFor(string $key, array $behaviour, float $timeout = 1.0, array $accountKeys = []): PlaidStandInServer
    {
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::STATEMENTS_LIST_PATH, $behaviour);
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-'.$key, updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet([
            ...array_map(
                fn (string $accountKey) => PlaidResponses::account('acc-'.$accountKey.'-checking', name: 'Fixture checking', mask: $this->maskFor($accountKey.'-checking'), type: 'depository', subtype: 'checking'),
                $accountKeys === [] ? [$key] : $accountKeys
            ),
        ])['body']]);
        $server->bind($this->app, $timeout);

        return $server;
    }

    private function asked(PlaidStandInServer $server, string $path = self::STATEMENTS_LIST_PATH): int
    {
        return count($this->statementRequests($server, $path));
    }

    private function sweepAt(Carbon $at): void
    {
        $this->travelTo($at);
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->workDueJobs();
    }

    #[Test]
    public function a_temporary_failure_every_time_is_asked_at_most_four_times_a_day_never_inside_an_hour_and_again_on_the_next_day_while_downloads_run(): void
    {
        $itemId = $this->linkStatementsLink($this->user, $this->plaid, 'h');
        $this->recordStatementConsent([$itemId]);
        $server = $this->standInFor('h', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null]);
        $before = $this->statementLinkOf($this->user, $itemId);
        $start = Carbon::now();
        $times = [];
        $seen = 0;

        for ($tick = 0; $tick <= 25 * 60; $tick++) {
            $at = $start->copy()->addMinutes($tick);
            $this->travelTo($at);
            if ($tick % 60 === 30) {
                $this->sweepAt($at);
            }
            $this->runStatementCheck();
            $now = $this->asked($server);
            if ($now > $seen) {
                $times[] = $at->getTimestamp();
                $seen = $now;
            }
        }
        $this->assertNoFailedJobs();

        $this->assertGreaterThanOrEqual(5, count($times), 'premise: asked in the first day and again after it');
        $this->assertSame(3660, $times[1] - $times[0], 'a run at exactly requested_at + 3600 asks nothing: the next claim is the first run after it');
        for ($i = 1; $i < count($times); $i++) {
            $this->assertGreaterThanOrEqual(3601, $times[$i] - $times[$i - 1], 'requests '.$i.' and '.($i + 1).' are more than 3600 s apart');
        }
        foreach ($times as $i => $from) {
            $inWindow = count(array_filter($times, fn (int $at) => $at >= $from && $at < $from + 86400));
            $this->assertLessThanOrEqual(4, $inWindow, 'a rolling 24 h window from request '.($i + 1));
        }
        $this->assertGreaterThanOrEqual(86400, $times[4] - $times[0], 'the fifth request waits until the first has left the window');
        $this->assertLessThanOrEqual(25 * 3600, $times[4] - $times[0], 'and is made in the 25th hour');

        $after = $this->statementLinkOf($this->user, $itemId);
        $this->assertSame($before['status'], $after['status'], 'the link\'s status is unchanged by the failures');
        $this->assertSame($before['attention_reason'], $after['attention_reason']);
        $downloads = count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/transactions/sync'));
        $this->assertGreaterThanOrEqual(24, $downloads, 'premise: downloads ran hourly meanwhile and succeeded');
        $this->assertSame('failed', $after['statements']['state'], 'the screen says the statements could not be updated');
        $this->assertNotNull($after['statements']['message']);
        $this->assertSame(0, $this->asked($server, self::STATEMENTS_REFRESH_PATH), 'a failed list is never followed by a refresh');
    }

    #[Test]
    public function when_only_the_routine_rule_is_due_each_consented_link_is_asked_once_in_24_hours_and_again_when_the_day_is_up(): void
    {
        // Two owners: one Plaid account id of one owner is one account row, so a second link of the same
        // owner listing the same account ids would take them from the first at its hourly download.
        $second = $this->makeUser();
        $this->sentinelCredentials($second);
        $ids = [
            $this->linkStatementsLink($this->user, $this->plaid, 'p'),
            $this->linkStatementsLink($second, $this->plaid, 'q'),
        ];
        $this->recordStatementConsent($ids);
        $server = $this->standInFor('p', ['mode' => 'statements_list'], accountKeys: ['p', 'q']);
        $start = Carbon::now();

        for ($tick = 0; $tick < 24 * 60; $tick++) {
            $at = $start->copy()->addMinutes($tick);
            $this->travelTo($at);
            if ($tick % 60 === 30) {
                $this->sweepAt($at);
            }
            $this->runStatementCheck();
        }
        $this->assertNoFailedJobs();

        $this->assertSame(2, $this->asked($server), 'one list per consented link in the first 24 hours');
        $this->assertSame(0, $this->asked($server, self::STATEMENTS_REFRESH_PATH), 'and no refresh on a first check');
        $this->assertSame(2, DB::table('plaid_statement_checks')->where('outcome', 'ok')->count(), 'premise: both checks succeeded');

        $this->travelTo($start->copy()->addHours(24));
        $this->runStatementCheck();
        $this->assertSame(4, $this->asked($server), 'each is asked again when its 24 hours are up');
    }

    /** @return array<string, array{0: string}> */
    public static function holdOffs(): array
    {
        return [
            'plan, PRODUCT_NOT_ENABLED'         => ['plan PRODUCT_NOT_ENABLED'],
            'plan, INVALID_PRODUCT'             => ['plan INVALID_PRODUCT'],
            'institution, PRODUCTS_NOT_SUPPORTED' => ['institution PRODUCTS_NOT_SUPPORTED'],
        ];
    }

    #[Test]
    #[DataProvider('holdOffs')]
    public function a_refusal_for_the_plan_or_the_institution_holds_the_link_off_for_its_period_despite_hourly_downloads(string $case): void
    {
        $row = StatementCases::table()[$case];
        $periodHours = $row['hours'];
        $this->assertGreaterThan(0, $periodHours, 'premise: the case has a hold-off period');
        $id = $this->linkStatementsLink($this->user, $this->plaid, 'h');
        $this->recordStatementConsent([$id]);
        $server = $this->standInFor('h', $row['behaviour']);
        $downloads = fn () => count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/transactions/sync'));
        $start = Carbon::now();

        $this->runStatementCheck();
        $this->assertSame(1, $this->asked($server), 'premise: the first request was made');
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->first();
        $this->assertNotNull($memo, 'premise: the refusal was remembered');

        for ($hour = 1; $hour <= $periodHours; $hour++) {
            $this->sweepAt($start->copy()->addHours($hour));
            $this->runStatementCheck();
            $this->assertSame(1, $this->asked($server), "one request in all, after {$hour} hours (the memo lasts the period and one second more)");
        }
        $this->assertGreaterThanOrEqual((int) ($periodHours * 0.9), $downloads(), 'premise: the link downloaded about hourly meanwhile');
        $this->assertNoFailedJobs();

        $this->travelTo($start->copy()->addSeconds($periodHours * 3600));
        $this->runStatementCheck();
        $this->assertSame(1, $this->asked($server), 'nothing at the period\'s own end');
        $this->travelTo($start->copy()->addSeconds($periodHours * 3600 + 1));
        $this->runStatementCheck();
        $this->assertSame(2, $this->asked($server), 'asked again one second after it');
    }

    #[Test]
    public function a_run_asks_at_most_the_configured_number_of_links_and_the_others_wait_for_the_next_run(): void
    {
        $this->assertSame(20, config('plaid-integration.statements_calls_per_run'), 'premise: the shipped ceiling is 20 calls a run');
        $ids = [];
        for ($i = 1; $i <= 30; $i++) {
            $ids[] = $this->linkStatementsLink($this->user, $this->plaid, sprintf('l%02d', $i));
            $this->travel(1)->minutes();
        }
        $this->recordStatementConsent($ids);
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $this->statementRequestLog[] = ['path' => self::STATEMENTS_LIST_PATH, 'at' => Carbon::now()->getTimestamp()];

            return PlaidResponses::statementsList([PlaidResponses::statementAccount('acc-'.$key.'-checking', [PlaidResponses::statement('stmt-'.$key, 3, 2026, '2026-04-01')])]);
        });

        $this->runStatementCheck();
        $this->assertCount(20, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'one run makes no more than 20 calls');

        $this->runStatementCheck();
        $tokens = array_map(fn (array $b) => $b['access_token'], $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH));
        $this->assertCount(30, $tokens, 'the other ten on the next run');
        $this->assertCount(30, array_unique($tokens), 'and no link is asked twice');

        $this->runStatementCheck();
        $this->assertCount(30, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'nothing more once every link has been asked');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function once_the_run_time_is_used_up_no_further_link_is_started(): void
    {
        $this->assertSame(45, config('plaid-integration.statements_run_seconds'), 'premise: the shipped run time is 45 seconds');
        $ids = [];
        for ($i = 1; $i <= 10; $i++) {
            $ids[] = $this->linkStatementsLink($this->user, $this->plaid, sprintf('d%02d', $i));
            $this->travel(1)->minutes();
        }
        $this->recordStatementConsent($ids);
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $this->statementRequestLog[] = ['path' => self::STATEMENTS_LIST_PATH, 'at' => Carbon::now()->getTimestamp()];

            return PlaidResponses::statementsList([]);
        });
        // Each answer takes 20 simulated seconds: starts at 0, 20 and 40 seconds; the one at 60 would be past 45.
        $this->advanceClockWhenAnswered(self::STATEMENTS_LIST_PATH, 20);

        $this->runStatementCheck();

        $this->assertCount(3, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'three links were started; the deadline stopped the run before the others');
        $this->assertSame(3, DB::table('plaid_statement_checks')->count(), 'the others were not even claimed');

        $this->runStatementCheck();
        $this->assertCount(6, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'the next run starts the next three');
    }

    #[Test]
    public function refresh_a_bank_fetch_the_screens_and_the_consent_start_never_ask_for_statements(): void
    {
        $itemId = $this->linkWithStatementAccounts($this->user, $this->plaid);
        // The institution offers liabilities too, so the consent start below is one it accepts.
        $this->grantStatementsByHealthCheck($this->plaid, institutionProducts: ['statements', 'transactions', 'liabilities']);
        $this->answerStatementsList($this->plaid, $this->fullStatementsAnswer());
        $this->plaid->routeAlways('/transactions/refresh', fn () => PlaidResponses::transactionsRefresh());
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(nextCursor: 'cursor-stmt-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $this->plaid->route('/accounts/get', PlaidResponses::statementAccounts());

        $this->travel(5)->minutes();
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$itemId.'/refresh'))->assertStatus(202);
        $this->workQueueOnce();
        $this->travel(5)->minutes();
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$itemId.'/bank-fetch'))->assertStatus(202);
        $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
        $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
        $this->actingAs($this->user, 'api')->getJson($this->api('/statements'))->assertOk();
        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities'])->assertOk();
        $this->assertNoFailedJobs();

        $this->assertSame([], $this->statementRequests($this->plaid), 'none of them asked Plaid for statements');
        $this->assertSame(0, DB::table('plaid_statement_checks')->count(), 'nor claimed a check');

        $this->runStatementCheck();
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'only the command asks, once');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    // ------------------------------------------------------------------ a simulated day with every automatic path

    private const DAY_MINUTES = 1440;

    /** The minutes of the day at which the first link's owner completes the statements consent step again. */
    private const COMPLETION_MINUTES = [120, 180, 300];

    /** @var array<string, array<string, list<Carbon>>> path => link key => the times Plaid was asked */
    private array $calls = [];

    /** @var list<string> what Plaid reports a link consented to, now */
    private array $dayProducts = ['investments', 'liabilities', 'transactions'];

    private function keyOfRequest(RequestInterface $request): string
    {
        $body = json_decode((string) $request->getBody(), true) ?? [];

        return $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));
    }

    private function logCall(string $path, string $key): void
    {
        $this->calls[$path][$key][] = Carbon::now();
    }

    /** @return list<Carbon> */
    private function times(string $path, string $key): array
    {
        return $this->calls[$path][$key] ?? [];
    }

    /** @return list<array> the checking account, the brokerage and the card of a link of its own */
    private function dayAccounts(string $key): array
    {
        return [
            PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: $this->maskFor($key.'-checking'), type: 'depository', subtype: 'checking'),
            PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null),
            PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: $this->maskFor($key.'-card'), type: 'credit', subtype: 'credit card'),
        ];
    }

    private function dayLink(string $key): string
    {
        return $this->linkStatementsLink($this->user, $this->plaid, $key, [['checking', 'depository', 'checking'], ['brokerage', 'investment', 'brokerage'], ['card', 'credit', 'credit card']]);
    }

    /** Every path an automatic day touches, answered for any link by the token the request carries. */
    private function scriptDay(): void
    {
        $this->scriptHealth(
            $this->plaid,
            item: fn (array $body) => PlaidResponses::itemGet(lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(), institutionId: 'ins_fixture_1', consentedProducts: $this->dayProducts),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: $this->dayProducts),
        );
        $this->plaid->routeAlways('/transactions/sync', function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall('/transactions/sync', $key);
            $n = count($this->calls['/transactions/sync'][$key]);

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction("txn-{$key}-{$n}", 'acc-'.$key.'-checking', amount: 5, date: '2026-12-01', name: 'DAY '.$n)],
                nextCursor: "cursor-{$key}-{$n}",
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall('/accounts/get', $key);

            return PlaidResponses::accountsGet($this->dayAccounts($key));
        });
        $this->plaid->routeAlways('/transactions/refresh', fn () => PlaidResponses::transactionsRefresh());
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/transactions/recurring/get', fn () => PlaidResponses::recurringGet([], []));
        $this->plaid->routeAlways('/liabilities/get', function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall('/liabilities/get', $key);

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$key.'-card')]);
        });
        $this->plaid->routeAlways(self::HOLDINGS_PATH, function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall(self::HOLDINGS_PATH, $key);

            return $this->brokerageHoldingsFor($key);
        });
        $this->plaid->routeAlways(self::INVESTMENT_TRANSACTIONS_PATH, function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall(self::INVESTMENT_TRANSACTIONS_PATH, $key);

            return PlaidResponses::investmentTransactions([], 0, [PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)], [PlaidResponses::investmentSecurity('sec-'.$key)]);
        });
        // Statements: the link "a" holds a statement 40 days old (stale), every other link one issued two days before the day began.
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall(self::STATEMENTS_LIST_PATH, $key);
            $posted = Carbon::parse(self::T0)->subDays(in_array($key, ['a', 'c'], true) ? 40 : 2);

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [
                    PlaidResponses::statement('stmt-'.$key.'-1', (int) $posted->format('n'), (int) $posted->format('Y'), $posted->toDateString()),
                ], ['account_mask' => $this->maskFor($key.'-checking')]),
            ]);
        });
        $this->plaid->routeAlways(self::STATEMENTS_REFRESH_PATH, function (RequestInterface $request) {
            $this->logCall(self::STATEMENTS_REFRESH_PATH, $this->keyOfRequest($request));

            return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode(['request_id' => 'req-statements-refresh-1']));
        });
        $this->answerStatementPdf($this->plaid, fn (string $id) => PlaidResponses::statementPdf(2048, $id));
    }

    /**
     * One simulated day for two links of their own (keys $a and $b), each
     * consented to investments and liabilities. With $withStatements both are
     * also consented to statements, the command runs every minute, and the
     * first link's owner completes the statements consent step again at
     * minutes 120, 180 and 300 (the record having just stopped naming it). The
     * sweep, health, logo, recurring, liabilities and investments commands run
     * on their own schedules, Refresh every ten minutes, a bank fetch at the
     * first minute, and GET /items and GET /statements every minute.
     *
     * @return array{0: string, 1: string} the two link ids
     */
    private function simulateStatementsDay(string $a, string $b, bool $withStatements): array
    {
        $this->workDueJobs();
        $ids = [$this->dayLink($a), $this->dayLink($b)];
        $plain = 'investments,liabilities,transactions';
        $all = 'investments,liabilities,statements,transactions';
        $this->dayProducts = $withStatements ? ['investments', 'liabilities', 'statements', 'transactions'] : ['investments', 'liabilities', 'transactions'];
        $this->recordStatementConsent($ids, $withStatements ? $all : $plain);
        $start = Carbon::now();
        $this->calls = [];

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));

            if ($minute === 1) {
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$ids[0].'/bank-fetch'))->assertStatus(202);
            }
            if ($withStatements && in_array($minute, self::COMPLETION_MINUTES, true)) {
                $this->recordStatementConsent([$ids[0]], $plain);
                $response = $this->completeConsent($this->user, $ids[0], 'statements');
                $response->assertOk();
                $this->assertSame('granted', $response->json('consent.outcome'), "the consent completion at minute {$minute} was granted");
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runHealthCheck());
                $this->assertSame(0, $this->runRecurringCheck());
                $this->assertSame(0, $this->runLiabilityCheck());
                $this->assertSame(0, $this->runInvestmentCheck());
            }
            if ($withStatements) {
                $this->runStatementCheck();
            }
            $this->assertSame(0, Artisan::call('plaid:tend-logos'));
            $this->workDueJobs();

            if ($minute % 10 === 0) {
                foreach ($ids as $id) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202, "refresh at minute {$minute}");
                }
            }
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            $this->actingAs($this->user, 'api')->getJson($this->api('/statements'))->assertOk();
        }
        $this->assertNoFailedJobs();

        return $ids;
    }

    #[Test]
    public function over_a_simulated_day_a_link_costs_at_most_four_lists_and_one_refresh_none_within_an_hour_and_nothing_else_costs_more(): void
    {
        $this->scriptDay();

        // The baseline day: two links, the same day, without statements.
        $this->simulateStatementsDay('c', 'd', withStatements: false);
        $baseline = [];
        foreach (['/transactions/sync', '/accounts/get', '/liabilities/get', self::HOLDINGS_PATH, self::INVESTMENT_TRANSACTIONS_PATH] as $path) {
            $baseline[$path] = [count($this->times($path, 'c')), count($this->times($path, 'd'))];
        }
        $this->assertGreaterThanOrEqual(20, $baseline['/transactions/sync'][0], 'premise: the baseline day downloaded hourly or more');
        $this->assertGreaterThanOrEqual(1, $baseline['/liabilities/get'][0], 'premise: the baseline day asked for liabilities');
        $this->assertGreaterThanOrEqual(1, $baseline[self::HOLDINGS_PATH][0], 'premise: the baseline day asked for holdings');
        $this->assertSame([], $this->times(self::STATEMENTS_LIST_PATH, 'c'), 'premise: no statements request on the baseline day');

        // The day under test: two other links, statements consented and the command running.
        $this->calls = [];
        $dayIds = $this->simulateStatementsDay('a', 'b', withStatements: true);

        $this->assertSame([], $this->plaid->unscriptedCalls());
        $listsA = $this->times(self::STATEMENTS_LIST_PATH, 'a');
        $listsB = $this->times(self::STATEMENTS_LIST_PATH, 'b');
        $this->assertLessThanOrEqual(4, count($listsA), 'at most four list claims a day');
        for ($i = 1; $i < count($listsA); $i++) {
            $this->assertGreaterThan(3600, $listsA[$i]->getTimestamp() - $listsA[$i - 1]->getTimestamp(), 'lists '.$i.' and '.($i + 1).' are more than 3600 s apart');
        }
        $first = $listsA[0];
        $this->assertSame([0, 119, 180, 299], array_map(fn (Carbon $at) => (int) $first->diffInMinutes($at), $listsA), 'the first link: the first check, then the check each completion owes (a completion within the hour of the last request waits for the interval)');
        $this->assertCount(1, $listsB, 'the second link: only the routine rule is due, so exactly one check, on its first');

        $refreshA = $this->times(self::STATEMENTS_REFRESH_PATH, 'a');
        $this->assertCount(1, $refreshA, 'the stale first link asked for one refresh in the day');
        $this->assertSame($listsA[1]->getTimestamp(), $refreshA[0]->getTimestamp(), 'on its second check, never on the first, after that check\'s list');
        $this->assertSame([], $this->times(self::STATEMENTS_REFRESH_PATH, 'b'), 'a link with no stale or empty account asks for none');
        $this->assertSame(0, count($this->times(self::STATEMENTS_REFRESH_PATH, 'c')) + count($this->times(self::STATEMENTS_REFRESH_PATH, 'd')), 'and the baseline day none');

        // Every document was downloaded once, each by the hourly queue or the command; the refresh is the only billed statements call.
        $this->assertEqualsCanonicalizing(['stmt-a-1', 'stmt-b-1'], DB::table('plaid_statements')->whereIn('plaid_item_id', $dayIds)->pluck('plaid_statement_id')->all(), 'premise: one statement each');
        $this->assertSame(2, DB::table('plaid_statements')->whereIn('plaid_item_id', $dayIds)->where('document_state', 'stored')->count(), 'each stored');
        $downloads = array_values(array_filter($this->plaid->paths(), fn (string $p) => $p === self::STATEMENTS_DOWNLOAD_PATH));
        // The health check also lets the two baseline links learn of their statements consent on this day, so their documents are downloaded too.
        $this->assertSame(4, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: the two other links stored theirs');
        $this->assertCount(4, $downloads, 'and every stored document, the two of this day\'s links included, was downloaded once');

        // Downloads, account reads, liability and investment requests are exactly what they are without statements.
        foreach ($baseline as $path => $counts) {
            $this->assertSame($counts, [count($this->times($path, 'a')), count($this->times($path, 'b'))], "{$path} counts equal the baseline day");
        }
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Statement%')->where('payload', 'not like', '%DownloadStatementJob%')->count(), 'the command queued nothing but downloads');
    }
    // ------------------------------------------------------------------ a bank fetch and a real-time balance read

    /**
     * One simulated day for two links of the owner, made alike through POST /items; the first is
     * consented to statements, the second never is. Both get, at the same minutes, a bank fetch
     * (POST /items/{id}/bank-fetch, then the sweep's follow-up downloads) and a real-time balance
     * read, while the statements command runs every minute. Plaid's calls are counted per link.
     *
     * @return array{0: string, 1: string} the consented link's id and the other's
     */
    private function simulateFetchDay(): array
    {
        $keys = ['f', 'g'];
        $ids = [];
        foreach ($keys as $key) {
            $ids[$key] = $this->linkStatementsLink($this->user, $this->plaid, $key);
            $this->travel(1)->minutes();
        }
        $this->recordStatementConsent([$ids['f']]);
        $this->calls = [];
        foreach (['/transactions/sync', '/accounts/get', '/transactions/refresh', '/accounts/balance/get', self::STATEMENTS_LIST_PATH, self::STATEMENTS_REFRESH_PATH, self::STATEMENTS_DOWNLOAD_PATH] as $path) {
            $this->plaid->routeAlways($path, function (RequestInterface $request) use ($path) {
                $key = $this->keyOfRequest($request);
                $this->logCall($path, $key);

                return match ($path) {
                    // The bank's new transaction arrives with the second download, so the fetch ends with a change.
                    '/transactions/sync'         => PlaidResponses::syncPage(
                        added: count($this->calls[$path][$key]) === 2 ? [PlaidResponses::transaction('tx-'.$key.'-fetched', 'acc-'.$key.'-checking', 9.0, date: '2026-12-06')] : [],
                        nextCursor: 'cursor-'.$key.'-'.count($this->calls[$path][$key]),
                        updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
                    ),
                    '/accounts/get'              => PlaidResponses::accountsGet([PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: $this->maskFor($key.'-checking'))]),
                    '/transactions/refresh'      => PlaidResponses::transactionsRefresh(),
                    '/accounts/balance/get'      => PlaidResponses::balanceGet([PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: $this->maskFor($key.'-checking'), current: 150.0, available: 140.0)]),
                    self::STATEMENTS_LIST_PATH   => PlaidResponses::statementsList([PlaidResponses::statementAccount('acc-'.$key.'-checking', [PlaidResponses::statement('stmt-'.$key.'-1', 11, 2026, '2026-12-02')], ['account_mask' => $this->maskFor($key.'-checking')])]),
                    self::STATEMENTS_REFRESH_PATH => new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode(['request_id' => 'req-refresh'])),
                    default                      => $this->documentAnswer($request),
                };
            });
        }
        $start = Carbon::now();

        for ($minute = 1; $minute <= 6 * 60; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
            if ($minute === 1) {
                foreach ($ids as $id) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/bank-fetch'))->assertStatus(202);
                }
            }
            if ($minute === 30) {
                foreach ($keys as $key) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/accounts/'.DeterministicId::account((string) $this->user->id, 'acc-'.$key.'-checking').'/realtime-balance'))->assertStatus(202);
                }
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->runStatementCheck();
            $this->workDueJobs();
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            $this->actingAs($this->user, 'api')->getJson($this->api('/statements'))->assertOk();
        }
        $this->assertNoFailedJobs();

        return [$ids['f'], $ids['g']];
    }

    private function documentAnswer(RequestInterface $request): \GuzzleHttp\Psr7\Response
    {
        $bytes = PlaidResponses::statementPdf(3000, (string) (json_decode((string) $request->getBody(), true)['statement_id'] ?? ''));

        return new \GuzzleHttp\Psr7\Response(200, [
            'Content-Type'       => 'application/pdf',
            'Content-Length'     => (string) strlen($bytes),
            'Plaid-Content-Hash' => hash('sha256', $bytes),
        ], $bytes);
    }

    #[Test]
    public function a_bank_fetch_with_its_follow_up_downloads_and_a_real_time_balance_read_on_a_consented_link_cost_no_extra_statements_request_and_change_none_of_their_own_calls(): void
    {
        [$consented, $other] = $this->simulateFetchDay();

        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame([1, 1], [DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-f-fetched')->count(), DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-g-fetched')->count()], 'premise: the fetch brought each link a new transaction, which stamps the link as changed');
        foreach (['f' => 1, 'g' => 1] as $key => $expected) {
            $this->assertSame($expected, count($this->times('/transactions/refresh', $key)), "premise: link {$key}'s bank fetch was accepted once");
            $this->assertSame($expected, count($this->times('/accounts/balance/get', $key)), "premise: link {$key}'s balance was read once");
        }
        $acceptedAt = $this->times('/transactions/refresh', 'g')[0];
        $followUps = array_filter($this->times('/transactions/sync', 'g'), fn (Carbon $at) => $at->gt($acceptedAt) && $at->lte($acceptedAt->copy()->addMinutes(16)));
        $this->assertGreaterThanOrEqual(2, count($followUps), 'premise: the sweep requested follow-up downloads after the fetch was accepted');
        foreach (['/transactions/sync', '/accounts/get', '/transactions/refresh', '/accounts/balance/get'] as $path) {
            $this->assertSame(
                array_map(fn (Carbon $at) => $at->getTimestamp(), $this->times($path, 'g')),
                array_map(fn (Carbon $at) => $at->getTimestamp(), $this->times($path, 'f')),
                "{$path}: the consented link's calls come at the same moments as the other link's, to the second"
            );
        }

        $lists = $this->times(self::STATEMENTS_LIST_PATH, 'f');
        $this->assertCount(1, $lists, 'one statements list in six hours: only the first check, whatever the fetch and the balance read did');
        $this->assertSame([], $this->times(self::STATEMENTS_REFRESH_PATH, 'f'), 'no statements refresh');
        $this->assertCount(1, $this->times(self::STATEMENTS_DOWNLOAD_PATH, 'f'), 'its one document was downloaded once');
        $this->assertSame([], array_merge($this->times(self::STATEMENTS_LIST_PATH, 'g'), $this->times(self::STATEMENTS_REFRESH_PATH, 'g'), $this->times(self::STATEMENTS_DOWNLOAD_PATH, 'g')), 'the link that never consented was asked nothing');
        $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $consented)->where('document_state', 'stored')->count());
        $this->assertSame(0, DB::table('plaid_statements')->where('plaid_item_id', $other)->count());
        $this->assertSame(1, DB::table('plaid_statement_checks')->count(), 'one check row on the node');
    }
}
