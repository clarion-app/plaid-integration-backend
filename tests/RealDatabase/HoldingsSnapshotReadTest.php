<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * A reader never sees half of a replacement. A forked reader loops over GET /investments while a forked
 * `plaid:check-investments` replaces a 300-entry holdings set with a
 * different 280-entry one: every read equals exactly the old set or exactly
 * the new one, never a mixture and never empty. The same while two different
 * links that were never claimed are checked for the first time at once and
 * the reader reads both: an account is either not yet received (no holdings,
 * no time) or complete with its time, never in between.
 */
#[Group('real-db')]
class HoldingsSnapshotReadTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
    }

    private function readInvestments(): array
    {
        $response = $this->actingAs($this->ownerUser(), 'api')->getJson('/api/clarion-app/plaid-integration/investments');
        $this->assertSame(200, $response->getStatusCode(), 'GET /investments answers 200');

        return $response->json();
    }

    /** The holdings of the account with this Plaid id as the list serves them now. */
    private function holdingsOf(array $json, string $plaidAccountId): array
    {
        $id = (string) DB::table('plaid_accounts')->where('plaid_account_id', $plaidAccountId)->value('id');
        $this->assertNotSame('', $id, "premise: account {$plaidAccountId} exists");
        foreach ($json['data'] as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        $this->fail("GET /investments lists no account {$plaidAccountId}");
    }

    /** @return array<string, string> account id => "never" | "set:{hash}:{count}" for the reader's every observation */
    private static function stateOf(array $account): string
    {
        $holdings = $account['holdings'] ?? [];
        $received = $account['holdings_received_at'] ?? null;
        if ($received === null && $holdings === []) {
            return 'never';
        }
        if ($received === null || $holdings === []) {
            return 'torn:'.($received === null ? 'holdings without a time' : 'a time without holdings');
        }

        return 'set:'.md5(json_encode($holdings)).':'.count($holdings);
    }

    /**
     * Fork a reader that loops until "{$dir}/stop" exists and then reads
     * three more times; its result lists, per account id, how often each
     * state was seen.
     */
    private function forkReader(string $dir): int
    {
        return $this->forkChild($dir, 'reader', function () use ($dir) {
            self::awaitGo($dir, 'reader');
            $seen = [];
            $reads = 0;
            $extra = 3;
            while ($extra > 0) {
                $json = $this->readInvestments();
                if ($json['data'] === []) {
                    $seen['(no account)']['empty'] = ($seen['(no account)']['empty'] ?? 0) + 1;
                }
                foreach ($json['data'] as $account) {
                    $state = self::stateOf($account);
                    $seen[$account['id']][$state] = ($seen[$account['id']][$state] ?? 0) + 1;
                }
                $reads++;
                if (is_file("{$dir}/stop")) {
                    $extra--;
                }
                usleep(3_000);
            }

            return ['reads' => $reads, 'seen' => $seen];
        });
    }

    #[Test]
    public function a_reader_sees_exactly_the_old_set_or_exactly_the_new_one_while_it_is_replaced(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->investmentLinkOnMariaDb('s1');
        $dir = $this->tempDir('plaid-holdings-snapshot');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($dir) {
            if (is_file("{$dir}/round2")) {
                usleep(700_000); // the reader is looping over the old set meanwhile
                touch("{$dir}/answered");

                return $this->holdingsBodyFor('s1', 280, first: 1001, prefix: 'b');
            }

            return $this->holdingsBodyFor('s1', 300, first: 1, prefix: 'a');
        });

        $pids = [];
        try {
            // The first check, in this process: 300 entries.
            $this->assertSame(0, Artisan::call('plaid:check-investments'));
            $old = $this->holdingsOf($this->readInvestments(), 'acc-s1-brokerage');
            $this->assertCount(300, $old['holdings'], 'premise: the old set has 300 entries');
            $this->assertNotNull($old['holdings_received_at'], 'premise: with its time');
            $oldState = self::stateOf($old);

            // Owed again, the answer now a different 280-entry set.
            $past = Carbon::now()->subHours(26);
            $this->assertSame(1, DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->update(['requested_at' => $past, 'progress_at' => $past, 'completed_at' => $past, 'recent_requests' => '']), 'premise: the check is owed again');
            touch("{$dir}/round2");

            $pids['reader'] = $this->forkReader($dir);
            $pids['check'] = $this->forkChild($dir, 'check', function () use ($dir) {
                self::awaitGo($dir, 'check');

                return Artisan::call('plaid:check-investments');
            });
            $this->releaseWhenReady($dir, ['reader', 'check']);
            $this->waitForChildren(['check' => $pids['check']]);
            touch("{$dir}/stop");
            $this->waitForChildren(['reader' => $pids['reader']]);

            $check = $this->childResult($dir, 'check');
            $this->assertIsArray($check, 'the check finished and reported');
            $this->assertTrue($check['ok'], 'check: '.($check['error'] ?? ''));
            $this->assertSame(0, $check['value'], 'the command exited 0');
            $this->assertFileExists("{$dir}/answered", 'premise: the second answer was served');

            $new = $this->holdingsOf($this->readInvestments(), 'acc-s1-brokerage');
            $this->assertCount(280, $new['holdings'], 'premise: the new set has 280 entries');
            $newState = self::stateOf($new);
            $this->assertNotSame($oldState, $newState, 'premise: the two sets differ');

            $reader = $this->childResult($dir, 'reader');
            $this->assertIsArray($reader, 'the reader finished and reported');
            $this->assertTrue($reader['ok'], 'reader: '.($reader['error'] ?? ''));
            $seen = $reader['value']['seen'];
            $this->assertGreaterThan(20, $reader['value']['reads'], 'premise: the reader read many times');
            $accountSeen = $seen[$old['id']] ?? [];
            $this->assertNotEmpty($accountSeen, 'premise: the reader saw the account');
            foreach (array_keys($accountSeen) as $state) {
                $this->assertContains($state, [$oldState, $newState], "every read is exactly the old set or exactly the new one, never a mixture and never empty (saw: {$state})");
            }
            $this->assertArrayHasKey($oldState, $accountSeen, 'premise: the old set was read before the replacement');
            $this->assertArrayHasKey($newState, $accountSeen, 'premise: and the new one after it');
            $this->assertSame([$old['id']], array_keys($seen), 'the reader saw this account only, never an empty list');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function while_two_never_claimed_links_are_checked_for_the_first_time_at_once_a_reader_sees_each_account_not_yet_received_or_complete(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (['s1', 's2'] as $key) {
            $ids[$key] = $this->investmentLinkOnMariaDb($key);
        }
        $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: neither link has a check row');
        $dir = $this->tempDir('plaid-holdings-first');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) {
            $key = substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
            usleep(500_000); // the reader is looping over "not yet received" meanwhile

            return $this->holdingsBodyFor($key, 300, first: 1, prefix: $key);
        });

        $pids = [];
        try {
            $pids['reader'] = $this->forkReader($dir);
            $checks = [];
            foreach (['c1', 'c2'] as $role) {
                $checks[$role] = $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-investments');
                });
            }
            $this->releaseWhenReady($dir, ['reader', 'c1', 'c2']);
            $this->waitForChildren($checks);
            touch("{$dir}/stop");
            $this->waitForChildren(['reader' => $pids['reader']]);

            foreach (['c1', 'c2'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
            }

            $final = $this->readInvestments();
            $reader = $this->childResult($dir, 'reader');
            $this->assertIsArray($reader, 'the reader finished and reported');
            $this->assertTrue($reader['ok'], 'reader: '.($reader['error'] ?? ''));
            $this->assertGreaterThan(20, $reader['value']['reads'], 'premise: the reader read many times');

            foreach (['s1', 's2'] as $key) {
                $account = $this->holdingsOf($final, 'acc-'.$key.'-brokerage');
                $this->assertCount(300, $account['holdings'], "{$key}: premise: the set was stored");
                $complete = self::stateOf($account);
                $seen = $reader['value']['seen'][$account['id']] ?? [];
                $this->assertNotEmpty($seen, "{$key}: premise: the reader saw the account");
                foreach (array_keys($seen) as $state) {
                    $this->assertContains($state, ['never', $complete], "{$key}: not yet received, or complete with its time; never in between (saw: {$state})");
                }
                $this->assertArrayHasKey('never', $seen, "{$key}: premise: read before the check");
                $this->assertArrayHasKey($complete, $seen, "{$key}: premise: and after it");
            }
            $this->assertSame(['s1', 's2'], array_keys($ids), 'both links were read');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
