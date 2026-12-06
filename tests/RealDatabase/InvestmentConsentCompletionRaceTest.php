<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB: investments consent steps completed by forked requests
 * through the HTTP kernel, released together.
 *
 * 1. Two completions of one started step: Plaid is asked for /item/get once,
 *    the record names investments once, one request answers `granted` and
 *    the other `confirming` or `already_consented`.
 * 2. A liabilities completion and an investments completion of one link at
 *    once: both products are recorded, neither is undone, and each step row
 *    is touched only by its own product.
 * 3. Two different links' first investments starts and then completions at
 *    once, neither with a step row yet: no deadlock and no 500.
 *
 * Plaid is scripted at the HTTP transport and shared by file with the
 * children, which reconnect on their own connections.
 */
#[Group('real-db')]
class InvestmentConsentCompletionRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    private const MEET_SECONDS = 20.0;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks', 'plaid_liabilities', 'plaid_liability_checks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the race test');
        }
    }

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    /** In a child: stop until $count files named "{prefix}-*" exist in $dir. */
    private static function meet(string $dir, string $prefix, string $role, int $count = 2): void
    {
        touch("{$dir}/{$prefix}-{$role}");
        $deadline = microtime(true) + self::MEET_SECONDS;
        while (microtime(true) < $deadline) {
            clearstatcache();
            if (count(glob("{$dir}/{$prefix}-*") ?: []) >= $count) {
                return;
            }
            usleep(5_000);
        }
    }

    private function keyOfRequest(RequestInterface $request): string
    {
        return substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
    }

    private function addCard(string $itemId, string $key): void
    {
        $account = new PlaidAccount();
        $account->forceFill([
            'id'                   => DeterministicId::account($this->userId, 'acc-'.$key.'-card'),
            'user_id'              => $this->userId,
            'plaid_item_id'        => $itemId,
            'plaid_account_id'     => 'acc-'.$key.'-card',
            'name'                 => 'Fixture card',
            'mask'                 => '4444',
            'type'                 => 'credit',
            'subtype'              => 'credit card',
            'currency_code'        => 'USD',
            'currency_is_official' => true,
        ])->save();
    }

    private function startOf(string $itemId, string $product): \Illuminate\Testing\TestResponse
    {
        return $this->consentPost('/link-token', ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product]);
    }

    private function finishOf(string $itemId, string $product): \Illuminate\Testing\TestResponse
    {
        return $this->consentPost('/items/'.$itemId.'/repaired', ['mode' => 'consent', 'product' => $product]);
    }

    private function step(string $itemId, string $product): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', $product)->first();

        return $row === null ? null : (array) $row;
    }

    #[Test]
    public function two_investments_completions_released_together_make_one_item_get_and_record_the_product_once(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->investmentLinkOnMariaDb('race', 'transactions');
        $dir = $this->tempDir('plaid-investment-consent-race');
        $log = "{$dir}/calls.log";

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function () use ($log) {
            self::logLine($log, 'item');
            usleep(400_000); // long enough that the other completion arrives while this one is in flight

            return PlaidResponses::itemGet(consentedProducts: ['investments', 'transactions']);
        });

        $pids = [];
        try {
            $this->startOf($itemId, 'investments')->assertOk();
            $this->assertSame('started', $this->step($itemId, 'investments')['state'], 'premise: the step is started');
            $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: no product yet');

            foreach (['a', 'b'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $itemId) {
                    self::awaitGo($dir, $role);
                    $response = $this->finishOf($itemId, 'investments');

                    return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome'), 'product' => $response->json('consent.product')];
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
                $this->assertSame('investments', $result['value']['product']);
                $outcomes[] = $result['value']['outcome'];
            }
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame(['item'], self::readLines($log), 'exactly one /item/get');
            $this->assertCount(1, array_filter($outcomes, fn ($o) => $o === 'granted'), 'exactly one completion answered granted');
            $others = array_values(array_filter($outcomes, fn ($o) => $o !== 'granted'));
            $this->assertCount(1, $others);
            $this->assertContains($others[0], ['confirming', 'already_consented']);

            $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'the record holds investments once');
            $step = $this->step($itemId, 'investments');
            $this->assertSame(['idle', 'granted'], [$step['state'], $step['outcome']]);
            $this->assertSame(1, (int) $step['confirm_attempts']);
            $this->assertNotNull($step['confirmed_at']);
            $this->assertCount(1, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->get(), 'one step row, the product\'s own');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_liabilities_completion_and_an_investments_completion_of_one_link_at_once_record_both_and_touch_only_their_own_step(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->investmentLinkOnMariaDb('both', 'transactions');
        $this->addCard($itemId, 'both');
        $dir = $this->tempDir('plaid-investment-both-race');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function () use ($dir) {
            // Both consents were given in Link before either completion is called; each answer is held until the other is in flight too.
            self::meet($dir, 'asked', (string) getmypid());

            return PlaidResponses::itemGet(consentedProducts: ['investments', 'liabilities', 'transactions']);
        });

        $deadlocks = $this->deadlocks();
        $pids = [];
        try {
            $this->startOf($itemId, 'investments')->assertOk();
            $this->startOf($itemId, 'liabilities')->assertOk();
            $this->assertSame(2, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('state', 'started')->count(), 'premise: both steps are started');

            foreach (['liabilities', 'investments'] as $product) {
                $pids[$product] = $this->forkChild($dir, $product, function () use ($dir, $product, $itemId) {
                    self::awaitGo($dir, $product);
                    $response = $this->finishOf($itemId, $product);

                    return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome'), 'product' => $response->json('consent.product')];
                });
            }
            $this->releaseWhenReady($dir, ['liabilities', 'investments']);
            $this->waitForChildren($pids);

            foreach (['liabilities', 'investments'] as $product) {
                $result = $this->childResult($dir, $product);
                $this->assertIsArray($result, "{$product} finished and reported");
                $this->assertTrue($result['ok'], "{$product}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(['status' => 200, 'outcome' => 'granted', 'product' => $product], $result['value']);
            }
            $this->assertCount(2, glob("{$dir}/asked-*") ?: [], 'premise: both confirmations were in flight together');
            $this->assertSame($deadlocks, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());

            $this->assertSame('investments,liabilities,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'both products recorded, neither undone');
            foreach (['liabilities', 'investments'] as $product) {
                $step = $this->step($itemId, $product);
                $this->assertNotNull($step, "{$product}: its own step row");
                $this->assertSame(['idle', 'granted', 1], [$step['state'], $step['outcome'], (int) $step['confirm_attempts']], "{$product}: touched once, by its own completion");
                $this->assertNotNull($step['confirmed_at']);
            }
            $this->assertSame(2, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->count());
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_different_links_first_investments_starts_and_completions_at_once_do_not_deadlock_and_do_not_fail(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (['x1', 'x2'] as $key) {
            $ids[$key] = $this->investmentLinkOnMariaDb($key, 'transactions');
        }
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'premise: neither link has a step row yet');
        $dir = $this->tempDir('plaid-investment-first-consents');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function (RequestInterface $request) use ($dir) {
            self::meet($dir, 'confirm', $this->keyOfRequest($request));

            return PlaidResponses::itemGet(consentedProducts: ['investments', 'transactions']);
        });

        $deadlocks = $this->deadlocks();
        $pids = [];
        try {
            foreach ($ids as $key => $itemId) {
                $pids[$key] = $this->forkChild($dir, $key, function () use ($dir, $key, $itemId) {
                    self::awaitGo($dir, $key);
                    $met = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $key, &$met) {
                        // Right after the start reads its (new) step row FOR UPDATE.
                        if ($met || !str_contains($query->sql, 'plaid_consent_steps') || !str_contains($query->sql, 'for update')) {
                            return;
                        }
                        $met = true;
                        self::meet($dir, 'start', $key);
                    });
                    $started = $this->startOf($itemId, 'investments')->getStatusCode();
                    $finished = $this->finishOf($itemId, 'investments');

                    return ['started' => $started, 'status' => $finished->getStatusCode(), 'outcome' => $finished->json('consent.outcome')];
                });
            }
            $this->releaseWhenReady($dir, array_keys($ids));
            $this->waitForChildren($pids);

            foreach ($ids as $key => $itemId) {
                $result = $this->childResult($dir, $key);
                $this->assertIsArray($result, "{$key} finished and reported");
                $this->assertTrue($result['ok'], "{$key}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(['started' => 200, 'status' => 200, 'outcome' => 'granted'], $result['value'], "{$key}: no 500");
                $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), "{$key}: recorded");
                $this->assertSame(['idle', 'granted'], [$this->step($itemId, 'investments')['state'], $this->step($itemId, 'investments')['outcome']]);
            }
            $this->assertCount(2, glob("{$dir}/start-*") ?: [], 'premise: both starts were held at their step row together');
            $this->assertCount(2, glob("{$dir}/confirm-*") ?: [], 'premise: both confirmations were in flight together');
            $this->assertSame($deadlocks, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
