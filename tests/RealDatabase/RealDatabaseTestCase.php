<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as BaseTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Before;
use Tests\Feature\Concerns\UsesStatementsPath;
use Tests\RealDatabase\Support\ConnectionSpec;
use Tests\RealDatabase\Support\DatabaseProvisioner;
use Tests\RealDatabase\Support\IsolationGuard;
use Tests\RealDatabase\Support\IsolationVerdict;
use Tests\RealDatabase\Support\ProvisionOutcome;

/**
 * Base class for the real-engine (`real-db`) tests, adapted from llm-client's
 * tests/RealDatabase/RealDatabaseTestCase.php (spec 137 T016, FR-033).
 *
 * - The database comes from DatabaseProvisioner: a throwaway mariadb:11.8
 *   container this run starts and destroys (or, for CI only, an explicitly
 *   supplied empty database behind PLAID_REAL_DB_ALLOW_SUPPLIED=1).
 * - Before the first migration, IsolationGuard verifies the driver is
 *   mariadb/mysql, the database name equals the one this run generated (or
 *   was explicitly given), and the schema is empty; otherwise every test in
 *   the class fails, naming host, port and database. There is no bypass.
 * - The package's own migrations run once per class; the six plaid tables
 *   are truncated before each test.
 * - With no Docker the tests skip, unless PLAID_REAL_DB_STRICT=1, which turns
 *   the skip into a failure.
 *
 * llm-client's VECTOR/FULLTEXT capability probes and its skip report are not
 * carried over: this package needs neither.
 */
abstract class RealDatabaseTestCase extends BaseTestCase
{
    use UsesStatementsPath;

    /** The six package tables (data-model.md), truncated before each test. */
    public const PLAID_TABLES = [
        'plaid_credentials',
        'plaid_items',
        'plaid_item_secrets',
        'plaid_item_sync_states',
        'plaid_accounts',
        'plaid_transactions',
    ];

    protected ?DatabaseProvisioner $provisioner = null;
    protected ?ProvisionOutcome $outcome = null;
    protected ?ConnectionSpec $spec = null;
    protected ?IsolationVerdict $verdict = null;
    protected bool $migrated = false;
    protected bool $skippedClass = false;

    /** Extra tables a subclass seeds, truncated before each test as well. */
    protected array $seedTables = [];

    private static ?string $stateOwner = null;
    private static ?DatabaseProvisioner $sharedProvisioner = null;
    private static ?ProvisionOutcome $sharedOutcome = null;
    private static ?ConnectionSpec $sharedSpec = null;
    private static ?IsolationVerdict $sharedVerdict = null;
    private static bool $sharedMigrated = false;

    /** A class-level failure every test in the class reports (config error, isolation refusal, migration failure). */
    private static ?string $sharedFailure = null;

    protected function getPackageProviders($app): array
    {
        return [PlaidIntegrationServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        if ($this->spec !== null) {
            $app['config']->set('database.default', 'mysql');
            $app['config']->set('database.connections.mysql', $this->spec->toConnectionConfig());
        }

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        // The spec 144 tests describe a world with one optional product at
        // Link, so the suite starts with the investments switch off. Every
        // investments new-link test turns it on itself, and the shipped
        // default is pinned by loading config/plaid-integration.php.
        $app['config']->set('plaid-integration.investments_on_new_links', false);

        // The statements switch starts off for the same reason (the
        // "statements_on_new_links baseline"); each test gets its own
        // statements directory, removed in tearDown.
        $app['config']->set('plaid-integration.statements_on_new_links', false);
        $this->useFreshStatementsPath($app);

        $app['config']->set('eloquent-multichain-bridge.disabled', true);

        $app['config']->set('auth.defaults.guard', 'api');
        $app['config']->set('auth.guards.api', [
            'driver'   => 'session',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model'  => \ClarionApp\Backend\Models\User::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        $app->singleton('multichain', function () {
            return new class {
                public function __call($method, $arguments) { return null; }
                public function publish($stream, $key, $value) { return 'stub-txid'; }
                public function liststreams($stream) { throw new \Exception('not found'); }
                public function create($type, $name, $private) { return null; }
                public function subscribe($stream) { return null; }
            };
        });
    }

    #[Before]
    protected function provisionDatabase(): void
    {
        if (self::$stateOwner !== static::class) {
            self::resetClassState();
            self::$stateOwner = static::class;
            self::acquireDatabase();
        }

        $this->provisioner = self::$sharedProvisioner;
        $this->outcome     = self::$sharedOutcome;
        $this->spec        = self::$sharedSpec;
        $this->verdict     = self::$sharedVerdict;
        $this->migrated    = self::$sharedMigrated;

        if (self::$sharedFailure !== null) {
            $this->skippedClass = true;
            $this->fail(self::$sharedFailure);
        }

        if ($this->outcome === null || !$this->outcome->isAvailable()) {
            $this->handleUnavailable();
        }
    }

    /** Obtain and verify a database for the current class (static state only). */
    private static function acquireDatabase(): void
    {
        self::$sharedProvisioner = new DatabaseProvisioner();
        self::$sharedProvisioner->registerShutdownHandler();

        try {
            self::$sharedOutcome = self::$sharedProvisioner->provision();
        } catch (\RuntimeException $e) {
            self::$sharedFailure = 'Real-database configuration error: '.$e->getMessage();

            return;
        }

        if (!self::$sharedOutcome->isAvailable()) {
            return;
        }

        self::$sharedSpec = self::$sharedOutcome->spec();

        // Constitution §V: verified before anything writes to the instance.
        self::$sharedVerdict = (new IsolationGuard())->check(
            self::$sharedSpec,
            self::$sharedProvisioner->expectedDatabaseName()
        );

        if (!self::$sharedVerdict->isolated) {
            self::$sharedFailure = 'Isolation guard refused: '.self::$sharedVerdict->refusalMessage;

            return;
        }

        if (self::$sharedSpec->origin === 'supplied') {
            $spec = self::$sharedSpec;
            register_shutdown_function(static fn () => self::dropAllTables($spec));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->spec !== null && !$this->skippedClass) {
            $this->app['config']->set('database.default', 'mysql');
            $this->app['config']->set('database.connections.mysql', $this->spec->toConnectionConfig());
        }

        if (!$this->skippedClass && !self::$sharedMigrated) {
            $this->runMigrations();
        }
        $this->migrated = self::$sharedMigrated;

        if (!$this->skippedClass && $this->migrated) {
            $this->truncateTables();
        }
    }

    protected function tearDown(): void
    {
        $this->removeStatementsPath();

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        $spec = self::$sharedSpec;

        if ($spec !== null && $spec->origin === 'supplied' && self::$sharedVerdict?->isolated) {
            self::dropAllTables($spec);
        }

        self::$sharedProvisioner?->teardown();
        self::resetClassState();

        parent::tearDownAfterClass();
    }

    private static function resetClassState(): void
    {
        self::$stateOwner        = null;
        self::$sharedProvisioner = null;
        self::$sharedOutcome     = null;
        self::$sharedSpec        = null;
        self::$sharedVerdict     = null;
        self::$sharedMigrated    = false;
        self::$sharedFailure     = null;
    }

    /** Safe only because the guard proved the schema was empty before the first migration. */
    private static function dropAllTables(ConnectionSpec $spec): void
    {
        try {
            $pdo = self::pdoFor($spec, $spec->database);
            $tables = $pdo->query(
                'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES '
                ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
            )->fetchAll(PDO::FETCH_COLUMN);

            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                $pdo->exec('DROP TABLE IF EXISTS `'.str_replace('`', '', (string) $table).'`');
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (PDOException) {
            // Best effort: the next class's isolation guard reports leftovers.
        }
    }

    /** The package's own migrations, against the verified instance only. */
    private function runMigrations(): void
    {
        $exitCode = Artisan::call('migrate', ['--force' => true]);

        if ($exitCode !== 0) {
            $this->skippedClass = true;
            self::$sharedFailure = 'Migration failed: '.Artisan::output();
            $this->fail(self::$sharedFailure);
        }

        self::$sharedMigrated = true;
        $this->migrated = true;
    }

    private function truncateTables(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (array_unique(array_merge(self::PLAID_TABLES, $this->seedTables)) as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                DB::table($table)->truncate();
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** Before any scenario body: the engine is MariaDB/MySQL and migrated, never a fallback. */
    protected function assertReady(): void
    {
        if ($this->skippedClass) {
            return;
        }

        if ($this->spec === null) {
            $this->markTestSkipped('Database not provisioned (inconclusive)');
        }

        if (!in_array($this->spec->driver, ['mariadb', 'mysql'], true)) {
            $this->fail("Inconclusive: resolved driver is '{$this->spec->driver}', expected MariaDB.");
        }

        if (!$this->migrated) {
            $this->fail('Inconclusive: migrations did not run successfully.');
        }
    }

    private function handleUnavailable(): void
    {
        $this->skippedClass = true;
        $reason = $this->outcome ? $this->outcome->diagnostic() : 'Database unavailable';

        $strict = getenv('PLAID_REAL_DB_STRICT');
        if ($strict === '1' || $strict === 'true') {
            $this->fail("Strict mode: {$reason}");
        }

        $this->markTestSkipped($reason);
    }

    protected function getSpec(): ?ConnectionSpec
    {
        return $this->spec;
    }

    /** A root-level PDO on the provisioned server, optionally on another database. */
    protected static function pdoFor(ConnectionSpec $spec, ?string $database): PDO
    {
        $dsn = "mysql:host={$spec->host};port={$spec->port}".($database !== null ? ";dbname={$database}" : '');

        return new PDO($dsn, $spec->username, $spec->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
