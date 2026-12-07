<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
    use ChecksStatements;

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
}
