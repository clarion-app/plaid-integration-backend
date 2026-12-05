<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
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
 * The detail and the credit limit on the production engine, from the Plaid
 * response to the API: MariaDB hands DECIMAL, DATETIME and MEDIUMTEXT values
 * back as strings, where the fast suite's SQLite gives floats (coordinates)
 * or a text stand-in (the limit). The values are written by a real worker,
 * read back through GET /items and GET /transactions, and a second identical
 * download must leave every row untouched, so nothing is published again.
 */
#[Group('real-db')]
class DetailRoundTripTest extends RealDatabaseTestCase
{
    private const ACCESS_TOKEN = 'access-sandbox-SENTINEL-137';

    protected array $seedTables = ['jobs', 'failed_jobs'];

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

        // Queue tables in this run's throwaway database only.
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
        $secret->access_token = self::ACCESS_TOKEN;
        $secret->save();

        $state = new PlaidItemSyncState();
        $state->plaid_item_id = $item->id;
        $state->user_id = $userId;
        $state->status = PlaidItemSyncState::STATUS_SYNCING_HISTORY;
        $state->detail_backfill = 'done';
        $state->readiness_deadline = Carbon::now()->addMinutes(10);
        $state->save();

        return [$userId, (string) $item->id];
    }

    /** One download through the one enqueue path and a real worker, with the same answers each time. */
    private function download(string $itemId): void
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(added: [
            PlaidResponses::transaction('tx-full', 'acc-card', amount: 4.75, date: '2026-12-01', name: 'Fixture Coffee', detail: PlaidResponses::fullDetail()),
            PlaidResponses::transaction('tx-none', 'acc-card', amount: 9.0, date: '2026-11-30', name: 'Plain Shop'),
        ], nextCursor: 'cursor-1'));
        // JSON number tokens, so PlaidClient's own decoding of a money number
        // after `limit` is what reaches the database.
        $plaid->route('/accounts/get', PlaidResponses::accountsGetWithRawLimits([
            PlaidResponses::account('acc-card', 'Fixture Card', '1111', 'credit', 'credit card', current: 1700.0, available: 3300.0),
            PlaidResponses::account('acc-check', 'Fixture Checking', '2222', 'depository', 'checking', current: 110.0, available: 100.0),
        ], ['acc-card' => '5000.00', 'acc-check' => '250']));

        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId), 'premise: the download is queued');
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);

        $failures = DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all();
        $this->assertSame([], $failures, "the download must not fail on the real engine; failed:\n".implode("\n", $failures));
        $this->assertSame([], $plaid->unscriptedCalls());
    }

    private function owner(string $id): User
    {
        $user = new User();
        $user->forceFill(['id' => $id, 'name' => 'Real DB User', 'email' => $id.'@example.test']);

        return $user;
    }

    #[Test]
    public function the_detail_and_the_limit_round_trip_exactly_and_a_replay_writes_nothing(): void
    {
        $this->assertReady();

        [$userId, $itemId] = $this->linkedItem();
        $this->download($itemId);

        // Stored as the engine holds them.
        $tx = DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-full')->first();
        $this->assertSame('47.608013', $tx->location_lat);
        $this->assertSame('-122.335167', $tx->location_lon);
        $this->assertSame('2026-12-01 10:15:30', $tx->transaction_datetime);
        $this->assertSame('2026-12-01 09:00:00', $tx->authorized_datetime);
        $this->assertIsString($tx->counterparties);
        $this->assertCount(2, json_decode($tx->counterparties, true));
        $limits = DB::table('plaid_accounts')->where('user_id', $userId)->pluck('credit_limit', 'plaid_account_id')->all();
        $this->assertSame(['acc-card' => '5000.0000', 'acc-check' => '250.0000'], $limits);

        // Served.
        $accounts = collect($this->actingAs($this->owner($userId), 'api')
            ->getJson('/api/clarion-app/plaid-integration/items')->assertOk()->json('data.0.accounts'))
            ->keyBy('name');
        $this->assertSame('5000.0000', $accounts['Fixture Card']['credit_limit']);
        $this->assertSame(34, $accounts['Fixture Card']['credit_utilization']);
        $this->assertNull($accounts['Fixture Checking']['credit_limit'], 'an overdraft limit is stored but not shown');
        $this->assertNull($accounts['Fixture Checking']['credit_utilization']);

        $rows = collect($this->actingAs($this->owner($userId), 'api')
            ->getJson('/api/clarion-app/plaid-integration/transactions')->assertOk()->json('data'))
            ->keyBy('name');
        $full = $rows['Fixture Coffee'];
        $this->assertSame('47.608013', $full['location']['lat']);
        $this->assertSame('-122.335167', $full['location']['lon']);
        $this->assertSame('2026-12-01T10:15:30Z', $full['transaction_datetime']);
        $this->assertSame('2026-12-01T09:00:00Z', $full['authorized_datetime']);
        $this->assertSame(['Fixture Coffee', 'Fixture Pay'], array_column($full['counterparties'], 'name'));
        $this->assertSame(['name', 'type', 'website', 'entity_id', 'confidence_level'], array_keys($full['counterparties'][0]));
        $none = $rows['Plain Shop'];
        $this->assertNull($none['location']['lat']);
        $this->assertNull($none['transaction_datetime']);
        $this->assertSame([], $none['counterparties']);

        // A second, identical download changes nothing on the real engine.
        $writes = [];
        PlaidTransaction::updated(function (PlaidTransaction $t) use (&$writes) {
            $writes[] = 'transaction '.$t->plaid_transaction_id.' '.json_encode($t->getChanges());
        });
        PlaidAccount::updated(function (PlaidAccount $a) use (&$writes) {
            $writes[] = 'account '.$a->plaid_account_id.' '.json_encode($a->getChanges());
        });
        $this->travel(1)->minutes();
        $this->download($itemId);

        $this->assertSame([], $writes, 'an unchanged download writes, and so publishes, nothing');
    }
}
