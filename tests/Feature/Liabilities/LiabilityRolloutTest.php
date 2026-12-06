<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\BuildsRolloutLinks;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Links that exist before liability detail are unchanged (spec 144 G28,
 * FR-030, R14, QS section 11). The answers of the four reads for a link made
 * the spec 137 way are compared with answers recorded from the code that
 * predates the feature (tests/Support/Fixtures/rollout/), with the keys the
 * feature adds taken out. A simulated day of sweeps, health checks and
 * recurring checks, with the liability command running beside them, makes no
 * liability request for links that never consented and the same other
 * requests as the same day without the command.
 */
class LiabilityRolloutTest extends TestCase
{
    use BuildsRolloutLinks;
    use ChecksLiabilities;
    use ChecksRecurring;

    private const DAY_MINUTES = 1440;

    private User $user;
    private ScriptedPlaidTransport $plaid;

    /** @var array<string, string> access token => link key */
    private array $keysByToken = [];

    /** @var array<string, array<string, int>> path => key => how many times Plaid was asked */
    private array $calls = [];

    private function golden(): string
    {
        $path = __DIR__.'/../../Support/Fixtures/rollout/answers-before-liabilities.json';
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    #[Test]
    public function the_four_reads_of_a_link_from_before_the_feature_are_byte_identical_to_the_recorded_answers_once_the_added_keys_are_removed(): void
    {
        $this->buildRolloutLink();
        $this->predateLiabilities($this->rolloutItemId);

        $answers = $this->rolloutAnswers();

        $this->assertSame($this->golden(), $this->normalizedRolloutJson($answers)."\n", 'what the screens read is what it was');

        // What the feature adds reads as "never consented" and nothing else.
        $item = $answers['show']['data'];
        $this->assertSame(['transactions'], $item['consented_products']);
        $this->assertArrayHasKey('consented_products_at', $item);
        $this->assertNull($item['consented_products_at']);
        $this->assertSame('not_consented', $item['liabilities']['state']);
        $this->assertTrue($item['liabilities']['consent_offered'], 'offered: the link has a card and loans');
        $this->assertSame($item, $answers['items']['data'][0], 'the list carries the same link');
        foreach ($item['accounts'] as $account) {
            $this->assertArrayHasKey('liability', $account);
            $this->assertNull($account['liability'], 'no account has detail');
        }
        $this->assertSame(0, DB::table('plaid_liabilities')->count() + DB::table('plaid_liability_checks')->count() + DB::table('plaid_consent_steps')->count());
    }

    #[Test]
    public function the_fifth_offered_operation_the_refresh_answers_as_before_and_asks_for_no_liabilities(): void
    {
        $this->buildRolloutLink();
        $this->predateLiabilities($this->rolloutItemId);
        $before = $this->rolloutPlaid->requestCount();

        $response = $this->actingAs($this->rolloutOwner, 'api')->postJson($this->api('/items/'.$this->rolloutItemId.'/refresh'));

        $response->assertStatus(202);
        $this->assertSame($before, $this->rolloutPlaid->requestCount(), 'the refresh itself calls Plaid for nothing');
        $this->assertSame(1, DB::table('jobs')->count(), 'it queues one download');
        $this->assertStringNotContainsString('Liabilit', (string) json_encode($this->queuedJobPayloads()), 'and no liability job');
    }

    // ---- a simulated day ---------------------------------------------------

    private function keyOf(RequestInterface $request): string
    {
        $body = json_decode((string) $request->getBody(), true) ?? [];

        return $this->keysByToken[$body['access_token'] ?? ''] ?? 'unknown';
    }

    private function tally(string $path, string $key): void
    {
        $this->calls[$path][$key] = ($this->calls[$path][$key] ?? 0) + 1;
    }

    private function scriptDay(): void
    {
        $this->scriptHealth(
            $this->plaid,
            item: fn (array $body) => PlaidResponses::itemGet(
                lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
                institutionId: 'ins_fixture_1',
                consentedProducts: ['transactions'],
            ),
            institution: fn (array $body) => PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), products: ['liabilities', 'transactions']),
        );
        $this->plaid->routeAlways('/transactions/sync', function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->tally('/transactions/sync', $key);
            $n = $this->calls['/transactions/sync'][$key];

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction("txn-{$key}-{$n}", 'acc-'.$key.'-checking', amount: 5, date: '2026-12-01', name: 'DAY '.$n)],
                nextCursor: "cursor-{$key}-{$n}",
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $this->plaid->routeAlways('/accounts/get', function (RequestInterface $request) {
            $key = $this->keyOf($request);
            $this->tally('/accounts/get', $key);

            return PlaidResponses::accountsGet($this->accountList($key));
        });
        $this->plaid->routeAlways('/transactions/recurring/get', function (RequestInterface $request) {
            $this->tally('/transactions/recurring/get', $this->keyOf($request));

            return PlaidResponses::recurringGet([], []);
        });
        $this->plaid->routeAlways(self::LIABILITIES_PATH, function (RequestInterface $request) {
            $this->tally(self::LIABILITIES_PATH, $this->keyOf($request));

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$this->keyOf($request).'-card')]);
        });
    }

    /** The accounts of a day link: "-card", "-student" and "-checking"; the checking-only link has the last alone. */
    private function accountList(string $key): array
    {
        $list = [];
        foreach ($this->accountsOf($key) as [$suffix, $type, $subtype]) {
            $list[] = PlaidResponses::account('acc-'.$key.'-'.$suffix, name: 'Fixture '.$suffix, mask: $this->maskFor($key.'-'.$suffix), type: $type, subtype: $subtype);
        }

        return $list;
    }

    /** @var array<string, list<array{0: string, 1: string, 2: string}>> */
    private array $shapes = [];

    private function accountsOf(string $key): array
    {
        return $this->shapes[$key];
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
     * One day for three pre-feature links (a card and a student loan; a card;
     * checking only), with the automatic paths of a node. With $withCommand
     * the liability command runs on its five-minute schedule too.
     *
     * @return list<string> the three link ids
     */
    private function simulateDay(array $keys, bool $withCommand): array
    {
        [$k1, $k2, $k3] = $keys;
        $this->shapes[$k1] = [['card', 'credit', 'credit card'], ['student', 'loan', 'student'], ['checking', 'depository', 'checking']];
        $this->shapes[$k2] = [['card', 'credit', 'credit card'], ['checking', 'depository', 'checking']];
        $this->shapes[$k3] = [['checking', 'depository', 'checking']];
        $ids = [];
        foreach ($keys as $key) {
            $ids[] = $this->linkAccountsLink($this->user, $this->plaid, $key, $this->shapes[$key]);
            $this->keysByToken[$this->accessTokenFor($key)] = $key;
        }
        foreach ($ids as $id) {
            $this->predateLiabilities($id);
        }
        $this->workDueJobs();
        $start = Carbon::now();
        $this->calls = [];

        for ($minute = 1; $minute <= self::DAY_MINUTES; $minute++) {
            $this->travelTo($start->copy()->addMinutes($minute));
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
                    $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202);
                }
            }
            $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
        }
        $this->assertNoFailedJobs();

        return $ids;
    }

    /** @return list<int> how many times Plaid was asked at $path for each of the keys, in order */
    private function countsAt(string $path, array $keys): array
    {
        return array_map(fn (string $key) => $this->calls[$path][$key] ?? 0, $keys);
    }

    #[Test]
    public function a_day_of_sweeps_health_checks_and_recurring_checks_makes_no_liability_request_for_links_that_never_consented_and_the_same_other_requests_as_a_day_without_the_command(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptDay();

        // The baseline: the same day, the command never runs.
        $baselineKeys = ['a', 'b', 'c'];
        $this->simulateDay($baselineKeys, withCommand: false);
        $baseline = [];
        foreach (['/transactions/sync', '/accounts/get', '/item/get', '/transactions/recurring/get'] as $path) {
            $baseline[$path] = $this->countsAt($path, $baselineKeys);
        }
        $this->assertGreaterThanOrEqual(20, $baseline['/transactions/sync'][0], 'premise: the baseline day downloaded hourly or more');
        $this->assertGreaterThanOrEqual(1, $baseline['/transactions/recurring/get'][0] + $baseline['/transactions/recurring/get'][1], 'premise: recurring checks asked Plaid');
        $this->assertSame([0, 0, 0], $this->countsAt(self::LIABILITIES_PATH, $baselineKeys), 'premise: no liability request without the command');

        // The day under test: three other links, the command beside everything else.
        $keys = ['d', 'e', 'f'];
        $ids = $this->simulateDay($keys, withCommand: true);

        $this->assertSame([0, 0, 0], $this->countsAt(self::LIABILITIES_PATH, $keys), 'no liability request, for any link');
        $this->assertSame([], array_values(array_filter($this->plaid->paths(), fn (string $p) => str_ends_with($p, self::LIABILITIES_PATH))), 'none at all on the transport');
        foreach ($baseline as $path => $counts) {
            $this->assertSame($counts, $this->countsAt($path, $keys), "{$path}: the same number of requests as the baseline day");
        }
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'no detail was stored');
        $this->assertSame(0, DB::table('plaid_consent_steps')->count() + DB::table('plaid_product_refusals')->count(), 'no step, no keys refusal');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%Liabilit%')->count());

        // Each link still reads as it did: the record, and the action only where a card or a loan is held.
        $listed = array_column($this->listItems($this->user), null, 'id');
        $expected = [
            $ids[0] => ['not_consented', true],
            $ids[1] => ['not_consented', true],
            $ids[2] => ['not_applicable', false],
        ];
        foreach ($expected as $id => [$state, $offered]) {
            $liabilities = $listed[$id]['liabilities'];
            $this->assertSame($state, $liabilities['state'], "link {$id}");
            $this->assertSame($offered, $liabilities['consent_offered'], "link {$id}: the action is offered only on a link with a card or loan");
            $this->assertSame(['transactions'], $listed[$id]['consented_products']);
            $this->assertArrayHasKey('consented_products_at', $listed[$id], 'a health check may have dated the record, which still names transactions only');
            foreach ($listed[$id]['accounts'] as $account) {
                $this->assertNull($account['liability'], 'no detail on any account');
            }
        }

        // The offered reads still answer.
        $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$ids[0]))->assertOk();
        $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->actingAs($this->user, 'api')->getJson($this->api('/recurring'))->assertOk();
    }
}
