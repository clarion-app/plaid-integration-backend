<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 143 T061 (G14, FR-011, FR-027, QS §4) on strict MariaDB: a real
 * `plaid:check-recurring` whose answer names a PENDING transaction, and a real
 * SyncPlaidItemJob (forked `queue:work --once`) whose page replaces that
 * transaction with its posted version (`pending_transaction_id`, and the
 * pending id removed), finish together, the commit order forced each way by
 * transport callbacks that hold one side's Plaid answer until the other side
 * has committed. Afterwards, in both orders, the stream's detail lists the
 * posted row exactly once and the pending row not at all, nothing deadlocked
 * or timed out, and every child exited 0.
 *
 * The pending transaction itself was stored by a first real download run in
 * the test's own process. Children reconnect on their own connections and end
 * with SIGKILL (see MakesHealthLinks).
 */
#[Group('real-db')]
class RecurringMembershipRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const WAIT_SECONDS = 25.0;

    protected array $seedTables = [
        'plaid_accounts', 'plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos',
        'plaid_merchant_logos', 'plaid_logo_images', 'jobs', 'failed_jobs',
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

    /** In a child: wait (bounded) for a file another process touches. */
    private static function waitForFile(string $path): bool
    {
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $path);
            if (is_file($path)) {
                return true;
            }
            usleep(20_000);
        }

        return false;
    }

    /**
     * @param 'check_first'|'download_first' $order which side commits first
     * @param bool $removesPending whether the replacing page also removes the pending id (Plaid may leave that to a later page)
     */
    private function race(string $order, bool $removesPending = true): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }

        $userId = $this->ownerWithKeys();
        $itemId = $this->makeLink('race', 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);
        $user = new User();
        $user->forceFill(['id' => $userId, 'name' => 'Real DB User', 'email' => $userId.'@example.test']);

        $dir = $this->tempDir('plaid-membership-race');
        $log = "{$dir}/calls.log";
        $phase = 'seed';

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet([PlaidResponses::account('acc-1', current: 110, available: 100)], 'item-race'));
        $plaid->routeAlways('/transactions/sync', function (RequestInterface $request) use (&$phase, $dir, $log, $order, $removesPending) {
            if ($phase === 'seed') {
                return PlaidResponses::syncPage(added: [
                    PlaidResponses::transaction('gym-1', 'acc-1', amount: 30, date: '2026-11-01', name: 'GYM'),
                    PlaidResponses::transaction('gym-pending', 'acc-1', amount: 30, date: '2026-12-01', name: 'GYM', pending: true),
                ], nextCursor: 'cursor-race-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE');
            }

            self::logLine($log, 'sync');
            touch("{$dir}/d-called");
            // Download second: its answer is held until the record has committed.
            // Download first: it answers once the command's request is in flight.
            $held = $order === 'check_first' ? 'c-done' : 'c-called';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }

            return PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('gym-posted', 'acc-1', amount: 30, date: '2026-12-02', name: 'GYM', pendingTransactionId: 'gym-pending')],
                removed: $removesPending ? ['gym-pending'] : [],
                nextCursor: 'cursor-race-2',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            );
        });
        $plaid->routeAlways('/transactions/recurring/get', function (RequestInterface $request) use ($dir, $log, $order) {
            self::logLine($log, 'streams');
            touch("{$dir}/c-called");
            // Command first: it answers once the download's request is in flight.
            // Command second: its answer is held until the download has committed.
            $held = $order === 'check_first' ? 'd-called' : 'd-done';
            if (!self::waitForFile("{$dir}/{$held}")) {
                throw new \RuntimeException("never saw {$held}");
            }

            return PlaidResponses::recurringGet([], [PlaidResponses::stream([
                'stream_id' => 'GYM', 'account_id' => 'acc-1', 'description' => 'GYM', 'transaction_ids' => ['gym-1', 'gym-pending'],
            ])]);
        });

        $pids = [];
        try {
            // The pending transaction, stored by a real download in this process.
            $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            $this->assertSame(0, DB::table('failed_jobs')->count(), 'premise: the first download did not fail');
            $this->assertSame(
                ['gym-1' => 0, 'gym-pending' => 1],
                DB::table('plaid_transactions')->whereNull('deleted_at')->orderBy('plaid_transaction_id')->pluck('pending', 'plaid_transaction_id')->map(fn ($p) => (int) $p)->all(),
                'premise: the held transactions, one of them pending'
            );

            // This process's array cache still holds the first job's uniqueness lock.
            Cache::lock('laravel_unique_job:'.\ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob::class.':'.$itemId)->forceRelease();
            $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: the replacing download is queued');
            $phase = 'race';

            $pids = [
                'c' => $this->forkChild($dir, 'c', function () use ($dir) {
                    self::awaitGo($dir, 'c');
                    $exit = Artisan::call('plaid:check-recurring');
                    touch("{$dir}/c-done");

                    return $exit;
                }),
                'd' => $this->forkChild($dir, 'd', function () use ($dir) {
                    self::awaitGo($dir, 'd');
                    $exit = Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
                    touch("{$dir}/d-done");

                    return $exit;
                }),
            ];
            $this->releaseWhenReady($dir, ['c', 'd']);
            $this->waitForChildren($pids);

            foreach (['c', 'd'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: exited 0 (no deadlock, no lock timeout)");
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no deadlock, lock timeout or other failure');
            $this->assertSame(0, DB::table('jobs')->count(), 'the download was taken');
            $this->assertEqualsCanonicalizing(['sync', 'streams'], self::readLines($log), 'one download and one streams request, each ran to its answer ('.$order.')');

            $this->assertSame(1, DB::table('plaid_recurring_streams')->count(), 'premise: the answer was recorded');
            $check = DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->sole();
            $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], 'premise: the check ended ok');
            $this->assertSame(
                [1, $removesPending ? 0 : 1],
                [
                    DB::table('plaid_transactions')->where('plaid_transaction_id', 'gym-posted')->whereNull('deleted_at')->count(),
                    DB::table('plaid_transactions')->where('plaid_transaction_id', 'gym-pending')->whereNull('deleted_at')->count(),
                ],
                'premise: the download stored the posted row, and the pending row is gone only when the page removed it'
            );

            $detail = $this->actingAs($user, 'api')
                ->getJson('/api/clarion-app/plaid-integration/recurring/'.DeterministicId::recurringStream($userId, 'GYM'))
                ->assertOk();
            $this->assertSame(
                [DeterministicId::transaction($userId, 'gym-posted'), DeterministicId::transaction($userId, 'gym-1')],
                array_column($detail->json('data.transactions'), 'id'),
                'the detail lists the posted row exactly once, and not the pending one ('.$order.')'
            );
        } finally {
            touch("{$dir}/c-called");
            touch("{$dir}/c-done");
            touch("{$dir}/d-called");
            touch("{$dir}/d-done");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function when_the_record_commits_first_the_detail_lists_the_posted_row_once(): void
    {
        $this->race('check_first');
    }

    #[Test]
    public function when_the_download_commits_first_the_detail_lists_the_posted_row_once(): void
    {
        $this->race('download_first');
    }

    /**
     * Phase 9 mutation 18: while the pending row still exists beside its
     * posted replacement (the page did not remove it), the posted row is the
     * one listed, once, in either commit order.
     */
    #[Test]
    public function when_the_page_leaves_the_pending_row_in_place_the_detail_still_lists_the_posted_row_once_record_first(): void
    {
        $this->race('check_first', removesPending: false);
    }

    #[Test]
    public function when_the_page_leaves_the_pending_row_in_place_the_detail_still_lists_the_posted_row_once_download_first(): void
    {
        $this->race('download_first', removesPending: false);
    }
}
