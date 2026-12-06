<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesInvestmentLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * On strict MariaDB: a consent completion (a forked request through the HTTP
 * kernel) overlaps a forked `plaid:check-investments` that pages a window of
 * five entries two at a time, the commit order forced each way. The check is
 * held on its second page; the completion's /item/get is either answered
 * first (the completion commits before the check ends) or held until the
 * check has ended. Two completions are tried: an investments completion of
 * another link of the owner and a liabilities completion of the link being
 * read. In every case the record holds every product, the read completes
 * (each page asked once, five transactions stored once, the receipt and the
 * holdings row present), nothing deadlocks and every child exits 0. A third
 * case claims two different links for the first time at once while a third
 * link's investments completion runs.
 */
#[Group('real-db')]
class ConsentDuringInvestmentCheckTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    private const MEET_SECONDS = 20.0;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks', 'plaid_liabilities', 'plaid_liability_checks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    /** The role of the process answering: set inside each forked child. */
    private string $role = 'parent';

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

    private function keyOfRequest(RequestInterface $request): string
    {
        return substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
    }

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

    private function holdUntil(string $path, int $seconds = 40): void
    {
        if (!self::waitForFile($path, (float) $seconds)) {
            throw new \RuntimeException('timed out waiting for '.basename($path));
        }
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

    /** @return list<array> five entries of $key's brokerage dated two days ago */
    private function windowOf(string $key): array
    {
        $date = Carbon::now()->subDays(2)->toDateString();
        $entries = [];
        for ($n = 1; $n <= 5; $n++) {
            $entries[] = PlaidResponses::investmentTransaction('itx-'.$key.'-'.$n, 'acc-'.$key.'-brokerage', 'sec-shared', $date);
        }

        return $entries;
    }

    /**
     * Plaid for the children: holdings and a window of five entries per link
     * (every request logged as "holdings|key" and "tx|key|offset"), a
     * confirmation that reports $consented, and the hooks of the two orders.
     *
     * @param list<string> $consented
     * @param null|callable(string $role, string $key, int $offset): void $onPage called before a page is answered
     * @param null|callable(): void $onConfirmation called before /item/get is answered
     */
    private function scriptPlaid(string $dir, array $consented, ?callable $onPage = null, ?callable $onConfirmation = null): void
    {
        $log = "{$dir}/calls.log";
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/get', function () use ($consented, $onConfirmation) {
            if ($onConfirmation !== null) {
                $onConfirmation();
            }

            return PlaidResponses::itemGet(consentedProducts: $consented);
        });
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($log) {
            self::logLine($log, 'holdings|'.$this->keyOfRequest($request));

            return $this->holdingsBodyFor($this->keyOfRequest($request), 1, shared: 'sec-shared');
        });
        $plaid->routeAlways('/investments/transactions/get', function (RequestInterface $request) use ($log, $onPage) {
            $key = $this->keyOfRequest($request);
            $body = json_decode((string) $request->getBody(), true);
            $offset = (int) ($body['options']['offset'] ?? 0);
            $count = (int) ($body['options']['count'] ?? 500);
            self::logLine($log, 'tx|'.$key.'|'.$offset);
            if ($onPage !== null) {
                $onPage($this->role, $key, $offset);
            }
            $all = $this->windowOf($key);

            return PlaidResponses::investmentTransactions(
                array_slice($all, $offset, $count),
                count($all),
                [PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentSecurity('sec-shared', ['name' => 'Shared security', 'ticker_symbol' => 'SHR'])],
            );
        });
    }

    private function assertRead(string $itemId, string $key, string $dir): void
    {
        $lines = self::readLines("{$dir}/calls.log");
        $this->assertSame(1, count(array_keys($lines, 'holdings|'.$key, true)), "{$key}: holdings asked once");
        foreach ([0, 2, 4] as $offset) {
            $this->assertSame(1, count(array_keys($lines, 'tx|'.$key.'|'.$offset, true)), "{$key}: the page at offset {$offset} asked once");
        }
        $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($check, "{$key}: a check row exists");
        $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], "{$key}: the check finished and read completely");
        $this->assertNotNull($check->completed_at);
        $ids = DB::table('plaid_investment_transactions')->where('plaid_item_id', $itemId)->pluck('plaid_investment_transaction_id')->all();
        $this->assertCount(5, $ids, "{$key}: five transactions stored");
        $this->assertCount(5, array_unique($ids), "{$key}: each once");
        $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $itemId)->count(), "{$key}: the holdings row");
        $this->assertSame(1, DB::table('plaid_investment_receipts')->where('plaid_item_id', $itemId)->whereNotNull('holdings_received_at')->count(), "{$key}: and its receipt");
        $this->assertSame(1, DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->count(), 'the shared security is stored once');
    }

    public static function cases(): array
    {
        return [
            'investments completion of another link, completion first'    => ['investments_other_link', 'completion_first'],
            'investments completion of another link, check first'         => ['investments_other_link', 'check_first'],
            'liabilities completion of the link being read, completion first' => ['liabilities_same_link', 'completion_first'],
            'liabilities completion of the link being read, check first'      => ['liabilities_same_link', 'check_first'],
        ];
    }

    #[DataProvider('cases')]
    #[Test]
    public function a_consent_completion_during_a_paging_check_loses_and_duplicates_nothing(string $scenario, string $order): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        config(['plaid-integration.investments_page_size' => 2]);
        $read = $this->investmentLinkOnMariaDb('aa');
        if ($scenario === 'liabilities_same_link') {
            $this->addCard($read, 'aa');
            $product = 'liabilities';
            $target = $read;
            $consented = ['investments', 'liabilities', 'transactions'];
        } else {
            $product = 'investments';
            $target = $this->investmentLinkOnMariaDb('bb', 'transactions');
            $consented = ['investments', 'transactions'];
        }
        $expectedRecord = implode(',', $consented);
        $dir = $this->tempDir('plaid-investment-consent-check');
        $this->scriptPlaid(
            $dir,
            $consented,
            function (string $role, string $key, int $offset) use ($dir): void {
                if ($role === 'check' && $key === 'aa' && $offset === 2) {
                    touch("{$dir}/check-paging");
                    $this->holdUntil("{$dir}/go-on");
                }
            },
            function () use ($dir, $order): void {
                touch("{$dir}/completion-asked");
                if ($order === 'check_first') {
                    $this->holdUntil("{$dir}/check-done");
                }
            },
        );

        $pids = [];
        try {
            $before = $this->deadlocks();
            $this->consentPost('/link-token', ['item_id' => $target, 'mode' => 'consent', 'product' => $product])->assertOk();
            $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $target)->where('product', $product)->value('state'), 'premise: the step is started');
            $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: never claimed');

            $pids['check'] = $this->forkChild($dir, 'check', function () use ($dir) {
                $this->role = 'check';
                self::awaitGo($dir, 'check');
                $exit = Artisan::call('plaid:check-investments');
                touch("{$dir}/check-done");

                return $exit;
            });
            $pids['completion'] = $this->forkChild($dir, 'completion', function () use ($dir, $target, $product) {
                $this->role = 'completion';
                self::awaitGo($dir, 'completion');
                $response = $this->consentPost('/items/'.$target.'/repaired', ['mode' => 'consent', 'product' => $product]);
                touch("{$dir}/completion-done");

                return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome')];
            });
            $this->releaseWhenReady($dir, ['check', 'completion']);

            $this->holdUntil("{$dir}/check-paging");
            if ($order === 'completion_first') {
                $this->holdUntil("{$dir}/completion-done");
            } else {
                $this->holdUntil("{$dir}/completion-asked");
            }
            touch("{$dir}/go-on");
            $this->waitForChildren($pids);

            foreach (['check', 'completion'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            }
            $this->assertSame(0, $this->childResult($dir, 'check')['value'], 'the check exited 0');
            $this->assertSame(['status' => 200, 'outcome' => 'granted'], $this->childResult($dir, 'completion')['value'], 'the completion granted');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame($expectedRecord, DB::table('plaid_items')->where('id', $target)->value('consented_products'), 'the record holds every product ('.$order.')');
            $this->assertRead($read, 'aa', $dir);

            if ($scenario === 'investments_other_link') {
                // The other link was not part of the run; the next run reads it once.
                $this->assertNull(DB::table('plaid_investment_checks')->where('plaid_item_id', $target)->first(), 'the other link was not read by the overlapped run');
                Artisan::call('plaid:check-investments');
                $this->assertSame(1, count(array_keys(self::readLines("{$dir}/calls.log"), 'holdings|bb', true)), 'the consented link is read once by the next run');
                $this->assertSame(1, count(array_keys(self::readLines("{$dir}/calls.log"), 'holdings|aa', true)), 'and the first link is not read again');
            }
        } finally {
            foreach (['go-on', 'check-done'] as $file) {
                touch("{$dir}/{$file}");
            }
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_claimed_for_the_first_time_at_once_while_a_third_links_investments_completion_runs_all_complete(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        config(['plaid-integration.investments_page_size' => 2]);
        $ids = ['x1' => $this->investmentLinkOnMariaDb('x1'), 'x2' => $this->investmentLinkOnMariaDb('x2')];
        $third = $this->investmentLinkOnMariaDb('zz', 'transactions');
        $dir = $this->tempDir('plaid-investment-consent-first-claims');
        $this->scriptPlaid($dir, ['investments', 'transactions']);
        $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: neither link has a check row yet');

        $pids = [];
        try {
            $before = $this->deadlocks();
            $this->consentPost('/link-token', ['item_id' => $third, 'mode' => 'consent', 'product' => 'investments'])->assertOk();

            foreach (array_keys($ids) as $key) {
                $pids[$key] = $this->forkChild($dir, $key, function () use ($dir, $key) {
                    $this->role = $key;
                    self::awaitGo($dir, $key);
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
                    $met = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $key, &$met) {
                        // Right after the claim reads its check row FOR UPDATE.
                        if ($met || !str_contains($query->sql, 'plaid_investment_checks') || !str_contains($query->sql, 'for update')) {
                            return;
                        }
                        $met = true;
                        self::meet($dir, 'at', $key);
                    });

                    return Artisan::call('plaid:check-investments');
                });
            }
            $pids['completion'] = $this->forkChild($dir, 'completion', function () use ($dir, $third) {
                $this->role = 'completion';
                self::awaitGo($dir, 'completion');
                $response = $this->consentPost('/items/'.$third.'/repaired', ['mode' => 'consent', 'product' => 'investments']);

                return ['status' => $response->getStatusCode(), 'outcome' => $response->json('consent.outcome')];
            });
            $this->releaseWhenReady($dir, ['x1', 'x2', 'completion']);
            $this->waitForChildren($pids);

            foreach (['x1', 'x2', 'completion'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            }
            $this->assertSame(0, $this->childResult($dir, 'x1')['value']);
            $this->assertSame(0, $this->childResult($dir, 'x2')['value']);
            $this->assertSame(['status' => 200, 'outcome' => 'granted'], $this->childResult($dir, 'completion')['value']);
            $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both claims reached the check row lock together');
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
            $this->assertSame('investments,transactions', DB::table('plaid_items')->where('id', $third)->value('consented_products'));
            foreach ($ids as $key => $itemId) {
                $this->assertRead($itemId, $key, $dir);
            }
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
