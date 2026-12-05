<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\PlaidIntegration\Logos\HostResolver;
use ClarionApp\PlaidIntegration\Logos\LogoHttp;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\Support\FixedHostResolver;
use Tests\Support\LogoStandInServer;
use Tests\Support\StandInLogoHttp;
use Tests\TestCase;

/**
 * Logo work on the real engine: the database queue on the throwaway MariaDB,
 * the TLS stand-in, and the two seams (research R13). Only the command and a
 * real queue worker run the logo job.
 *
 * For a RealDatabaseTestCase. Call configureLogoQueue() from defineEnvironment()
 * and createLogoQueueTables() from setUp() after parent::setUp().
 */
trait RunsLogoJobs
{
    use SeedsLogoRows;

    protected ?LogoStandInServer $cdn = null;
    protected ?FixedHostResolver $resolver = null;
    protected ?StandInLogoHttp $http = null;

    /** The cache is per process, as on the harness: ShouldBeUnique cannot be what keeps fetches to one. */
    protected function configureLogoQueue($app): void
    {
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

    protected function createLogoQueueTables(): void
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
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->delete();
    }

    /**
     * Start the stand-in and bind only the two seams to it.
     *
     * @param array<string, list<string>> $hostMap overrides over TestCase::LOGO_PUBLIC_HOSTS
     */
    protected function startCdn(array $hostMap = []): LogoStandInServer
    {
        $this->cdn = LogoStandInServer::start();
        $this->resolver = new FixedHostResolver(array_replace(TestCase::LOGO_PUBLIC_HOSTS, $hostMap));
        $this->http = new StandInLogoHttp($this->cdn->port, $this->cdn->caPath());
        $this->app->instance(HostResolver::class, $this->resolver);
        $this->app->instance(LogoHttp::class, $this->http);

        return $this->cdn;
    }

    /** `plaid:tend-logos`, then a real worker for each job it queued (a few at most). */
    protected function tendAndWork(): void
    {
        Artisan::call('plaid:tend-logos');
        for ($i = 0; $i < 5 && DB::table('jobs')->count() > 0; $i++) {
            $this->workOnce();
        }
    }

    protected function workOnce(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) config('plaid-integration.queue', 'default'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->cdn?->destroy();
        $this->cdn = null;

        parent::tearDown();
    }
}
