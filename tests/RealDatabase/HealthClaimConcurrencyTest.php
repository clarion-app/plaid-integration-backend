<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidInstitutionPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\MakesHealthLinks;

/**
 * Two overlapping runs of `plaid:check-health` (two processes on two real
 * connections, released together) never call Plaid twice for one link or one
 * institution: the claim is a row lock on the real engine, which SQLite
 * ignores.
 */
#[Group('real-db')]
class HealthClaimConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    protected array $seedTables = ['plaid_institutions', 'plaid_item_health_polls', 'plaid_institution_polls'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
    }

    #[Test]
    public function two_processes_running_the_command_at_once_make_one_call_per_link_and_per_institution(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $this->ownerWithKeys();
        $links = ['a1' => 'ins_a', 'a2' => 'ins_a', 'b1' => 'ins_b'];
        $ids = [];
        foreach ($links as $key => $institution) {
            $ids[$key] = $this->makeLink($key, $institution);
        }

        $dir = $this->tempDir('plaid-health-claim');
        $log = "{$dir}/calls.log";
        $this->scriptCountingPlaid($log, function (array $body) {
            usleep(150_000); // long enough for the other process to reach the same candidate
            $institution = ['access-sandbox-SENTINEL-137-a1' => 'ins_a', 'access-sandbox-SENTINEL-137-a2' => 'ins_a', 'access-sandbox-SENTINEL-137-b1' => 'ins_b'][$body['access_token']] ?? 'ins_a';

            return \Tests\Support\Fixtures\PlaidResponses::itemGet('2027-03-01T00:00:00Z', null, null, $institution);
        });

        try {
            $pids = [];
            foreach (['first', 'second'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-health');
                });
            }
            $this->releaseWhenReady($dir, ['first', 'second']);
            $this->waitForChildren($pids);

            foreach (['first', 'second'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: the command succeeded");
            }
            $lines = self::readLines($log);
        } finally {
            $this->removeDir($dir);
        }

        $counts = array_count_values($lines);
        foreach ($links as $key => $institution) {
            $this->assertSame(1, $counts['item|'.self::SECRET_PREFIX.$key] ?? 0, "exactly one /item/get for {$key}");
        }
        $this->assertSame(1, $counts['institution|ins_a'] ?? 0, 'one institution call for ins_a');
        $this->assertSame(1, $counts['institution|ins_b'] ?? 0, 'one institution call for ins_b');
        $this->assertCount(5, $lines, 'three link calls and two institution calls, no more');

        $this->assertSame(3, PlaidItemHealthPoll::count(), 'one poll row per link');
        foreach (PlaidItemHealthPoll::all() as $poll) {
            $this->assertNotNull($poll->last_attempt_at, 'claimed once');
            $this->assertNotNull($poll->next_check_at);
            $this->assertSame(0, (int) $poll->consecutive_failures);
        }
        $this->assertSame(2, PlaidInstitutionPoll::count(), 'one poll row per (user, institution)');
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('plaid_institutions')->count());
    }
}
