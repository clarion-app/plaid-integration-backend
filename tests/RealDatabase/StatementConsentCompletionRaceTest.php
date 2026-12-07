<?php

namespace Tests\RealDatabase;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB: statements consent steps completed by forked requests
 * through the HTTP kernel, released together.
 *
 * 1. Two completions of one started step: Plaid is asked for /item/get once,
 *    the record names statements once, one request answers `granted` and the
 *    other `confirming` or `already_consented`; two forked checks that follow
 *    ask for one list.
 * 2. A statements, a liabilities and an investments completion of one link at
 *    once: each product is recorded once, none is undone, each step row is
 *    touched only by its own product, nothing deadlocks; then one list.
 * 3. Two different links' first statements starts and then completions at
 *    once, neither with a step row yet: no deadlock and no 500; then one list
 *    for each link.
 *
 * Plaid is scripted at the HTTP transport and shared by file with the
 * children, which reconnect on their own connections.
 */
#[Group('real-db')]
class StatementConsentCompletionRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks;

    private const MEET_SECONDS = 20.0;

    private const ACCOUNTS = [['checking', 'depository', 'checking', '0000'], ['brokerage', 'investment', 'brokerage', '8801'], ['card', 'credit', 'credit card', '4444']];

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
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

    /** Plaid for the children: a token, a confirmation reporting $consented and a list per link, every request logged. */
    private function scriptPlaid(string $dir, array $consented, ?callable $onConfirmation = null): void
    {
        $log = "{$dir}/calls.log";
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function (RequestInterface $request) use ($log, $consented, $onConfirmation) {
            self::logLine($log, 'item|'.$this->keyOfRequest($request));
            if ($onConfirmation !== null) {
                $onConfirmation($request);
            }

            return PlaidResponses::itemGet(consentedProducts: $consented);
        });
        $plaid->routeAlways('/statements/list', function (RequestInterface $request) use ($log) {
            $key = $this->keyOfRequest($request);
            self::logLine($log, 'list|'.$key);
            usleep(200_000); // long enough for a second run to reach the same candidate

            return $this->statementsBodyFor($key);
        });
    }

    /** @param list<string> $roles forked `plaid:check-statements` runs, released together */
    private function runChecksTogether(string $dir, array $roles): void
    {
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($roles as $role) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                self::awaitGo($dir, $role);

                return Artisan::call('plaid:check-statements');
            });
        }
        $this->releaseWhenReady($dir, $roles);
        $this->waitForChildren($pids);
        foreach ($roles as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
        }
    }

    #[Test]
    public function two_statements_completions_released_together_make_one_item_get_record_the_product_once_and_give_one_list(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->statementLinkOnMariaDb('race', 'transactions');
        $dir = $this->tempDir('plaid-statement-consent-race');
        $this->scriptPlaid($dir, ['statements', 'transactions'], fn () => usleep(400_000)); // the other completion arrives while this one is in flight

        $pids = [];
        try {
            $before = $this->deadlocks();
            $this->startOf($itemId, 'statements')->assertOk();
            $this->assertSame('started', $this->step($itemId, 'statements')['state'], 'premise: the step is started');
            $this->assertSame('transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: no product yet');

            foreach (['a', 'b'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $itemId) {
                    self::awaitGo($dir, $role);
                    $response = $this->finishOf($itemId, 'statements');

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
                $this->assertSame('statements', $result['value']['product']);
                $outcomes[] = $result['value']['outcome'];
            }
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame(['item|race'], self::readLines("{$dir}/calls.log"), 'exactly one /item/get and no statements call');
            $this->assertCount(1, array_filter($outcomes, fn ($o) => $o === 'granted'), 'exactly one completion answered granted');
            $others = array_values(array_filter($outcomes, fn ($o) => $o !== 'granted'));
            $this->assertCount(1, $others);
            $this->assertContains($others[0], ['confirming', 'already_consented']);

            $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'the record holds statements once');
            $step = $this->step($itemId, 'statements');
            $this->assertSame(['idle', 'granted'], [$step['state'], $step['outcome']]);
            $this->assertSame(1, (int) $step['confirm_attempts']);
            $this->assertNotNull($step['confirmed_at']);
            $this->assertSame(1, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->count(), "one step row, the product's own");

            $this->runChecksTogether($dir, ['run1', 'run2', 'run3']);
            $this->assertSame(1, count(array_keys(self::readLines("{$dir}/calls.log"), 'list|race', true)), 'one list for the three runs');
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(), 'its statement is recorded once');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock while the runs met either');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_statements_a_liabilities_and_an_investments_completion_of_one_link_at_once_record_each_once_and_touch_only_their_own_step(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->statementLinkOnMariaDb('three', 'transactions', self::ACCOUNTS);
        $dir = $this->tempDir('plaid-statement-three-race');
        // Every consent was given in Link before any completion is called; each answer is held until the others are in flight too.
        $this->scriptPlaid($dir, ['investments', 'liabilities', 'statements', 'transactions'], fn () => self::meet($dir, 'asked', (string) getmypid(), 3));

        $products = ['statements', 'liabilities', 'investments'];
        $pids = [];
        try {
            $before = $this->deadlocks();
            foreach ($products as $product) {
                $this->startOf($itemId, $product)->assertOk();
            }
            $this->assertSame(3, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('state', 'started')->count(), 'premise: three steps are started');

            foreach ($products as $product) {
                $pids[$product] = $this->forkChild($dir, $product, function () use ($dir, $product, $itemId) {
                    self::awaitGo($dir, $product);
                    $response = $this->finishOf($itemId, $product);

                    return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome'), 'product' => $response->json('consent.product')];
                });
            }
            $this->releaseWhenReady($dir, $products);
            $this->waitForChildren($pids);

            foreach ($products as $product) {
                $result = $this->childResult($dir, $product);
                $this->assertIsArray($result, "{$product} finished and reported");
                $this->assertTrue($result['ok'], "{$product}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(['status' => 200, 'outcome' => 'granted', 'product' => $product], $result['value']);
            }
            $this->assertCount(3, glob("{$dir}/asked-*") ?: [], 'premise: the three confirmations were in flight together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame('investments,liabilities,statements,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'each product recorded once, none undone');
            foreach ($products as $product) {
                $step = $this->step($itemId, $product);
                $this->assertNotNull($step, "{$product}: its own step row");
                $this->assertSame(['idle', 'granted', 1], [$step['state'], $step['outcome'], (int) $step['confirm_attempts']], "{$product}: touched once, by its own completion");
                $this->assertNotNull($step['confirmed_at']);
            }
            $this->assertSame(3, DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->count());

            $this->runChecksTogether($dir, ['run1', 'run2']);
            $this->assertSame(1, count(array_keys(self::readLines("{$dir}/calls.log"), 'list|three', true)), 'one list');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_different_links_first_statements_starts_and_completions_at_once_do_not_deadlock_and_do_not_fail(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (['x1', 'x2'] as $key) {
            $ids[$key] = $this->statementLinkOnMariaDb($key, 'transactions');
        }
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'premise: neither link has a step row yet');
        $dir = $this->tempDir('plaid-statement-first-consents');
        $this->scriptPlaid($dir, ['statements', 'transactions'], fn (RequestInterface $request) => self::meet($dir, 'confirm', $this->keyOfRequest($request)));

        $pids = [];
        try {
            $before = $this->deadlocks();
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
                    $started = $this->startOf($itemId, 'statements')->getStatusCode();
                    $finished = $this->finishOf($itemId, 'statements');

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
                $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), "{$key}: recorded");
                $this->assertSame(['idle', 'granted'], [$this->step($itemId, 'statements')['state'], $this->step($itemId, 'statements')['outcome']]);
            }
            $this->assertCount(2, glob("{$dir}/start-*") ?: [], 'premise: both starts were held at their step row together');
            $this->assertCount(2, glob("{$dir}/confirm-*") ?: [], 'premise: both confirmations were in flight together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());

            $this->runChecksTogether($dir, ['run1', 'run2', 'run3', 'run4']);
            $lines = self::readLines("{$dir}/calls.log");
            foreach (array_keys($ids) as $key) {
                $this->assertSame(1, count(array_keys($lines, 'list|'.$key, true)), "{$key}: one list");
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
