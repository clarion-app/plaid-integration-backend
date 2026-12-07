<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The cost ceiling for holdings requests, in the claim's and the command's
 * first version. Every
 * failure is Plaid's own answer from the local stand-in through the real
 * client; downloads run hourly between the checks, so a bound that only
 * holds while nothing else happens would show.
 */
class InvestmentCallsBudgetTest extends TestCase
{
    use ChecksInvestments;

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

    /** The stand-in answers the downloads of $key's link and $holdings for the holdings request. */
    private function standInFor(string $key, array $holdings, float $timeout = 1.0): PlaidStandInServer
    {
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::HOLDINGS_PATH, $holdings);
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-'.$key, updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet([
            PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null),
        ])['body']]);
        $server->bind($this->app, $timeout);

        return $server;
    }

    private function asked(PlaidStandInServer $server): int
    {
        return count($this->investmentRequests($server, self::HOLDINGS_PATH));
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
        $itemId = $this->linkInvestmentsLink($this->user, $this->plaid, 'h');
        $this->recordInvestmentConsent([$itemId]);
        $server = $this->standInFor('h', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null]);
        $before = $this->investmentLinkOf($this->user, $itemId);
        $start = Carbon::now();
        $times = [];
        $seen = 0;

        for ($tick = 0; $tick <= 25 * 12; $tick++) {
            $at = $start->copy()->addMinutes($tick * 5);
            $this->travelTo($at);
            if ($tick % 12 === 6) {
                $this->sweepAt($at);
            }
            $this->runInvestmentCheck();
            $now = $this->asked($server);
            if ($now > $seen) {
                $times[] = $at->getTimestamp();
                $seen = $now;
            }
        }
        $this->assertNoFailedJobs();

        $this->assertGreaterThanOrEqual(5, count($times), 'premise: asked in the first day and again after it');
        $this->assertSame(3900, $times[1] - $times[0], 'a run at exactly requested_at + 3600 asks nothing: the next claim is the first run after it');
        for ($i = 1; $i < count($times); $i++) {
            $this->assertGreaterThanOrEqual(3601, $times[$i] - $times[$i - 1], 'requests '.$i.' and '.($i + 1).' are more than 3600 s apart');
        }
        foreach ($times as $i => $from) {
            $inWindow = count(array_filter($times, fn (int $at) => $at >= $from && $at < $from + 86400));
            $this->assertLessThanOrEqual(4, $inWindow, 'a rolling 24 h window from request '.($i + 1));
        }
        $this->assertGreaterThanOrEqual(86400, $times[4] - $times[0], 'the fifth request waits until the first has left the window');
        $this->assertLessThanOrEqual(25 * 3600, $times[4] - $times[0], 'and is made in the 25th hour');

        $after = $this->investmentLinkOf($this->user, $itemId);
        $this->assertSame($before['status'], $after['status'], 'the link\'s status is unchanged by the failures');
        $this->assertSame($before['attention_reason'], $after['attention_reason']);
        $downloads = count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/transactions/sync'));
        $this->assertGreaterThanOrEqual(24, $downloads, 'premise: downloads ran hourly meanwhile and succeeded');
        $this->assertSame('failed', $after['investments']['state'], 'the screen says the details could not be updated');
        $this->assertNotNull($after['investments']['message']);
    }

    /**
     * One consented link whose holdings request Plaid answers with $type /
     * $code (the stand-in, the real client), while its downloads run every
     * hour. Asked once at the start, never again until the period and one
     * second have passed, then once more.
     */
    private function holdsOffFor(string $type, string $code, int $periodHours): PlaidStandInServer
    {
        $id = $this->linkInvestmentsLink($this->user, $this->plaid, 'h');
        $this->recordInvestmentConsent([$id]);
        $server = $this->standInFor('h', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => $type, 'error_code' => $code, 'display_message' => null]);
        $downloads = fn () => count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/transactions/sync'));
        $start = Carbon::now();

        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked($server), 'premise: the first request was made');

        for ($hour = 1; $hour <= $periodHours; $hour++) {
            $this->sweepAt($start->copy()->addHours($hour));
            $this->runInvestmentCheck();
            $this->assertSame(1, $this->asked($server), "one request in all, after {$hour} hours (the memo lasts the period and one second more)");
        }
        $this->assertGreaterThanOrEqual((int) ($periodHours * 0.9), $downloads(), 'premise: the link downloaded about hourly meanwhile');
        $this->assertNoFailedJobs();

        $this->sweepAt($start->copy()->addHours($periodHours + 1));
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked($server), 'asked again in the next hour');

        return $server;
    }

    #[Test]
    public function with_invalid_product_exactly_one_request_is_made_in_24_hours_despite_hourly_downloads_and_the_25th_hour_asks_again(): void
    {
        $this->holdsOffFor('INVALID_INPUT', 'INVALID_PRODUCT', 24);
    }

    #[Test]
    public function with_products_not_supported_exactly_one_request_is_made_in_seven_days(): void
    {
        $this->holdsOffFor('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED', 168);
    }

    #[Test]
    public function with_additional_consent_required_exactly_one_request_is_made_in_24_hours(): void
    {
        $this->holdsOffFor('ITEM_ERROR', 'ADDITIONAL_CONSENT_REQUIRED', 24);
    }

    #[Test]
    public function a_consent_granted_after_an_additional_consent_refusal_lifts_the_hold_at_once(): void
    {
        $id = $this->linkInvestmentsLink($this->user, $this->plaid, 'c');
        $this->recordInvestmentConsent([$id]);
        $server = $this->standInFor('c', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ADDITIONAL_CONSENT_REQUIRED', 'display_message' => null]);

        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked($server), 'premise: asked once');
        $this->travel(2)->hours();
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked($server), 'held off by the consent memo');

        // The memo overrides "already consented": the step starts and completes, and the bank reports the product.
        $server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-c-1')['body']]);
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['investments', 'transactions']]);
        $server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'investment_holdings']);
        $server->bind($this->app);
        $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'consent', 'product' => 'investments'])->assertOk();
        $this->travel(2)->seconds();
        $finish = $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'consent', 'product' => 'investments']);
        $finish->assertOk();
        $this->assertSame('granted', $finish->json('consent.outcome'));

        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked($server), 'a granted consent lifts the hold: one request at the next run');
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked($server), 'and not another inside the hour');
    }

    #[Test]
    public function the_memo_is_measured_from_the_claim_plus_one_second_not_from_the_answer(): void
    {
        $id = $this->linkInvestmentsLink($this->user, $this->plaid, 'm');
        $this->recordInvestmentConsent([$id]);
        $second = Carbon::parse('2026-12-06 12:00:00');
        $this->travelTo($second->copy()->addMicroseconds(100000));
        $server = $this->standInFor('m', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT', 'display_message' => null]);
        // The answer lands a later whole second than the claim.
        $this->advanceClockWhenAnswered(self::HOLDINGS_PATH, 3);

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->asked($server), 'premise: the request was made');
        $this->assertGreaterThanOrEqual($second->getTimestamp() + 3, Carbon::now()->getTimestamp(), 'premise: the clock moved while the answer was in flight');
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'investments')->first();
        $this->assertNotNull($memo, 'premise: the answer was remembered');
        $this->assertSame($second->getTimestamp() + 86400 + 1, Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'the claim\'s second + 24 h + 1 s');

        $this->travelTo($second->copy()->addSeconds(86400));
        $this->runInvestmentCheck();
        $this->assertSame(1, $this->asked($server), 'no second request at +24 h of the stored second');
        $this->travelTo($second->copy()->addSeconds(86401));
        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked($server), 'one at +24 h + 1 s');
    }

    #[Test]
    public function a_run_asks_at_most_the_configured_number_of_links_and_the_others_wait_for_the_next_run(): void
    {
        // A link costs one holdings call and one transactions page (nothing to read): four calls are two links.
        config(['plaid-integration.investments_calls_per_run' => 4]);
        $ids = [];
        foreach (['r1', 'r2', 'r3'] as $key) {
            $ids[] = $this->linkInvestmentsLink($this->user, $this->plaid, $key);
            $this->travel(1)->minutes();
        }
        $this->recordInvestmentConsent($ids);
        $this->answerBrokerageOfEachLink($this->plaid);
        $this->answerInvestmentEntries($this->plaid, fn () => []);

        $this->runInvestmentCheck();
        $this->assertSame([$this->accessTokenFor('r1'), $this->accessTokenFor('r2')], $this->investmentRequestTokens($this->plaid), 'two requests in one run, oldest link first');

        $this->runInvestmentCheck();
        $this->assertSame([$this->accessTokenFor('r1'), $this->accessTokenFor('r2'), $this->accessTokenFor('r3')], $this->investmentRequestTokens($this->plaid), 'the third on the next run; the two are not asked again');
        $this->assertSame(
            [$this->accessTokenFor('r1'), $this->accessTokenFor('r2'), $this->accessTokenFor('r3')],
            $this->investmentRequestTokens($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH),
            'one transactions page for each link asked, none for a link that was not',
        );
    }

    #[Test]
    public function once_the_run_time_is_used_up_no_further_link_is_started(): void
    {
        config([
            'plaid-integration.investments_run_seconds'                   => 30,
            'plaid-integration.investments_holdings_timeout_seconds'      => 1,
            'plaid-integration.investments_http_connect_timeout_seconds'  => 1,
        ]);
        $ids = [];
        foreach (['d1', 'd2', 'd3'] as $key) {
            $ids[] = $this->linkInvestmentsLink($this->user, $this->plaid, $key);
            $this->travel(1)->minutes();
        }
        $this->recordInvestmentConsent($ids);
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::HOLDINGS_PATH, ['mode' => 'sleep_past_timeout', 'seconds' => 3]);
        $server->bind($this->app, 1.0);
        // The request that times out takes the whole run time on the simulated clock.
        $this->advanceClockWhenAnswered(self::HOLDINGS_PATH, 31);

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->asked($server), 'one link was started; the deadline stopped the run before the others');
        $this->assertSame(0, DB::table('plaid_investment_checks')->whereIn('plaid_item_id', [$ids[1], $ids[2]])->count(), 'the others were not even claimed');

        $this->runInvestmentCheck();
        $this->assertSame(2, $this->asked($server), 'the next run starts the next link: the first is held back for the hour');
    }

    // ------------------------------------------------------------------ a simulated day with every automatic path

    private const DAY_MINUTES = 1440;

    /** The hours of the day at which the first link's owner completes the investments consent step again. */
    private const COMPLETION_HOURS = [2, 3, 5];

    /** @var array<string, array<string, list<Carbon>>> path => link key => the times Plaid was asked */
    private array $calls = [];

    /** @var array<string, list<int>> link key => the 1-based numbers of its holdings requests answered PRODUCT_NOT_READY */
    private array $notReady = [];

    /** @var array<string, bool> link key => whether the second page of its transactions fails with a temporary error */
    private array $pageTwoFails = [];

    /** @var list<array> the entries the transactions answer serves */
    private array $dayEntries = [];

    private function keyOfRequest(RequestInterface $request): string
    {
        $body = json_decode((string) $request->getBody(), true) ?? [];

        return $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));
    }

    private function logCall(string $path, string $key): void
    {
        $this->calls[$path][$key][] = Carbon::now();
    }

    /** @return list<array> the brokerage and the card of a link of its own */
    private function dayAccounts(string $key): array
    {
        return [
            PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null),
            PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: $this->maskFor($key.'-card'), type: 'credit', subtype: 'credit card'),
        ];
    }

    private function dayLink(string $key): string
    {
        return $this->linkInvestmentsLink($this->user, $this->plaid, $key, [['brokerage', 'investment', 'brokerage'], ['card', 'credit', 'credit card']]);
    }

    /** Every path an automatic day touches, answered for any link by the token the request carries. */
    private function scriptDay(): void
    {
        $products = ['investments', 'liabilities', 'transactions'];
        $this->scriptHealth(
            $this->plaid,
            item: fn (array $body) => PlaidResponses::itemGet(lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(), institutionId: 'ins_fixture_1', consentedProducts: $products),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: $products),
        );
        $this->plaid->routeAlways('/transactions/sync', function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall('/transactions/sync', $key);
            $n = count($this->calls['/transactions/sync'][$key]);

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction("txn-{$key}-{$n}", 'acc-'.$key.'-brokerage', amount: 5, date: '2026-12-01', name: 'DAY '.$n)],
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
            $this->investmentRequestLog[] = ['path' => self::HOLDINGS_PATH, 'at' => Carbon::now()->getTimestamp()];

            return in_array(count($this->calls[self::HOLDINGS_PATH][$key]), $this->notReady[$key] ?? [], true)
                ? PlaidResponses::error('ITEM_ERROR', 'PRODUCT_NOT_READY', null, 400)
                : $this->brokerageHoldingsFor($key);
        });
        $this->plaid->routeAlways(self::INVESTMENT_TRANSACTIONS_PATH, function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $key = $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));
            $this->logCall(self::INVESTMENT_TRANSACTIONS_PATH, $key);
            $this->investmentRequestLog[] = ['path' => self::INVESTMENT_TRANSACTIONS_PATH, 'at' => Carbon::now()->getTimestamp()];
            $offset = (int) ($body['options']['offset'] ?? 0);
            if (($this->pageTwoFails[$key] ?? false) && $offset > 0) {
                return PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);
            }
            $matching = array_values(array_filter(
                $this->dayEntries,
                fn (array $e) => (string) $e['date'] >= (string) $body['start_date'] && (string) $e['date'] <= (string) $body['end_date']
            ));

            return PlaidResponses::investmentTransactions(
                array_slice($matching, $offset, (int) ($body['options']['count'] ?? 100)),
                count($matching),
                [PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentSecurity('sec-'.$key)],
            );
        });
    }

    /** @return list<Carbon> */
    private function times(string $path, string $key): array
    {
        return $this->calls[$path][$key] ?? [];
    }

    /**
     * One simulated day for two links of their own (keys $a and $b), each
     * consented to investments and liabilities. With $withCommand the
     * investments command runs on its five-minute schedule and the first
     * link's owner completes the investments consent step again at hours 2, 3
     * and 5 (the record having just stopped naming it, so the step is offered).
     *
     * @return array{0: string, 1: string} the two link ids
     */
    private function simulateDay(string $a, string $b, bool $withCommand): array
    {
        $this->workDueJobs();
        $ids = [$this->dayLink($a), $this->dayLink($b)];
        $this->recordInvestmentConsent($ids, 'investments,liabilities,transactions');
        $start = Carbon::now();
        $this->calls = [];

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));

            if ($minute === 1) {
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$ids[0].'/bank-fetch'))->assertStatus(202);
            }
            if ($withCommand && in_array($minute, array_map(fn (int $h) => $h * 60, self::COMPLETION_HOURS), true)) {
                $this->recordInvestmentConsent([$ids[0]], 'liabilities,transactions');
                $response = $this->completeConsent($this->user, $ids[0], 'investments');
                $response->assertOk();
                $this->assertSame('granted', $response->json('consent.outcome'), "the consent completion at minute {$minute} was granted");
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runHealthCheck());
                $this->assertSame(0, $this->runRecurringCheck());
                $this->assertSame(0, $this->runLiabilityCheck());
                if ($withCommand) {
                    $this->assertSame(0, $this->runInvestmentCheck());
                }
            }
            $this->assertSame(0, Artisan::call('plaid:tend-logos'));
            $this->workDueJobs();

            if ($minute % 10 === 0) {
                foreach ($ids as $id) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202, "refresh at minute {$minute}");
                }
            }
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            $this->actingAs($this->user, 'api')->getJson($this->api('/investments'))->assertOk();
        }
        $this->assertNoFailedJobs();

        return $ids;
    }

    /**
     * What a link cost over the period: its claims from the check row, the
     * holdings calls and the pages Plaid saw, each claim a holdings call and
     * at most the configured pages, and no two claims within an hour.
     *
     * @return array{claims: int, holdings: int, pages: int}
     */
    private function assertCostOf(string $key, string $itemId, int $maxChecks): array
    {
        $holdings = $this->times(self::HOLDINGS_PATH, $key);
        $pages = $this->times(self::INVESTMENT_TRANSACTIONS_PATH, $key);
        $this->assertGreaterThanOrEqual(1, count($holdings), "link {$key}: premise: asked");
        $this->assertLessThanOrEqual($maxChecks, count($holdings), "link {$key}: at most {$maxChecks} checks, each with one holdings call");
        for ($i = 1; $i < count($holdings); $i++) {
            $gap = $holdings[$i]->getTimestamp() - $holdings[$i - 1]->getTimestamp();
            $this->assertGreaterThan(3600, $gap, "link {$key}: checks {$i} and ".($i + 1).' are more than 3600 s apart');
        }
        $perCheck = (int) config('plaid-integration.investments_pages_per_check');
        $this->assertLessThanOrEqual(count($holdings) * $perCheck, count($pages), "link {$key}: at most {$perCheck} pages a check");
        $claims = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->value('recent_requests');
        $this->assertNotNull($claims, "link {$key}: premise: a check row");
        $claimed = array_map('intval', array_filter(explode(',', (string) $claims), fn (string $part) => $part !== ''));
        $this->assertLessThanOrEqual(4, count($claimed), "link {$key}: the row never remembers more than four claims");
        foreach ($claimed as $i => $from) {
            $inWindow = count(array_filter($claimed, fn (int $at) => $at >= $from && $at < $from + 86400));
            $this->assertLessThanOrEqual(4, $inWindow, "link {$key}: a 24-hour window from claim ".($i + 1));
        }

        return ['claims' => count($claimed), 'holdings' => count($holdings), 'pages' => count($pages)];
    }

    #[Test]
    public function over_a_simulated_day_a_link_is_asked_at_most_four_times_never_twice_within_an_hour_and_nothing_else_is_asked_more(): void
    {
        $this->scriptDay();
        $this->dayEntries = [];

        // The baseline day: two links, the same day, the investments command never runs.
        $this->simulateDay('a', 'b', withCommand: false);
        $baseline = [];
        foreach (['/transactions/sync', '/accounts/get', '/liabilities/get'] as $path) {
            $baseline[$path] = [count($this->times($path, 'a')), count($this->times($path, 'b'))];
        }
        $this->assertGreaterThanOrEqual(20, $baseline['/transactions/sync'][0], 'premise: the baseline day downloaded hourly or more');
        $this->assertGreaterThanOrEqual(1, $baseline['/liabilities/get'][0], 'premise: the baseline day asked for liabilities');
        $this->assertSame([], $this->times(self::HOLDINGS_PATH, 'a'), 'premise: no investment request without the command');
        $this->assertSame([], $this->times(self::INVESTMENT_TRANSACTIONS_PATH, 'a'));

        // The day under test: two other links; the first link's first two holdings requests are not ready.
        $this->notReady['c'] = [1, 2];
        $ids = $this->simulateDay('c', 'd', withCommand: true);

        $this->assertSame([], $this->plaid->unscriptedCalls());
        $c = $this->assertCostOf('c', $ids[0], 4);
        $d = $this->assertCostOf('d', $ids[1], 4);

        // Not ready twice, then two checks the consents at hours 3 (and 2, 5 when the hour allowed) owe: the daily maximum holds.
        $this->assertSame(4, $c['holdings'], 'the first link: two not-ready answers an hour apart, then the consent checks, then the daily maximum holds');
        $this->assertSame($c['holdings'], $c['pages'], 'each check read the one page its empty window needs');

        // The link with nothing but the routine rule due: exactly one check.
        $this->assertSame(1, $d['holdings'], 'the second link: the first check only; the routine one is not yet due');
        $this->assertSame(1, $d['pages']);

        // Downloads, account reads and liability requests are exactly what they are without the command.
        foreach ($baseline as $path => $counts) {
            $this->assertSame($counts, [count($this->times($path, 'c')), count($this->times($path, 'd'))], "{$path} counts equal the baseline day");
        }
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Investment%')->count(), 'the command queued nothing of its own');
    }

    /** @return list<array> $count entries of the brokerage dated one per two days back from $today, so the 24-month window holds them all */
    private function windowEntries(int $count, Carbon $today): array
    {
        $entries = [];
        for ($i = 1; $i <= $count; $i++) {
            $entries[] = PlaidResponses::investmentTransaction('itx-'.$i, 'acc-m-brokerage', 'sec-m', $today->copy()->subDays(intdiv($i, 2))->toDateString(), ['amount' => 100 + $i]);
        }

        return $entries;
    }

    #[Test]
    public function a_day_with_a_monthly_full_read_and_another_links_provisional_full_read_keeps_every_bound(): void
    {
        $this->scriptDay();
        $m = $this->dayLink('m');
        $p = $this->dayLink('p');
        $this->recordInvestmentConsent([$m], 'investments,liabilities,transactions');

        // The first link settles and then goes thirty-one days since its last full read.
        $this->dayEntries = [];
        $this->runInvestmentCheck();
        $first = Carbon::now()->startOfSecond();
        $this->travelTo($first->copy()->addDays(7));
        $this->runInvestmentCheck();
        $row = (array) DB::table('plaid_investment_checks')->where('plaid_item_id', $m)->first();
        $this->assertNotNull($row['history_settled_at'], 'premise: the first link settled');
        $lastFull = Carbon::parse((string) $row['last_full_read_at']);
        $this->assertSame(2, count($this->times(self::HOLDINGS_PATH, 'm')), 'premise: two checks so far');

        // The day: 1,234 entries over 24 months for both links; the second link is first asked on this day, and its first request is not ready.
        $day = $lastFull->copy()->addDays(31)->setTime(9, 0, 0);
        $this->travelTo($day);
        $this->dayEntries = $this->windowEntries(1234, $day->copy()->subDay());
        $this->calls = [];
        $before = count($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH));
        $this->notReady['p'] = [1];
        $this->recordInvestmentConsent([$p], 'investments,liabilities,transactions');
        $this->workDueJobs();
        $start = Carbon::now();

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runHealthCheck());
                $this->assertSame(0, $this->runInvestmentCheck());
            }
            $this->workDueJobs();
        }
        $this->assertNoFailedJobs();
        $this->assertSame([], $this->plaid->unscriptedCalls());

        $monthly = $this->assertCostOf('m', $m, 4);
        $provisional = $this->assertCostOf('p', $p, 4);
        $this->assertSame(1, $monthly['holdings'], 'the monthly read is one check');
        $this->assertSame(3, $monthly['pages'], 'of 1,234 entries in three pages');
        $this->assertSame(2, $provisional['holdings'], 'the provisional link: the not-ready check and its retry');
        $full = $day->copy()->subMonthsNoOverflow(24)->toDateString();
        $starts = array_map(fn (array $b) => $b['start_date'], array_slice($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH), $before));
        $this->assertSame([$full], array_values(array_unique($starts)), 'every read of the day was the full window: the monthly one and the provisional one');
        $this->assertSame(3, $monthly['pages'], 'three pages for the monthly read');
        $this->assertSame(2 * 3, $provisional['pages'], 'and three for each of the provisional link\'s two checks: a not-ready holdings answer still reads the transactions');
    }

    #[Test]
    public function a_provisional_link_whose_second_page_always_fails_costs_at_most_four_checks_a_day_for_seven_days(): void
    {
        $this->scriptDay();
        $p = $this->dayLink('p');
        $this->recordInvestmentConsent([$p], 'investments,liabilities,transactions');
        $this->dayEntries = $this->windowEntries(1234, Carbon::now());
        $this->pageTwoFails['p'] = true;
        $this->calls = [];
        $start = Carbon::now();

        for ($tick = 1; $tick <= 7 * 288; $tick++) {
            $this->travelTo($start->copy()->addMinutes($tick * 5));
            $this->assertSame(0, $this->runInvestmentCheck());
        }

        $cost = $this->assertCostOf('p', $p, 7 * 4);
        $this->assertGreaterThanOrEqual(24, $cost['holdings'], 'premise: the failures kept the link owed nearly all the time');
        $row = (array) DB::table('plaid_investment_checks')->where('plaid_item_id', $p)->first();
        $this->assertNull($row['history_settled_at'], 'premise: the history never settled, so every read was the full window');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    // ---- a bank fetch and a real-time balance read during a day -------------------

    /** @return int the requests Plaid saw on $path that carried link $key's token */
    private function requestsOn(string $path, string $key): int
    {
        return count(array_filter($this->plaid->bodiesFor($path), fn (array $body) => ($body['access_token'] ?? null) === $this->accessTokenFor($key)));
    }

    #[Test]
    public function a_bank_fetch_with_its_follow_up_downloads_and_a_real_time_balance_read_in_a_day_on_a_consented_link_add_no_investment_request_and_cost_what_they_cost_a_link_without_the_product(): void
    {
        $this->scriptDay();
        $this->plaid->routeAlways('/accounts/balance/get', function (RequestInterface $request) {
            $key = $this->keyOfRequest($request);
            $this->logCall('/accounts/balance/get', $key);

            return PlaidResponses::balanceGet([
                PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: $this->maskFor($key.'-card'), type: 'credit', subtype: 'credit card', current: 55.0, available: 945.0),
            ]);
        });
        $this->workDueJobs();
        $with = $this->dayLink('x');
        $without = $this->dayLink('y');
        $this->recordInvestmentConsent([$with], 'investments,transactions');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $without)->value('consented_products'), 'premise: the other link never consented');
        $start = Carbon::now();
        $this->calls = [];

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
            if ($minute === 12) {
                foreach ([$with, $without] as $id) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/bank-fetch'))->assertStatus(202);
                }
            }
            if ($minute === 17 || $minute === 600) {
                foreach (['x', 'y'] as $key) {
                    $card = \ClarionApp\PlaidIntegration\Support\DeterministicId::account((string) $this->user->id, 'acc-'.$key.'-card');
                    $this->actingAs($this->user, 'api')->postJson($this->api('/accounts/'.$card.'/realtime-balance'))->assertStatus(202);
                }
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runInvestmentCheck());
            }
            $this->workDueJobs();
        }
        $this->assertNoFailedJobs();

        $this->assertSame([], $this->plaid->unscriptedCalls());
        foreach (['/transactions/refresh', '/accounts/balance/get', '/transactions/sync', '/accounts/get'] as $path) {
            $this->assertSame($this->requestsOn($path, 'y'), $this->requestsOn($path, 'x'), "{$path}: the consented link costs what the other link costs");
        }
        $this->assertSame(1, $this->requestsOn('/transactions/refresh', 'x'), 'premise: one bank fetch was billed');
        $this->assertSame(2, $this->requestsOn('/accounts/balance/get', 'x'), 'premise: both readings were billed');
        $this->assertGreaterThan(5, $this->requestsOn('/transactions/sync', 'x'), 'premise: the fetch and the hourly sweeps downloaded');
        $this->assertSame(1, count($this->times(self::HOLDINGS_PATH, 'x')), 'the one investment check of the day, whatever else happened');
        $this->assertSame(1, count($this->times(self::INVESTMENT_TRANSACTIONS_PATH, 'x')));
        $this->assertSame([], $this->times(self::HOLDINGS_PATH, 'y'), 'and none for the link without the product');
        $this->assertSame([], $this->times(self::INVESTMENT_TRANSACTIONS_PATH, 'y'));
    }
}
