<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T075 (R2, G1, G9, FR-014, SC-003, QS section 1, user story 4
 * scenarios 1 and 4): the two billed calls happen only when the owner asks.
 * Everything else the package does over a simulated day (the sweep, the health
 * command, the logo tender, linking and its readiness polls, a transient
 * failure through the whole retry ladder, a repair, a removal, Refresh and the
 * screen polling the list) never reaches /transactions/refresh or
 * /accounts/balance/get. Calls are counted at the scripted Plaid transport.
 */
class BilledCallsBudgetTest extends TestCase
{
    use ChecksHealth, FetchesFromBank, ReadsRealtimeBalance, ChecksStatements;

    /** @var array<string, string> access token => the link's key, for the scripted /accounts/get */
    private array $keysByToken = [];

    /** @var list<array{at: Carbon}> every /transactions/sync call made, with its time */
    private array $syncCalls = [];

    private ?Carbon $failFrom = null;
    private ?Carbon $failUntil = null;
    private string $failToken = '';

    /** Quiet downloads for every link; one token's downloads fail transiently inside a window. */
    private function scriptDay(): void
    {
        $this->scriptHealth($this->plaid);
        $this->plaid->routeAlways('/transactions/sync', function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $this->syncCalls[] = ['at' => Carbon::now()];
            if ($this->failFrom && ($body['access_token'] ?? '') === $this->failToken
                && Carbon::now()->between($this->failFrom, $this->failUntil)) {
                return PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);
            }

            return PlaidResponses::syncPage(nextCursor: 'cursor-day-'.count($this->syncCalls), updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
        });
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $key = $this->keysByToken[$body['access_token'] ?? ''] ?? null;

            return PlaidResponses::accountsGet($key === null
                ? $this->balanceAccounts()
                : [PlaidResponses::account('acc-'.$key, mask: $this->maskFor($key))]);
        });
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());
        // Spec 143 T048: recurring streams succeed for every link, one stream of the link's own.
        $this->plaid->routeAlways('/transactions/recurring/get', function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];

            return PlaidResponses::recurringGet([], [PlaidResponses::stream(['stream_id' => 'STREAM-'.md5((string) ($body['access_token'] ?? ''))])]);
        });
        // Spec 144: liability requests succeed, one card entry for the balance link's card.
        $this->plaid->routeAlways('/liabilities/get', fn () => PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-2')]));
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

    /** One minute of background work: the sweep, the health command every fifth minute, the logo tender, the queue. */
    private function backgroundMinute(int $minute): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        if ($minute % 5 === 0) {
            $this->assertSame(0, $this->runHealthCheck());
            // Spec 143 T048: the recurring-streams command runs on its five-minute schedule too.
            $this->assertSame(0, $this->runRecurringCheck());
            // Spec 144: the liability command runs on its five-minute schedule too.
            $this->assertSame(0, Artisan::call('plaid:check-liabilities'));
            // Spec 145: the investments command runs on its five-minute schedule too.
            $this->assertSame(0, $this->runInvestmentCheck());
        }
        $this->assertSame(0, Artisan::call('plaid:tend-logos'));
        $this->workDueJobs();
    }

    private function billedCalls(): int
    {
        return $this->callsTo('/transactions/refresh') + $this->callsTo(self::BALANCE_PATH);
    }

    #[Test]
    public function over_a_simulated_day_nothing_the_package_does_on_its_own_makes_a_billed_call(): void
    {
        $this->setUpBalanceLink();
        $this->scriptDay();
        // Spec 144: the balance link consents to liabilities (its health answers say so), so the command asks for its card.
        $this->scriptHealth(
            $this->plaid,
            item: fn (array $body) => ($body['access_token'] ?? '') === self::SENTINEL_ACCESS_TOKEN
                ? PlaidResponses::itemGet(lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(), consentedProducts: ['liabilities', 'transactions'])
                : $this->healthyItemAnswer($body),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: ['liabilities', 'transactions']),
        );
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'liabilities,transactions', 'consented_products_at' => Carbon::now()]);
        $this->keysByToken = [];

        $b = $this->linkPollable($this->user, $this->plaid, 'b', 'ins_b');
        $c = $this->linkPollable($this->user, $this->plaid, 'c', 'ins_c');
        $this->keysByToken = [$this->accessTokenFor('b') => 'b', $this->accessTokenFor('c') => 'c'];
        // The link-making calls are over; from here on the day is simulated.
        $this->syncCalls = [];
        $start = Carbon::now();
        $this->failToken = $this->accessTokenFor('b');
        $this->failFrom = $start->copy()->addMinutes(120);
        $this->failUntil = $start->copy()->addMinutes(360);
        $callsBefore = count($this->plaid->paths());

        $brokeC = false;
        $removedC = false;
        $deepestRetry = 0;
        for ($minute = 1; $minute <= 1440; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->backgroundMinute($minute);

            if ($minute % 10 === 0) {
                foreach ([$this->itemId, $b] as $id) {
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202);
                }
            }
            if ($minute === 200 && ! $brokeC) {
                $brokeC = true;
                PlaidItemSyncState::where('plaid_item_id', $c)->firstOrFail()
                    ->forceFill(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED'])->save();
                $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $c, 'mode' => 'repair'])->assertOk();
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$c.'/repaired'), ['mode' => 'repair'])->assertOk();
            }
            if ($minute === 900 && ! $removedC) {
                $removedC = true;
                $this->actingAs($this->user, 'api')->deleteJson($this->api('/items/'.$c.'?keep_data=false'))->assertStatus(202);
                $this->workDueJobs();
            }
            $deepestRetry = max($deepestRetry, (int) DB::table('plaid_item_sync_states')->where('plaid_item_id', $b)->value('retry_count'));
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
        }
        $this->assertNoFailedJobs();

        $this->assertGreaterThanOrEqual(count(config('plaid-integration.retry_ladder_minutes')), $deepestRetry, 'premise: the transient failure ran through the whole retry ladder');
        $this->assertTrue($brokeC && $removedC, 'premise: the repair and the removal happened');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $simulated = array_slice($this->plaid->paths(), $callsBefore);
        $this->assertContains('/transactions/sync', $simulated, 'premise: downloads ran');
        $this->assertContains('/item/get', $simulated, 'premise: the health command ran');
        $this->assertContains('/link/token/create', $simulated, 'premise: the repair asked for its token');
        $this->assertContains('/item/remove', $simulated, 'premise: the removal revoked the link');
        $this->assertContains('/transactions/recurring/get', $simulated, 'premise: the recurring-streams command ran and asked');
        $this->assertContains('/liabilities/get', $simulated, 'premise: the liability command ran and asked');
        $this->assertGreaterThanOrEqual(1, count(array_filter($this->syncCalls, fn ($c2) => $c2['at']->between($this->failFrom, $this->failUntil))), 'premise: a download met the transient failure');
        // Spec 145: no link consented to investments, so the command asked for nothing.
        $this->assertSame(0, $this->callsTo('/investments/holdings/get'), 'no /investments/holdings/get in a day');
        $this->assertSame(0, $this->callsTo('/investments/transactions/get'), 'no /investments/transactions/get in a day');
        $this->assertSame(0, $this->callsTo('/transactions/refresh'), 'no /transactions/refresh in a day');
        $this->assertSame(0, $this->callsTo(self::BALANCE_PATH), 'no /accounts/balance/get in a day');
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count(), 'nothing of either action was ever written');
    }

    #[Test]
    public function one_accepted_fetch_costs_one_refresh_call_and_at_most_five_download_loops_none_after_the_window(): void
    {
        $this->setUpFetchLink();
        $this->scriptDay();
        $this->plaid->route('/transactions/sync');
        $this->syncCalls = [];

        $this->acceptFetch();
        $accepted = $this->acceptedAt->copy();
        // Thirty minutes: the fetch's window plus a margin, and before the hourly interval download is due.
        for ($minute = 1; $minute <= 30; $minute++) {
            $this->travelTo($accepted->copy()->addMinutes($minute));
            $this->backgroundMinute($minute);
        }
        $this->assertNoFailedJobs();

        $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'exactly one /transactions/refresh');
        $this->assertSame(0, $this->callsTo(self::BALANCE_PATH));
        $this->assertGreaterThanOrEqual(1, count($this->syncCalls), 'premise: the follow-up checks ran');
        $this->assertLessThanOrEqual(5, count($this->syncCalls), 'at most five /transactions/sync loops (US4 scenario 4)');
        foreach ($this->syncCalls as $call) {
            $this->assertTrue($call['at']->lessThanOrEqualTo($accepted->copy()->addMinutes(15)), 'no download after the last check at +15 minutes');
        }
        $this->assertSame('ended', $this->bankFetchJson()['state']);
    }

    #[Test]
    public function a_failed_fetch_and_a_failed_reading_are_never_retried_by_any_path_over_the_rest_of_the_day(): void
    {
        $this->setUpBalanceLink();
        $this->scriptDay();
        $this->plaid->route('/transactions/refresh', PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $this->plaid->route(self::BALANCE_PATH, PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));

        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/bank-fetch'))
            ->assertStatus(200)->assertJsonPath('data.bank_fetch.outcome', 'failed');
        $this->requestReading('acc-2');
        $this->travel(5)->seconds();
        $this->runReadingJob();
        $this->assertSame('failed', $this->accountJson('acc-2')['realtime_balance']['outcome'], 'premise: the reading failed');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
        $this->assertSame(1, $this->balanceCalls());

        $start = Carbon::now();
        for ($minute = 1; $minute <= 1440; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->backgroundMinute($minute);
            if ($minute % 10 === 0) {
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(202);
            }
            if ($minute % 5 === 0) {
                $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            }
        }
        $this->assertNoFailedJobs();

        $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'the failed fetch was never retried');
        $this->assertSame(1, $this->balanceCalls(), 'the failed reading was never retried');
    }

    // ---- Spec 146: /statements/refresh is a billed call, asked only under its own rule ----------

    /** Every billed call of the package: the two of spec 142 and the statements refresh. */
    private function billedCallsWithStatements(): int
    {
        return $this->billedCalls() + $this->callsTo(self::STATEMENTS_REFRESH_PATH);
    }

    /**
     * Two owners' links with one checking account each, consented to statements,
     * the first holding a statement 40 days old and the second one two days old
     * (relative to the day the test starts), Plaid scripted for the list, the
     * refresh and the downloads.
     *
     * @return array{0: string, 1: string} the two link ids
     */
    private function statementsDay(): array
    {
        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $second = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->sentinelCredentials($second);
        $this->plaid = $this->scriptPlaidRoutes();
        $ids = [
            $this->linkStatementsLink($this->user, $this->plaid, 'old'),
            $this->linkStatementsLink($second, $this->plaid, 'new'),
        ];
        $this->recordStatementConsent($ids);
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $key = $this->statementLinkKeyOfToken((string) ($body['access_token'] ?? ''));
            $posted = Carbon::parse(self::T0)->subDays($key === 'old' ? 40 : 2);

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [
                    PlaidResponses::statement('stmt-'.$key, (int) $posted->format('n'), (int) $posted->format('Y'), $posted->toDateString()),
                ], ['account_mask' => $this->maskFor($key.'-checking')]),
            ]);
        });
        $this->plaid->routeAlways(self::STATEMENTS_REFRESH_PATH, fn () => new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode(['request_id' => 'req-statements-refresh-1'])));
        $this->answerStatementPdf($this->plaid, fn (string $id) => PlaidResponses::statementPdf(2048, $id));

        return $ids;
    }

    /** Run the statements command every five minutes and the queued downloads, as the schedule does, and the screens that list them. */
    private function statementsMinutes(int $from, int $to, Carbon $start, array $ids): void
    {
        for ($minute = $from; $minute <= $to; $minute += 5) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->runStatementCheck();
            $this->workDueJobs();
            $this->actingAs($this->user, 'api')->getJson($this->api('/statements'))->assertOk();
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
        }
    }

    #[Test]
    public function the_statements_refresh_is_a_billed_call_asked_only_for_a_stale_link_and_never_on_its_first_check(): void
    {
        $ids = $this->statementsDay();
        $start = Carbon::now();

        $this->statementsMinutes(5, 1435, $start, $ids);
        $this->assertNoFailedJobs();

        $this->assertSame(2, $this->callsTo(self::STATEMENTS_LIST_PATH), 'premise: each link was listed on its first check');
        $this->assertSame(0, $this->callsTo(self::STATEMENTS_REFRESH_PATH), 'no refresh on a first check, although one link is stale');
        $this->assertSame(0, $this->billedCallsWithStatements(), 'so nothing billed in the first day');

        $this->statementsMinutes(1440, 1440 + 60, $start, $ids);
        $this->assertSame(4, $this->callsTo(self::STATEMENTS_LIST_PATH), 'premise: the routine check of the second day listed both');
        $this->assertSame(1, $this->callsTo(self::STATEMENTS_REFRESH_PATH), 'one refresh: the stale link\'s, after its list');
        $this->assertSame(1, $this->billedCallsWithStatements(), 'the refresh is the only billed call');
        $this->assertSame(0, $this->callsTo('/transactions/refresh') + $this->callsTo(self::BALANCE_PATH), 'none of spec 142\'s two billed calls');
        $accessTokens = array_values(array_filter(array_map(
            fn (array $request) => $request['path'] === self::STATEMENTS_REFRESH_PATH ? (string) ($request['body']['access_token'] ?? '') : null,
            $this->plaid->requests()
        )));
        $this->assertSame([$this->accessTokenFor('old')], $accessTokens, 'and only for the stale link');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function listing_and_downloading_statements_never_trigger_a_billed_call(): void
    {
        $ids = $this->statementsDay();
        // Both links hold fresh statements and no empty open account: the refresh rule is never due.
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $key = $this->statementLinkKeyOfToken((string) ($body['access_token'] ?? ''));
            $posted = Carbon::now()->subDays(2);

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [
                    PlaidResponses::statement('stmt-'.$key.'-'.$posted->toDateString(), (int) $posted->format('n'), (int) $posted->format('Y'), $posted->toDateString()),
                ], ['account_mask' => $this->maskFor($key.'-checking')]),
            ]);
        });
        $start = Carbon::now();

        $this->statementsMinutes(5, 3 * 1440, $start, $ids);
        $this->assertNoFailedJobs();

        $this->assertSame(6, $this->callsTo(self::STATEMENTS_LIST_PATH), 'premise: three days of routine lists for two links');
        $this->assertGreaterThanOrEqual(2, $this->callsTo(self::STATEMENTS_DOWNLOAD_PATH), 'premise: documents were downloaded');
        $this->assertSame(0, $this->billedCallsWithStatements(), 'a list and a download never cost a billed call');
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count(), 'nor a bank fetch or a reading');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }
}
