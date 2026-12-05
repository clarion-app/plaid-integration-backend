<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * T050 — FR-011 on the production engine: two downloads write the same
 * transactions at the same moment and leave exactly one row each, with no
 * exception escaping the sync. Plus the decimal(19,4) round trip (R7).
 *
 * Two forked processes each run a real `queue:work --once` on the database
 * queue in the throwaway MariaDB, each taking one of two SyncPlaidItemJob
 * rows for the same link. The job-level claims (ShouldBeUnique, the
 * plaid-sync cache lock) are deliberately out of the way: the cache store is
 * per-process `array` and the two jobs are pushed straight onto the queue.
 * That is the premise: if those claims ever lapse (a lock expiring under a
 * slow run, two workers on different hosts), the database write path alone
 * must hold. A file barrier on the first PlaidTransaction `saving` event
 * makes both processes look for the row before either inserts it; it waits
 * at most BARRIER_SECONDS, so an implementation that serialises the two page
 * transactions (R5's lockForUpdate on the sync-state row) is not deadlocked
 * by the test.
 *
 * The children end with SIGKILL so that no shutdown handler (the harness
 * tears the container down in one) and no PDO destructor runs in them.
 */
#[Group('real-db')]
class TransactionUpsertConcurrencyTest extends RealDatabaseTestCase
{
    private const BARRIER_SECONDS = 3;
    private const CHILD_TIMEOUT_SECONDS = 90;
    private const SECRET_ACCESS_TOKEN = 'access-sandbox-SENTINEL-137';

    protected array $seedTables = ['jobs', 'failed_jobs'];

    /** PDO handles a child must keep alive (never closed in a child). */
    private static array $inherited = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Per-process locks: the job-level claims do not span the two workers.
        $app['config']->set('cache.default', 'array');

        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 600,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.failed', [
            'driver'   => 'database-uuids',
            'database' => 'mysql',
            'table'    => 'failed_jobs',
        ]);
    }

    protected function setUp(): void
    {
        // The queue tables live only in this run's throwaway database, beside
        // the package's own tables; they are created before the harness
        // truncates $seedTables.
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

    /** A link as POST /items leaves it (credential, item, secret, sync state). */
    private function linkedItem(): array
    {
        $userId = (string) Str::uuid();

        $credential = new PlaidCredential();
        $credential->forceFill([
            'user_id'           => $userId,
            'environment'       => 'sandbox',
            'client_id'         => 'SENTINEL-CLIENT-ID-137',
            'secret'            => 'SENTINEL-PLAID-SECRET-137',
            'key_fingerprint'   => KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'),
            'secret_updated_at' => Carbon::now(),
        ])->save();

        $item = new PlaidItem();
        $item->user_id = $userId;
        $item->plaid_item_id = 'item-fixture-0001';
        $item->institution_id = 'ins_fixture_1';
        $item->institution_name = 'First Platypus Bank';
        $item->key_fingerprint = KeyFingerprint::forCredential($credential);
        $item->save();

        $secret = new PlaidItemSecret();
        $secret->plaid_item_id = $item->id;
        $secret->user_id = $userId;
        $secret->access_token = self::SECRET_ACCESS_TOKEN;
        $secret->save();

        $state = new PlaidItemSyncState();
        $state->plaid_item_id = $item->id;
        $state->user_id = $userId;
        $state->status = PlaidItemSyncState::STATUS_SYNCING_HISTORY;
        $state->readiness_deadline = Carbon::now()->addMinutes(10);
        $state->save();

        return [$userId, (string) $item->id];
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1')];
    }

    private function workOnce(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
    }

    /** @return list<string> the start of every failed job's exception */
    private function failures(): array
    {
        return DB::table('failed_jobs')->pluck('exception')
            ->map(fn ($e) => strtok((string) $e, "\n"))->all();
    }

    #[Test]
    public function money_round_trips_exactly_through_the_real_write_path(): void
    {
        $this->assertReady();

        [$userId, $itemId] = $this->linkedItem();
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(added: [
            PlaidResponses::transaction('tx-big', 'acc-1', amount: -12345.6789),
            PlaidResponses::transaction('tx-cent', 'acc-1', amount: 0.01),
        ]));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));

        $this->app->make(SyncDispatcher::class)->request($itemId);
        $this->workOnce();
        $this->assertSame([], $this->failures());

        $big = PlaidTransaction::findOrFail(DeterministicId::transaction($userId, 'tx-big'));
        $cent = PlaidTransaction::findOrFail(DeterministicId::transaction($userId, 'tx-cent'));
        $this->assertSame('-12345.6789', $big->amount);
        $this->assertSame('0.0100', $cent->amount);

        $raw = DB::table('plaid_transactions')->whereIn('plaid_transaction_id', ['tx-big', 'tx-cent'])
            ->pluck('amount', 'plaid_transaction_id')->all();
        $this->assertSame('-12345.6789', (string) $raw['tx-big'], 'the engine stores the exact decimal');
        $this->assertSame('0.0100', (string) $raw['tx-cent']);
    }

    #[Test]
    public function two_downloads_writing_the_same_transactions_at_once_leave_one_row_each(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrent-writer test');
        }

        [$userId, $itemId] = $this->linkedItem();
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);

        // Real earlier state: a first, sequential download creates the account.
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-0', 'acc-1')], nextCursor: 'cursor-0'));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));
        $this->app->make(SyncDispatcher::class)->request($itemId);
        $this->workOnce();
        $this->assertSame([], $this->failures(), 'premise: the first download succeeded');

        // The same update for both workers.
        $shared = [];
        foreach (range(1, 5) as $i) {
            $shared[] = PlaidResponses::transaction("tx-shared-{$i}", 'acc-1', amount: $i + 0.25, name: "Fixture Shared {$i}");
        }
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(added: $shared, nextCursor: 'cursor-1'));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));

        // Two runs of the same link's job, past the job-level claims.
        Queue::connection('database')->push(new SyncPlaidItemJob($itemId));
        Queue::connection('database')->push(new SyncPlaidItemJob($itemId));
        $this->assertSame(2, DB::table('jobs')->count(), 'premise: two runs are queued');

        $dir = sys_get_temp_dir().'/plaid-upsert-race-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $pids = [];
            foreach ([1, 2] as $n) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('fork failed');
                }
                if ($pid === 0) {
                    $this->runChild($dir, $n);
                }
                $pids[$n] = $pid;
            }

            $this->waitFor($pids);

            $results = [];
            foreach ([1, 2] as $n) {
                $file = "{$dir}/result-{$n}.json";
                $results[$n] = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            }
            $arrived = count(glob("{$dir}/arrived-*") ?: []);
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }

        foreach ($results as $n => $result) {
            $this->assertIsArray($result, "worker {$n} finished and reported");
            $this->assertTrue($result['ok'], "worker {$n}: ".($result['error'] ?? ''));
        }

        $failures = $this->failures();
        $this->assertSame([], $failures, "no exception escapes the sync when two downloads write the same rows "
            ."({$arrived} worker(s) reached the barrier); failed:\n".implode("\n", $failures));
        $this->assertSame(0, DB::table('jobs')->count(), 'both runs were taken by the workers');

        foreach (range(1, 5) as $i) {
            $this->assertSame(1, DB::table('plaid_transactions')->where('user_id', $userId)->where('plaid_transaction_id', "tx-shared-{$i}")->count(),
                "exactly one row for tx-shared-{$i}");
            $this->assertSame(number_format($i + 0.25, 4, '.', ''),
                PlaidTransaction::findOrFail(DeterministicId::transaction($userId, "tx-shared-{$i}"))->amount);
        }
        $this->assertSame(6, DB::table('plaid_transactions')->where('user_id', $userId)->whereNull('deleted_at')->count());
        $this->assertSame('cursor-1', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->cursor);
    }

    /** Runs in the forked child; never returns. */
    private function runChild(string $dir, int $n): never
    {
        $result = ['ok' => false, 'error' => 'did not finish'];

        try {
            // The parent's PDO socket is shared after fork: keep the handles
            // alive (so no destructor closes the parent's session) and give
            // this process its own connection on the same Connection object.
            foreach (DB::getConnections() as $connection) {
                self::$inherited[] = $connection->getRawPdo();
                self::$inherited[] = $connection->getRawReadPdo();
            }
            foreach (array_keys(DB::getConnections()) as $name) {
                DB::reconnect($name);
            }

            $armed = true;
            PlaidTransaction::saving(function () use (&$armed, $dir, $n) {
                if (!$armed) {
                    return;
                }
                $armed = false;
                touch("{$dir}/arrived-{$n}");
                $deadline = microtime(true) + self::BARRIER_SECONDS;
                while (count(glob("{$dir}/arrived-*") ?: []) < 2 && microtime(true) < $deadline) {
                    usleep(10_000);
                }
            });

            $this->workOnce();
            $result = ['ok' => true];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$dir}/result-{$n}.json", json_encode($result));
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // unreachable
    }

    /** @param array<int, int> $pids */
    private function waitFor(array $pids): void
    {
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS;
        $pending = $pids;
        while ($pending !== [] && microtime(true) < $deadline) {
            foreach ($pending as $n => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    unset($pending[$n]);
                }
            }
            usleep(20_000);
        }
        foreach ($pending as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }
}
