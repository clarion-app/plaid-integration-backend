<?php

namespace Tests\Fixtures\upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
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
    use \Tests\Support\ResponseFixtureRows;
    use \Tests\Support\SavedStateBuild;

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

    /** The statement document of encrypted-values.json: its Plaid id, the attempt that stored it and its plaintext. */
    private const ENCRYPTED_DOCUMENT = [
        'attempt_id'         => 'f0f00000-0159-4f00-8f00-000000000002',
        'plaid_statement_id' => 'stmt-upgrade-encrypted',
        'plaintext'          => "%PDF-1.4\n% upgrade fixture: a statement encrypted on Laravel 11\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n",
    ];

    /**
     * encrypted-values.json, the statement document: one small PDF-shaped
     * plaintext encrypted by Statements\DocumentCipher under
     * UpgradeFixtures::APP_KEY, with its statement id and the file bytes as
     * stored (base64). Only the statement_document key is added: the file is
     * read, that key set, and the file written back in the same format, so
     * the access-material entries stay exactly as captured.
     */
    #[Test]
    public function statement_document(): void
    {
        $this->assertSame(UpgradeFixtures::APP_KEY, config('app.key'), 'the document is encrypted with the fixture key');

        $existing = json_decode((string) file_get_contents(UpgradeFixtures::path('encrypted-values.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('access_material', $existing, 'the access material was captured first');
        $this->assertArrayNotHasKey('statement_document', $existing, 'the statement document is captured once');

        $document = self::ENCRYPTED_DOCUMENT;
        $statementId = DeterministicId::statement(self::OWNER_ID, $document['plaid_statement_id']);
        $cipher = $this->app->make(\ClarionApp\PlaidIntegration\Statements\DocumentCipher::class);
        $file = $cipher->encrypt($document['plaintext'], $statementId);

        $this->assertStringStartsWith(\ClarionApp\PlaidIntegration\Statements\DocumentCipher::MAGIC, $file, 'the file opens with the cipher magic');
        $this->assertStringNotContainsString('upgrade fixture', $file, 'the file holds no plaintext');
        $this->assertSame($document['plaintext'], $cipher->decrypt($file, $statementId), 'the file decrypts to the plaintext');

        $existing['statement_document'] = [
            'attempt_id'         => $document['attempt_id'],
            'document_bytes'     => strlen($document['plaintext']),
            'file_base64'        => base64_encode($file),
            'file_name'          => $document['attempt_id'].'.cps',
            'owner_id'           => self::OWNER_ID,
            'plaid_statement_id' => $document['plaid_statement_id'],
            'plaintext'          => $document['plaintext'],
            'statement_id'       => $statementId,
        ];

        $this->writeFixture('encrypted-values.json', $existing);
    }

    /**
     * responses.json: the status and body of every GET route, signed in as
     * the fixture owner, over fixed rows (a credential, two links with their
     * accounts, transactions with every detail column set, a recurring
     * stream, investment holdings and transactions, a liability, a stored
     * statement and a served logo). Both listings that page are asked for
     * across a page boundary between two rows of the same date. For the two
     * binary routes, the status, the package-set headers and the body bytes
     * (base64) are kept.
     *
     * The rows are written through the models with fixed values and ids
     * (the credential, secrets and sync states get their ids from the
     * framework generator), then dumped exactly as stored, with the
     * statement file's bytes, so a test can put the same state back.
     */
    #[Test]
    public function responses(): void
    {
        $owner = $this->fixtureOwner();
        $this->writeResponseRows();

        $ids = self::RESPONSE_IDS;
        $statementId = DeterministicId::statement(self::OWNER_ID, 'stmt-upgrade-responses');
        $brokerage = DeterministicId::account(self::OWNER_ID, 'acc-upgrade-responses-brokerage');
        $json = [
            'credentials'                      => '/credentials',
            'items'                            => '/items',
            'items/{id}'                       => '/items/'.$ids['item_a'],
            'transactions'                     => '/transactions',
            'transactions page 1 of 2'         => '/transactions?per_page=2&page=1',
            'transactions page 2 of 2'         => '/transactions?per_page=2&page=2',
            'recurring'                        => '/recurring',
            'recurring/{id}'                   => '/recurring/'.DeterministicId::recurringStream(self::OWNER_ID, 'stream-upgrade-responses'),
            'investments'                      => '/investments',
            'investments/transactions'         => '/investments/transactions?account_id='.$brokerage,
            'investments/transactions page 1 of 2' => '/investments/transactions?account_id='.$brokerage.'&per_page=2&page=1',
            'investments/transactions page 2 of 2' => '/investments/transactions?account_id='.$brokerage.'&per_page=2&page=2',
            'statements'                       => '/statements',
        ];
        $binary = [
            'logos/{id} (merchant)'      => '/logos/'.$ids['logo_image'],
            'logos/{id} (institution)'   => '/logos/'.$ids['served_logo'],
            'statements/{id}/document'   => '/statements/'.$statementId.'/document',
            'statements/{id}/document?download=1' => '/statements/'.$statementId.'/document?download=1',
        ];

        $answers = [];
        foreach ($json as $name => $path) {
            $response = $this->actingAs($owner, 'api')->getJson($this->api($path));
            $this->assertSame(200, $response->status(), "{$name} answers 200: ".$response->getContent());
            $answers[] = [
                'body'    => $response->getContent(),
                'json'    => $response->json(),
                'name'    => $name,
                'path'    => $path,
                'status'  => $response->status(),
            ];
        }
        foreach ($binary as $name => $path) {
            $response = $this->actingAs($owner, 'api')->get($this->api($path));
            $status = $response->baseResponse->getStatusCode();
            $this->assertSame(200, $status, "{$name} answers 200");
            $bytes = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
                ? $response->streamedContent()
                : (string) $response->getContent();
            $headers = [];
            foreach (['Content-Type', 'Content-Disposition', 'Cache-Control'] as $header) {
                $headers[$header] = $response->headers->get($header);
            }
            $answers[] = [
                'body_base64' => base64_encode($bytes),
                'headers'     => $headers,
                'name'        => $name,
                'path'        => $path,
                'status'      => $status,
            ];
        }
        $document = end($answers);
        $this->assertSame(self::RESPONSE_DOCUMENT, base64_decode($document['body_base64']), 'the document route serves the plaintext');

        foreach (['transactions', 'investments/transactions'] as $listing) {
            $first = collect($answers)->firstWhere('name', $listing.' page 1 of 2')['json']['data'];
            $second = collect($answers)->firstWhere('name', $listing.' page 2 of 2')['json']['data'];
            $this->assertCount(2, $first, "{$listing}: page 1 is full");
            $this->assertNotEmpty($second, "{$listing}: page 2 has the rest");
            $this->assertSame(end($first)['date'], $second[0]['date'], "{$listing}: the page boundary falls between two rows of the same date");
        }

        $tables = $this->savedStateTables();
        $rows = [];
        $base64 = ['plaid_logo_images' => ['data']];
        foreach ($tables as $table) {
            $stored = $this->storedRows($table);
            if ($stored === []) {
                continue;
            }
            foreach ($base64[$table] ?? [] as $column) {
                foreach ($stored as $i => $row) {
                    $stored[$i][$column] = $row[$column] === null ? null : base64_encode((string) $row[$column]);
                }
            }
            $rows[$table] = $stored;
        }

        $store = $this->app->make(\ClarionApp\PlaidIntegration\Statements\StatementStore::class);
        $fileName = $ids['attempt'].'.cps';

        $this->writeFixture('responses.json', [
            'base64_columns'  => $base64,
            'capture_instant' => UpgradeFixtures::CAPTURE_INSTANT,
            'captured_on'     => $this->capturedOn(),
            'owner'           => ['id' => self::OWNER_ID],
            'responses'       => $answers,
            'rows'            => [
                'insert_order' => array_keys($rows),
                'tables'       => $rows,
            ],
            'statement_files' => [
                ['base64' => base64_encode((string) file_get_contents($store->path($fileName))), 'name' => $fileName, 'statement_id' => $statementId],
            ],
        ]);
    }

    /**
     * saved-state.json: the per-node rows a Laravel 11 node has stored
     * mid-way through its scheduled work, exactly as stored, for:
     * a link mid-history and an active one with the detail re-download
     * pending; a link in its removal back-off; due health and institution
     * polls; a recurring, a liability, an investment and a statement check
     * each with an expired claim (link "claims") and held off after a failure
     * (link "backoff"), and one statement download claimed and abandoned; a
     * merchant logo pending and one in back-off, with one stored image; and a
     * product refusal memo and an action memo in force.
     *
     * Every row is made by the package's own routes, commands, jobs and claim
     * classes, against scripted Plaid answers and the logo stand-in, on a
     * clock moved forward step by step up to the capture instant. An
     * abandoned claim is the claim class's own claim with nothing recorded
     * after it, which is what a worker killed mid-request leaves. The one
     * value set by hand is the backfill link's detail_backfill = 'pending'
     * (see hand_set). Jobs left queued are not saved state (the node drains
     * its queues before an upgrade) and are not captured.
     */
    #[Test]
    public function saved_state(): void
    {
        ['links' => $links, 'logos' => $logos, 'backfill_id' => $backfillId, 'steps' => $steps] = $this->buildSavedState();

        $tables = $this->savedStateTables();
        $rows = [];
        $binary = ['plaid_logo_images' => ['data']];
        foreach ($tables as $table) {
            $stored = $this->storedRows($table);
            if ($stored === []) {
                continue;
            }
            foreach ($binary[$table] ?? [] as $column) {
                foreach ($stored as $i => $row) {
                    $stored[$i][$column] = $row[$column] === null ? null : base64_encode((string) $row[$column]);
                }
            }
            $rows[$table] = $stored;
        }

        $this->writeFixture('saved-state.json', [
            'base64_columns'  => $binary,
            'capture_instant' => UpgradeFixtures::CAPTURE_INSTANT,
            'captured_on'     => $this->capturedOn(),
            'empty_tables'    => array_values(array_diff($tables, array_keys($rows))),
            'hand_set'        => [
                'detail_backfill' => 'pending',
                'id'              => $backfillId,
                'table'           => 'plaid_item_sync_states',
                'why'             => 'pre-139 link after its migration',
            ],
            'links'           => array_map(fn (string $key) => [
                'access_token'  => $this->accessTokenFor($key),
                'id'            => $links[$key],
                'key'           => $key,
                'plaid_item_id' => 'item-upgrade-'.$key,
                'role'          => self::SAVED_LINKS[$key]['role'],
            ], array_keys($links)),
            'logo_addresses'  => $logos,
            'owner'           => ['id' => self::OWNER_ID],
            'rows'            => [
                'insert_order' => array_keys($rows),
                'tables'       => $rows,
            ],
            'side_queues'     => self::SIDE_QUEUES,
            'steps'           => $steps,
        ]);
    }

    /**
     * The users table and every package table, in the order the schema
     * declares them (parents before the rows that name them).
     *
     * @return list<string>
     */
    private function savedStateTables(): array
    {
        $tables = DB::table('sqlite_master')->where('type', 'table')->orderBy('rowid')->pluck('name')->map(fn ($n) => (string) $n)->all();

        return array_values(array_filter($tables, fn (string $t) => $t === 'users' || str_starts_with($t, 'plaid_')));
    }

    /** The link every replicated-payload row belongs to: a fixed id. */
    private const REPLICATED_ITEM_ID = 'c0ffee15-9a11-4b0d-8e13-000000000159';

    /** Text with unicode, quotes, slashes and a backslash, for string columns. */
    private const AWKWARD_TEXT = 'Café "Zoë" / Ünïcødé — 日本 \\ back';

    /**
     * replicated-payloads.json: one row per bridged model, saved through
     * Eloquent with the bridge on, and what the bridge published for it
     * ({tableName, tableData}), plus the payloads of two soft deletes.
     *
     * Each row's attributes are kept as an ordered list of {column, value}
     * pairs, in the order they were set, because the published key order
     * follows it. A pair with "carbon": true was set as a Carbon parsed from
     * its value (with microseconds); every other value was set exactly as
     * written, floats included. The published JSON text is kept as well, so
     * key order, escaping and number forms can be compared exactly.
     */
    #[Test]
    public function replicated_payloads(): void
    {
        $spy = $this->enableRecordingBridge();

        $models = $this->bridgedModels();
        $order = array_keys($this->replicatedRows());
        $short = array_map(static fn (string $class) => class_basename($class), $models);
        $sortedOrder = $order;
        sort($sortedOrder);
        $this->assertSame($sortedOrder, $short, 'every bridged model has a fixture row, and only those');
        $this->assertCount(12, $models, 'twelve models use the bridge');

        $entries = [];
        $saved = [];
        foreach ($this->replicatedRows() as $name => $pairs) {
            $class = 'ClarionApp\\PlaidIntegration\\Models\\'.$name;
            $model = new $class();
            $values = [];
            foreach ($pairs as $pair) {
                $values[$pair['column']] = ($pair['carbon'] ?? false) ? Carbon::parse($pair['value']) : $pair['value'];
            }

            $before = count($spy->published);
            $model->forceFill($values)->save();
            $published = array_slice($spy->published, $before);
            $this->assertCount(1, $published, "{$name}: one publish for one save");
            $saved[$name] = $model;

            $entries[$name] = [
                'attributes' => $pairs,
                'class'      => $class,
                'id'         => (string) $model->getKey(),
                'published'  => $this->publishedEntry($published[0], $model),
                'table'      => $model->getTable(),
            ];
        }

        $softDeletes = [];
        foreach (['PlaidTransaction', 'PlaidRecurringStream'] as $name) {
            $before = count($spy->published);
            $saved[$name]->delete();
            $published = array_slice($spy->published, $before);
            $this->assertCount(1, $published, "{$name}: one publish for one soft delete");
            $this->assertNotNull($published[0]['entry']['tableData']['deleted_at'] ?? null, "{$name}: the removal carries deleted_at");
            $softDeletes[] = [
                'id'        => (string) $saved[$name]->getKey(),
                'model'     => $name,
                'published' => $this->publishedEntry($published[0], $saved[$name]),
            ];
        }

        $text = $spy->allPayloadText();
        foreach ([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $text, 'no payload carries access material');
        }

        $this->writeFixture('replicated-payloads.json', [
            'capture_instant'  => UpgradeFixtures::CAPTURE_INSTANT,
            'captured_on'      => $this->capturedOn(),
            'dependency_order' => $order,
            'models'           => $entries,
            'soft_deletes'     => $softDeletes,
        ]);
    }

    /**
     * What one recorded publish carried: the stream, the key, the JSON text
     * exactly as published, and its decoded tableName and tableData.
     *
     * @param  array{stream: string, key: string, entry: array|null, raw: string}  $publish
     */
    private function publishedEntry(array $publish, \Illuminate\Database\Eloquent\Model $model): array
    {
        $this->assertIsArray($publish['entry'], 'the publish decodes to an entry');
        $this->assertSame(['tableName', 'tableData'], array_keys($publish['entry']), 'the entry is {tableName, tableData}');
        $this->assertSame($model->getTable(), $publish['entry']['tableName']);
        $this->assertSame((string) $model->getKey(), $publish['key'], 'the publish is keyed by the row id');

        return [
            'json'      => $publish['raw'],
            'key'       => $publish['key'],
            'stream'    => $publish['stream'],
            'tableData' => $publish['entry']['tableData'],
            'tableName' => $publish['entry']['tableName'],
        ];
    }

    /**
     * Every model in src/Models that uses the bridge, found by reflection.
     *
     * @return list<class-string>
     */
    private function bridgedModels(): array
    {
        $models = [];
        foreach (glob(dirname(__DIR__, 3).'/src/Models/*.php') ?: [] as $file) {
            $class = 'ClarionApp\\PlaidIntegration\\Models\\'.basename($file, '.php');
            if (class_exists($class) && in_array(\ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge::class, class_uses_recursive($class), true)) {
                $models[] = $class;
            }
        }
        sort($models);

        return $models;
    }

    /**
     * The fixture rows, parents first, each an ordered list of
     * {column, value[, carbon]} pairs. Ids are the package's own: the
     * DeterministicId value for each derived kind and a fixed literal for the
     * link. The values cover every cast the bridged models use.
     *
     * @return array<string, list<array{column: string, value: mixed, carbon?: bool}>>
     */
    private function replicatedRows(): array
    {
        $owner = self::OWNER_ID;
        $item = self::REPLICATED_ITEM_ID;
        $account = DeterministicId::account($owner, 'acc-upgrade-replicated');
        $card = DeterministicId::account($owner, 'acc-upgrade-replicated-card');
        $transaction = DeterministicId::transaction($owner, 'tx-upgrade-replicated');
        $security = DeterministicId::security($owner, 'sec-upgrade-replicated');
        $logoBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $pair = static fn (string $column, mixed $value, bool $carbon = false): array => $carbon
            ? ['carbon' => true, 'column' => $column, 'value' => $value]
            : ['column' => $column, 'value' => $value];

        return [
            'PlaidItem' => [
                $pair('id', $item),
                $pair('user_id', $owner),
                $pair('plaid_item_id', 'item-upgrade-replicated'),
                $pair('institution_id', 'ins_upgrade_replicated'),
                $pair('institution_name', self::AWKWARD_TEXT),
                $pair('key_fingerprint', hash('sha256', 'upgrade-replicated-fingerprint')),
                $pair('disconnected_at', null),
                $pair('consent_expires_at', '2027-03-01 08:09:10.123456', true),
                $pair('bank_last_success_at', '2026-12-23 11:00:01'),
                $pair('bank_last_failure_at', null),
                $pair('health_checked_at', '2026-12-23 12:00:59', true),
                $pair('health_problem', null),
                $pair('repaired_at', null),
                $pair('recurring_received_at', '2026-12-22 23:59:59'),
                $pair('consented_products', 'liabilities,statements,transactions'),
                $pair('consented_products_at', '2026-12-20 07:06:05.999999', true),
                $pair('country_codes', 'US,CA'),
            ],
            'PlaidAccount' => [
                $pair('id', $account),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', 'acc-upgrade-replicated'),
                $pair('name', 'Everyday ✓ "Checking" / main \\ 1'),
                $pair('official_name', null),
                $pair('mask', '0159'),
                $pair('type', 'depository'),
                $pair('subtype', 'checking'),
                $pair('currency_code', 'USD'),
                $pair('currency_is_official', true),
                $pair('current_balance', '-1234.5600'),
                $pair('available_balance', 0.1 + 0.2),
                $pair('credit_limit', '999999999999999.9999'),
                $pair('balance_updated_at', '2026-12-23 12:34:00.654321', true),
                $pair('balance_realtime_at', null),
                $pair('closed_at', null),
            ],
            'PlaidInstitution' => [
                $pair('id', DeterministicId::institution($owner, 'ins_upgrade_replicated')),
                $pair('user_id', $owner),
                $pair('institution_id', 'ins_upgrade_replicated'),
                $pair('name', self::AWKWARD_TEXT),
                $pair('website', 'https://bank.example/upgrade/"replicated"'),
                $pair('oauth', true),
                $pair('health', 'HEALTHY'),
                $pair('health_checked_at', '2026-12-23 12:30:07', true),
                $pair('supports_liabilities', false),
                $pair('supports_investments', null),
                $pair('supports_statements', true),
            ],
            'PlaidInstitutionLogo' => [
                $pair('id', DeterministicId::institutionLogo($owner, 'ins_upgrade_replicated')),
                $pair('user_id', $owner),
                $pair('institution_id', 'ins_upgrade_replicated'),
                $pair('served_id', 'b16b00b5-0159-4c0d-9e11-000000000001'),
                $pair('content_sha256', hash('sha256', $logoBytes)),
                $pair('format', 'png'),
                $pair('width', '1'),
                $pair('height', 1),
                $pair('byte_size', strlen($logoBytes)),
                $pair('data', base64_encode($logoBytes)),
            ],
            'PlaidTransaction' => [
                $pair('id', $transaction),
                $pair('user_id', $owner),
                $pair('plaid_account_id', $account),
                $pair('plaid_transaction_id', 'tx-upgrade-replicated'),
                $pair('pending_transaction_id', null),
                $pair('date', '2026-12-21'),
                $pair('authorized_date', null),
                $pair('name', self::AWKWARD_TEXT),
                $pair('merchant_name', 'Fixture Coffee & "Tea"'),
                $pair('amount', '-1500.2500'),
                $pair('currency_code', 'USD'),
                $pair('currency_is_official', true),
                $pair('category_primary', 'FOOD_AND_DRINK'),
                $pair('category_detailed', 'FOOD_AND_DRINK_COFFEE'),
                $pair('pending', false),
                $pair('payment_channel', 'online'),
                $pair('merchant_website', 'fixturecoffee.example/a/b'),
                $pair('merchant_entity_id', 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd'),
                $pair('category_confidence', 'HIGH'),
                $pair('transaction_datetime', '2026-12-21 10:15:30.250000', true),
                $pair('authorized_datetime', '2026-12-21 09:00:01'),
                $pair('check_number', '1042'),
                $pair('account_owner', 'Pat Example'),
                $pair('original_description', 'FIXTURE COFFEE #12 SEATTLE WA 4521 / "late"'),
                $pair('logo_url', 'https://plaid-merchant-logos.plaid.com/fixture_coffee_1.png'),
                $pair('category_icon_url', 'https://plaid-category-icons.plaid.com/PFC_FOOD_AND_DRINK.png'),
                $pair('location_address', '12 Pike Street'),
                $pair('location_city', 'Zürich'),
                $pair('location_region', 'ZH'),
                $pair('location_postal_code', '8001'),
                $pair('location_country', 'CH'),
                $pair('location_store_number', '12'),
                $pair('location_lat', '-33.868820'),
                $pair('location_lon', 151.209295),
                $pair('payment_reference_number', 'REF-0001'),
                $pair('payment_ppd_id', 'PPD-0001'),
                $pair('payment_payee', 'Fixture Coffee Ltd'),
                $pair('payment_payer', 'Pat Example'),
                $pair('payment_by_order_of', 'Pat Example Trust'),
                $pair('payment_method', 'ACH'),
                $pair('payment_processor', 'Fixture Processor'),
                $pair('payment_reason', 'Morning coffee'),
                $pair('counterparties', json_encode([
                    ['name' => 'Café "Zoë"', 'type' => 'merchant', 'website' => 'fixturecoffee.example/a', 'logo_url' => null, 'entity_id' => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd', 'confidence_level' => 'VERY_HIGH'],
                ])),
            ],
            'PlaidRecurringStream' => [
                $pair('id', DeterministicId::recurringStream($owner, 'stream-upgrade-replicated')),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', $account),
                $pair('plaid_stream_id', 'stream-upgrade-replicated'),
                $pair('direction', 'outflow'),
                $pair('description', self::AWKWARD_TEXT),
                $pair('merchant_name', null),
                $pair('frequency', 'MONTHLY'),
                $pair('category_primary', 'FOOD_AND_DRINK'),
                $pair('category_detailed', null),
                $pair('average_amount', '-42.1000'),
                $pair('average_currency_code', 'USD'),
                $pair('average_currency_is_official', true),
                $pair('last_amount', 42.1),
                $pair('last_currency_code', 'USD'),
                $pair('last_currency_is_official', false),
                $pair('first_date', '2026-01-21'),
                $pair('last_date', '2026-12-21'),
                $pair('predicted_next_date', null),
                $pair('plaid_is_active', true),
                $pair('plaid_status', 'MATURE'),
                $pair('ended_at', null),
                $pair('end_reason', null),
                $pair('transaction_ids', json_encode([$transaction])),
            ],
            'PlaidLiability' => [
                $pair('id', DeterministicId::liability($owner, 'acc-upgrade-replicated-card')),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', $card),
                $pair('kind', 'credit'),
                $pair('aprs', json_encode([
                    ['type' => 'purchase_apr', 'percentage' => '24.99', 'balance_subject_to_apr' => '1562.32', 'interest_charge_amount' => '130.22'],
                ])),
                $pair('is_overdue', false),
                $pair('last_payment_amount', '168.2500'),
                $pair('last_payment_date', '2026-12-01'),
                $pair('last_statement_balance', 1708.77),
                $pair('last_statement_issue_date', '2026-11-28'),
                $pair('minimum_payment_amount', '-0.0001'),
                $pair('next_payment_due_date', '2027-01-15'),
                $pair('interest_rate_percentage', '24.990000'),
                $pair('interest_rate_type', null),
                $pair('origination_principal_amount', null),
                $pair('origination_date', null),
                $pair('outstanding_interest_amount', null),
                $pair('expected_payoff_date', null),
                $pair('loan_name', null),
                $pair('loan_status_type', null),
                $pair('loan_status_end_date', null),
                $pair('repayment_plan_type', null),
                $pair('repayment_plan_description', null),
                $pair('maturity_date', null),
                $pair('next_monthly_payment', null),
                $pair('past_due_amount', '0.0000'),
                $pair('current_late_fee', null),
                $pair('escrow_balance', null),
                $pair('loan_type_description', null),
                $pair('loan_term', null),
                $pair('received_at', '2026-12-23 12:00:00.500000', true),
            ],
            'PlaidSecurity' => [
                $pair('id', $security),
                $pair('user_id', $owner),
                $pair('plaid_security_id', 'sec-upgrade-replicated'),
                $pair('name', self::AWKWARD_TEXT),
                $pair('ticker_symbol', 'UPGR'),
                $pair('type', 'etf'),
                $pair('currency_code', 'USD'),
                $pair('currency_is_official', true),
                $pair('described_at', '2026-12-23 12:00:00'),
            ],
            'PlaidInvestmentAccount' => [
                $pair('id', DeterministicId::investmentAccount($owner, 'acc-upgrade-replicated')),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', $account),
                $pair('holdings', json_encode([
                    ['security_id' => $security, 'quantity' => '12.3456789012', 'price' => '101.25', 'price_as_of' => '2026-12-22', 'value' => '1250.0000', 'cost_basis' => null, 'currency_code' => 'USD', 'currency_is_official' => true],
                ])),
                $pair('holdings_count', 1),
                $pair('holdings_truncated', false),
            ],
            'PlaidInvestmentReceipt' => [
                $pair('id', DeterministicId::investmentReceipt($owner, 'acc-upgrade-replicated')),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', $account),
                $pair('holdings_received_at', '2026-12-23 12:10:11.000001', true),
                $pair('transactions_received_at', null),
            ],
            'PlaidInvestmentTransaction' => [
                $pair('id', DeterministicId::investmentTransaction($owner, 'invtx-upgrade-replicated')),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', $account),
                $pair('plaid_investment_transaction_id', 'invtx-upgrade-replicated'),
                $pair('security_id', $security),
                $pair('date', '2026-12-20'),
                $pair('type', 'buy'),
                $pair('subtype', 'buy'),
                $pair('name', self::AWKWARD_TEXT),
                $pair('quantity', '12.3456789012'),
                $pair('price', 101.25),
                $pair('amount', '-1250.000000'),
                $pair('fees', '0.990000'),
                $pair('currency_code', 'USD'),
                $pair('currency_is_official', true),
            ],
            'PlaidStatement' => [
                $pair('id', DeterministicId::statement($owner, 'stmt-upgrade-replicated')),
                $pair('user_id', $owner),
                $pair('plaid_item_id', $item),
                $pair('plaid_account_id', $account),
                $pair('plaid_statement_id', 'stmt-upgrade-replicated'),
                $pair('period_year', 2026),
                $pair('period_month', 11),
                $pair('posted_on', '2026-11-30'),
                $pair('document_state', 'stored'),
                $pair('document_bytes', 2048),
                $pair('stored_at', '2026-12-23 12:20:30.400000', true),
            ],
        ];
    }

    /**
     * schedule.json: the package's scheduled events in registration order, read
     * from the resolved Schedule with the package's default configuration: the
     * artisan command and its class, the cron expression, whether the event
     * refuses to overlap itself and the overlap mutex's expiry in minutes, the
     * background and one-server flags, and the mutex name with the normalised
     * command line it is hashed from ("php artisan <command>", so the name does
     * not depend on where PHP or artisan live).
     */
    #[Test]
    public function schedule(): void
    {
        $registered = Artisan::all();

        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (!preg_match("/^.*?'?artisan'?\\s+(plaid:\\S+)$/", (string) $event->command, $match)) {
                continue;
            }
            $command = $match[1];
            $this->assertArrayHasKey($command, $registered, "{$command} is scheduled and registered");

            $events[] = [
                'command' => $command,
                'command_class' => $registered[$command]::class,
                'command_line' => Event::normalizeCommand((string) $event->command),
                'expression' => $event->expression,
                'without_overlapping' => $event->withoutOverlapping,
                'expires_at' => $event->expiresAt,
                'run_in_background' => $event->runInBackground,
                'on_one_server' => $event->onOneServer,
                'mutex_name' => $event->mutexName(),
            ];
        }

        $commands = array_column($events, 'command');
        $this->assertSame([
            'plaid:sync-items',
            'plaid:check-health',
            'plaid:tend-logos',
            'plaid:check-recurring',
            'plaid:check-liabilities',
            'plaid:check-investments',
            'plaid:check-statements',
        ], $commands, 'the seven package events, each once, in registration order');
        foreach ($events as $entry) {
            $this->assertTrue($entry['without_overlapping'], "{$entry['command']} refuses to overlap itself");
            $this->assertSame('php artisan '.$entry['command'], $entry['command_line']);
            $this->assertSame(
                'framework'.DIRECTORY_SEPARATOR.'schedule-'.sha1($entry['expression'].$entry['command_line']),
                $entry['mutex_name'],
                "{$entry['command']}'s mutex is the framework's default name",
            );
        }

        $this->writeFixture('schedule.json', [
            'captured_on' => $this->capturedOn(),
            'event_count' => count($events),
            'events' => $events,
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
