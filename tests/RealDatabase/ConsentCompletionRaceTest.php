<?php

namespace Tests\RealDatabase;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB: a
 * started consent step is completed by two forked requests through the HTTP
 * kernel, released together. Plaid is asked for /item/get exactly once, the
 * record names liabilities once, one request answers `granted` and the other
 * `confirming` or `already_consented`, and nothing deadlocks or times out.
 * Then eight forked `plaid:check-liabilities` runs ask for /liabilities/get
 * exactly once between them.
 *
 * Plaid is scripted at the HTTP transport; the counts are written to a file
 * every process shares. Children reconnect on their own connections and end
 * with SIGKILL (see MakesHealthLinks).
 */
#[Group('real-db')]
class ConsentCompletionRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    #[Test]
    public function two_completions_released_together_make_one_item_get_and_eight_checks_make_one_liability_request(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }

        $this->ownerWithKeys();
        $itemId = $this->cardLinkOnMariaDb('race');
        $dir = $this->tempDir('plaid-consent-race');
        $log = "{$dir}/calls.log";

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function (RequestInterface $request) use ($log) {
            self::logLine($log, 'item');
            // Long enough that the other completion arrives while this one is in flight.
            usleep(400_000);

            return PlaidResponses::itemGet(consentedProducts: ['liabilities', 'transactions']);
        });
        $plaid->routeAlways('/liabilities/get', function () use ($log) {
            self::logLine($log, 'liabilities');
            usleep(300_000);

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-race-card')]);
        });

        $pids = [];
        try {
            $this->startConsentOf($itemId)->assertOk();
            $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->value('state'), 'premise: the step is started');
            $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: a link from before the feature');

            foreach (['a', 'b'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $itemId) {
                    self::awaitGo($dir, $role);
                    $response = $this->finishConsentOf($itemId);

                    return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome'), 'message' => $response->json('consent.message')];
                });
            }
            $this->releaseWhenReady($dir, ['a', 'b']);
            $this->waitForChildren($pids);

            $outcomes = [];
            foreach (['a', 'b'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(200, $result['value']['status'], "{$role}: answered 200");
                $outcomes[] = $result['value']['outcome'];
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame(['item'], self::readLines($log), 'exactly one /item/get');

            $this->assertCount(1, array_filter($outcomes, fn ($o) => $o === 'granted'), 'exactly one completion answered granted');
            $others = array_values(array_filter($outcomes, fn ($o) => $o !== 'granted'));
            $this->assertCount(1, $others);
            $this->assertContains($others[0], ['confirming', 'already_consented'], 'the other answered confirming or already_consented');

            $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'the record holds liabilities once');
            $step = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->sole();
            $this->assertSame(['idle', 'granted'], [$step->state, $step->outcome]);
            $this->assertSame(1, (int) $step->confirm_attempts);
            $this->assertNotNull($step->confirmed_at);

            // Eight runs of the command at once.
            $pids = [];
            for ($i = 1; $i <= 8; $i++) {
                $role = 'run'.$i;
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-liabilities');
                });
            }
            $this->releaseWhenReady($dir, array_map(fn (int $i) => 'run'.$i, range(1, 8)));
            $this->waitForChildren($pids);
            for ($i = 1; $i <= 8; $i++) {
                $result = $this->childResult($dir, 'run'.$i);
                $this->assertIsArray($result, "run{$i} finished and reported");
                $this->assertTrue($result['ok'], "run{$i}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "run{$i} exited 0");
            }

            $this->assertSame(['item', 'liabilities'], self::readLines($log), 'exactly one /liabilities/get among the eight runs');
            $this->assertSame(1, DB::table('plaid_liabilities')->where('plaid_item_id', $itemId)->count(), 'the card\'s detail is stored once');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
