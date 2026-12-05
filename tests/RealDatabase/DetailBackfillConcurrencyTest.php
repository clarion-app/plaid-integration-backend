<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * The one-time re-download starts exactly once on the production engine, even
 * when two sweeps and a refresh reach the same link at the same moment.
 *
 * Three forked processes, each on its own real connection, wait at a barrier
 * and then run `plaid:sync-items`, `plaid:sync-items` and the real
 * POST /items/{id}/refresh through the HTTP kernel. The cache is the shared
 * database cache (an array cache would give every process its own locks), so
 * the start lock and the job's unique lock behave as they do on a node with
 * several workers.
 *
 * A model listener, inherited by the children, writes one file for every
 * cursor reset (a save that turns a stored cursor into null) and one for every
 * marker write of `done`. Those files are the evidence for "exactly one reset"
 * and "done exactly once", whichever process won.
 *
 * Children reconnect on the same Connection objects, keep the inherited PDO
 * handles alive and end with SIGKILL, so neither the harness's teardown nor a
 * PDO destructor runs in them.
 */
#[Group('real-db')]
class DetailBackfillConcurrencyTest extends RealDatabaseTestCase
{
    private const CHILD_TIMEOUT_SECONDS = 90;
    private const ACCESS_TOKEN = 'access-sandbox-SENTINEL-backfill';
    private const C0 = 'cursor-0';

    protected array $seedTables = ['jobs', 'failed_jobs', 'cache', 'cache_locks'];

    /** PDO handles a child must keep alive (never closed in a child). */
    private static array $inherited = [];

    private string $userId;
    private string $itemId;
    private ScriptedPlaidTransport $plaid;
    private string $dir;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'database');
        $app['config']->set('cache.stores.database', [
            'driver'          => 'database',
            'connection'      => null,
            'table'           => 'cache',
            'lock_connection' => null,
            'lock_table'      => 'cache_locks',
        ]);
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
        if (!Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }
        if (!Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }
        foreach (['jobs', 'failed_jobs', 'cache', 'cache_locks'] as $table) {
            DB::table($table)->delete();
        }

        $this->dir = sys_get_temp_dir().'/plaid-backfill-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            array_map('unlink', glob("{$this->dir}/*") ?: []);
            @rmdir($this->dir);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A link as POST /items leaves it and a first, sequential download (two
     * transactions, one account, cursor C0), then put in the state the
     * migration leaves a link that already existed: marker pending.
     */
    private function linkWithHistory(): void
    {
        $this->userId = (string) Str::uuid();

        $credential = new PlaidCredential();
        $credential->forceFill([
            'user_id'           => $this->userId,
            'environment'       => 'sandbox',
            'client_id'         => 'SENTINEL-CLIENT-ID-backfill',
            'secret'            => 'SENTINEL-PLAID-SECRET-backfill',
            'key_fingerprint'   => KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-backfill'),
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
        $secret->access_token = self::ACCESS_TOKEN;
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
            added: [
                PlaidResponses::transaction('tx-0', 'acc-1', name: 'Base Zero'),
                PlaidResponses::transaction('tx-1', 'acc-1', amount: 9.99, name: 'Base One'),
            ],
            nextCursor: self::C0,
        ));
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]));
        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($this->itemId), 'premise: a download is queued');
        $this->workOnce();
        $this->assertSame([], $this->failures(), 'premise: the first download succeeded');
        $this->assertSame(self::C0, $this->state()->cursor, 'premise: it stored its cursor');

        $this->markPending();
        $this->assertSame(2, PlaidTransaction::count(), 'premise: two stored transactions');
    }

    private function markPending(): void
    {
        // The earlier download finished a while ago: on the real clock a request in
        // the same second as its finish is not "after" it (SyncStamps: requested > finished).
        $earlier = Carbon::now()->subMinutes(5)->toDateTimeString();
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)
            ->update([
                'detail_backfill' => 'pending',
                'detail_backfill_started_at' => null,
                'sync_requested_at' => $earlier,
                'sync_started_at' => $earlier,
                'sync_heartbeat_at' => $earlier,
                'sync_finished_at' => $earlier,
            ]);
        DB::table('plaid_transactions')->update(['payment_channel' => null, 'original_description' => null]);
    }

    /** Count every cursor reset and every marker write of done, in any process. */
    private function recordMarkerEvents(): void
    {
        $dir = $this->dir;
        PlaidItemSyncState::saving(function (PlaidItemSyncState $state) use ($dir) {
            if ($state->isDirty('cursor') && $state->cursor === null && $state->getOriginal('cursor') !== null) {
                touch($dir.'/reset-'.getmypid().'-'.bin2hex(random_bytes(3)));
            }
            if ($state->isDirty('detail_backfill') && $state->detail_backfill === 'done') {
                touch($dir.'/done-'.getmypid().'-'.bin2hex(random_bytes(3)));
            }
        });
    }

    private function events(string $kind): int
    {
        return count(glob("{$this->dir}/{$kind}-*") ?: []);
    }

    private function userWithId(string $id): User
    {
        $user = new User();
        $user->forceFill(['id' => $id, 'name' => 'Real DB User', 'email' => $id.'@example.test']);

        return $user;
    }

    private function refresh(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->userWithId($this->userId), 'api')
            ->postJson('/api/clarion-app/plaid-integration/items/'.$this->itemId.'/refresh');
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::withTrashed()->where('plaid_item_id', $this->itemId)->sole();
    }

    private function marker(): string
    {
        return (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('detail_backfill');
    }

    private function workOnce(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
    }

    /** @return list<string> */
    private function failures(): array
    {
        return DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all();
    }

    private function queuedDownloads(): int
    {
        return DB::table('jobs')->get()->filter(
            fn ($row) => (json_decode((string) $row->payload, true)['displayName'] ?? null) === SyncPlaidItemJob::class
        )->count();
    }

    private function sweepHere(): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
    }

    /** Work the queued download with a complete answer that carries the detail. */
    private function workDownloadWithDetail(): void
    {
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(
            modified: [
                PlaidResponses::transaction('tx-0', 'acc-1', name: 'Base Zero', detail: PlaidResponses::fullDetail()),
                PlaidResponses::transaction('tx-1', 'acc-1', amount: 9.99, name: 'Base One', detail: PlaidResponses::fullDetail()),
            ],
            nextCursor: 'cursor-after-'.bin2hex(random_bytes(3)),
        ));
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]));
        $this->workOnce();
        $this->assertSame([], $this->failures(), 'the download succeeded on the real engine');
    }

    // ------------------------------------------------------------------ tests

    #[Test]
    public function two_sweeps_and_a_refresh_at_once_reset_the_cursor_exactly_once_and_complete_the_marker_once(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $this->linkWithHistory();
        $this->recordMarkerEvents();

        $roles = ['sweep-a', 'sweep-b', 'refresh'];
        $pids = [];
        foreach ($roles as $role) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                $this->fail('fork failed');
            }
            if ($pid === 0) {
                $this->runChild($role);
            }
            $pids[$role] = $pid;
        }

        // Release all three together once every one is connected and waiting.
        $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 3;
        while (microtime(true) < $deadline && count(glob("{$this->dir}/ready-*") ?: []) < count($roles)) {
            usleep(10_000);
        }
        $this->assertCount(count($roles), glob("{$this->dir}/ready-*") ?: [], 'premise: all three processes are waiting at the barrier');
        touch("{$this->dir}/go");
        $this->waitFor($pids);

        $results = [];
        foreach ($roles as $role) {
            $path = "{$this->dir}/result-{$role}.json";
            $results[$role] = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            $this->assertIsArray($results[$role], "{$role} finished and reported");
            $this->assertTrue($results[$role]['ok'], "{$role}: ".($results[$role]['error'] ?? ''));
        }
        $this->assertSame(0, $results['sweep-a']['exit']);
        $this->assertSame(0, $results['sweep-b']['exit']);
        $this->assertSame(202, $results['refresh']['status'], 'the refresh was accepted');

        $this->assertSame([], $this->failures());
        $this->assertSame(1, $this->queuedDownloads(), 'one download is queued, whichever process queued it');
        $this->assertLessThanOrEqual(1, $this->events('reset'), 'the concurrent requests reset the cursor at most once');
        $raceReset = $this->events('reset') === 1;
        $this->assertSame($raceReset ? 'running' : 'pending', $this->marker(),
            'a reset and a running marker go together; without one the refresh won and the link is still pending');

        // Work the queue; a refresh that won the race leaves the backfill for the next sweep.
        $this->workDownloadWithDetail();
        if ($this->marker() === 'pending') {
            $this->assertFalse($raceReset);
            $this->sweepHere();
            $this->assertSame(1, $this->queuedDownloads(), 'the next sweep starts the one backfill');
            $this->workDownloadWithDetail();
        }

        $this->assertSame(1, $this->events('reset'), 'exactly one cursor reset in total');
        $this->assertSame('done', $this->marker());
        $this->assertSame(1, $this->events('done'), 'the marker reached done exactly once');
        $this->assertSame(2, PlaidTransaction::count(), 'the transaction count is unchanged');
        $this->assertSame(2, PlaidTransaction::whereNotNull('payment_channel')->count(), 'and both rows gained their detail');
        $this->assertNotNull($this->state()->detail_backfill_started_at);

        $this->sweepHere();
        $this->assertSame(0, $this->queuedDownloads(), 'nothing starts it again');
        $this->assertSame(1, $this->events('reset'));
    }

    #[Test]
    public function a_refresh_queued_just_before_the_sweep_makes_the_start_answer_already_syncing(): void
    {
        $this->assertReady();

        $this->linkWithHistory();
        $this->recordMarkerEvents();

        $this->refresh()->assertStatus(202);
        $this->assertSame(1, $this->queuedDownloads(), 'premise: the refresh queued a download');

        $this->assertSame(SyncDispatcher::ALREADY_SYNCING, $this->app->make(SyncDispatcher::class)->requestDetailBackfill($this->itemId),
            'a download is queued, so the start is refused under the row lock');
        $this->sweepHere();
        $this->assertSame(self::C0, $this->state()->cursor, 'no reset under a queued download');
        $this->assertSame('pending', $this->marker());
        $this->assertSame(0, $this->events('reset'));
        $this->assertSame(1, $this->queuedDownloads());

        // The refresh's ordinary download runs; the next sweep then starts the backfill.
        $this->workDownloadWithDetail();
        $this->assertSame('pending', $this->marker(), 'an update from a stored cursor does not complete it');
        $this->sweepHere();
        $this->assertSame('running', $this->marker());
        $this->assertSame(1, $this->events('reset'));
        $this->workDownloadWithDetail();

        $this->assertSame('done', $this->marker());
        $this->assertSame(1, $this->events('done'));
        $this->assertSame(1, $this->events('reset'));
        $this->assertSame(2, PlaidTransaction::count());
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

    /** One racing process, in the forked child; never returns. */
    private function runChild(string $role): never
    {
        $result = ['ok' => false, 'error' => 'did not finish'];

        try {
            self::detachConnections();

            touch("{$this->dir}/ready-{$role}");
            $deadline = microtime(true) + self::CHILD_TIMEOUT_SECONDS / 2;
            while (!is_file("{$this->dir}/go") && microtime(true) < $deadline) {
                usleep(1_000);
            }
            if (!is_file("{$this->dir}/go")) {
                throw new \RuntimeException('the barrier never opened');
            }

            if ($role === 'refresh') {
                $response = $this->refresh();
                $result = ['ok' => true, 'status' => $response->getStatusCode()];
            } else {
                $result = ['ok' => true, 'exit' => Artisan::call('plaid:sync-items')];
            }
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'error' => get_class($e).': '.strtok($e->getMessage(), "\n")];
        }

        file_put_contents("{$this->dir}/result-{$role}.json", json_encode($result));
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
