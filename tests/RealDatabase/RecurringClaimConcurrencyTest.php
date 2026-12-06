<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 143 T049 (G5, FR-013, FR-027, QS §2) on strict MariaDB: three links
 * with changes owed; eight forked `plaid:check-recurring` runs released at a
 * barrier together with forked `queue:work --once` workers that take the
 * links' queued downloads (pages that change rows) give exactly one
 * /transactions/recurring/get per link, a counting transport shared through a
 * file, no deadlock or lock timeout in any child and every child exiting 0.
 * Then, inside the hour, eight more runs give none.
 *
 * Children reconnect on their own connections, keep the inherited PDO handles
 * alive and end with SIGKILL (see MakesHealthLinks). The cache is per process,
 * so ShouldBeUnique cannot be what keeps the requests to one: only the claim can.
 */
#[Group('real-db')]
class RecurringClaimConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const KEYS = ['r1', 'r2', 'r3'];

    protected array $seedTables = [
        'plaid_accounts', 'plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos', 'jobs', 'failed_jobs',
    ];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 600, 'after_commit' => false,
        ]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }
        if (!Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->delete();
    }

    /** A link whose first history is complete, whose last streams were received two hours ago, with a change since. */
    private function owedLink(string $key): string
    {
        $itemId = $this->makeLink($key, 'ins_'.$key);
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update([
            'update_status'           => 'HISTORICAL_UPDATE_COMPLETE',
            'transactions_change_seq' => 1,
        ]);

        $account = new PlaidAccount();
        $account->forceFill([
            'id' => DeterministicId::account($this->userId, 'acc-'.$key), 'user_id' => $this->userId, 'plaid_item_id' => $itemId,
            'plaid_account_id' => 'acc-'.$key, 'name' => 'Fixture Checking', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking',
            'currency_code' => 'USD', 'currency_is_official' => true, 'current_balance' => '110.0000', 'available_balance' => '100.0000',
            'balance_updated_at' => Carbon::now()->subHour(),
        ])->save();

        $twoHoursAgo = Carbon::now()->subHours(2)->startOfSecond();
        DB::table('plaid_recurring_checks')->insert([
            'id'                 => (string) Str::uuid(),
            'plaid_item_id'      => $itemId,
            'user_id'            => $this->userId,
            'state'              => 'idle',
            'requested_at'       => $twoHoursAgo,
            'received_at'        => $twoHoursAgo,
            'claimed_change_seq' => 0,
            'seen_change_seq'    => 0,
            'outcome'            => 'ok',
            'created_at'         => $twoHoursAgo,
            'updated_at'         => $twoHoursAgo,
        ]);

        return $itemId;
    }

    /** @param list<string> $roles */
    private function runForkedCommands(string $dir, array $roles): void
    {
        // A fresh barrier: the earlier release must not let these through early.
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($roles as $role) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                self::awaitGo($dir, $role);

                return Artisan::call('plaid:check-recurring');
            });
        }
        $this->releaseWhenReady($dir, $roles);
        $this->waitForChildren($pids);

        foreach ($roles as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
        }
    }

    #[Test]
    public function eight_runs_and_the_downloads_of_the_same_links_at_a_barrier_make_exactly_one_request_per_link_and_none_inside_the_hour(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->owedLink($key);
        }

        $dir = $this->tempDir('plaid-recurring-claim');
        $log = "{$dir}/calls.log";
        $keyOf = fn (RequestInterface $request) => substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        // Every download brings a new row (a change), whichever process runs it.
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'sync|'.$key);
            usleep(150_000);
            $unique = bin2hex(random_bytes(4));

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('txn-'.$key.'-'.$unique, 'acc-'.$key, amount: 5, date: '2026-12-01', name: 'CHANGE '.$unique)],
                nextCursor: 'cursor-'.$key.'-'.$unique,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/accounts/get', fn (RequestInterface $request) => PlaidResponses::accountsGet([PlaidResponses::account('acc-'.$keyOf($request), current: 110, available: 100)], 'item-'.$keyOf($request)));
        $plaid->routeAlways('/transactions/recurring/get', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'streams|'.$key);
            usleep(300_000); // long enough for the other runs to reach the same candidate

            return PlaidResponses::recurringGet([], [PlaidResponses::stream([
                'stream_id' => 'STREAM-'.$key, 'account_id' => 'acc-'.$key, 'description' => 'BILL '.$key, 'transaction_ids' => [],
            ])]);
        });

        try {
            foreach ($ids as $itemId) {
                $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
            }
            $this->assertSame(3, DB::table('jobs')->count(), 'premise: three downloads are queued');

            $pids = [];
            $roles = [];
            foreach (range(1, 8) as $n) {
                $roles[] = $role = "run{$n}";
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-recurring');
                });
            }
            foreach (self::KEYS as $key) {
                $roles[] = $role = "worker-{$key}";
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                });
            }
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);

            foreach ($roles as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: exited 0 (no deadlock, no lock timeout)");
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no download failed');
            $this->assertSame(0, DB::table('jobs')->count(), 'the three downloads were taken');

            $counts = array_count_values(self::readLines($log));
            foreach (self::KEYS as $key) {
                $this->assertSame(1, $counts['sync|'.$key] ?? 0, "premise: the download of {$key} ran");
                $this->assertSame(1, $counts['streams|'.$key] ?? 0, "exactly one /transactions/recurring/get for {$key}, whatever the eight runs and the download did");
            }

            $this->assertSame(3, DB::table('plaid_recurring_checks')->where('state', 'idle')->where('outcome', 'ok')->count(), 'every check recorded');
            $this->assertSame(3, DB::table('plaid_recurring_streams')->count(), 'one stream per link stored');
            $threshold = Carbon::now()->subHour();
            foreach ($ids as $key => $itemId) {
                $check = DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertTrue(Carbon::parse($check->requested_at)->greaterThan($threshold), "{$key}: asked just now");
                $this->assertSame(1, DB::table('plaid_recurring_streams')->where('plaid_item_id', $itemId)->count());
            }

            // Inside the hour: eight more runs ask nothing, however many changes the downloads brought.
            $this->runForkedCommands($dir, array_map(fn (int $n) => "again{$n}", range(1, 8)));
            $counts = array_count_values(self::readLines($log));
            foreach (self::KEYS as $key) {
                $this->assertSame(1, $counts['streams|'.$key] ?? 0, "{$key}: no further request inside the hour");
            }
        } finally {
            $this->removeDir($dir);
        }
    }
}
