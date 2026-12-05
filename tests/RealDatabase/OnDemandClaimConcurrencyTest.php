<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 142 T028, fetch half (research R7, G6, SC-004, FR-017, FR-030): ten
 * simultaneous POST /items/{id}/bank-fetch requests, five with each of two
 * bearer tokens of the same owner (two open screens), reach Plaid once.
 *
 * Ten child processes, each on its own real connection, wait at a barrier and
 * then send the request through the HTTP kernel. The two bearer tokens are
 * real: the `api` guard here is a request guard that maps the Authorization
 * header to the owner, so each child is authenticated the way a screen is, not
 * through actingAs(). Billed calls are counted at the transport, in a file
 * every process appends to.
 *
 * Phase 2: once the fetch has ended (the sweep and a real worker run its five
 * checks, minute by minute), ten more requests at a barrier inside the minimum
 * interval make no call and all answer 409 too_soon.
 */
#[Group('real-db')]
class OnDemandClaimConcurrencyTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const TOKENS = ['screen-one-token-0001', 'screen-two-token-0002'];

    protected array $seedTables = [
        'plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos', 'jobs', 'failed_jobs', 'cache', 'cache_locks',
    ];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Two screens of one owner: a request guard over the bearer token. It
        // is set here, after the base class's session guard: Testbench runs
        // defineEnvironment() first, so a value set there is overwritten.
        $app['config']->set('auth.guards.api', ['driver' => 'plaid-two-screens', 'provider' => 'users']);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // The shared database cache and queue, as on a node with several workers.
        $app['config']->set('cache.default', 'database');
        $app['config']->set('cache.stores.database', [
            'driver' => 'database', 'connection' => null, 'table' => 'cache', 'lock_connection' => null, 'lock_table' => 'cache_locks',
        ]);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 600, 'after_commit' => false,
        ]);
        $app['config']->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Auth::viaRequest('plaid-two-screens', function (Request $request) {
            $token = $request->bearerToken();
            if (!in_array($token, self::TOKENS, true) || $this->userId === '') {
                return null;
            }
            $user = new User();
            $user->forceFill(['id' => $this->userId, 'name' => 'Real DB User', 'email' => $this->userId.'@example.test']);

            return $user;
        });

        $this->createSupportTables();
    }

    private function createSupportTables(): void
    {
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
    }

    /**
     * Ten children at a barrier, five per token, each sending one POST.
     *
     * @return list<array{status: int, error: ?string}>
     */
    private function tenRequestsAtOnce(string $itemId, string $label): array
    {
        $dir = $this->tempDir('plaid-fetch-'.$label);
        $roles = [];
        $pids = [];
        try {
            for ($n = 0; $n < 10; $n++) {
                $role = "r{$n}";
                $roles[] = $role;
                $token = self::TOKENS[$n % 2];
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $token, $itemId) {
                    self::awaitGo($dir, $role);
                    $response = $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
                        ->postJson('/api/clarion-app/plaid-integration/items/'.$itemId.'/bank-fetch');

                    return ['status' => $response->status(), 'error' => $response->json('error')];
                });
            }
            $this->releaseWhenReady($dir, $roles);
            $this->waitForChildren($pids);

            $results = [];
            foreach ($roles as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $results[] = $result['value'];
            }

            return $results;
        } finally {
            $this->removeDir($dir);
        }
    }

    /** Run the every-minute sweep and a real worker until the fetch has ended. */
    private function runChecksToTheEnd(Carbon $acceptedAt): void
    {
        for ($minute = 1; $minute <= 17; $minute++) {
            $this->travelTo($acceptedAt->copy()->addMinutes($minute));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            for ($i = 0; $i < 5 && DB::table('jobs')->count() > 0; $i++) {
                Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
            }
        }
        $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no queued job failed');
    }

    #[Test]
    public function ten_simultaneous_requests_from_two_screens_make_one_call_and_then_ten_more_inside_the_interval_make_none(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }

        $this->ownerWithKeys();
        $itemId = $this->makeLink('a', 'ins_a');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);

        $dir = $this->tempDir('plaid-fetch-calls');
        $log = "{$dir}/calls.log";
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/transactions/refresh', function (RequestInterface $request) use ($log) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            self::logLine($log, 'refresh|'.($body['access_token'] ?? ''));
            usleep(250_000); // long enough for every other request to reach the claim

            return PlaidResponses::transactionsRefresh();
        });
        $plaid->routeAlways('/transactions/sync', fn () => PlaidResponses::syncPage(nextCursor: 'cursor-quiet'));
        $plaid->routeAlways('/accounts/get', fn () => PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]));

        try {
            // ---- phase 1: ten at a barrier, five per token
            $first = $this->tenRequestsAtOnce($itemId, 'one');

            $statuses = array_count_values(array_column($first, 'status'));
            $this->assertSame(1, $statuses[202] ?? 0, 'exactly one request is accepted: '.json_encode($first));
            $this->assertSame(9, $statuses[409] ?? 0, 'the other nine are refused: '.json_encode($first));
            foreach ($first as $result) {
                if ($result['status'] === 409) {
                    $this->assertSame('in_progress', $result['error'], 'the refusals are in_progress');
                }
            }
            $this->assertSame(['refresh|'.self::SECRET_PREFIX.'a'], self::readLines($log), 'exactly one /transactions/refresh reached the transport');
            $this->assertSame(1, DB::table('plaid_bank_fetches')->count(), 'one fetch row');
            $row = DB::table('plaid_bank_fetches')->where('plaid_item_id', $itemId)->sole();
            $this->assertSame('following_up', $row->state);
            $this->assertNotNull($row->accepted_at);

            // ---- the fetch ends: the sweep and a worker run its five checks
            $this->runChecksToTheEnd(Carbon::parse($row->accepted_at));
            $row = DB::table('plaid_bank_fetches')->where('plaid_item_id', $itemId)->sole();
            $this->assertSame('ended', $row->state, 'premise: the fetch ended');
            $this->assertSame('nothing_new', $row->outcome);

            // ---- phase 2: ten more inside the 30 minute interval
            $this->travelTo(Carbon::parse($row->requested_at)->addMinutes(25));
            $second = $this->tenRequestsAtOnce($itemId, 'two');

            foreach ($second as $result) {
                $this->assertSame(409, $result['status'], 'inside the interval every request is refused: '.json_encode($second));
                $this->assertSame('too_soon', $result['error']);
            }
            $this->assertSame(['refresh|'.self::SECRET_PREFIX.'a'], self::readLines($log), 'still one call in all');
            $this->assertSame(
                Carbon::parse($row->requested_at)->toDateTimeString(),
                Carbon::parse(DB::table('plaid_bank_fetches')->where('plaid_item_id', $itemId)->value('requested_at'))->toDateTimeString(),
                'refused requests do not move requested_at'
            );
        } finally {
            $this->removeDir($dir);
        }
    }
}
