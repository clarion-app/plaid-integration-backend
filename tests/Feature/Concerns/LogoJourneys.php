<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\TestHandler;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LogoStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * The common ground of the logo tests: a user with keys, scripted Plaid, a
 * TLS logo stand-in and the two seams bound (spec 141 R13). Addresses reach
 * the tables the way they do in production, through POST /items and the queued
 * download; the logo work then runs only through `plaid:tend-logos` and the
 * queue (tasks.md "Drive the job").
 *
 * For a Tests\TestCase; do not also use LinksInstitutions or SeedsLogoRows
 * (this includes both).
 */
trait LogoJourneys
{
    use LinksInstitutions, SeedsLogoRows;

    protected User $user;
    protected ScriptedPlaidTransport $plaid;
    protected LogoStandInServer $cdn;

    /**
     * @param array<string, list<string>> $hostMap overrides over TestCase::LOGO_PUBLIC_HOSTS
     * @param bool $bind false leaves the production HostResolver and LogoHttp in place
     */
    protected function setUpLogoJourney(array $hostMap = [], bool $bind = true): void
    {
        $this->travelTo('2026-12-05 09:00:00');
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->cdn = $this->startLogoStandIn();
        if ($bind) {
            $this->bindLogoStandIn($this->cdn, $hostMap);
        }
    }

    /**
     * Link and download once, one transaction per address (the same address
     * may repeat). Returns the link's id.
     *
     * @param list<?string> $urls
     */
    protected function syncAddresses(array $urls, string $plaidItemId = 'item-fixture-0001'): string
    {
        $transactions = [];
        foreach (array_values($urls) as $i => $url) {
            $transactions[] = PlaidResponses::transaction("tx-{$plaidItemId}-{$i}", 'acc-1', logoUrl: $url);
        }

        return $this->linkAndSync($this->user, $this->plaid, $transactions, [PlaidResponses::account('acc-1')], null, $plaidItemId);
    }

    /** The merchant logo row of $url, asserting that discovery made one. */
    protected function rowOf(string $url): object
    {
        $row = $this->logoRow($url);
        $this->assertNotNull($row, "discovery made a merchant logo row for {$url}");

        return $row;
    }

    /**
     * Assert what the node remembers about one address.
     *
     * @param ?int $attempts null skips the check
     */
    protected function assertLogoOutcome(string $url, string $status, ?string $failure, ?int $attempts = null, ?int $httpStatus = null, string $message = ''): void
    {
        $row = $this->rowOf($url);
        $label = $message !== '' ? $message : $url;

        $this->assertSame($status, $row->status, "status of {$label}");
        $this->assertSame($failure, $row->failure, "failure of {$label}");
        if ($attempts !== null) {
            $this->assertSame($attempts, (int) $row->attempts, "attempts of {$label}");
        }
        $this->assertSame($httpStatus, $row->http_status === null ? null : (int) $row->http_status, "http_status of {$label}");
        if ($failure !== null) {
            $this->assertContains($failure, LogoFailure::codes(), "{$label}: a catalogue code");
        }
    }

    /** `plaid:tend-logos` through Artisan; returns the exit code. */
    protected function tend(): int
    {
        return \Illuminate\Support\Facades\Artisan::call('plaid:tend-logos');
    }

    /** @return list<string> the class base names of the jobs waiting on the queue */
    protected function queuedJobNames(): array
    {
        return array_map(
            fn (array $payload) => class_basename((string) ($payload['displayName'] ?? '')),
            $this->queuedJobPayloads()
        );
    }

    /**
     * Run tend $perMinute times a minute for $minutes minutes, with a worker
     * after the last run of each minute; never more than one job is queued.
     */
    protected function tendRepeatedly(int $minutes, int $perMinute): void
    {
        for ($m = 0; $m < $minutes; $m++) {
            $this->travel(1)->minutes();
            for ($i = 0; $i < $perMinute; $i++) {
                $this->tend();
                $this->assertLessThanOrEqual(1, DB::table('jobs')->count(), 'ShouldBeUnique: at most one logo job is queued');
            }
            for ($i = 0; $i < 5 && DB::table('jobs')->count() > 0; $i++) {
                $this->workQueueOnce();
            }
        }
    }

    /** Capture what the application logs from now on. */
    protected function captureLogs(): TestHandler
    {
        config([
            'logging.default'          => 'logo-capture',
            'logging.channels.logo-capture' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);

        /** @var TestHandler $handler */
        $handler = $this->app->make('log')->channel('logo-capture')->getLogger()->getHandlers()[0];

        return $handler;
    }
}
