<?php

namespace Tests\Fixtures\upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * Writes the JSON fixtures in this directory, which record what the Laravel 11
 * line of this package generates, publishes, answers and stores, so tests can
 * check that a later framework line still reads and treats the same data the
 * same way. Tests read them through Tests\Support\UpgradeFixtures.
 *
 * This is not a test: the file name does not end in Test.php and no
 * phpunit.xml test suite lists this directory, so `composer test`,
 * `composer test:real-db` and `phpunit tests/` never collect it. Run it by
 * path, on the Laravel 11 harness only, and never to make a failing test pass:
 *
 *     ./vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter <method>
 *
 * There is one method per fixture file, and each writes only its own file.
 * Some files hold random values (ordered ids, ciphertexts), so always name one
 * method with --filter: a whole-class run would rewrite every file. A file is
 * regenerated only on Laravel 11, and only when a model gains a column.
 *
 * Everything runs inside the test application, on the fast suite's
 * hand-declared SQLite :memory: schema; no migration is run. The clock is
 * frozen at UpgradeFixtures::CAPTURE_INSTANT and the application key is
 * UpgradeFixtures::APP_KEY.
 */
class GenerateUpgradeFixtures extends TestCase
{
    /**
     * Refuses any framework line but 11, then loads the array session handler
     * once with deprecations silenced, before any application exists in this
     * process. On PHP 8.6 its first load raises a create_sid() deprecation,
     * which Laravel 11's error handler turns into an exception; the signed-in
     * requests and bridge saves the methods make would otherwise meet it.
     */
    public static function setUpBeforeClass(): void
    {
        $major = (int) explode('.', Application::VERSION)[0];
        if ($major !== 11) {
            throw new AssertionFailedError('The upgrade fixtures are captured on the Laravel 11 harness only; this is Laravel '.Application::VERSION.'.');
        }

        $reporting = error_reporting();
        error_reporting($reporting & ~E_DEPRECATED);
        try {
            class_exists(\Illuminate\Session\ArraySessionHandler::class);
        } finally {
            error_reporting($reporting);
        }

        parent::setUpBeforeClass();
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Str::createUuidsNormally();

        parent::tearDown();
    }

    /** The owner of every row the methods build through the API. */
    private const OWNER_ID = '6a0c3f52-8d1e-4b7a-9c25-11a2b3c4d5e6';

    /**
     * The two links built for legacy-ids.json, each with its own institution,
     * account mask and access token so they are not duplicates of each other.
     */
    private const LINKS = [
        'a' => ['institution' => 'ins_upgrade_a', 'name' => 'Upgrade Fixture Bank A', 'account' => 'acc-upgrade-a', 'mask' => '1101'],
        'b' => ['institution' => 'ins_upgrade_b', 'name' => 'Upgrade Fixture Bank B', 'account' => 'acc-upgrade-b', 'mask' => '1102'],
    ];

    /** Fixed inputs for each DeterministicId function: (user id, Plaid's id). */
    private const DETERMINISTIC_INPUTS = [
        'account'               => [self::OWNER_ID, 'acc-upgrade-0001'],
        'institution'           => [self::OWNER_ID, 'ins_upgrade_0001'],
        'institutionLogo'       => [self::OWNER_ID, 'ins_upgrade_0001'],
        'investmentAccount'     => [self::OWNER_ID, 'acc-upgrade-invest-0001'],
        'investmentReceipt'     => [self::OWNER_ID, 'acc-upgrade-invest-0001'],
        'investmentTransaction' => [self::OWNER_ID, 'invtx-upgrade-0001'],
        'liability'             => [self::OWNER_ID, 'acc-upgrade-credit-0001'],
        'recurringStream'       => [self::OWNER_ID, 'stream-upgrade-0001'],
        'security'              => [self::OWNER_ID, 'sec-upgrade-0001'],
        'statement'             => [self::OWNER_ID, 'stmt-upgrade-0001'],
        'transaction'           => [self::OWNER_ID, 'tx-upgrade-0001'],
    ];

    /**
     * legacy-ids.json: what this line's id generator gives every model that
     * uses HasUuids, a few Str::uuid7() ids for comparison, and the stored
     * rows of the three unbridged kinds saved without an id (a credential,
     * and two links' secrets and sync states), with their parents.
     */
    #[Test]
    public function legacy_ids(): void
    {
        $generated = [];
        $comb = [];
        foreach ($this->uuidModels() as $class) {
            $ids = [];
            for ($i = 0; $i < 5; $i++) {
                $before = microtime(true);
                $id = (new $class())->newUniqueId();
                $after = microtime(true);

                $this->assertSame(4, UuidShape::versionNibble($id), "{$class} id {$id} is version 4");
                $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$class} id {$id} has the RFC 4122 variant");
                $this->assertTrue(UuidShape::combPrefixIsNear($id, $before, $after), "{$class} id {$id} starts with the time it was made");

                $ids[] = ['id' => $id, 'microtime_after' => $after, 'microtime_before' => $before];
                $comb[] = $id;
            }
            $generated[$class] = $ids;
        }
        $this->assertCount(25, $generated, 'every model using HasUuids is captured');

        // Made in one tight loop: ramsey's version 7 generator only counts up
        // within a millisecond, so they come out ascending.
        $uuid7 = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];
        foreach ($uuid7 as $i => $id) {
            $this->assertSame(7, UuidShape::versionNibble($id), "uuid7 example {$id} is version 7");
            if ($i > 0) {
                $this->assertLessThan(0, strcmp($uuid7[$i - 1], $id), 'the uuid7 examples are ascending');
            }
            foreach ($comb as $combId) {
                $this->assertLessThan(0, strcmp($id, $combId), "uuid7 example {$id} sorts before ordered id {$combId}");
            }
        }

        $server = $this->standIn();
        $owner = $this->fixtureOwner();
        $this->saveSentinelKeys($owner);

        $links = [];
        foreach (array_keys(self::LINKS) as $key) {
            $itemId = $this->linkAndSync($server, $owner, $key);
            $links[$key] = $itemId;
        }

        foreach ($links as $key => $itemId) {
            $state = DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
            $this->assertSame(PlaidItemSyncState::STATUS_ACTIVE, $state->status, "link {$key} is active after its first download");
            $this->assertSame('cursor-upgrade-'.$key, $state->cursor, "link {$key} has its cursor");
            $this->assertSame('done', $state->detail_backfill, "link {$key} was made with the detail already");
        }

        // No code path writes 'pending': it is the value the transaction
        // detail migration gave every link that existed before it. Link b is
        // put in that state by this one update, so the detail re-download
        // sweep has a candidate.
        $pendingId = (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['b'])->value('id');
        $changed = DB::table('plaid_item_sync_states')->where('id', $pendingId)->update(['detail_backfill' => 'pending']);
        $this->assertSame(1, $changed);
        $pending = DB::table('plaid_item_sync_states')->where('id', $pendingId)->first();
        $this->assertNull($pending->next_retry_at);
        $this->assertNull($pending->detail_backfill_started_at);

        $order = ['users', 'plaid_credentials', 'plaid_items', 'plaid_accounts', 'plaid_item_secrets', 'plaid_item_sync_states'];
        $rows = [];
        foreach ($order as $table) {
            $rows[$table] = $this->storedRows($table);
        }
        $this->assertCount(1, $rows['plaid_credentials']);
        foreach (['plaid_items', 'plaid_accounts', 'plaid_item_secrets', 'plaid_item_sync_states'] as $table) {
            $this->assertCount(2, $rows[$table], "{$table} holds one row per link");
        }
        foreach (['plaid_credentials', 'plaid_item_secrets', 'plaid_item_sync_states'] as $table) {
            foreach ($rows[$table] as $row) {
                $this->assertSame(4, UuidShape::versionNibble($row['id']), "{$table} id {$row['id']} came from the ordered generator");
                $this->assertGreaterThan(0, UuidShape::combPrefix($row['id']));
            }
        }
        foreach (['client_id', 'secret'] as $column) {
            $this->assertEncrypterEnvelope($rows['plaid_credentials'][0][$column]);
        }
        foreach ($rows['plaid_item_secrets'] as $row) {
            $this->assertEncrypterEnvelope($row['access_token']);
        }

        $this->writeFixture('legacy-ids.json', [
            'capture_instant' => UpgradeFixtures::CAPTURE_INSTANT,
            'captured_on'     => $this->capturedOn(),
            'generated'       => $generated,
            'hand_set'        => [
                'detail_backfill' => 'pending',
                'id'              => $pendingId,
                'table'           => 'plaid_item_sync_states',
                'why'             => 'pre-139 link after its migration',
            ],
            'links'           => array_map(fn (string $key, string $itemId) => [
                'access_token'     => $this->accessTokenFor($key),
                'cursor'           => 'cursor-upgrade-'.$key,
                'id'               => $itemId,
                'key'              => $key,
                'plaid_account_id' => self::LINKS[$key]['account'],
                'plaid_item_id'    => 'item-upgrade-'.$key,
                'secret_id'        => (string) DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->value('id'),
                'sync_state_id'    => (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('id'),
            ], array_keys($links), array_values($links)),
            'owner'           => [
                'client_id'     => self::SENTINEL_CLIENT_ID,
                'credential_id' => $rows['plaid_credentials'][0]['id'],
                'environment'   => 'sandbox',
                'id'            => self::OWNER_ID,
                'secret'        => self::SENTINEL_SECRET,
            ],
            'rows'            => [
                'insert_order' => $order,
                'tables'       => $rows,
            ],
            'uuid7_examples'  => $uuid7,
        ]);
    }

    /**
     * deterministic-ids.json: each DeterministicId function's value for a
     * fixed pair of inputs.
     */
    #[Test]
    public function deterministic_ids(): void
    {
        $functions = array_values(array_filter(
            (new \ReflectionClass(DeterministicId::class))->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_STATIC),
            static fn (\ReflectionMethod $method) => $method->isStatic() && $method->isPublic(),
        ));
        $names = array_map(static fn (\ReflectionMethod $method) => $method->getName(), $functions);
        sort($names);
        $expected = array_keys(self::DETERMINISTIC_INPUTS);
        sort($expected);
        $this->assertSame($expected, $names, 'every DeterministicId function has fixed inputs');

        $values = [];
        foreach (self::DETERMINISTIC_INPUTS as $function => $inputs) {
            $value = DeterministicId::$function(...$inputs);
            $this->assertTrue(Str::isUuid($value), "{$function} gives a UUID");
            $this->assertSame(5, UuidShape::versionNibble($value), "{$function} gives a version 5 UUID");
            $this->assertSame($value, DeterministicId::$function(...$inputs), "{$function} gives the same value twice");
            $values[$function] = ['inputs' => $inputs, 'value' => $value];
        }

        $this->writeFixture('deterministic-ids.json', [
            'captured_on' => $this->capturedOn(),
            'functions'   => $values,
        ]);
    }

    /**
     * encrypted-values.json, the access material: the sentinel keys and access
     * token as stored, encrypted with UpgradeFixtures::APP_KEY. Built through
     * PUT credentials and POST items.
     */
    #[Test]
    public function encrypted_values(): void
    {
        $this->assertSame(UpgradeFixtures::APP_KEY, config('app.key'), 'the values are encrypted with the fixture key');

        $server = $this->standIn();
        $owner = $this->fixtureOwner();
        $this->saveSentinelKeys($owner);

        $server->scriptFor('/item/public_token/exchange', ['mode' => 'ok_json'] + PlaidResponses::publicTokenExchange(self::SENTINEL_ACCESS_TOKEN, 'item-upgrade-encrypted'));
        $response = $this->actingAs($owner, 'api')->postJson($this->api('/items'), $this->linkBody('a'));
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $credential = DB::table('plaid_credentials')->where('user_id', self::OWNER_ID)->first();
        $secret = DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($credential);
        $this->assertNotNull($secret);

        $entries = [
            ['column' => 'client_id', 'id' => $credential->id, 'plaintext' => self::SENTINEL_CLIENT_ID, 'table' => 'plaid_credentials', 'stored' => $credential->client_id],
            ['column' => 'secret', 'id' => $credential->id, 'plaintext' => self::SENTINEL_SECRET, 'table' => 'plaid_credentials', 'stored' => $credential->secret],
            ['column' => 'access_token', 'id' => $secret->id, 'plaintext' => self::SENTINEL_ACCESS_TOKEN, 'table' => 'plaid_item_secrets', 'stored' => $secret->access_token],
        ];
        foreach ($entries as $entry) {
            $this->assertEncrypterEnvelope($entry['stored']);
            $this->assertStringNotContainsString($entry['plaintext'], $entry['stored']);
            $this->assertSame($entry['plaintext'], decrypt($entry['stored'], false), "{$entry['table']}.{$entry['column']} decrypts to its sentinel");
        }

        $this->writeFixture('encrypted-values.json', [
            'access_material' => array_map(static fn (array $entry) => [
                'ciphertext' => $entry['stored'],
                'column'     => $entry['column'],
                'id'         => $entry['id'],
                'plaintext'  => $entry['plaintext'],
                'table'      => $entry['table'],
            ], $entries),
            'app_key'         => UpgradeFixtures::APP_KEY,
            'captured_on'     => $this->capturedOn(),
        ]);
    }

    /**
     * Every model in src/Models that uses HasUuids, found by reflection.
     *
     * @return list<class-string>
     */
    private function uuidModels(): array
    {
        $models = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Models/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\PlaidIntegration\\Models\\'.basename($file, '.php');
            if (class_exists($class) && in_array(HasUuids::class, class_uses_recursive($class), true)) {
                $models[] = $class;
            }
        }
        sort($models);

        return $models;
    }

    private function standIn(): PlaidStandInServer
    {
        $server = $this->startPlaidStandIn();
        $server->bind($this->app);

        return $server;
    }

    private function fixtureOwner(): User
    {
        return User::forceCreate([
            'id'       => self::OWNER_ID,
            'name'     => 'Upgrade Fixture Owner',
            'email'    => 'upgrade-fixture-owner@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }

    private function saveSentinelKeys(User $owner): void
    {
        $this->actingAs($owner, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'redirect_uri' => null,
        ])->assertOk();
    }

    private function accessTokenFor(string $key): string
    {
        return self::SENTINEL_ACCESS_TOKEN.'-'.$key;
    }

    /** The body Link's onSuccess sends to POST /items for one of LINKS. */
    private function linkBody(string $key): array
    {
        $link = self::LINKS[$key];

        return [
            'public_token' => 'public-sandbox-upgrade-'.$key,
            'institution'  => ['id' => $link['institution'], 'name' => $link['name']],
            'accounts'     => [
                ['id' => $link['account'], 'mask' => $link['mask'], 'type' => 'depository', 'subtype' => 'checking'],
            ],
        ];
    }

    /**
     * One link made the way a user makes it: POST /items, then the queued
     * first download taken by a real worker. Returns the link's id.
     */
    private function linkAndSync(PlaidStandInServer $server, User $owner, string $key): string
    {
        $link = self::LINKS[$key];
        $plaidItemId = 'item-upgrade-'.$key;

        $server->scriptFor('/item/public_token/exchange', ['mode' => 'ok_json'] + PlaidResponses::publicTokenExchange($this->accessTokenFor($key), $plaidItemId));
        $response = $this->actingAs($owner, 'api')->postJson($this->api('/items'), $this->linkBody($key));
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json'] + PlaidResponses::syncPage(
            nextCursor: 'cursor-upgrade-'.$key,
            updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
        ));
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json'] + PlaidResponses::accountsGet(
            [PlaidResponses::account($link['account'], mask: $link['mask'])],
            $plaidItemId,
            $link['institution'],
        ));

        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count(), "link {$key}'s first download left nothing queued");

        return $itemId;
    }

    /**
     * A table's rows exactly as stored, in insert order.
     *
     * @return list<array<string, mixed>>
     */
    private function storedRows(string $table): array
    {
        return DB::table($table)->orderByRaw('rowid')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    private function assertEncrypterEnvelope(mixed $stored): void
    {
        $this->assertIsString($stored);
        $payload = json_decode((string) base64_decode($stored, true), true);
        $this->assertIsArray($payload, 'the stored value is a base64 JSON envelope');
        foreach (['iv', 'value', 'mac'] as $key) {
            $this->assertArrayHasKey($key, $payload, "the envelope has its {$key}");
        }
    }

    /**
     * Writes one fixture file: keys sorted at every level (lists keep their
     * order), pretty printed, with a trailing newline, so a regenerated file
     * diffs cleanly.
     *
     * @param  array<string, mixed>  $data
     */
    private function writeFixture(string $file, array $data): void
    {
        $json = json_encode(
            self::sortKeys($data),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        $path = UpgradeFixtures::path($file);
        file_put_contents($path, $json."\n");

        $this->assertFileExists($path);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(static fn (mixed $entry): mixed => self::sortKeys($entry), $value);
    }

    /** Which framework and PHP the fixture was captured on, for every file. */
    private function capturedOn(): array
    {
        return ['laravel' => $this->app->version(), 'php' => PHP_VERSION];
    }
}
