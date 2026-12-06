<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The cost ceiling for liability requests (G9, G12, FR-016, FR-020, SC-004,
 * QS section 1): a simulated day for two consented links with every
 * automatic path running at once (the sweep every minute, the health,
 * recurring and liability commands every five minutes, the logo tender every
 * minute, hourly downloads, Refresh every ten minutes, one bank fetch with
 * its follow-up checks, the screen polling the list every minute), plus three
 * consent completions for one of the links and scripted temporary failures.
 *
 * Everything is counted at the scripted Plaid transport with the time of each
 * request. The same day is first run for two other links without the command
 * (the baseline), so "downloads untouched" is a comparison, not a number
 * written into the test.
 */
class LiabilityCallsBudgetTest extends TestCase
{
    use ChecksLiabilities;

    private const DAY_MINUTES = 1440;

    /** The hours of the day at which the first link's owner completes the consent step again. */
    private const COMPLETION_HOURS = [2, 3, 5];

    private User $user;
    private ScriptedPlaidTransport $plaid;

    /** @var array<string, string> access token => link key */
    private array $keysByToken = [];

    /** @var array<string, array<string, list<Carbon>>> path => key => the times Plaid was asked */
    private array $calls = [];

    /** @var array<string, list<bool>> key => for each /liabilities/get, whether it was answered with a failure */
    private array $liabilityAnswers = [];

    /** @var array<string, list<int>> key => the 1-based request numbers of /liabilities/get that fail */
    private array $failures = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptDay();
    }

    private function keyOf(RequestInterface $request): string
    {
        $body = json_decode((string) $request->getBody(), true) ?? [];

        return $this->keysByToken[$body['access_token'] ?? ''] ?? 'unknown';
    }

    private function log(string $path, string $key): void
    {
        $this->calls[$path][$key][] = Carbon::now();
    }

    private function cardList(string $key): array
    {
        return [PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: $this->maskFor($key.'-card'), type: 'credit', subtype: 'credit card')];
    }

    private function scriptDay(): void
    {
        $this->scriptHealth(
            $this->plaid,
            item: fn (array $body) => PlaidResponses::itemGet(
                lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
                institutionId: 'ins_fixture_1',
                consentedProducts: ['liabilities', 'transactions'],
            ),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: ['liabilities', 'transactions']),
        );
        $this->plaid->routeAlways('/transactions/sync', function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->log('/transactions/sync', $key);
            $n = count($this->calls['/transactions/sync'][$key]);

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction("txn-{$key}-{$n}", 'acc-'.$key.'-card', amount: 5, date: '2026-12-01', name: 'DAY '.$n)],
                nextCursor: "cursor-{$key}-{$n}",
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->log('/accounts/get', $key);

            return PlaidResponses::accountsGet($this->cardList($key));
        });
        $this->plaid->routeAlways('/transactions/refresh', fn () => PlaidResponses::transactionsRefresh());
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/transactions/recurring/get', fn () => PlaidResponses::recurringGet([], []));
        $this->plaid->routeAlways(self::LIABILITIES_PATH, function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->log(self::LIABILITIES_PATH, $key);
            $number = count($this->calls[self::LIABILITIES_PATH][$key]);
            $fails = in_array($number, $this->failures[$key] ?? [], true);
            $this->liabilityAnswers[$key][] = $fails;

            return $fails
                ? PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500)
                : PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$key.'-card')]);
        });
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

    /**
     * One simulated day for two links of their own (keys $a and $b), each with
     * a consented card. With $withCommand the liability command runs on its
     * five-minute schedule and the first link's owner completes the consent
     * step again at hours 2, 3 and 5 (the bank connection having reported
     * transactions only just before each, so the step is offered).
     *
     * @return array{0: string, 1: string} the two link ids
     */
    private function simulateDay(string $a, string $b, bool $withCommand): array
    {
        $this->workDueJobs();
        $ids = [$this->linkCardLink($this->user, $this->plaid, $a), $this->linkCardLink($this->user, $this->plaid, $b)];
        foreach ([$a, $b] as $key) {
            $this->keysByToken[$this->accessTokenFor($key)] = $key;
        }
        $this->recordConsent($ids);
        $start = Carbon::now();
        $this->calls = [];

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));

            if ($minute === 1) {
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$ids[0].'/bank-fetch'))->assertStatus(202);
            }
            if ($withCommand && in_array($minute, array_map(fn (int $h) => $h * 60, self::COMPLETION_HOURS), true)) {
                $this->recordConsent([$ids[0]], 'transactions');
                $response = $this->completeConsent($this->user, $ids[0]);
                $response->assertOk();
                $this->assertSame('granted', $response->json('consent.outcome'), "the consent completion at minute {$minute} was granted");
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runHealthCheck());
                $this->assertSame(0, $this->runRecurringCheck());
                if ($withCommand) {
                    $this->assertSame(0, $this->runLiabilityCheck());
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
        }
        $this->assertNoFailedJobs();

        return $ids;
    }

    /** @return list<Carbon> */
    private function times(string $path, string $key): array
    {
        return $this->calls[$path][$key] ?? [];
    }

    #[Test]
    public function over_a_simulated_day_a_link_is_asked_at_most_four_times_never_twice_within_an_hour_and_downloads_are_untouched(): void
    {
        // The baseline day: two links, the same day, the command never runs.
        $this->simulateDay('a', 'b', withCommand: false);
        $baseline = [
            'sync'     => [count($this->times('/transactions/sync', 'a')), count($this->times('/transactions/sync', 'b'))],
            'accounts' => [count($this->times('/accounts/get', 'a')), count($this->times('/accounts/get', 'b'))],
        ];
        $this->assertGreaterThanOrEqual(20, $baseline['sync'][0], 'premise: the baseline day downloaded hourly or more');
        $this->assertSame([], $this->times(self::LIABILITIES_PATH, 'a'), 'premise: no liability request without the command');

        // The day under test: two other links; the first link's second and third requests fail.
        $this->failures['c'] = [2, 3];
        $ids = $this->simulateDay('c', 'd', withCommand: true);

        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame([false, true, true, false], array_slice($this->liabilityAnswers['c'] ?? [], 0, 4), 'premise: the two scripted failures were met and answered');

        foreach (['c', 'd'] as $key) {
            $times = $this->times(self::LIABILITIES_PATH, $key);
            $this->assertGreaterThanOrEqual(1, count($times), "link {$key}: premise: asked");
            $this->assertLessThanOrEqual(4, count($times), "link {$key}: at most 4 requests in the day");
            for ($i = 1; $i < count($times); $i++) {
                $gap = $times[$i]->getTimestamp() - $times[$i - 1]->getTimestamp();
                $this->assertGreaterThan(3600, $gap, "link {$key}: requests {$i} and ".($i + 1).' are more than 3600 s apart');
            }
            foreach ($times as $i => $from) {
                $inWindow = count(array_filter($times, fn (Carbon $at) => $at->getTimestamp() >= $from->getTimestamp() && $at->getTimestamp() < $from->getTimestamp() + 86400));
                $this->assertLessThanOrEqual(4, $inWindow, "link {$key}: a 24-hour window from request ".($i + 1));
            }
        }

        // Three consent completions, two failures and the routine rule together are the whole day's cost for the first link.
        $this->assertCount(4, $this->times(self::LIABILITIES_PATH, 'c'), 'the first link: the first request, the consent at hour 2 (failed), its retry (failed) and one more, then the daily maximum holds');

        // The link with nothing but the routine rule due: exactly one request.
        $this->assertCount(1, $this->times(self::LIABILITIES_PATH, 'd'), 'the second link: the first request only, the routine one is not yet due');

        // Downloads and account reads are exactly what they are without the command.
        $this->assertSame($baseline['sync'], [count($this->times('/transactions/sync', 'c')), count($this->times('/transactions/sync', 'd'))], '/transactions/sync counts equal the baseline day');
        $this->assertSame($baseline['accounts'], [count($this->times('/accounts/get', 'c')), count($this->times('/accounts/get', 'd'))], '/accounts/get counts equal the baseline day');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Liabilit%')->count(), 'the command queued nothing of its own');
        $this->assertCount(2, $ids);
    }

    /**
     * One consented link whose liability request Plaid answers with $type /
     * $code (through the stand-in and the real client), while its downloads
     * run every hour. Asked once at the start, never again until the period
     * and one second have passed, then once more.
     */
    private function holdsOffFor(string $type, string $code, int $periodHours): void
    {
        $id = $this->linkCardLink($this->user, $this->plaid, 'h');
        $this->recordConsent([$id]);
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::LIABILITIES_PATH, ['mode' => 'plaid_error', 'status' => 400, 'error_type' => $type, 'error_code' => $code]);
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-hold', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet($this->cardList('h'))['body']]);
        $server->bind($this->app);
        $asked = fn () => count(array_filter($server->requests(), fn (array $r) => $r['path'] === self::LIABILITIES_PATH));
        $downloads = fn () => count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/transactions/sync'));
        $start = Carbon::now();

        $this->assertSame(0, $this->runLiabilityCheck());
        $this->assertSame(1, $asked(), 'premise: the first request was made');

        for ($hour = 1; $hour <= $periodHours; $hour++) {
            $this->travelTo($start->copy()->addHours($hour));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->workDueJobs();
            $this->assertSame(0, $this->runLiabilityCheck());
            $this->assertSame(1, $asked(), "one request in all, after {$hour} hours (the memo lasts the period and one second more)");
        }
        $this->assertGreaterThanOrEqual((int) ($periodHours * 0.9), $downloads(), 'premise: the link downloaded about hourly meanwhile');
        $this->assertNoFailedJobs();

        $this->travelTo($start->copy()->addHours($periodHours + 1));
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $this->workDueJobs();
        $this->runLiabilityCheck();
        $this->assertSame(2, $asked(), 'asked again in the next hour');
    }

    #[Test]
    public function with_invalid_product_scripted_exactly_one_request_is_made_in_24_hours_despite_hourly_downloads_and_the_25th_hour_asks_again(): void
    {
        $this->holdsOffFor('INVALID_INPUT', 'INVALID_PRODUCT', 24);
    }

    #[Test]
    public function with_products_not_supported_scripted_exactly_one_request_is_made_in_seven_days(): void
    {
        $this->holdsOffFor('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED', 168);
    }

    #[Test]
    public function the_memo_is_measured_from_the_claim_plus_one_second(): void
    {
        $id = $this->linkCardLink($this->user, $this->plaid, 'm');
        $this->recordConsent([$id]);
        $second = Carbon::parse('2026-12-06 12:00:00');
        $claimedAt = $second->copy()->addMicroseconds(100000);
        $answeredAt = $second->copy()->addSeconds(3)->addMicroseconds(900000); // a later whole second than the claim's
        $this->travelTo($claimedAt);
        // Only the clock has to move between the claim and the answer, which a real connection cannot do under a frozen clock.
        $this->plaid->routeAlways(self::LIABILITIES_PATH, function () use ($answeredAt) {
            $this->liabilityRequestLog[] = Carbon::now()->getTimestamp();
            $this->travelTo($answeredAt);

            return PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT', null, 400);
        });

        $this->assertSame(0, $this->runLiabilityCheck());

        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise: the request was made');
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'liabilities')->first();
        $this->assertNotNull($memo, 'premise: the answer was remembered');
        $this->assertSame($second->getTimestamp() + 86400 + 1, Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'the claim\'s second + 24 h + 1 s');

        $this->travelTo($second->copy()->addSeconds(86400));
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'no second request at +24 h of the stored second');
        $this->travelTo($second->copy()->addSeconds(86401));
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->liabilityRequests($this->plaid), 'one at +24 h + 1 s');
    }

    #[Test]
    public function a_bank_fetch_and_its_follow_up_downloads_on_a_consented_link_add_no_liability_request_to_the_routine_one(): void
    {
        $ids = [$this->linkCardLink($this->user, $this->plaid, 'f'), $this->linkCardLink($this->user, $this->plaid, 'g')];
        foreach (['f', 'g'] as $key) {
            $this->keysByToken[$this->accessTokenFor($key)] = $key;
        }
        $this->recordConsent($ids);
        $this->workDueJobs();
        $start = Carbon::now();
        $this->calls = [];
        $this->assertSame(0, $this->runLiabilityCheck());

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
            if ($minute === 30) {
                // The owner asks the bank for new transactions on the first link only.
                $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$ids[0].'/bank-fetch'))->assertStatus(202);
            }
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($minute % 5 === 0) {
                $this->assertSame(0, $this->runLiabilityCheck());
            }
            $this->workDueJobs();
        }
        $this->assertNoFailedJobs();

        $this->assertCount(1, $this->plaid->bodiesFor('/transactions/refresh'), 'premise: Plaid was asked to fetch once');
        $fetch = DB::table('plaid_bank_fetches')->where('plaid_item_id', $ids[0])->first();
        $this->assertSame(['ended', 'found'], [$fetch->state, $fetch->outcome], 'premise: the fetch ran its course through a follow-up download');
        $minutesOf = fn (string $key) => array_map(fn (Carbon $at) => (int) (($at->getTimestamp() - $start->getTimestamp()) / 60), $this->times('/transactions/sync', $key));
        $this->assertContains(31, $minutesOf('f'), 'premise: the follow-up download ran a minute after Plaid accepted the fetch');
        $this->assertNotContains(31, $minutesOf('g'), 'and the control link had none');
        $this->assertSame([], $this->plaid->unscriptedCalls());

        $asked = fn (string $key) => array_map(fn (Carbon $at) => $at->getTimestamp() - $start->getTimestamp(), $this->times(self::LIABILITIES_PATH, $key));
        $this->assertSame([0, 86400], $asked('g'), 'the control link: the first request and the routine one a day later');
        $this->assertSame($asked('g'), $asked('f'), 'the fetched link was asked at exactly the same moments: no extra liability request');
    }
}
