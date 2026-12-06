<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Existing links, screens and operations after the upgrade (spec 143 G22,
 * FR-025, R14; QS §12). Links are made the spec 137 way and put in the state
 * they have before this feature by `predateRecurring()`; everything is then
 * driven through the routes, `plaid:check-recurring` and `plaid:sync-items`.
 */
class RecurringRolloutTest extends TestCase
{
    use ChecksRecurring;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** @return array<string, string> the existing screens' answers as bytes, keyed by what was asked */
    private function existingAnswers(array $itemIds): array
    {
        $answers = [
            'GET /items'        => $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->getContent(),
            'GET /transactions' => $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent(),
        ];
        foreach ($itemIds as $id) {
            $answers['GET /items/'.$id] = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$id))->assertOk()->getContent();
        }

        return $answers;
    }

    private function streamsAsked(): array
    {
        return array_map(fn (array $body) => (string) $body['access_token'], $this->streamRequests($this->plaid));
    }

    #[Test]
    public function links_made_before_the_feature_show_the_same_screens_before_and_after_the_first_check_and_are_asked_exactly_once_each(): void
    {
        $a = $this->linkForRecurring($this->owner, $this->plaid, 'a');
        $b = $this->linkForRecurring($this->owner, $this->plaid, 'b');
        foreach ([$a, $b] as $id) {
            $this->predateRecurring($id);
        }
        $this->answerStreams($this->plaid, [], [PlaidResponses::stream(['stream_id' => 'RO-STREAM', 'account_id' => 'acc-a'])]);
        $before = $this->existingAnswers([$a, $b]);
        $this->assertSame([], $this->streamRequests($this->plaid), 'premise: nothing has asked for streams');

        $this->travel(5)->minutes();
        $this->runRecurringCheck();

        $this->assertEqualsCanonicalizing([$this->accessTokenFor('a'), $this->accessTokenFor('b')], $this->streamsAsked(), 'exactly one request per link');
        $this->assertGreaterThan(0, DB::table('plaid_recurring_streams')->count(), 'premise: the check stored something');
        $this->assertSame($before, $this->existingAnswers([$a, $b]), 'GET /items, GET /items/{id} and GET /transactions are byte-identical');

        // The other offered operations answer as before: the refresh still only queues a download.
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: nothing queued');
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$a.'/refresh'))->assertStatus(202)->assertExactJson(['queued' => true]);
        $commands = $this->queuedCommands();
        $this->assertCount(1, $commands);
        $this->assertInstanceOf(SyncPlaidItemJob::class, $commands[0]);
        $this->assertSame($a, $commands[0]->itemId);

        // And a later run, with nothing changed and the day not over, asks nothing.
        $this->travel(10)->minutes();
        $this->runRecurringCheck();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'one request per link, not one per run');
    }

    #[Test]
    public function the_first_run_asks_at_most_the_per_run_limit_and_the_next_run_asks_the_rest_once_each(): void
    {
        config(['plaid-integration.recurring_calls_per_run' => 2]);
        try {
            $ids = [];
            foreach (['a', 'b', 'c'] as $key) {
                $ids[$key] = $this->linkForRecurring($this->owner, $this->plaid, $key);
                $this->predateRecurring($ids[$key]);
            }
            $this->answerStreams($this->plaid, [], []);

            $this->travel(5)->minutes();
            $this->runRecurringCheck();
            $this->assertCount(2, $this->streamRequests($this->plaid), 'at most recurring_calls_per_run in one run');

            $this->travel(5)->minutes();
            $this->runRecurringCheck();
            $this->assertCount(3, $this->streamRequests($this->plaid), 'the next run asks the link left over');
            $this->assertEqualsCanonicalizing(
                [$this->accessTokenFor('a'), $this->accessTokenFor('b'), $this->accessTokenFor('c')],
                $this->streamsAsked(),
                'each link exactly once'
            );

            $this->travel(5)->minutes();
            $this->runRecurringCheck();
            $this->assertCount(3, $this->streamRequests($this->plaid));
        } finally {
            config(['plaid-integration.recurring_calls_per_run' => 10]);
        }
    }

    /**
     * Quiet answers to the download's own calls, and the day's calls to them per link.
     *
     * @return array<string, int> path => calls for one link's token
     */
    private function dayOfSweeps(string $key, bool $withCommand): array
    {
        $this->plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-quiet-'.$key, updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = substr((string) ((json_decode((string) $request->getBody(), true) ?? [])['access_token'] ?? ''), strlen($this->accessTokenFor('')));

            return PlaidResponses::accountsGet([PlaidResponses::account('acc-'.$key, mask: $this->maskFor($key))]);
        });
        $callsBefore = count($this->plaid->requests());

        $start = Carbon::now();
        for ($minute = 5; $minute <= 24 * 60; $minute += 5) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            if ($withCommand) {
                $this->assertSame(0, Artisan::call('plaid:check-recurring'));
            }
            for ($i = 0; $i < 10 && DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', Carbon::now()->getTimestamp())->count() > 0; $i++) {
                $this->workQueueOnce();
            }
        }
        $this->assertNoFailedJobs();

        $calls = [];
        foreach (array_slice($this->plaid->requests(), $callsBefore) as $request) {
            if (($request['body']['access_token'] ?? null) === $this->accessTokenFor($key) && in_array($request['path'], ['/transactions/sync', '/accounts/get'], true)) {
                $calls[$request['path']] = ($calls[$request['path']] ?? 0) + 1;
            }
        }
        ksort($calls);

        return $calls;
    }

    #[Test]
    public function a_day_of_sweeps_with_the_command_makes_the_same_download_calls_as_a_day_without_it(): void
    {
        // The baseline: a day of the sweep alone, for a link in the pre-feature state.
        $this->predateRecurring($this->linkForRecurring($this->owner, $this->plaid, 'base'));
        $baseline = $this->dayOfSweeps('base', withCommand: false);
        $this->assertSame([], $this->streamRequests($this->plaid), 'premise: the baseline day asked for no streams');

        // The same day, for a link made the same way, with the command running every five minutes.
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));
        $this->answerStreams($this->plaid, [], [PlaidResponses::stream(['stream_id' => 'RO-DAY', 'account_id' => 'acc-feat'])]);
        $this->predateRecurring($this->linkForRecurring($this->owner, $this->plaid, 'feat'));
        $with = $this->dayOfSweeps('feat', withCommand: true);

        $this->assertArrayHasKey('/transactions/sync', $baseline, 'premise: the sweep downloaded');
        $this->assertArrayHasKey('/accounts/get', $baseline, 'premise: and asked for the accounts');
        $this->assertSame($baseline, $with, 'the same paths and the same counts');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $asked = count(array_keys($this->streamsAsked(), $this->accessTokenFor('feat'), true));
        $this->assertGreaterThanOrEqual(1, $asked, 'premise: the command did its one request');
        $this->assertLessThanOrEqual(2, $asked, 'and no more than the first and the daily one');
    }
}
