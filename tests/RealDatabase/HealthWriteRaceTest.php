<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\FileRecordingMultiChain;

/**
 * A health answer that arrives after the user removed the link must write
 * nothing, and what peers last hear about the link is that it is
 * disconnected. Three processes on three real connections work one link:
 *
 * - the health command, whose /item/get answer is held until the removal has
 *   finished (it claimed the link first, so it is the late writer);
 * - a queued download, which runs while the health call is in flight;
 * - the real DELETE /items/{id} request followed by the queued removal job.
 *
 * Row locks are no-ops on SQLite, so the guarantee needs MariaDB.
 */
#[Group('real-db')]
class HealthWriteRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    protected array $seedTables = ['plaid_institutions', 'plaid_item_health_polls', 'plaid_institution_polls', 'jobs', 'failed_jobs'];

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

    private function workOnce(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
    }

    private function waitForFile(string $path, float $seconds = 40.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (!is_file($path) && microtime(true) < $deadline) {
            usleep(10_000);
        }

        return is_file($path);
    }

    #[Test]
    public function a_health_answer_that_arrives_after_the_removal_writes_nothing_and_the_last_payload_says_disconnected(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }

        $userId = $this->ownerWithKeys();
        $itemId = $this->makeLink('race', 'ins_a');
        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: a download is queued');

        $dir = $this->tempDir('plaid-health-race');
        $spy = new FileRecordingMultiChain("{$dir}/published.log");
        $this->app->singleton('multichain', fn () => $spy);
        \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);

        $plaid = $this->scriptCountingPlaid("{$dir}/calls.log", function () use ($dir) {
            touch("{$dir}/health-called");
            $this->waitForFile("{$dir}/removal-finished");

            return PlaidResponses::itemGet('2027-03-01T00:00:00Z', '2026-12-05T08:00:00Z', null, 'ins_a');
        });
        $plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-race-new', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'));
        $plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet([PlaidResponses::account('acc-race')]));
        $plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());

        $user = new User();
        $user->forceFill(['id' => $userId, 'name' => 'Real DB User', 'email' => $userId.'@example.test']);

        try {
            $pids = [
                'health' => $this->forkChild($dir, 'health', function () use ($dir) {
                    self::awaitGo($dir, 'health');

                    return Artisan::call('plaid:check-health');
                }),
                'sync' => $this->forkChild($dir, 'sync', function () use ($dir) {
                    self::awaitGo($dir, 'sync');
                    $this->waitForFile("{$dir}/health-called");
                    $this->workOnce();
                    touch("{$dir}/sync-done");

                    return true;
                }),
                'remove' => $this->forkChild($dir, 'remove', function () use ($dir, $user, $itemId) {
                    self::awaitGo($dir, 'remove');
                    $this->waitForFile("{$dir}/health-called");
                    $this->waitForFile("{$dir}/sync-done");
                    $response = $this->actingAs($user, 'api')
                        ->deleteJson('/api/clarion-app/plaid-integration/items/'.$itemId.'?keep_data=true');
                    $this->workOnce();
                    touch("{$dir}/removal-finished");

                    return $response->getStatusCode();
                }),
            ];
            $this->releaseWhenReady($dir, ['health', 'sync', 'remove']);
            $this->waitForChildren($pids);

            $results = [];
            foreach (['health', 'sync', 'remove'] as $role) {
                $results[$role] = $this->childResult($dir, $role);
                $this->assertIsArray($results[$role], "{$role} finished and reported");
                $this->assertTrue($results[$role]['ok'], "{$role}: ".($results[$role]['error'] ?? ''));
            }
            $publishes = $spy->allPublishes();
            $calls = self::readLines("{$dir}/calls.log");
        } finally {
            $this->removeDir($dir);
        }

        $this->assertSame(0, $results['health']['value'], 'the command succeeded');
        $this->assertSame(202, $results['remove']['value'], 'the real DELETE accepted the removal');
        $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no job failed');
        $this->assertContains('item|'.self::SECRET_PREFIX.'race', $calls, 'premise: the health call was made');

        $state = PlaidItemSyncState::withTrashed()->where('plaid_item_id', $itemId)->sole();
        $this->assertSame('disconnected', $state->status, 'the removal finished');
        $this->assertSame('cursor-race-new', $state->cursor, 'the download\'s writes are unaffected');

        $item = PlaidItem::withTrashed()->findOrFail($itemId);
        $this->assertNotNull($item->disconnected_at, 'the row keeps disconnected_at');
        foreach (['consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at', 'health_checked_at', 'health_problem'] as $column) {
            $this->assertNull($item->$column, "{$column}: no health value was written after the removal committed");
        }
        $this->assertNotNull(PlaidItemHealthPoll::where('plaid_item_id', $itemId)->first(), 'the link was claimed');

        $itemPayloads = array_values(array_filter(
            $publishes,
            fn (array $p) => $p['stream'] === 'plaid_items' && ($p['entry']['tableData']['id'] ?? null) === $itemId
        ));
        $this->assertNotSame([], $itemPayloads, 'premise: the item was published');
        $last = end($itemPayloads)['entry']['tableData'];
        $this->assertNotNull($last['disconnected_at'], 'the last payload for the item says it is disconnected');
        foreach ($itemPayloads as $payload) {
            // A new link's first payload has only the columns it set; later ones have every column.
            $data = $payload['entry']['tableData'];
            $this->assertTrue(!array_key_exists('health_checked_at', $data) || $data['health_checked_at'] === null, 'no payload carries a health write');
        }
    }
}
