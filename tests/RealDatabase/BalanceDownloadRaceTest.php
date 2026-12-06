<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 142 T050 (research R6 "Same-moment finish", G13, FR-012, FR-030): a real-time
 * reading's record and a SyncPlaidItemJob whose /accounts/get was answered BEFORE the
 * reading was taken, with a cache value C that differs from both the stored baseline B
 * and the reading R, finish together on strict MariaDB, in both commit orders.
 *
 * Afterwards, in both orders: the account shows the reading with its mark, the baseline
 * equals C, and no deadlock or lock timeout occurred. Money is 19 digits (15 integer, 4
 * fraction) so DECIMAL(19,4) exactness is proven on the real engine.
 *
 * The commit order is made deterministic without touching the code under test: the
 * parent holds a row lock on the account row (FOR UPDATE) from its own connection. Both
 * writers lock the sync-state row first and the account row last, so the first one to
 * reach the account blocks holding the sync-state lock, and the other queues behind it
 * at the sync-state lock. The parent watches INNODB_TRX for the waiters, then releases.
 * Transport callbacks (touched files) hold each Plaid answer until the parent says go,
 * so the download's read time precedes the reading by at least 1.6 s in both orders
 * (the stored timestamps have whole-second precision).
 *
 * Both jobs are driven through the database queue by real forked `queue:work --once`
 * workers: the download on the package queue, the reading on `balance`.
 */
#[Group('real-db')]
class BalanceDownloadRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const STEP_SECONDS = 25.0;
    private const GAP_SECONDS = 1.6;

    private const BASE_CURRENT = '110.0000';
    private const BASE_AVAILABLE = '100.0000';
    private const READING_CURRENT = '123456789012345.6789';
    private const READING_AVAILABLE = '123456789012340.1234';
    private const CACHE_CURRENT = '900000000000001.1111';
    private const CACHE_AVAILABLE = '800000000000001.2222';

    protected array $seedTables = [
        'plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos', 'jobs', 'failed_jobs',
    ];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('plaid-integration.balance_queue', 'balance');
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

    private function waitFor(callable $condition, float $seconds = self::STEP_SECONDS): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            // Not faster than 150 ms: INNODB_TRX serves a cached copy to a reader that comes back
            // within 100 ms of its last read, so a tighter loop never sees a new waiter.
            usleep(200_000);
        }

        return (bool) $condition();
    }

    private function touched(string $path): bool
    {
        clearstatcache(true, $path);

        return is_file($path);
    }

    private function lockWaiters(PDO $pdo): int
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetchColumn();
    }

    /** A /accounts/get or /accounts/balance/get account whose balances are the exact tokens given. */
    private function exact(array $answer, string $current, string $available): array
    {
        $answer['body'] = str_replace(
            ['"available":0', '"current":0'],
            ['"available":'.$available, '"current":'.$current],
            json_encode($answer['body'])
        );
        $this->assertStringContainsString('"current":'.$current, $answer['body'], 'premise: the wire carries the exact token');

        return $answer;
    }

    /**
     * @param 'download_first'|'reading_first' $order which writer commits first
     */
    private function race(string $order): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }

        $userId = $this->ownerWithKeys();
        $itemId = $this->makeLink('race', 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);
        $accountId = DeterministicId::account($userId, 'acc-1');
        $account = new PlaidAccount();
        $account->forceFill([
            'id' => $accountId, 'user_id' => $userId, 'plaid_item_id' => $itemId, 'plaid_account_id' => 'acc-1',
            'name' => 'Fixture Checking', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking',
            'currency_code' => 'USD', 'currency_is_official' => true,
            'current_balance' => self::BASE_CURRENT, 'available_balance' => self::BASE_AVAILABLE,
            'balance_updated_at' => Carbon::now()->subHour(),
        ])->save();

        $user = new User();
        $user->forceFill(['id' => $userId, 'name' => 'Real DB User', 'email' => $userId.'@example.test']);

        $dir = $this->tempDir('plaid-balance-race');
        $log = "{$dir}/calls.log";
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-race-new', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $plaid->routeAlways('/accounts/get', function (RequestInterface $request) use ($dir, $order) {
            touch("{$dir}/d-read");
            if ($order === 'reading_first') {
                $this->waitFor(fn () => $this->touched("{$dir}/go-d"));
            }

            return $this->exact(
                PlaidResponses::accountsGet([PlaidResponses::account('acc-1', current: 0, available: 0)], 'item-race'),
                self::CACHE_CURRENT,
                self::CACHE_AVAILABLE
            );
        });
        $plaid->routeAlways('/accounts/balance/get', function (RequestInterface $request) use ($dir, $log) {
            self::logLine($log, 'balance');
            touch("{$dir}/r-called");
            $this->waitFor(fn () => $this->touched("{$dir}/go-r"));

            return $this->exact(
                PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 0, available: 0)], 'item-race'),
                self::READING_CURRENT,
                self::READING_AVAILABLE
            );
        });

        $problem = null;
        $lock = self::pdoFor($this->spec, $this->spec->database);
        $watch = self::pdoFor($this->spec, $this->spec->database);
        $locked = false;
        $pids = [];
        try {
            // Both jobs are queued by the real entry points.
            $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
            $this->actingAs($user, 'api')->postJson('/api/clarion-app/plaid-integration/accounts/'.$accountId.'/realtime-balance')
                ->assertStatus(202);
            $this->assertSame(2, DB::table('jobs')->count(), 'premise: the download and the reading are queued');
            $this->assertSame(['balance', 'default'], DB::table('jobs')->orderBy('queue')->pluck('queue')->all(), 'premise: on their own queues');

            $lock->beginTransaction();
            $lock->query("SELECT id FROM plaid_accounts WHERE id = '{$accountId}' FOR UPDATE")->fetchAll();
            $locked = true;

            $pids = [
                'd' => $this->forkChild($dir, 'd', function () use ($dir) {
                    self::awaitGo($dir, 'd');
                    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                    touch("{$dir}/d-done");

                    return true;
                }),
                'r' => $this->forkChild($dir, 'r', function () use ($dir) {
                    self::awaitGo($dir, 'r');
                    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'balance']);
                    touch("{$dir}/r-done");

                    return true;
                }),
            ];
            $this->releaseWhenReady($dir, ['d', 'r']);

            $readingCalled = fn () => $this->touched("{$dir}/r-called") || $this->touched("{$dir}/r-done");
            if (!$this->waitFor(fn () => $this->touched("{$dir}/d-read"))) {
                $problem = 'the download never read /accounts/get';
            } elseif (!$this->waitFor($readingCalled)) {
                $problem = 'the reading job neither called Plaid nor finished';
            } elseif (!$this->touched("{$dir}/r-called")) {
                $problem = 'the reading job finished without calling /accounts/balance/get';
            } elseif ($order === 'download_first') {
                // The download reaches the locked account first and blocks holding the sync-state lock.
                if (!$this->waitFor(fn () => $this->lockWaiters($watch) >= 1)) {
                    $problem = 'the download never reached the account row';
                } else {
                    usleep((int) (self::GAP_SECONDS * 1_000_000));
                    touch("{$dir}/go-r");
                    if (!$this->waitFor(fn () => $this->lockWaiters($watch) >= 2)) {
                        $problem = 'the reading never queued behind the download';
                    }
                }
            } else {
                // The reading reaches the locked account first; the download, which read Plaid earlier, queues behind it.
                usleep((int) (self::GAP_SECONDS * 1_000_000));
                touch("{$dir}/go-r");
                if (!$this->waitFor(fn () => $this->lockWaiters($watch) >= 1)) {
                    $problem = 'the reading never reached the account row';
                } else {
                    touch("{$dir}/go-d");
                    if (!$this->waitFor(fn () => $this->lockWaiters($watch) >= 2)) {
                        $problem = 'the download never queued behind the reading';
                    }
                }
            }
        } finally {
            if ($locked) {
                $lock->commit();
            }
            touch("{$dir}/go-r");
            touch("{$dir}/go-d");
            $this->waitForChildren($pids);
        }

        try {
            $this->assertNull($problem, (string) $problem);
            foreach (['d', 'r'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no deadlock, lock timeout or other failure');
            $this->assertSame(0, DB::table('jobs')->count(), 'both jobs were taken');
            $this->assertSame(['balance'], self::readLines($log), 'one /accounts/balance/get');

            $shown = PlaidAccount::findOrFail($accountId);
            $this->assertSame(self::READING_CURRENT, $shown->current_balance, 'the account shows the reading ('.$order.')');
            $this->assertSame(self::READING_AVAILABLE, $shown->available_balance);
            $this->assertNotNull($shown->balance_realtime_at, 'with its mark');
            $reading = PlaidBalanceRead::where('plaid_account_id', $accountId)->sole();
            $this->assertSame('ended', $reading->state);
            $this->assertSame('ok', $reading->outcome);
            $this->assertSame(self::CACHE_CURRENT, $reading->baseline_current, 'the baseline equals the pair the download read');
            $this->assertSame(self::CACHE_AVAILABLE, $reading->baseline_available);

            // A following download that reads the same C leaves the reading in place and writes nothing.
            // The reading is dated well before it, so the download is not
            // spared by the read-time rule: only the comparison with the
            // baseline (not with the stored pair) keeps the reading.
            DB::table('plaid_accounts')->where('id', $accountId)->update(['balance_realtime_at' => Carbon::now()->subMinutes(5)->toDateTimeString()]);
            $before = (array) DB::table('plaid_accounts')->where('id', $accountId)->first();
            // The first download was queued from this process, whose array
            // cache still holds that job's uniqueness lock (the child that ran
            // it released only its own copy), so a second queued download would
            // be dropped and this check would run nothing.
            Cache::lock('laravel_unique_job:'.SyncPlaidItemJob::class.':'.$itemId)->forceRelease();
            $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: another download is queued');
            $listed = fn () => count(array_filter($plaid->paths(), fn (string $path) => str_ends_with($path, '/accounts/get')));
            $listedBefore = $listed();
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            $this->assertSame($listedBefore + 1, $listed(), 'premise: the following download read /accounts/get');
            $this->assertSame($before, (array) DB::table('plaid_accounts')->where('id', $accountId)->first(), 'the account row is byte-identical');
            $this->assertSame(self::CACHE_CURRENT, PlaidBalanceRead::where('plaid_account_id', $accountId)->sole()->baseline_current);
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function when_the_download_commits_first_the_account_shows_the_reading_and_the_baseline_is_the_downloads_pair(): void
    {
        $this->race('download_first');
    }

    #[Test]
    public function when_the_reading_commits_first_the_account_keeps_the_reading_and_the_baseline_is_the_downloads_pair(): void
    {
        $this->race('reading_first');
    }
}
