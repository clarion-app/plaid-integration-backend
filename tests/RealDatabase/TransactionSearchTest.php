<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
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
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * T059 — GET /transactions on the production engine (FR-016, FR-033, SC-005):
 *
 * - `q` is case-insensitive on the real collation, and `%`/`_` are literal;
 * - over-length institution text written by the real sync path (the queued
 *   SyncPlaidItemJob on a real worker, TransactionSyncer inside it) is stored
 *   cut, not refused by strict MariaDB;
 * - with about 30,000 rows across 10 accounts for one user (5,000 for
 *   another), the first page of each filter, and of all combined, returns in
 *   under 2 s. The timings are written to STDERR for the Progress Log.
 *
 * The API is called over the package's real route as an authenticated user
 * (the session guard holds an unsaved User with the row owner's id; the
 * throwaway database has no users table).
 */
#[Group('real-db')]
class TransactionSearchTest extends RealDatabaseTestCase
{
    private const SC005_SECONDS = 2.0;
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

    // ---------------------------------------------------------------------
    // helpers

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
        $state->readiness_deadline = Carbon::now()->addMinutes(10);
        $state->save();

        return [$userId, (string) $item->id];
    }

    /** One download through the one enqueue path and a real worker. */
    private function syncThroughTheJob(string $itemId, array $transactions): void
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(
            added: $transactions, nextCursor: 'cursor-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'
        ));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]));

        $this->assertSame(SyncDispatcher::QUEUED, $this->app->make(SyncDispatcher::class)->request($itemId));
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);

        $failures = DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all();
        $this->assertSame([], $failures, "the download must not fail on the real engine; failed:\n".implode("\n", $failures));
        $this->assertSame(0, DB::table('jobs')->count(), 'premise: the worker took the job');
    }

    private function userWithId(string $id): User
    {
        $user = new User();
        $user->forceFill(['id' => $id, 'name' => 'Real DB User', 'email' => $id.'@example.test']);

        return $user;
    }

    private function list(string $userId, array $query): TestResponse
    {
        return $this->actingAs($this->userWithId($userId), 'api')
            ->getJson('/api/clarion-app/plaid-integration/transactions?'.http_build_query($query));
    }

    /** @return list<string> the Plaid ids of the returned rows, sorted */
    private function plaidIds(TestResponse $response, string $userId): array
    {
        $byUuid = PlaidTransaction::where('user_id', $userId)->pluck('plaid_transaction_id', 'id')->all();
        $out = [];
        foreach ((array) $response->json('data') as $row) {
            $out[] = $byUuid[$row['id']] ?? 'foreign:'.$row['id'];
        }
        sort($out);

        return $out;
    }

    // ---------------------------------------------------------------------
    // FR-016 on the real collation

    #[Test]
    public function q_is_case_insensitive_on_the_real_collation_and_wildcards_are_literal(): void
    {
        $this->assertReady();

        [$userId, $itemId] = $this->linkedItem();
        $this->syncThroughTheJob($itemId, [
            PlaidResponses::transaction('c-star', 'acc-1', name: 'STARBUCKS STORE 00123', merchantName: 'Starbucks'),
            PlaidResponses::transaction('c-cafe', 'acc-1', name: 'Café Lumière', merchantName: 'CAFÉ LUMIÈRE PARIS'),
            PlaidResponses::transaction('c-other', 'acc-1', name: 'Corner Market', merchantName: null),
            PlaidResponses::transaction('c-pct', 'acc-1', name: 'Save 50% Outlet', merchantName: null),
            PlaidResponses::transaction('c-500', 'acc-1', name: 'Save 500 Outlet', merchantName: null),
            PlaidResponses::transaction('c-underscore', 'acc-1', name: 'a_b Supplies', merchantName: null),
            PlaidResponses::transaction('c-axb', 'acc-1', name: 'axb Supplies', merchantName: null),
        ]);

        $cases = [
            'starbucks' => ['c-star'],
            'STARBUCKS' => ['c-star'],
            'StarBucks' => ['c-star'],
            'café'      => ['c-cafe'],
            'CAFÉ'      => ['c-cafe'],
            'lumière'   => ['c-cafe'],
            'paris'     => ['c-cafe'],
            '50%'       => ['c-pct'],
            'a_b'       => ['c-underscore'],
        ];

        foreach ($cases as $q => $expected) {
            $response = $this->list($userId, ['q' => $q])->assertOk();
            $this->assertSame($expected, $this->plaidIds($response, $userId), "q={$q} on MariaDB");
            $this->assertSame(count($expected), $response->json('meta.total'), "q={$q} meta.total");
        }
    }

    // ---------------------------------------------------------------------
    // FR-033 through the real sync path

    #[Test]
    public function over_length_name_and_merchant_from_the_sync_are_stored_cut_not_refused(): void
    {
        $this->assertReady();

        $sqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        $this->assertStringContainsString('STRICT_TRANS_TABLES', $sqlMode, 'premise: strict mode refuses over-long writes');

        // 600 characters with 4-byte code points; 300 characters of accented text.
        $name = mb_substr(str_repeat('Café 😀 ', 100), 0, 600);
        $merchant = mb_substr(str_repeat('Ünïcödé ', 40), 0, 300);
        $this->assertSame(600, mb_strlen($name));
        $this->assertSame(300, mb_strlen($merchant));

        [$userId, $itemId] = $this->linkedItem();
        $this->syncThroughTheJob($itemId, [
            PlaidResponses::transaction('tx-long', 'acc-1', name: $name, merchantName: $merchant),
        ]);

        $raw = DB::table('plaid_transactions')->where('user_id', $userId)->where('plaid_transaction_id', 'tx-long')->first();
        $this->assertNotNull($raw, 'the row is stored, not refused (FR-033)');
        $this->assertSame(mb_substr($name, 0, 512), $raw->name, 'name is cut to 512 characters');
        $this->assertSame(mb_substr($merchant, 0, 255), $raw->merchant_name, 'merchant_name is cut to 255 characters');
        $this->assertTrue(mb_check_encoding($raw->name, 'UTF-8'), 'no code point is split');

        // And it is shown.
        $response = $this->list($userId, [])->assertOk();
        $this->assertSame(mb_substr($name, 0, 512), $response->json('data.0.name'));
        $this->assertSame(mb_substr($merchant, 0, 255), $response->json('data.0.merchant_name'));
    }

    // ---------------------------------------------------------------------
    // SC-005

    /** Spread across the seeded rows; null is a row with no recorded channel. */
    private const CHANNELS = ['online', 'in_store', 'other', null];

    private const MERCHANTS = [
        'Starbucks Coffee', 'Blue Bottle', 'Whole Foods Market', 'Shell Oil', 'Amazon Marketplace',
        'Netflix', 'Uber Trip', 'Lyft Ride', 'Payroll Deposit', 'Rent Payment',
        'Trader Joes', 'Home Depot', 'Target Store', 'Costco Wholesale', 'Chipotle',
        'Delta Air Lines', 'Spotify', 'Apple Store', 'CVS Pharmacy', 'Walgreens',
    ];

    /**
     * Seed $count rows across $accounts accounts of one link for $userId,
     * straight into the tables (bulk insert; the write path is covered above).
     *
     * @return array{accounts: list<string>, rows: list<array>}
     */
    private function seedVolume(string $userId, int $count, int $accounts): array
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $itemId = (string) Str::uuid();
        DB::table('plaid_items')->insert([
            'id' => $itemId, 'user_id' => $userId, 'plaid_item_id' => 'item-volume-'.substr($userId, 0, 8),
            'institution_id' => 'ins_volume', 'institution_name' => 'Volume Bank', 'key_fingerprint' => str_repeat('a', 64),
            'disconnected_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $accountIds = [];
        for ($a = 0; $a < $accounts; $a++) {
            $accountId = DeterministicId::account($userId, "vol-acc-{$a}");
            $accountIds[] = $accountId;
            DB::table('plaid_accounts')->insert([
                'id' => $accountId, 'user_id' => $userId, 'plaid_item_id' => $itemId, 'plaid_account_id' => "vol-acc-{$a}",
                'name' => "Volume Account {$a}", 'official_name' => null, 'mask' => sprintf('%04d', $a), 'type' => 'depository',
                'subtype' => 'checking', 'currency_code' => 'USD', 'currency_is_official' => true,
                'current_balance' => '100.0000', 'available_balance' => '100.0000', 'balance_updated_at' => $now,
                'closed_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $start = Carbon::parse('2023-01-01');
        $rows = [];
        $batch = [];
        for ($i = 0; $i < $count; $i++) {
            $merchant = self::MERCHANTS[$i % count(self::MERCHANTS)];
            $cents = ($i * 7919) % 50000;
            $negative = $i % 5 === 0;
            $amount = ($negative ? '-' : '').intdiv($cents, 100).'.'.sprintf('%02d', $cents % 100).'00';
            $row = [
                'id'                     => DeterministicId::transaction($userId, "vol-tx-{$i}"),
                'user_id'                => $userId,
                'plaid_account_id'       => $accountIds[$i % $accounts],
                'plaid_transaction_id'   => "vol-tx-{$i}",
                'pending_transaction_id' => null,
                'date'                   => $start->copy()->addDays(($i * 37) % 1200)->toDateString(),
                'authorized_date'        => null,
                'name'                   => strtoupper($merchant).' #'.($i % 997),
                'merchant_name'          => $i % 3 === 0 ? null : $merchant,
                'amount'                 => $amount,
                'currency_code'          => 'USD',
                'currency_is_official'   => true,
                'category_primary'       => 'GENERAL_MERCHANDISE',
                'category_detailed'      => 'GENERAL_MERCHANDISE_OTHER_GENERAL_MERCHANDISE',
                'pending'                => false,
                'payment_channel'        => self::CHANNELS[intdiv($i, 7) % 4],
                'created_at'             => $now,
                'updated_at'             => $now,
            ];
            $rows[] = ['id' => $row['id'], 'account' => $row['plaid_account_id'], 'date' => $row['date'],
                'name' => $row['name'], 'merchant' => $row['merchant_name'], 'cents' => $cents,
                'channel' => $row['payment_channel']];
            $batch[] = $row;
            if (count($batch) === 1000) {
                DB::table('plaid_transactions')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('plaid_transactions')->insert($batch);
        }

        return ['accounts' => $accountIds, 'rows' => $rows];
    }

    /** The filter applied in PHP to the generated rows (dates inclusive, |amount| bounds in cents, q case-insensitive). */
    private static function expected(array $rows, array $f): array
    {
        return array_values(array_filter($rows, function (array $r) use ($f) {
            if (isset($f['account_id']) && $r['account'] !== $f['account_id']) {
                return false;
            }
            if (isset($f['from']) && $r['date'] < $f['from']) {
                return false;
            }
            if (isset($f['to']) && $r['date'] > $f['to']) {
                return false;
            }
            if (isset($f['min_amount']) && $r['cents'] < (int) round(((float) $f['min_amount']) * 100)) {
                return false;
            }
            if (isset($f['max_amount']) && $r['cents'] > (int) round(((float) $f['max_amount']) * 100)) {
                return false;
            }
            if (isset($f['payment_channel']) && $r['channel'] !== $f['payment_channel']) {
                return false;
            }
            if (isset($f['q'])) {
                $inName = stripos($r['name'], $f['q']) !== false;
                $inMerchant = $r['merchant'] !== null && stripos($r['merchant'], $f['q']) !== false;
                if (!$inName && !$inMerchant) {
                    return false;
                }
            }

            return true;
        }));
    }

    #[Test]
    public function the_first_page_of_every_filter_returns_in_under_two_seconds_at_30k_rows(): void
    {
        $this->assertReady();

        $a = (string) Str::uuid();
        $b = (string) Str::uuid();

        $seedStart = microtime(true);
        $volumeA = $this->seedVolume($a, 30000, 10);
        $this->seedVolume($b, 5000, 2);
        $seedSeconds = microtime(true) - $seedStart;
        $this->assertSame(35000, DB::table('plaid_transactions')->count(), 'premise: 35,000 rows seeded');

        $filters = [
            'none'       => [],
            'account_id' => ['account_id' => $volumeA['accounts'][3]],
            'from/to'    => ['from' => '2024-01-01', 'to' => '2024-12-31'],
            'min/max'    => ['min_amount' => '20', 'max_amount' => '50'],
            'q'          => ['q' => 'coffee'],
            'combined'   => [
                'account_id' => $volumeA['accounts'][0],
                'from'       => '2023-06-01',
                'to'         => '2025-06-01',
                'min_amount' => '10',
                'max_amount' => '200',
                'q'          => 'COFFEE',
            ],
        ];

        // Measure every first page, report the timings, then check them.
        $timings = [];
        $responses = [];
        foreach ($filters as $label => $query) {
            $started = microtime(true);
            $responses[$label] = $this->list($a, $query);
            $timings[$label] = microtime(true) - $started;
        }

        $report = sprintf("\n[SC-005] seeded 35,000 rows in %.1f s; first page:", $seedSeconds);
        foreach ($timings as $label => $seconds) {
            $report .= sprintf(' %s=%.0f ms;', $label, $seconds * 1000);
        }
        fwrite(STDERR, $report."\n");

        foreach ($filters as $label => $query) {
            $expected = self::expected($volumeA['rows'], $query);
            $this->assertNotSame([], $expected, "premise: the {$label} filter matches some rows");

            $response = $responses[$label];
            $response->assertOk();
            $this->assertSame(count($expected), $response->json('meta.total'), "{$label}: meta.total is the number of matching rows");

            $page = (array) $response->json('data');
            $this->assertCount(min(50, count($expected)), $page, "{$label}: the first page is full");
            $expectedIds = array_flip(array_column($expected, 'id'));
            $previousDate = null;
            foreach ($page as $row) {
                $this->assertArrayHasKey($row['id'], $expectedIds, "{$label}: every returned row matches the filter");
                if ($previousDate !== null) {
                    $this->assertLessThanOrEqual($previousDate, $row['date'], "{$label}: newest first");
                }
                $previousDate = $row['date'];
            }

            $this->assertLessThan(self::SC005_SECONDS, $timings[$label], sprintf('%s: first page in %.3f s (SC-005: under 2 s)', $label, $timings[$label]));
        }
    }

    #[Test]
    public function the_payment_channel_filter_returns_the_first_page_in_under_two_seconds_at_30k_rows(): void
    {
        $this->assertReady();

        $a = (string) Str::uuid();
        $b = (string) Str::uuid();

        $volumeA = $this->seedVolume($a, 30000, 10);
        $this->seedVolume($b, 5000, 2);
        $this->assertSame(35000, DB::table('plaid_transactions')->count(), 'premise: 35,000 rows seeded');
        $this->assertGreaterThan(0, DB::table('plaid_transactions')->where('user_id', $a)->whereNull('payment_channel')->count(), 'premise: some rows have no channel');

        $filters = [
            'online'             => ['payment_channel' => 'online'],
            'in_store'           => ['payment_channel' => 'in_store'],
            'other'              => ['payment_channel' => 'other'],
            'channel+account+month' => [
                'payment_channel' => 'online',
                'account_id'      => $volumeA['accounts'][2],
                'from'            => '2024-03-01',
                'to'              => '2024-03-31',
            ],
            'channel+everything' => [
                'payment_channel' => 'in_store',
                'account_id'      => $volumeA['accounts'][0],
                'from'            => '2023-06-01',
                'to'              => '2025-06-01',
                'min_amount'      => '10',
                'max_amount'      => '200',
                'q'               => 'COFFEE',
            ],
        ];

        $timings = [];
        $responses = [];
        foreach ($filters as $label => $query) {
            $started = microtime(true);
            $responses[$label] = $this->list($a, $query);
            $timings[$label] = microtime(true) - $started;
        }

        $report = "\n[SC-006] first page:";
        foreach ($timings as $label => $seconds) {
            $report .= sprintf(' %s=%.0f ms;', $label, $seconds * 1000);
        }
        fwrite(STDERR, $report."\n");

        $explain = DB::select(
            'EXPLAIN SELECT * FROM plaid_transactions WHERE user_id = ? AND payment_channel = ? AND plaid_account_id = ? AND date >= ? AND date <= ? AND deleted_at IS NULL ORDER BY date DESC LIMIT 50',
            [$a, 'online', $volumeA['accounts'][2], '2024-03-01', '2024-03-31']
        );
        fwrite(STDERR, '[SC-006] EXPLAIN: '.json_encode(array_map(fn ($r) => ['key' => $r->key, 'possible_keys' => $r->possible_keys, 'rows' => $r->rows, 'Extra' => $r->Extra], $explain))."\n");

        foreach ($filters as $label => $query) {
            $expected = self::expected($volumeA['rows'], $query);
            $this->assertNotSame([], $expected, "premise: the {$label} filter matches some rows");

            $response = $responses[$label];
            $response->assertOk();
            $this->assertSame(count($expected), $response->json('meta.total'), "{$label}: meta.total is the number of matching rows");

            $page = (array) $response->json('data');
            $this->assertCount(min(50, count($expected)), $page, "{$label}: the first page is full");
            $expectedIds = array_flip(array_column($expected, 'id'));
            foreach ($page as $row) {
                $this->assertArrayHasKey($row['id'], $expectedIds, "{$label}: every returned row matches the filter");
                $this->assertSame($query['payment_channel'], $row['payment_channel'], "{$label}: only that channel");
            }

            $this->assertLessThan(self::SC005_SECONDS, $timings[$label], sprintf('%s: first page in %.3f s (SC-006: under 2 s)', $label, $timings[$label]));
        }

        // Another user's rows never leak in, and rows with no channel never match.
        $other = $this->list($b, ['payment_channel' => 'online'])->assertOk();
        $this->assertSame(
            DB::table('plaid_transactions')->where('user_id', $b)->where('payment_channel', 'online')->count(),
            $other->json('meta.total')
        );
    }
}
