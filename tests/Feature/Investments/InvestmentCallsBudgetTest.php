<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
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
}
