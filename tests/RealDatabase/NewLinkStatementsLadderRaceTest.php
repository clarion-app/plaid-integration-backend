<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Two tabs asking for a new link's token at once, all three optional
 * products on, run the ladder for three products at the same moment on
 * strict MariaDB: no deadlock, no duplicate-key error, no 500, one refusal
 * row per product and owner, at most six calls to Plaid in each tab, and
 * every tab ends with a valid token or the transactions-only fallback. Tested
 * for two tabs of one owner and for two owners who have no refusal rows at
 * all, for a plan refusal (several writes per tab) and for a refused
 * statements date object.
 *
 * Each forked child stops until the other has run the same kind of statement
 * on `plaid_product_refusals`: after its first read of the table (so both
 * tabs have found no refusal and ask Plaid for all three products) and after
 * its first write (so the first two writes overlap exactly there). A
 * deadlock is read from the engine's own counter.
 */
#[Group('real-db')]
class NewLinkStatementsLadderRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    private const MEET_SECONDS = 5.0;
    private const TOKEN_PATH = '/link/token/create';

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
    }

    /**
     * Plaid refuses every set of two or more optional products for the plan
     * and accepts a single one (or none), so a tab climbs the ladder to
     * liabilities alone and then fails to add statements to it.
     */
    private function plaidRefusingTwoTogether(): ScriptedPlaidTransport
    {
        return $this->plaidAnswering(function (array $optional) {
            return count($optional) >= 2 ? PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT') : PlaidResponses::linkTokenCreate();
        });
    }

    /** Plaid refuses the statements date object of every call that carries it, and accepts the rest. */
    private function plaidRefusingTheDateObject(): ScriptedPlaidTransport
    {
        return $this->plaidAnswering(function (array $optional) {
            return in_array('statements', $optional, true)
                ? PlaidResponses::error('INVALID_REQUEST', 'INVALID_FIELD')
                : PlaidResponses::linkTokenCreate();
        });
    }

    /** Plaid refuses every optional product for the plan, so every tab reaches transactions only. */
    private function plaidRefusingEverything(): ScriptedPlaidTransport
    {
        return $this->plaidAnswering(function (array $optional) {
            return $optional !== [] ? PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT') : PlaidResponses::linkTokenCreate();
        });
    }

    private function plaidAnswering(callable $answer): ScriptedPlaidTransport
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways(self::TOKEN_PATH, function (RequestInterface $request) use ($answer) {
            $body = json_decode((string) $request->getBody(), true) ?? [];

            return $answer($body['optional_products'] ?? []);
        });

        return $plaid;
    }

    /**
     * Run one tab per entry of $owners ($role => owner id) at once.
     *
     * @param array<string, string> $owners
     * @return array<string, array{ok: bool, value?: mixed, error?: string}>
     */
    private function runTabs(ScriptedPlaidTransport $plaid, array $owners, string $dir): array
    {
        $pids = [];
        $results = [];
        try {
            foreach ($owners as $role => $ownerId) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $ownerId, $plaid) {
                    $this->userId = $ownerId;
                    self::awaitGo($dir, $role);
                    $met = [];
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, &$met) {
                        if (!str_contains($query->sql, 'plaid_product_refusals')) {
                            return;
                        }
                        $stage = str_starts_with(strtolower(ltrim($query->sql)), 'insert') ? 'write' : 'read';
                        if (isset($met[$stage])) {
                            return;
                        }
                        $met[$stage] = true;
                        touch("{$dir}/{$stage}-{$role}");
                        $deadline = microtime(true) + self::MEET_SECONDS;
                        while (microtime(true) < $deadline) {
                            clearstatcache();
                            if (count(glob("{$dir}/{$stage}-*") ?: []) >= 2) {
                                return;
                            }
                            usleep(5_000);
                        }
                    });

                    $response = $this->consentPost('/link-token');
                    $asked = array_map(fn (array $body) => $body['optional_products'] ?? [], $plaid->bodiesFor(self::TOKEN_PATH));

                    return [$response->getStatusCode(), $response->json('link_token'), $asked];
                });
            }
            $this->releaseWhenReady($dir, array_keys($owners));
            $this->waitForChildren($pids);
        } finally {
            $this->waitForChildren($pids);
        }
        foreach (array_keys($owners) as $role) {
            $results[$role] = $this->childResult($dir, $role) ?? ['ok' => false, 'error' => 'no result'];
        }

        return $results;
    }

    private function assertEveryTabWasIssuedATokenWithinSixCalls(array $results): void
    {
        foreach ($results as $role => $result) {
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            [$status, $token, $asked] = $result['value'];
            $this->assertSame(200, $status, "{$role}: no 500 and no refusal reaches the user");
            $this->assertSame('link-sandbox-fixture-0001', $token, "{$role}: a valid token, or the transactions-only fallback, was issued");
            $this->assertNotEmpty($asked, "{$role}: the tab called Plaid");
            $this->assertLessThanOrEqual(6, count($asked), "{$role}: at most six calls");
            $this->assertSame(['liabilities', 'investments', 'statements'], $asked[0], "{$role}: premise: it first asked for all three products");
        }
    }

    /** @param list<string> $owners @param list<string> $expected */
    private function assertRowsPerOwner(array $owners, array $expected): void
    {
        sort($expected);
        foreach (array_unique($owners) as $owner) {
            $rows = DB::table('plaid_product_refusals')->where('user_id', $owner)->orderBy('product')->get();
            $this->assertSame($expected, $rows->pluck('product')->all(), 'one row per product for the owner');
            $this->assertSame(count($expected), $rows->count());
        }
        $this->assertSame(count($expected) * count(array_unique($owners)), DB::table('plaid_product_refusals')->count(), 'and nothing else');
    }

    /**
     * @param list<string> $owners the owners of the two tabs
     * @param list<string> $expected the products the table must hold per owner
     */
    private function raceOn(ScriptedPlaidTransport $plaid, array $owners, array $expected, string $name): void
    {
        $dir = $this->tempDir($name);
        try {
            $before = $this->deadlocks();

            $results = $this->runTabs($plaid, ['t1' => $owners[0], 't2' => $owners[1]], $dir);

            $this->assertCount(2, glob("{$dir}/read-*") ?: [], 'premise: both tabs read the refusals before either wrote');
            $this->assertCount(2, glob("{$dir}/write-*") ?: [], 'premise: both tabs reached the refusal write');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertEveryTabWasIssuedATokenWithinSixCalls($results);
            $this->assertRowsPerOwner($owners, $expected);
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_tabs_of_one_owner_climbing_the_ladder_at_once_make_one_row_per_product_and_both_get_a_token(): void
    {
        $this->requireFork();
        $owner = $this->ownerWithKeys();

        $this->raceOn($this->plaidRefusingTwoTogether(), [$owner, $owner], ['investments:inferred', 'statements:inferred'], 'plaid-ladder3-one-owner');
    }

    #[Test]
    public function two_owners_with_no_refusal_rows_climbing_the_ladder_at_once_each_get_their_own_rows_and_a_token(): void
    {
        $this->requireFork();
        $first = $this->ownerWithKeys();
        $second = $this->ownerWithKeys();
        $this->assertNotSame($first, $second, 'premise: two owners');
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'premise: no refusal row of any owner');

        $this->raceOn($this->plaidRefusingTwoTogether(), [$first, $second], ['investments:inferred', 'statements:inferred'], 'plaid-ladder3-two-owners');
    }

    #[Test]
    public function two_tabs_of_one_owner_through_all_six_calls_make_three_explicit_rows_and_both_get_the_fallback(): void
    {
        $this->requireFork();
        $owner = $this->ownerWithKeys();

        $this->raceOn($this->plaidRefusingEverything(), [$owner, $owner], ['investments', 'liabilities', 'statements'], 'plaid-ladder3-six-calls');
    }

    #[Test]
    public function two_owners_through_all_six_calls_each_make_three_explicit_rows(): void
    {
        $this->requireFork();
        $first = $this->ownerWithKeys();
        $second = $this->ownerWithKeys();

        $this->raceOn($this->plaidRefusingEverything(), [$first, $second], ['investments', 'liabilities', 'statements'], 'plaid-ladder3-six-calls-two');
    }

    #[Test]
    public function two_tabs_of_one_owner_whose_date_object_is_refused_make_one_inferred_row_and_both_get_a_token(): void
    {
        $this->requireFork();
        $owner = $this->ownerWithKeys();

        $this->raceOn($this->plaidRefusingTheDateObject(), [$owner, $owner], ['statements:inferred'], 'plaid-ladder3-drop-one-owner');
    }

    #[Test]
    public function two_owners_whose_date_object_is_refused_each_make_their_own_inferred_row(): void
    {
        $this->requireFork();
        $first = $this->ownerWithKeys();
        $second = $this->ownerWithKeys();

        $this->raceOn($this->plaidRefusingTheDateObject(), [$first, $second], ['statements:inferred'], 'plaid-ladder3-drop-two-owners');
    }

    #[Test]
    public function two_tabs_whose_inferred_rows_already_exist_and_have_lapsed_only_wait_for_each_other(): void
    {
        $this->requireFork();
        $owner = $this->ownerWithKeys();
        foreach (['investments:inferred', 'statements:inferred'] as $product) {
            DB::table('plaid_product_refusals')->insert([
                'id'              => (string) \Illuminate\Support\Str::uuid(),
                'user_id'         => $owner,
                'key_fingerprint' => \ClarionApp\PlaidIntegration\Support\KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'),
                'product'         => $product,
                'retry_at'        => Carbon::now()->subDay(),
                'last_error_code' => 'INVALID_PRODUCT',
                'created_at'      => Carbon::now()->subDays(3),
                'updated_at'      => Carbon::now()->subDays(2),
            ]);
        }

        $this->raceOn($this->plaidRefusingTwoTogether(), [$owner, $owner], ['investments:inferred', 'statements:inferred'], 'plaid-ladder3-lapsed');

        foreach (DB::table('plaid_product_refusals')->where('user_id', $owner)->get() as $row) {
            $this->assertGreaterThan(Carbon::now()->addHours(23)->getTimestamp(), Carbon::parse($row->retry_at)->getTimestamp(), $row->product.' is live again');
        }
    }
}
