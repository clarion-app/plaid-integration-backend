<?php

namespace Tests\Feature\OnDemand;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T078 (R13, G18, FR-029, QS section 11): shipping the feature
 * changes nothing for what already exists. Links and accounts made the spec 137
 * way and put in the state the migration leaves them in read as cached with an
 * idle fetch; a day of the schedule asks Plaid for exactly what it asked for
 * before, link for link; and a download over unchanged data publishes nothing.
 */
class OnDemandRolloutTest extends TestCase
{
    use ChecksHealth, FetchesFromBank, ReadsRealtimeBalance;

    private function accountsOf(string $key): array
    {
        return [PlaidResponses::account('acc-'.$key, mask: $this->maskFor($key))];
    }

    #[Test]
    public function links_and_accounts_made_before_the_feature_read_as_cached_with_an_idle_fetch(): void
    {
        $this->setUpBalanceLink();
        $this->predateOnDemand($this->itemId);
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count(), 'premise: no row of the feature exists');
        $this->assertNull($this->accountRow('acc-2')->balance_realtime_at, 'premise: the mark is null');

        $item = $this->itemJson();

        $this->assertSame('idle', $item['bank_fetch']['state']);
        $this->assertTrue($item['bank_fetch']['offered'], 'a settled link can be asked');
        $this->assertNull($item['bank_fetch']['outcome']);
        $this->assertNull($item['bank_fetch']['requested_at']);
        $this->assertCount(2, $item['accounts']);
        foreach ($item['accounts'] as $account) {
            $this->assertSame('cached', $account['balance_source']);
            $this->assertNull($account['balance_realtime_at']);
            $this->assertSame('idle', $account['realtime_balance']['state']);
            $this->assertTrue($account['realtime_balance']['offered']);
            $this->assertNotNull($account['balance_updated_at'], 'the cached time is what it was');
        }
        $this->assertSame('250.0000', $this->accountJson('acc-2')['current_balance'], 'the stored balances are untouched');
        $this->assertSame('1000.0000', $this->accountJson('acc-2')['credit_limit']);
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count(), 'reading the list wrote nothing');
        $this->assertSame(0, $this->callsTo('/transactions/refresh') + $this->callsTo(self::BALANCE_PATH));
    }

    #[Test]
    public function a_day_of_the_schedule_asks_plaid_for_exactly_what_it_asked_before_the_feature_link_for_link(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($this->plaid);
        // Two links made the same way at the same moment: one is left as the
        // feature's code made it (the baseline), the other is put in the state a
        // link made before the feature has. Their calls must not differ.
        $baseline = $this->linkPollable($this->user, $this->plaid, 'a', 'ins_a');
        $legacy = $this->linkPollable($this->user, $this->plaid, 'b', 'ins_b');
        $this->predateOnDemand($legacy);
        $this->plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-quiet', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $token = (json_decode((string) $request->getBody(), true) ?? [])['access_token'] ?? '';
            $key = $token === $this->accessTokenFor('b') ? 'b' : 'a';

            return PlaidResponses::accountsGet($this->accountsOf($key));
        });
        $callsBefore = count($this->plaid->requests());

        $start = Carbon::now();
        for ($minute = 5; $minute <= 24 * 60; $minute += 5) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->assertSame(0, $this->runHealthCheck());
            $this->assertSame(0, Artisan::call('plaid:tend-logos'));
            for ($i = 0; $i < 10 && DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', Carbon::now()->getTimestamp())->count() > 0; $i++) {
                $this->workQueueOnce();
            }
            if ($minute % 60 === 0) {
                $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
            }
        }
        $this->assertNoFailedJobs();
        $this->assertSame([], $this->plaid->unscriptedCalls());

        $perLink = ['baseline' => [], 'legacy' => []];
        foreach (array_slice($this->plaid->requests(), $callsBefore) as $request) {
            $token = $request['body']['access_token'] ?? null;
            $which = match ($token) {
                $this->accessTokenFor('a') => 'baseline',
                $this->accessTokenFor('b') => 'legacy',
                default => null,
            };
            if ($which !== null) {
                $perLink[$which][$request['path']] = ($perLink[$which][$request['path']] ?? 0) + 1;
            }
        }
        ksort($perLink['baseline']);
        ksort($perLink['legacy']);
        $this->assertNotSame([], $perLink['baseline'], 'premise: the day made calls');
        $this->assertArrayHasKey('/transactions/sync', $perLink['baseline'], 'premise: the sweep downloaded');
        $this->assertArrayHasKey('/item/get', $perLink['baseline'], 'premise: the health command ran');
        $this->assertSame($perLink['baseline'], $perLink['legacy'], 'the same paths, the same counts');
        $this->assertArrayNotHasKey('/transactions/refresh', $perLink['legacy']);
        $this->assertArrayNotHasKey(self::BALANCE_PATH, $perLink['legacy']);
        $this->assertSame(0, $this->callsTo('/transactions/refresh') + $this->callsTo(self::BALANCE_PATH));
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count(), 'the day created no row of the feature');
    }

    #[Test]
    public function a_download_over_unchanged_data_publishes_nothing_and_stamps_nothing(): void
    {
        $this->setUpBalanceLink();
        $this->predateOnDemand($this->itemId);
        $bridge = $this->enableRecordingBridge();
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1')], nextCursor: 'cursor-replay', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet($this->balanceAccounts()));

        $accountCalls = count($this->plaid->bodiesFor('/accounts/get'));
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $this->assertSame(1, $this->sweepNow(), 'the interval download is requested');
        $this->drainDownloads();

        $this->assertSame($accountCalls + 1, count($this->plaid->bodiesFor('/accounts/get')), 'premise: the download ran and asked for the accounts');
        $this->assertSame([], $bridge->streams(), 'nothing is published for data that did not change');
        $this->assertNull(DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('transactions_changed_at'), 'no change, no stamp');
        $this->assertNull($this->accountRow('acc-2')->balance_realtime_at);
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count());
    }
}
