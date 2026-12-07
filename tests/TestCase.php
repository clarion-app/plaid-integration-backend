<?php

namespace Tests;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase as BaseTestCase;
use ClarionApp\PlaidIntegration\Logos\HostResolver;
use ClarionApp\PlaidIntegration\Logos\LogoHttp;
use Tests\Feature\Concerns\UsesStatementsPath;
use Tests\Support\FixedHostResolver;
use Tests\Support\LogoStandInServer;
use Tests\Support\PlaidStandInServer;
use Tests\Support\StandInLogoHttp;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Fast-suite base class (SQLite :memory:, bridge disabled), following
 * life-log-backend's tests/TestCase.php.
 *
 * No migration is ever run here. Every table is declared by hand;
 * declarePlaidTables() must stay identical, column for column, to
 * database/migrations/2026_12_04_000001_create_plaid_tables.php plus
 * database/migrations/2026_12_05_000001_add_transaction_detail.php plus
 * database/migrations/2026_12_06_000001_add_connection_health.php plus the later add_local_logos,
 * add_on_demand_refresh, add_recurring_streams and add_liabilities migrations.
 */
abstract class TestCase extends BaseTestCase
{
    use UsesStatementsPath;

    /** Sentinels (tasks.md safety rules). Never a real secret. */
    public const SENTINEL_SECRET = 'SENTINEL-PLAID-SECRET-137';
    public const SENTINEL_ACCESS_TOKEN = 'access-sandbox-SENTINEL-137';
    public const SENTINEL_CLIENT_ID = 'SENTINEL-CLIENT-ID-137';

    /** @var list<PlaidStandInServer> servers to stop in tearDown */
    private array $standIns = [];

    /** @var list<LogoStandInServer> logo stand-ins to destroy in tearDown */
    private array $logoStandIns = [];

    /** The seams bindLogoStandIn() put in the container. */
    protected ?FixedHostResolver $logoResolver = null;
    protected ?StandInLogoHttp $logoHttp = null;

    /** Public addresses the stand-in hosts resolve to by default (never contacted: CONNECT_TO moves the socket). */
    public const LOGO_PUBLIC_HOSTS = [
        'logos.stand-in.test'      => ['93.184.215.14'],
        'redirect.stand-in.test'   => ['93.184.215.15'],
        'untrusted.stand-in.test'  => ['93.184.215.16'],
        'other.stand-in.test'      => ['93.184.215.17'],
        'third.stand-in.test'      => ['93.184.215.18'],
        'fourth.stand-in.test'     => ['93.184.215.19'],
    ];

    protected function getPackageProviders($app): array
    {
        return [
            PlaidIntegrationServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        // The spec 144 tests describe a world with one optional product at
        // Link, so the suite starts with the investments switch off. Every
        // investments new-link test turns it on itself, and the shipped
        // default is pinned by loading config/plaid-integration.php.
        $app['config']->set('plaid-integration.investments_on_new_links', false);

        // The spec 144 and 145 tests describe a world with at most two optional
        // products at Link, so the suite also starts with the statements switch
        // off (the "statements_on_new_links baseline"). Every statements
        // new-link test turns it on itself, and the shipped default is pinned
        // by loading config/plaid-integration.php. Each test gets its own
        // statements directory, removed in tearDown.
        $app['config']->set('plaid-integration.statements_on_new_links', false);
        $this->useFreshStatementsPath($app);

        // Disable bridge by default — tests opt in via enableRecordingBridge()
        $app['config']->set('eloquent-multichain-bridge.disabled', true);

        // Session-driver api guard so actingAs() works.
        $app['config']->set('auth.defaults.guard', 'api');
        $app['config']->set('auth.guards.api', [
            'driver'   => 'session',
            'provider' => 'users',
        ]);
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model'  => User::class,
        ]);

        // A real database queue: sync and removal tests dispatch the job and
        // run it with queue:work --once (tasks.md "Drive the job").
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver'       => 'database',
            'connection'   => null,
            'table'        => 'jobs',
            'queue'        => 'default',
            'retry_after'  => 90,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.batching', [
            'database' => 'sqlite',
            'table'    => 'job_batches',
        ]);
        $app['config']->set('queue.failed', [
            'driver'   => 'database-uuids',
            'database' => 'sqlite',
            'table'    => 'failed_jobs',
        ]);

        // Database cache, so Cache::lock and ShouldBeUnique locks are real rows.
        $app['config']->set('cache.default', 'database');
        $app['config']->set('cache.stores.database', [
            'driver'          => 'database',
            'connection'      => null,
            'table'           => 'cache',
            'lock_connection' => null,
            'lock_table'      => 'cache_locks',
        ]);
    }

    protected function defineEnvironment($app): void
    {
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        // Stub multichain service (no-op by default)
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

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('data_stream_registries', function (Blueprint $table) {
            $table->id();
            $table->string('class_name')->unique();
            $table->string('data_stream');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });

        $this->declarePlaidTables();
    }

    /**
     * The package tables, exactly per data-model.md. Keep identical to the
     * four package migrations (create_plaid_tables, add_transaction_detail,
     * add_connection_health and add_local_logos), columns, indexes and defaults.
     */
    protected function declarePlaidTables(): void
    {
        Schema::create('plaid_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('environment', 16);
            $table->text('client_id');
            $table->text('secret');
            $table->string('key_fingerprint', 64);
            $table->string('redirect_uri', 512)->nullable();
            $table->timestamp('secret_updated_at');
            $table->timestamps();
            $table->softDeletes();

            $table->unique('user_id'); // one key set per user; DELETE force-deletes (D5)
        });

        Schema::create('plaid_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('plaid_item_id', 64);
            $table->string('institution_id', 64)->nullable();
            $table->string('institution_name', 255);
            $table->string('key_fingerprint', 64);
            $table->timestamp('disconnected_at')->nullable();
            $table->dateTime('consent_expires_at')->nullable();
            $table->dateTime('bank_last_success_at')->nullable();
            $table->dateTime('bank_last_failure_at')->nullable();
            $table->timestamp('health_checked_at')->nullable();
            $table->string('health_problem', 255)->nullable();
            $table->timestamp('repaired_at')->nullable();
            $table->timestamp('recurring_received_at')->nullable();
            $table->string('consented_products', 255)->default('transactions');
            $table->timestamp('consented_products_at')->nullable();
            $table->string('country_codes', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_institutions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('institution_id', 64);
            $table->string('name', 255)->nullable();
            $table->string('website', 512)->nullable();
            $table->boolean('oauth')->nullable();
            $table->string('health', 16)->nullable();
            $table->timestamp('health_checked_at')->nullable();
            $table->boolean('supports_liabilities')->nullable();
            $table->boolean('supports_investments')->nullable();
            $table->boolean('supports_statements')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'institution_id']);
        });

        Schema::create('plaid_merchant_logos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('url', 512);
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->char('claim_token', 36)->nullable();
            $table->dateTime('last_attempt_at')->nullable();
            $table->string('failure', 32)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->uuid('image_id')->nullable();
            $table->dateTime('stored_at')->nullable();
            $table->timestamps();

            $table->unique('url');
            $table->index(['status', 'next_attempt_at']);
            $table->index('image_id');
        });

        Schema::create('plaid_logo_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('content_sha256', 64)->unique();
            $table->string('format', 8);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedInteger('byte_size');
            $table->binary('data');
            $table->timestamps();
        });

        Schema::create('plaid_institution_logos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('institution_id', 64);
            $table->uuid('served_id');
            $table->char('content_sha256', 64);
            $table->string('format', 8);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedInteger('byte_size');
            $table->mediumText('data');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'institution_id']);
            $table->unique('served_id');
        });

        Schema::create('plaid_item_health_polls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->timestamp('next_check_at')->nullable()->index();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('recheck_due_at')->nullable();
            $table->timestamp('last_recheck_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestamps();
        });

        Schema::create('plaid_institution_polls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('institution_id', 64);
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->unsignedTinyInteger('consecutive_failures')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'institution_id']);
        });

        Schema::create('plaid_item_secrets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->text('access_token');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plaid_item_sync_states', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('status', 24);
            $table->string('attention_reason', 48)->nullable();
            $table->text('cursor')->nullable();
            $table->string('update_status', 48)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error_message', 255)->nullable();
            $table->unsignedTinyInteger('retry_count')->default(0);
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamp('readiness_deadline')->nullable();
            $table->timestamp('sync_requested_at')->nullable();
            $table->timestamp('sync_started_at')->nullable();
            $table->timestamp('sync_heartbeat_at')->nullable();
            $table->timestamp('sync_finished_at')->nullable();
            $table->timestamp('removal_requested_at')->nullable();
            $table->boolean('removal_keep_data')->nullable();
            $table->boolean('revoke_unconfirmed')->default(false);
            $table->string('detail_backfill', 16)->default('pending');
            $table->timestamp('detail_backfill_started_at')->nullable();
            $table->timestamp('transactions_changed_at')->nullable();
            $table->unsignedBigInteger('transactions_change_seq')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plaid_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('plaid_item_id')->index();
            $table->string('plaid_account_id', 64);
            $table->string('name', 255);
            $table->string('official_name', 255)->nullable();
            $table->string('mask', 16)->nullable();
            $table->string('type', 32);
            $table->string('subtype', 48)->nullable();
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official');
            $table->decimal('current_balance', 19, 4)->nullable();
            $table->decimal('available_balance', 19, 4)->nullable();
            $table->timestamp('balance_updated_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            // SQLite would turn a 19-digit decimal into a REAL and lose digits;
            // text keeps the exact string the way MariaDB's DECIMAL(19,4) does.
            $table->string('credit_limit', 24)->nullable();
            $table->timestamp('balance_realtime_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
        });

        Schema::create('plaid_bank_fetches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->unsignedTinyInteger('checks_used')->default(0);
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('check_requested_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->index(['state', 'next_check_at']);
        });

        Schema::create('plaid_balance_reads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_account_id')->unique();
            $table->uuid('plaid_item_id')->index();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->decimal('baseline_current', 19, 4)->nullable();
            $table->decimal('baseline_available', 19, 4)->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_action_memos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id');
            $table->uuid('user_id');
            $table->string('action', 24);
            $table->string('kind', 16);
            $table->string('message', 255);
            $table->timestamp('answered_at');
            $table->timestamp('retry_at');
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['plaid_item_id', 'action']);
        });

        Schema::create('plaid_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_account_id');
            $table->string('plaid_transaction_id', 64);
            $table->string('pending_transaction_id', 64)->nullable();
            $table->date('date');
            $table->date('authorized_date')->nullable();
            $table->string('name', 512);
            $table->string('merchant_name', 255)->nullable();
            $table->decimal('amount', 19, 4);
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official');
            $table->string('category_primary', 128)->nullable();
            $table->string('category_detailed', 128)->nullable();
            $table->boolean('pending');
            $table->string('payment_channel', 16)->nullable();
            $table->string('merchant_website', 255)->nullable();
            $table->string('merchant_entity_id', 64)->nullable();
            $table->string('category_confidence', 16)->nullable();
            $table->dateTime('transaction_datetime')->nullable();
            $table->dateTime('authorized_datetime')->nullable();
            $table->string('check_number', 64)->nullable();
            $table->string('account_owner', 255)->nullable();
            $table->string('original_description', 512)->nullable();
            $table->string('logo_url', 512)->nullable();
            $table->string('category_icon_url', 512)->nullable();
            $table->string('location_address', 255)->nullable();
            $table->string('location_city', 128)->nullable();
            $table->string('location_region', 128)->nullable();
            $table->string('location_postal_code', 32)->nullable();
            $table->string('location_country', 32)->nullable();
            $table->string('location_store_number', 64)->nullable();
            $table->decimal('location_lat', 9, 6)->nullable();
            $table->decimal('location_lon', 10, 6)->nullable();
            $table->string('payment_reference_number', 128)->nullable();
            $table->string('payment_ppd_id', 128)->nullable();
            $table->string('payment_payee', 255)->nullable();
            $table->string('payment_payer', 255)->nullable();
            $table->string('payment_by_order_of', 255)->nullable();
            $table->string('payment_method', 64)->nullable();
            $table->string('payment_processor', 128)->nullable();
            $table->string('payment_reason', 255)->nullable();
            $table->mediumText('counterparties')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_transaction_id']);
            $table->index(['user_id', 'date']);
            $table->index(['plaid_account_id', 'date']);
            $table->index(['user_id', 'payment_channel', 'date'], 'plaid_transactions_user_channel_date_index');
            $table->index('logo_url', 'plaid_transactions_logo_url_index');
            $table->index(['user_id', 'pending_transaction_id'], 'plaid_transactions_user_pending_index');
        });

        Schema::create('plaid_recurring_streams', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->string('plaid_stream_id', 64);
            $table->string('direction', 8);
            $table->string('description', 512);
            $table->string('merchant_name', 255)->nullable();
            $table->string('frequency', 16);
            $table->string('category_primary', 128)->nullable();
            $table->string('category_detailed', 128)->nullable();
            $table->decimal('average_amount', 19, 4)->nullable();
            $table->string('average_currency_code', 16)->nullable();
            $table->boolean('average_currency_is_official');
            $table->decimal('last_amount', 19, 4)->nullable();
            $table->string('last_currency_code', 16)->nullable();
            $table->boolean('last_currency_is_official');
            $table->date('first_date')->nullable();
            $table->date('last_date')->nullable();
            $table->date('predicted_next_date')->nullable();
            $table->boolean('plaid_is_active');
            $table->string('plaid_status', 24);
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 16)->nullable();
            $table->mediumText('transaction_ids');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_stream_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_recurring_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->unsignedBigInteger('claimed_change_seq')->default(0);
            $table->unsignedBigInteger('seen_change_seq')->default(0);
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_liabilities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->string('kind', 16);
            $table->text('aprs');
            $table->boolean('is_overdue')->nullable();
            $table->decimal('last_payment_amount', 19, 4)->nullable();
            $table->date('last_payment_date')->nullable();
            $table->decimal('last_statement_balance', 19, 4)->nullable();
            $table->date('last_statement_issue_date')->nullable();
            $table->decimal('minimum_payment_amount', 19, 4)->nullable();
            $table->date('next_payment_due_date')->nullable();
            $table->decimal('interest_rate_percentage', 10, 6)->nullable();
            $table->string('interest_rate_type', 16)->nullable();
            $table->decimal('origination_principal_amount', 19, 4)->nullable();
            $table->date('origination_date')->nullable();
            $table->decimal('outstanding_interest_amount', 19, 4)->nullable();
            $table->date('expected_payoff_date')->nullable();
            $table->string('loan_name', 255)->nullable();
            $table->string('loan_status_type', 32)->nullable();
            $table->date('loan_status_end_date')->nullable();
            $table->string('repayment_plan_type', 48)->nullable();
            $table->string('repayment_plan_description', 255)->nullable();
            $table->date('maturity_date')->nullable();
            $table->decimal('next_monthly_payment', 19, 4)->nullable();
            $table->decimal('past_due_amount', 19, 4)->nullable();
            $table->decimal('current_late_fee', 19, 4)->nullable();
            $table->decimal('escrow_balance', 19, 4)->nullable();
            $table->string('loan_type_description', 255)->nullable();
            $table->string('loan_term', 64)->nullable();
            $table->timestamp('received_at');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_liability_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->string('recent_requests', 64)->default('');
            $table->timestamp('received_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_consent_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id');
            $table->uuid('user_id');
            $table->string('product', 32);
            $table->string('state', 16)->default('idle');
            $table->timestamp('started_at')->nullable();
            $table->uuid('confirm_attempt_id')->nullable();
            $table->timestamp('confirm_claimed_at')->nullable();
            $table->unsignedTinyInteger('confirm_attempts')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['plaid_item_id', 'product']);
        });

        Schema::create('plaid_product_refusals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('key_fingerprint', 64);
            $table->string('product', 32);
            $table->timestamp('retry_at');
            $table->string('last_error_code', 64)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'key_fingerprint', 'product']);
        });

        Schema::create('plaid_securities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('plaid_security_id', 64);
            $table->string('name', 255)->nullable();
            $table->string('ticker_symbol', 32)->nullable();
            $table->string('type', 32)->nullable();
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official')->default(false);
            $table->timestamp('described_at');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_security_id']);
            $table->index('user_id');
        });

        Schema::create('plaid_investment_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->mediumText('holdings')->default('[]');
            $table->unsignedInteger('holdings_count')->default(0);
            $table->boolean('holdings_truncated')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_investment_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->timestamp('holdings_received_at')->nullable();
            $table->timestamp('transactions_received_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_account_id']);
            $table->index(['user_id', 'plaid_item_id']);
        });

        Schema::create('plaid_investment_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id');
            $table->uuid('plaid_account_id');
            $table->string('plaid_investment_transaction_id', 64);
            $table->uuid('security_id')->nullable();
            $table->date('date');
            $table->string('type', 16)->nullable();
            $table->string('subtype', 48)->nullable();
            $table->string('name', 255)->nullable();
            $table->decimal('quantity', 32, 10)->nullable();
            $table->decimal('price', 28, 10)->nullable();
            $table->decimal('amount', 24, 6)->nullable();
            $table->decimal('fees', 24, 6)->nullable();
            $table->string('currency_code', 16)->nullable();
            $table->boolean('currency_is_official')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_investment_transaction_id'], 'plaid_inv_tx_user_tx_id_unique');
            $table->index(['user_id', 'plaid_account_id', 'date'], 'plaid_inv_tx_user_account_date_index');
            $table->index('plaid_item_id');
        });

        Schema::create('plaid_investment_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->uuid('user_id');
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('progress_at')->nullable();
            $table->string('recent_requests', 64)->default('');
            $table->timestamp('completed_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->string('holdings_outcome', 16)->nullable();
            $table->string('transactions_outcome', 16)->nullable();
            $table->string('failed_part', 16)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->date('complete_through')->nullable();
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->boolean('window_full')->default(false);
            $table->unsignedInteger('next_offset')->default(0);
            $table->unsignedInteger('window_total')->nullable();
            $table->unsignedInteger('seen_count')->default(0);
            $table->unsignedTinyInteger('incomplete_reads')->default(0);
            $table->timestamp('gap_noted_at')->nullable();
            $table->timestamp('first_complete_at')->nullable();
            $table->timestamp('last_full_read_at')->nullable();
            $table->timestamp('history_settled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_investment_owner_locks', function (Blueprint $table) {
            $table->uuid('user_id')->primary();
            $table->timestamp('locked_at');
        });

        Schema::create('plaid_statements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('plaid_item_id')->index();
            $table->uuid('plaid_account_id');
            $table->string('plaid_statement_id', 128);
            $table->unsignedSmallInteger('period_year')->nullable();
            $table->unsignedTinyInteger('period_month')->nullable();
            $table->date('posted_on')->nullable();
            $table->string('document_state', 24)->default('waiting');
            $table->unsignedBigInteger('document_bytes')->nullable();
            $table->timestamp('stored_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['user_id', 'plaid_statement_id'], 'plaid_statements_user_statement_unique');
            $table->index(['user_id', 'plaid_account_id', 'period_year', 'period_month'], 'plaid_statements_user_account_period_index');
        });

        Schema::create('plaid_statement_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('plaid_item_id')->unique();
            $table->string('state', 16)->default('idle');
            $table->uuid('attempt_id')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('progress_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('first_listed_at')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('recent_requests', 255)->nullable();
            $table->timestamp('refreshed_at')->nullable();
            $table->string('refresh_outcome', 16)->nullable();
            $table->timestamp('refresh_unavailable_until')->nullable();
            $table->uuid('download_attempt_id')->nullable();
            $table->uuid('download_statement_id')->nullable();
            $table->timestamp('download_started_at')->nullable();
            $table->timestamp('download_queued_at')->nullable();
            $table->timestamp('storage_full_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plaid_statement_downloads', function (Blueprint $table) {
            $table->uuid('statement_id')->primary();
            $table->uuid('plaid_item_id');
            $table->uuid('attempt_id')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('first_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('file_name', 41)->nullable();
            $table->unsignedBigInteger('file_bytes')->nullable();
            $table->timestamp('stored_at')->nullable();
            $table->timestamps();

            $table->index(['plaid_item_id', 'next_attempt_at'], 'plaid_statement_downloads_item_next_index');
            $table->index('file_name');
        });

        Schema::create('plaid_statement_store_locks', function (Blueprint $table) {
            $table->string('name', 16)->primary();
            $table->timestamp('locked_at');
        });
    }

    /**
     * Turn the bridge on with a recording spy in place of MultiChain.
     *
     * The bridged models name their own $stream, so no data_stream_registries
     * row is needed.
     */
    public function enableRecordingBridge(): RecordingMultiChain
    {
        $spy = new RecordingMultiChain();
        $this->app->singleton('multichain', fn () => $spy);
        // The facade caches the resolved instance.
        \ClarionApp\MultiChain\Facades\MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);

        return $spy;
    }

    protected function makeUser(array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'id'       => (string) Str::uuid(),
            'name'     => 'Test User '.Str::random(6),
            'email'    => Str::random(10).'@example.test',
            'password' => 'not-a-real-hash',
        ]);
    }

    /**
     * Script Plaid's HTTP responses (PlaidResponses builders, Throwables or
     * callables) and bind the transport's Guzzle client into the container.
     * The real PlaidClient still runs.
     */
    protected function scriptPlaid(array $responses = []): ScriptedPlaidTransport
    {
        $transport = ScriptedPlaidTransport::make();
        foreach ($responses as $response) {
            $transport->push($response);
        }
        $transport->bind($this->app);

        return $transport;
    }

    /** Store the sentinel keys as $user's Plaid credentials. */
    protected function sentinelCredentials(User $user, string $environment = 'sandbox', ?string $redirectUri = null): PlaidCredential
    {
        $credential = new PlaidCredential();
        $credential->forceFill([
            'user_id'           => $user->id,
            'environment'       => $environment,
            'client_id'         => self::SENTINEL_CLIENT_ID,
            'secret'            => self::SENTINEL_SECRET,
            'key_fingerprint'   => KeyFingerprint::of($environment, self::SENTINEL_CLIENT_ID),
            'redirect_uri'      => $redirectUri,
            'secret_updated_at' => now(),
        ])->save();

        return $credential->fresh();
    }

    /**
     * A ScriptedPlaidTransport in path-routed mode, bound into the container.
     * Script each Plaid path with ->route($path, ...$responses).
     */
    protected function scriptPlaidRoutes(): ScriptedPlaidTransport
    {
        $transport = ScriptedPlaidTransport::make();
        $transport->bind($this->app);

        return $transport;
    }

    /** The package's API URL for $path (prefix from extra.clarion.app-name). */
    protected function api(string $path): string
    {
        return '/api/clarion-app/plaid-integration'.$path;
    }

    /**
     * One real queue worker takes one job off the database queue (tasks.md
     * "Drive the job, not the handler"). A job must already be queued.
     */
    protected function workQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) config('plaid-integration.queue', 'default'),
        ]);
    }

    /** @return list<array> the decoded payloads of the jobs waiting on the database queue */
    protected function queuedJobPayloads(): array
    {
        return DB::table('jobs')->orderBy('id')->pluck('payload')
            ->map(fn ($payload) => json_decode((string) $payload, true))
            ->all();
    }

    /** @return list<object> the unserialized commands waiting on the database queue */
    protected function queuedCommands(): array
    {
        return array_map(
            fn (array $payload) => unserialize($payload['data']['command']),
            $this->queuedJobPayloads()
        );
    }

    protected function assertNoFailedJobs(): void
    {
        $failures = DB::table('failed_jobs')->pluck('exception')
            ->map(fn ($e) => strtok((string) $e, "\n"))
            ->all();

        $this->assertSame([], $failures, "no queued job may fail; failed:\n".implode("\n", $failures));
    }

    /**
     * Replace the broadcasting transport with a recorder (or one that throws).
     * The package's events and Laravel's broadcast pipeline run unchanged.
     */
    protected function recordBroadcasts(bool $throws = false): RecordingBroadcaster
    {
        $recorder = new RecordingBroadcaster($throws);
        $manager = $this->app->make(BroadcastManager::class);
        $manager->extend('recording', fn () => $recorder);
        config([
            'broadcasting.default'                => 'recording',
            'broadcasting.connections.recording'  => ['driver' => 'recording'],
        ]);
        $manager->purge('recording');

        return $recorder;
    }

    /** Start the php -S stand-in Plaid server; it is stopped in tearDown. */
    protected function startPlaidStandIn(): PlaidStandInServer
    {
        $server = PlaidStandInServer::start();
        $this->standIns[] = $server;

        return $server;
    }

    /** Start the TLS logo stand-in; it is destroyed in tearDown. */
    protected function startLogoStandIn(): LogoStandInServer
    {
        $server = LogoStandInServer::start();
        $this->logoStandIns[] = $server;

        return $server;
    }

    /**
     * Bind the two logo seams and nothing else: HostResolver to a
     * FixedHostResolver (the stand-in hosts resolve to public addresses unless
     * $hostMap says otherwise) and LogoHttp to a StandInLogoHttp that sends
     * the socket to $server. AddressPolicy is never bound or changed.
     *
     * @param array<string, list<string>> $hostMap overrides over LOGO_PUBLIC_HOSTS
     */
    protected function bindLogoStandIn(LogoStandInServer $server, array $hostMap = []): FixedHostResolver
    {
        $this->logoResolver = new FixedHostResolver(array_replace(self::LOGO_PUBLIC_HOSTS, $hostMap));
        $this->logoHttp = new StandInLogoHttp($server->port, $server->caPath());

        $this->app->instance(HostResolver::class, $this->logoResolver);
        $this->app->instance(LogoHttp::class, $this->logoHttp);

        return $this->logoResolver;
    }

    protected function tearDown(): void
    {
        foreach ($this->standIns as $server) {
            $server->stop();
        }
        $this->standIns = [];

        foreach ($this->logoStandIns as $server) {
            $server->destroy();
        }
        $this->logoStandIns = [];

        $this->removeStatementsPath();

        parent::tearDown();
    }
}
