<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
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
 * FR-006 and FR-007 on the production engine (research R13, CLAUDE.md length
 * rule): a download whose detail values are far longer than their columns,
 * with multibyte characters at every cut point, stores every transaction.
 * SQLite never enforces a length; strict MariaDB refuses an over-long write,
 * so only a real worker running the queued download against it proves the
 * cut. Plaid is scripted at the HTTP transport; the job is the real
 * SyncPlaidItemJob taken off the database queue by `queue:work --once`.
 */
#[Group('real-db')]
class TransactionDetailLengthTest extends RealDatabaseTestCase
{
    private const SECRET_ACCESS_TOKEN = 'access-sandbox-SENTINEL-137';

    /** column => [bound in characters, Plaid-shaped path of the source value]. */
    private const TEXT_COLUMNS = [
        'merchant_website'         => [255, ['website']],
        'check_number'             => [64, ['check_number']],
        'account_owner'            => [255, ['account_owner']],
        'original_description'     => [512, ['original_description']],
        'location_address'         => [255, ['location', 'address']],
        'location_city'            => [128, ['location', 'city']],
        'location_region'          => [128, ['location', 'region']],
        'location_postal_code'     => [32, ['location', 'postal_code']],
        'location_country'         => [32, ['location', 'country']],
        'location_store_number'    => [64, ['location', 'store_number']],
        'payment_reference_number' => [128, ['payment_meta', 'reference_number']],
        'payment_ppd_id'           => [128, ['payment_meta', 'ppd_id']],
        'payment_payee'            => [255, ['payment_meta', 'payee']],
        'payment_payer'            => [255, ['payment_meta', 'payer']],
        'payment_by_order_of'      => [255, ['payment_meta', 'by_order_of']],
        'payment_method'           => [64, ['payment_meta', 'payment_method']],
        'payment_processor'        => [128, ['payment_meta', 'payment_processor']],
        'payment_reason'           => [255, ['payment_meta', 'reason']],
    ];

    protected array $seedTables = ['jobs', 'failed_jobs'];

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

    /** One text value of 3x the bound whose cut point lands inside a run of four-byte characters. */
    private static function overLong(int $bound): string
    {
        return str_repeat('a', $bound - 3).str_repeat("\u{1F375}", $bound * 2);
    }

    private static function expectedCut(int $bound): string
    {
        return str_repeat('a', $bound - 3).str_repeat("\u{1F375}", 3);
    }

    private function hostileEntry(): array
    {
        $detail = [
            'payment_channel'           => 'in store',
            'merchant_entity_id'        => str_repeat('e', 300),
            'datetime'                  => 'noon-ish',
            'authorized_datetime'       => '2026-12-04',
            'logo_url'                  => 'https://logos.example/'.str_repeat('a', 600),
            'personal_finance_category_icon_url' => 'https://icons.example/'.str_repeat('a', 600),
            'personal_finance_category' => ['primary' => 'FOOD_AND_DRINK', 'detailed' => 'FOOD_AND_DRINK_COFFEE', 'confidence_level' => 'HIGH'],
            'location'                  => ['lat' => 95.5, 'lon' => 10.5],
            'payment_meta'              => [],
            'counterparties'            => [],
        ];
        foreach (self::TEXT_COLUMNS as [$bound, $path]) {
            if (count($path) === 1) {
                $detail[$path[0]] = self::overLong($bound);
            } else {
                $detail[$path[0]][$path[1]] = self::overLong($bound);
            }
        }
        for ($i = 1; $i <= 25; $i++) {
            $detail['counterparties'][] = [
                'name'             => str_repeat('n', 252).str_repeat("\u{1F375}", 2000),
                'type'             => str_repeat("\u{1F375}", 200),
                'website'          => str_repeat("\u{1F375}", 2000),
                'logo_url'         => 'https://logos.example/'.str_repeat('a', 600),
                'entity_id'        => str_repeat('e', 2000),
                'confidence_level' => 'HIGH',
            ];
        }

        return PlaidResponses::transaction('tx-hostile', 'acc-1', detail: $detail);
    }

    #[Test]
    public function over_long_multibyte_detail_is_cut_and_every_transaction_is_stored_on_strict_mariadb(): void
    {
        $this->assertReady();
        $mode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode, 'premise: the engine refuses over-long writes');

        [$userId, $itemId] = $this->linkedItem();
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->route('/transactions/sync', PlaidResponses::syncPage(added: [
            PlaidResponses::transaction('tx-before', 'acc-1', detail: ['website' => 'before.example']),
            $this->hostileEntry(),
            PlaidResponses::transaction('tx-after', 'acc-1', detail: ['website' => 'after.example']),
        ]));
        $plaid->route('/accounts/get', PlaidResponses::accountsGet($this->accounts()));

        $this->app->make(SyncDispatcher::class)->request($itemId);
        $this->workOnce();

        $this->assertSame([], $this->failures(), 'the job does not fail');
        $this->assertSame(3, DB::table('plaid_transactions')->where('user_id', $userId)->count(), 'every transaction is stored');
        $this->assertSame('before.example', DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-before')->value('merchant_website'));
        $this->assertSame('after.example', DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-after')->value('merchant_website'));

        $row = (array) DB::table('plaid_transactions')->where('plaid_transaction_id', 'tx-hostile')->first();
        foreach (self::TEXT_COLUMNS as $column => [$bound]) {
            $value = (string) $row[$column];
            $this->assertTrue(mb_check_encoding($value, 'UTF-8'), "{$column} holds valid UTF-8");
            $this->assertSame($bound, mb_strlen($value), "{$column} is cut to exactly {$bound} characters");
            $this->assertSame(self::expectedCut($bound), $value, "{$column} is the cut of the supplied value");
            $this->assertSame($bound, (int) DB::selectOne("SELECT CHAR_LENGTH({$column}) AS n FROM plaid_transactions WHERE plaid_transaction_id = 'tx-hostile'")->n,
                "the engine counts {$bound} characters in {$column}");
        }

        $this->assertSame('in_store', $row['payment_channel']);
        $this->assertSame('HIGH', $row['category_confidence']);
        $this->assertNull($row['merchant_entity_id'], 'an over-long identity is null, not cut');
        $this->assertNull($row['logo_url'], 'an over-long address is null');
        $this->assertNull($row['category_icon_url']);
        $this->assertNull($row['transaction_datetime'], 'a malformed time is null');
        $this->assertNull($row['authorized_datetime'], 'a date-only time is null, never midnight');
        $this->assertNull($row['location_lat'], 'an out-of-range pair is null');
        $this->assertNull($row['location_lon']);

        $stored = (string) $row['counterparties'];
        $this->assertTrue(mb_check_encoding($stored, 'UTF-8'));
        $counterparties = json_decode($stored, true);
        $this->assertIsArray($counterparties, 'the stored counterparties are valid JSON');
        $this->assertCount(10, $counterparties, 'at most ten are kept');
        foreach ($counterparties as $entry) {
            $this->assertSame(255, mb_strlen($entry['name']));
            $this->assertSame(32, mb_strlen($entry['type']));
            $this->assertSame(255, mb_strlen($entry['website']));
            $this->assertNull($entry['logo_url']);
            $this->assertNull($entry['entity_id']);
            $this->assertSame('HIGH', $entry['confidence_level']);
        }
    }

    #[Test]
    public function an_out_of_range_limit_is_stored_null_and_a_widest_fitting_limit_is_stored_exactly_on_strict_mariadb(): void
    {
        $this->assertReady();
        $mode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode, 'premise: the engine refuses an out-of-range decimal');

        [$userId, $itemId] = $this->linkedItem();
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->route('/transactions/sync', PlaidResponses::syncPage());
        $plaid->route('/accounts/get', PlaidResponses::accountsGetWithRawLimits([
            PlaidResponses::account('acc-wide', 'Wide Card', '1111', 'credit', 'credit card'),
            PlaidResponses::account('acc-huge', 'Huge Card', '2222', 'credit', 'credit card'),
            PlaidResponses::account('acc-plain', 'Plain Card', '3333', 'credit', 'credit card'),
            PlaidResponses::account('acc-carry', 'Carry Card', '4444', 'credit', 'credit card'),
        ], [
            'acc-wide'  => '123456789012345.1234',
            'acc-huge'  => '12345678901234567890',
            'acc-plain' => '5000.5',
            'acc-carry' => '999999999999999.99995',
        ]));

        $this->app->make(SyncDispatcher::class)->request($itemId);
        $this->workOnce();

        $this->assertSame([], $this->failures(), 'the job does not fail');
        $limit = fn (string $plaidId) => DB::table('plaid_accounts')->where('user_id', $userId)->where('plaid_account_id', $plaidId)->value('credit_limit');
        $this->assertSame('123456789012345.1234', $limit('acc-wide'), 'fifteen integer digits with four decimals fit exactly');
        $this->assertNull($limit('acc-huge'), 'twenty digits would overflow the column and are stored null');
        $this->assertSame('5000.5000', $limit('acc-plain'));
        $this->assertNull($limit('acc-carry'), 'rounding to four decimals would carry into a sixteenth integer digit');
        $this->assertSame(4, DB::table('plaid_accounts')->where('user_id', $userId)->count(), 'every account is stored');
    }
}
