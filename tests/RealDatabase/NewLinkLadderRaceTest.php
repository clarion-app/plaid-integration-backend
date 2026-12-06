<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Events\QueryExecuted;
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
 * Two tabs asking for a new link's token at once, both products on and Plaid
 * refusing the two together for the plan, run the ladder at the same moment
 * on strict MariaDB: no deadlock, no duplicate-key error, no 500, one
 * inferred refusal per owner, a token for every tab and at most four calls
 * to Plaid in each. Tested for two tabs of one owner and for two owners.
 *
 * Each forked child stops twice until the other has run the same kind of
 * statement on `plaid_product_refusals`: after its first read of the table
 * (so both tabs have found no refusal and ask Plaid for both products) and
 * after its first write (so the two writes overlap exactly there). A
 * deadlock is read from the engine's own counter.
 */
#[Group('real-db')]
class NewLinkLadderRaceTest extends RealDatabaseTestCase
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
    }

    /** Plaid refuses the two optional products together and accepts either alone. */
    private function plaidRefusingBothTogether(): ScriptedPlaidTransport
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways(self::TOKEN_PATH, function (RequestInterface $request) {
            $body = json_decode((string) $request->getBody(), true) ?? [];

            return count($body['optional_products'] ?? []) >= 2
                ? PlaidResponses::error('INVALID_INPUT', 'INVALID_PRODUCT')
                : PlaidResponses::linkTokenCreate();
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

    private function assertEveryTabWasIssuedATokenWithinFourCalls(array $results): void
    {
        foreach ($results as $role => $result) {
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            [$status, $token, $asked] = $result['value'];
            $this->assertSame(200, $status, "{$role}: no 500 and no refusal reaches the user");
            $this->assertSame('link-sandbox-fixture-0001', $token, "{$role}: the token was issued");
            $this->assertNotEmpty($asked, "{$role}: the tab called Plaid");
            $this->assertLessThanOrEqual(4, count($asked), "{$role}: at most four calls");
            $this->assertSame(['liabilities', 'investments'], $asked[0], "{$role}: premise: it first asked for both products");
        }
    }

    #[Test]
    public function two_tabs_of_one_owner_running_the_ladder_at_once_make_one_inferred_row_and_both_get_a_token(): void
    {
        $this->requireFork();
        config(['plaid-integration.investments_on_new_links' => true, 'plaid-integration.liabilities_on_new_links' => true]);
        $owner = $this->ownerWithKeys();
        $plaid = $this->plaidRefusingBothTogether();
        $dir = $this->tempDir('plaid-ladder-one-owner');
        try {
            $before = $this->deadlocks();

            $results = $this->runTabs($plaid, ['t1' => $owner, 't2' => $owner], $dir);

            $this->assertCount(2, glob("{$dir}/read-*") ?: [], 'premise: both tabs read the refusals before either wrote');
            $this->assertCount(2, glob("{$dir}/write-*") ?: [], 'premise: both tabs reached the refusal write');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock between the two tabs');
            $this->assertEveryTabWasIssuedATokenWithinFourCalls($results);
            $rows = DB::table('plaid_product_refusals')->where('user_id', $owner)->get();
            $this->assertSame(['investments:inferred'], $rows->pluck('product')->all(), 'one inferred row, written by the upsert of both');
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_owners_running_the_ladder_at_once_each_get_their_own_inferred_row_and_a_token(): void
    {
        $this->requireFork();
        config(['plaid-integration.investments_on_new_links' => true, 'plaid-integration.liabilities_on_new_links' => true]);
        $first = $this->ownerWithKeys();
        $second = $this->ownerWithKeys();
        $this->assertNotSame($first, $second, 'premise: two owners');
        $plaid = $this->plaidRefusingBothTogether();
        $dir = $this->tempDir('plaid-ladder-two-owners');
        try {
            $before = $this->deadlocks();

            $results = $this->runTabs($plaid, ['t1' => $first, 't2' => $second], $dir);

            $this->assertCount(2, glob("{$dir}/read-*") ?: [], 'premise: both tabs read the refusals before either wrote');
            $this->assertCount(2, glob("{$dir}/write-*") ?: [], 'premise: both tabs reached the refusal write');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock between the two owners');
            $this->assertEveryTabWasIssuedATokenWithinFourCalls($results);
            foreach ([$first, $second] as $owner) {
                $rows = DB::table('plaid_product_refusals')->where('user_id', $owner)->get();
                $this->assertSame(['investments:inferred'], $rows->pluck('product')->all(), 'one inferred row for each owner');
            }
            $this->assertSame(2, DB::table('plaid_product_refusals')->count(), 'and nothing else');
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_tabs_whose_inferred_row_already_exists_and_has_lapsed_only_wait_for_each_other(): void
    {
        $this->requireFork();
        config(['plaid-integration.investments_on_new_links' => true, 'plaid-integration.liabilities_on_new_links' => true]);
        $owner = $this->ownerWithKeys();
        DB::table('plaid_product_refusals')->insert([
            'id'              => (string) \Illuminate\Support\Str::uuid(),
            'user_id'         => $owner,
            'key_fingerprint' => \ClarionApp\PlaidIntegration\Support\KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'),
            'product'         => 'investments:inferred',
            'retry_at'        => \Illuminate\Support\Carbon::now()->subDay(),
            'last_error_code' => 'INVALID_PRODUCT',
            'created_at'      => \Illuminate\Support\Carbon::now()->subDays(3),
            'updated_at'      => \Illuminate\Support\Carbon::now()->subDays(2),
        ]);
        $plaid = $this->plaidRefusingBothTogether();
        $dir = $this->tempDir('plaid-ladder-lapsed');
        try {
            $before = $this->deadlocks();

            $results = $this->runTabs($plaid, ['t1' => $owner, 't2' => $owner], $dir);

            $this->assertCount(2, glob("{$dir}/write-*") ?: [], 'premise: both tabs reached the refusal write');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock on an existing row');
            $this->assertEveryTabWasIssuedATokenWithinFourCalls($results);
            $rows = DB::table('plaid_product_refusals')->where('user_id', $owner)->get();
            $this->assertSame(['investments:inferred'], $rows->pluck('product')->all(), 'still one row');
            $this->assertGreaterThan(\Illuminate\Support\Carbon::now()->addHours(23)->getTimestamp(), \Illuminate\Support\Carbon::parse($rows[0]->retry_at)->getTimestamp(), 'the refusal is live again');
        } finally {
            $this->removeDir($dir);
        }
    }
}
