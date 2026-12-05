<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * T075 — FR-025 on the production engine: once a removal commits, no page of
 * a running download commits after it. SQLite ignores lockForUpdate, so the
 * guarantee needs MariaDB (plan §Complexity Tracking).
 *
 * Lock order: two forked processes on two real connections.
 * - Worker A runs the queued SyncPlaidItemJob (`queue:work --once`). Inside
 *   page 1's transaction, after it has locked the sync-state row, a
 *   PlaidTransaction `saving` hook signals "locked" and holds the
 *   transaction open until the engine reports a transaction in LOCK WAIT
 *   (information_schema.INNODB_TRX), at most LOCK_WAIT_SECONDS.
 * - Worker B, once A holds the lock, sends the real DELETE
 *   /items/{id}?keep_data=false through the HTTP kernel; it must block on
 *   the row lock.
 * - A commits page 1; B's removal commits after it. A's page 2 is answered
 *   only after B's DELETE has returned, so page 2's transaction starts after
 *   the removal committed and must see `removing` and write nothing.
 *
 * Reverse order (one process): the removal commits before page 1's
 * transaction (DELETE sent from inside the transport while page 1 is
 * fetched), so page 1 writes nothing.
 *
 * Removal against removal (mutation row M19): DELETE's read of the
 * sync-state row must be a locking read. A kept removal is finishing
 * (RemovePlaidItemJob holds the row lock and has written `disconnected`,
 * uncommitted) when a second DELETE ?keep_data=false arrives. A plain read
 * would see the stale `removing`. On MariaDB 11.8 (innodb_snapshot_isolation
 * on by default) the DELETE's UPDATE is then refused with error 1020 and the
 * request fails with a 500; without snapshot isolation Eloquent would not
 * write the status (unchanged in its eyes) and the second removal's job
 * would find the link `disconnected` and do nothing, so the user's "delete
 * them" would be lost. With lockForUpdate the DELETE reads the committed
 * `disconnected` and starts a new removal that deletes the data.
 *
 * Children reconnect on the same Connection objects, keep the inherited PDO
 * handles alive and end with SIGKILL (the TransactionUpsertConcurrencyTest
 * pattern), so neither the harness's teardown nor a PDO destructor runs in
 * them.
 */
#[Group('real-db')]
class RemoveDuringSyncLockTest extends RealDatabaseTestCase
{
    private const LOCK_WAIT_SECONDS = 5;
    private const CHILD_TIMEOUT_SECONDS = 90;
    private const SECRET_ACCESS_TOKEN = 'access-sandbox-SENTINEL-137';
    private const C0 = 'cursor-0';

    protected array $seedTables = ['jobs', 'failed_jobs'];

    /** PDO handles a child must keep alive (never closed in a child). */
    private static array $inherited = [];

    private string $userId;
    private string $itemId;
    private ScriptedPlaidTransport $plaid;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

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

    // ---------------------------------------------------------------- helpers

    /**
     * A link as POST /items leaves it, then a first, sequential download
     * (tx-0, the account, cursor C0): real earlier state.
     */
    private function linkAndFirstDownload(): void
    {
        $this->userId = (string) Str::uuid();

        $credential = new PlaidCredential();
        $credential->forceFill([
            'user_id'           => $this->userId,
            'environment'       => 'sandbox',
            'client_id'         => 'SENTINEL-CLIENT-ID-137',
            'secret'            => 'SENTINEL-PLAID-SECRET-137',
            'key_fingerprint'   => KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'),
            'secret_updated_at' => Carbon::now(),
        ])->save();

        $item = new PlaidItem();
        $item->user_id = $this->userId;
        $item->plaid_item_id = 'item-fixture-0001';
        $item->institution_id = 'ins_fixture_1';
        $item->institution_name = 'First Platypus Bank';
        $item->key_fingerprint = KeyFingerprint::forCredential($credential);
        $item->save();
        $this->itemId = (string) $item->id;

        $secret = new PlaidItemSecret();
        $secret->plaid_item_id = $item->id;
        $secret->user_id = $this->userId;
        $secret->access_token = self::SECRET_ACCESS_TOKEN;
        $secret->save();

        $state = new PlaidItemSyncState();
        $state->plaid_item_id = $item->id;
        $state->user_id = $this->userId;
        $state->status = PlaidItemSyncState::STATUS_SYNCING_HISTORY;
        $state->readiness_deadline = Carbon::now()->addMinutes(10);
        $state->save();

        $this->plaid = ScriptedPlaidTransport::make();
        $this->plaid->bind($this->app);
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(
            added: [PlaidResponses::transaction('tx-0', 'acc-1', name: 'Base Zero')],
            nextCursor: self::C0,
        ));
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-1', current: 110.0)]));
        $this->requestDownload();
        $this->workOnce();
        $this->assertSame([], $this->failures(), 'premise: the first download succeeded');
        $this->assertSame(self::C0, $this->state()->cursor, 'premise: the first download stored its cursor');
        $this->assertSame('active', $this->state()->status);
    }

    private function requestDownload(): void
    {
        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($this->itemId), 'premise: a download is queued');
    }

    private function userWithId(string $id): User
    {
        $user = new User();
        $user->forceFill(['id' => $id, 'name' => 'Real DB User', 'email' => $id.'@example.test']);

        return $user;
    }

    private function deleteLink(string $keepData): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->userWithId($this->userId), 'api')
            ->deleteJson('/api/clarion-app/plaid-integration/items/'.$this->itemId.'?keep_data='.$keepData);
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
    }

    /** @return array<string, array{name: string, deleted: bool}> */
    private function rows(): array
    {
        $rows = [];
        foreach (PlaidTransaction::withTrashed()->where('user_id', $this->userId)->orderBy('plaid_transaction_id')->get() as $tx) {
            $rows[$tx->plaid_transaction_id] = ['name' => $tx->name, 'deleted' => $tx->trashed()];
        }

        return $rows;
    }

    private function balance(): ?string
    {
        return PlaidAccount::withTrashed()->where('plaid_item_id', $this->itemId)->sole()->current_balance;
    }

    private function workOnce(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
    }

    /** @return list<string> */
    private function failures(): array
    {
        return DB::table('failed_jobs')->pluck('exception')
            ->map(fn ($e) => strtok((string) $e, "\n"))->all();
    }

    /** The queued removal runs on a real worker; then the final state. */
    private function finishRemoval(): void
    {
        $classes = DB::table('jobs')->pluck('payload')
            ->map(fn ($p) => json_decode((string) $p, true)['displayName'] ?? null)->all();
        $this->assertSame([RemovePlaidItemJob::class], $classes, 'only the removal is queued; the download did not re-queue itself');

        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->workOnce();
        $this->assertSame([], $this->failures(), 'the removal job succeeds on the real engine');
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed(), 'final state: the link is deleted');
    }

    // ------------------------------------------------------------------ tests

    #[Test]
    public function a_removal_waiting_on_a_page_lock_commits_after_that_page_and_the_next_page_writes_nothing(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the lock-order test');
        }

        $this->linkAndFirstDownload();
        $this->requestDownload();

        $dir = sys_get_temp_dir().'/plaid-remove-lock-'.bin2hex(random_bytes(4));
        mkdir($dir);

        // Worker A's Plaid answers (inherited by the fork).
        $this->plaid->route('/transactions/sync',
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-1', 'acc-1', name: 'Page One New')],
                hasMore: true,
                nextCursor: 'cursor-1',
            ),
            function () use ($dir) {
                // Page 2 is fetched only once B's DELETE has returned, so its
                // transaction starts after the removal committed.
                $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
                while (!is_file("{$dir}/remover-done") && microtime(true) < $deadline) {
                    usleep(10_000);
                }

                return PlaidResponses::syncPage(
                    added: [PlaidResponses::transaction('tx-2', 'acc-1', name: 'Page Two New')],
                    modified: [PlaidResponses::transaction('tx-0', 'acc-1', name: 'Base Zero Renamed On Page 2')],
                    nextCursor: 'cursor-2',
                );
            },
        );
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-1', current: 999.0)]));

        try {
            $pids = [];
            foreach (['sync', 'remover'] as $role) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('fork failed');
                }
                if ($pid === 0) {
                    $role === 'sync' ? $this->runSyncWorker($dir) : $this->runRemover($dir);
                }
                $pids[$role] = $pid;
            }

            $this->waitFor($pids);

            $read = fn (string $name) => is_file("{$dir}/{$name}.json") ? json_decode((string) file_get_contents("{$dir}/{$name}.json"), true) : null;
            $sync = $read('sync');
            $remover = $read('remover');
            $lock = $read('lock');
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }

        $this->assertIsArray($sync, 'worker A finished and reported');
        $this->assertTrue($sync['ok'], 'worker A: '.($sync['error'] ?? ''));
        $this->assertIsArray($remover, 'worker B finished and reported');
        $this->assertTrue($remover['ok'], 'worker B: '.($remover['error'] ?? ''));
        $this->assertSame(202, $remover['status'], 'the real DELETE path accepted the removal');
        $this->assertIsArray($lock, 'premise: page 1 took the row lock and paused');

        $this->assertTrue($lock['saw_lock_wait'], 'the removal waited on the row lock page 1 held (FR-025)');
        $this->assertFalse($lock['remover_done_while_locked'], 'the removal did not commit while page 1 held the lock');

        $this->assertSame([], $this->failures(), 'no job failed');
        $this->assertSame('removing', $this->state()->status, 'the removal committed');
        $this->assertSame([
            'tx-0' => ['name' => 'Base Zero', 'deleted' => false],
            'tx-1' => ['name' => 'Page One New', 'deleted' => false],
        ], $this->rows(), 'page 1 committed before the removal; page 2 wrote nothing after it');
        $this->assertSame(self::C0, $this->state()->cursor, 'the cursor does not advance');
        $this->assertSame('110.0000', $this->balance(), '/accounts/get after the removal writes nothing');

        $this->finishRemoval();

        $this->assertSame([
            'tx-0' => ['name' => 'Base Zero', 'deleted' => true],
            'tx-1' => ['name' => 'Page One New', 'deleted' => true],
        ], $this->rows(), 'final state: exactly the rows committed before the removal, all deleted');
        $this->assertSame(self::C0, $this->state()->cursor);
    }

    #[Test]
    public function a_removal_committed_before_a_page_means_that_page_writes_nothing(): void
    {
        $this->assertReady();

        $this->linkAndFirstDownload();
        $this->requestDownload();

        $removal = null;
        $this->plaid->route('/transactions/sync', function () use (&$removal) {
            // The job has started (its entry check passed); the removal
            // commits before page 1's transaction begins.
            $removal = $this->deleteLink('false');

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-1', 'acc-1', name: 'Page One New')],
                modified: [PlaidResponses::transaction('tx-0', 'acc-1', name: 'Base Zero Renamed On Page 1')],
                nextCursor: 'cursor-1',
            );
        });
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-1', current: 999.0)]));

        $this->workOnce();

        $this->assertNotNull($removal, 'premise: the removal ran while page 1 was fetched');
        $removal->assertStatus(202);
        $this->assertSame([], $this->failures(), 'no job failed');
        $this->assertSame('removing', $this->state()->status);
        $this->assertSame(['tx-0' => ['name' => 'Base Zero', 'deleted' => false]], $this->rows(), 'page 1 wrote nothing');
        $this->assertSame(self::C0, $this->state()->cursor, 'the cursor does not advance');
        $this->assertSame('110.0000', $this->balance());

        $this->finishRemoval();

        $this->assertSame(['tx-0' => ['name' => 'Base Zero', 'deleted' => true]], $this->rows());
        $this->assertSame(self::C0, $this->state()->cursor);
    }

    #[Test]
    public function a_second_removal_arriving_while_a_kept_removal_finishes_is_not_lost(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the lock-order test');
        }

        $this->linkAndFirstDownload();

        // The first removal keeps the data; its job is queued, not yet run.
        $this->deleteLink('true')->assertStatus(202);
        $this->assertSame('removing', $this->state()->status, 'premise: the first removal is pending');
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());

        // The first job's ShouldBeUnique claim was taken in this process's
        // array cache at dispatch; left there it would follow the second
        // DELETE into its fork and drop that dispatch. It is released here as
        // the worker running the job would release it. (In production a claim
        // still held at that moment is covered by next_retry_at and the
        // sweep, which RemoveItemTest exercises.)
        Cache::lock(UniqueLock::getKey(new RemovePlaidItemJob($this->itemId)))->forceRelease();

        $dir = sys_get_temp_dir().'/plaid-remove-twice-'.bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            $pids = [];
            foreach (['finisher', 'remover'] as $role) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('fork failed');
                }
                if ($pid === 0) {
                    $role === 'finisher' ? $this->runRemovalWorker($dir) : $this->runRemover($dir);
                }
                $pids[$role] = $pid;
            }

            $this->waitFor($pids);

            $read = fn (string $name) => is_file("{$dir}/{$name}.json") ? json_decode((string) file_get_contents("{$dir}/{$name}.json"), true) : null;
            $finisher = $read('finisher');
            $remover = $read('remover');
            $lock = $read('lock');
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }

        $this->assertIsArray($finisher, 'the first removal\'s worker finished and reported');
        $this->assertTrue($finisher['ok'], 'first removal: '.($finisher['error'] ?? ''));
        $this->assertIsArray($remover, 'the second DELETE finished and reported');
        $this->assertTrue($remover['ok'], 'second DELETE: '.($remover['error'] ?? ''));
        $this->assertSame(202, $remover['status'], 'the second DELETE was accepted; '.($remover['exception'] ?? ''));
        $this->assertIsArray($lock, 'premise: the first removal took the row lock and paused');
        $this->assertTrue($lock['saw_lock_wait'], 'premise: the second DELETE waited on the finishing removal\'s row lock');
        $this->assertFalse($lock['remover_done_while_locked'], 'the second DELETE did not commit while the lock was held');
        $this->assertSame([], $this->failures(), 'no job failed');

        // The second DELETE saw the committed `disconnected` and started a
        // new removal; its queued job deletes the data.
        $this->assertSame('removing', $this->state()->status,
            'the second removal is pending (a stale read would leave the link disconnected and drop the request)');
        $this->assertFalse((bool) $this->state()->removal_keep_data);

        $classes = DB::table('jobs')->pluck('payload')
            ->map(fn ($p) => json_decode((string) $p, true)['displayName'] ?? null)->all();
        $this->assertSame([RemovePlaidItemJob::class], $classes, 'the second removal is queued');
        $this->workOnce();
        $this->assertSame([], $this->failures(), 'the second removal job succeeds on the real engine');

        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->itemId)->trashed(), 'the second removal deleted the link');
        $this->assertSame(['tx-0' => ['name' => 'Base Zero', 'deleted' => true]], $this->rows(),
            'the second removal deleted the kept transactions (FR-024)');
        $this->assertSame('disconnected', $this->state()->status);
    }

    // --------------------------------------------------------------- children

    /** Keep the inherited PDO handles alive and give this process its own connections. */
    private static function detachConnections(): void
    {
        foreach (DB::getConnections() as $connection) {
            self::$inherited[] = $connection->getRawPdo();
            self::$inherited[] = $connection->getRawReadPdo();
        }
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::reconnect($name);
        }
    }

    /** Worker A, in the forked child; never returns. */
    private function runSyncWorker(string $dir): never
    {
        $result = ['ok' => false, 'error' => 'did not finish'];

        try {
            self::detachConnections();

            $armed = true;
            PlaidTransaction::saving(function () use (&$armed, $dir) {
                if (!$armed) {
                    return;
                }
                $armed = false;

                // Inside page 1's transaction, after the sync-state row lock.
                touch("{$dir}/locked");
                $saw = false;
                $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
                while (microtime(true) < $deadline) {
                    $waiting = (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->n;
                    if ($waiting > 0) {
                        $saw = true;
                        break;
                    }
                    // InnoDB refreshes the INNODB_TRX cache only when it has
                    // not been read for 100 ms (CACHE_MIN_IDLE_TIME_US), so a
                    // faster poll keeps reading the snapshot taken before the
                    // remover started.
                    usleep(150_000);
                }
                if ($saw) {
                    usleep(300_000); // the remover stays blocked while the lock is held
                }
                file_put_contents("{$dir}/lock.json", json_encode([
                    'saw_lock_wait'             => $saw,
                    'remover_done_while_locked' => is_file("{$dir}/remover-done"),
                ]));
            });

            $this->workOnce();
            $result = ['ok' => true];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$dir}/sync.json", json_encode($result));
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // unreachable
    }

    /**
     * The first removal's worker, in the forked child; never returns. Inside
     * RemovePlaidItemJob::finish()'s transaction (after its row lock, when
     * it saves disconnected_at) it holds the transaction open until the
     * engine reports a LOCK WAIT, at most LOCK_WAIT_SECONDS.
     */
    private function runRemovalWorker(string $dir): never
    {
        $result = ['ok' => false, 'error' => 'did not finish'];

        try {
            self::detachConnections();

            $armed = true;
            PlaidItem::saving(function () use (&$armed, $dir) {
                if (!$armed) {
                    return;
                }
                $armed = false;
                $this->holdLockUntilAWaiter($dir);
            });

            $this->workOnce();
            $result = ['ok' => true];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$dir}/finisher.json", json_encode($result));
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // unreachable
    }

    /** Signal "locked", then wait (bounded) until another transaction waits on a lock. */
    private function holdLockUntilAWaiter(string $dir): void
    {
        touch("{$dir}/locked");
        $saw = false;
        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (microtime(true) < $deadline) {
            $waiting = (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->n;
            if ($waiting > 0) {
                $saw = true;
                break;
            }
            usleep(150_000); // see runSyncWorker: INNODB_TRX's 100 ms cache
        }
        if ($saw) {
            usleep(300_000);
        }
        file_put_contents("{$dir}/lock.json", json_encode([
            'saw_lock_wait'             => $saw,
            'remover_done_while_locked' => is_file("{$dir}/remover-done"),
        ]));
    }

    /** Worker B, in the forked child; never returns. */
    private function runRemover(string $dir): never
    {
        $result = ['ok' => false, 'error' => 'did not finish'];

        try {
            self::detachConnections();

            $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
            while (!is_file("{$dir}/locked") && microtime(true) < $deadline) {
                usleep(10_000);
            }
            if (!is_file("{$dir}/locked")) {
                throw new \RuntimeException('page 1 never took the lock');
            }

            $response = $this->deleteLink('false');
            $result = ['ok' => true, 'status' => $response->getStatusCode(),
                'exception' => $response->exception !== null ? get_class($response->exception).': '.strtok($response->exception->getMessage(), "\n") : null];
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$dir}/remover.json", json_encode($result));
        touch("{$dir}/remover-done");
        posix_kill(posix_getpid(), SIGKILL);
        exit(1); // unreachable
    }

    /** @param array<string, int> $pids */
    private function waitFor(array $pids): void
    {
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS;
        $pending = $pids;
        while ($pending !== [] && microtime(true) < $deadline) {
            foreach ($pending as $role => $pid) {
                if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                    unset($pending[$role]);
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
