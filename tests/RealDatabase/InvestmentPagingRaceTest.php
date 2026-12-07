<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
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
 * On strict MariaDB, with forked `plaid:check-investments` runs: a check that
 * pages slowly cannot be claimed again while it is making progress, even once
 * the first claim's own time bound has passed; a run whose claim was taken
 * over by a newer one has its late page refused; and two different links of
 * one owner, never claimed, page to completion at once with one new security
 * between them, without a duplicate row, a deadlock or a lock timeout.
 *
 * Plaid's answers come from the scripted transport, bound before the fork, so
 * every child answers the same way; a slow page is a sleep inside the answer
 * and a request log is a file shared by every process. A child sets its own
 * simulated clock; the claim and the record read the clock the child set.
 * `investments_min_interval_minutes` is lowered at runtime, after boot and so
 * past the boot guard, so the interval gate would admit a second claim and
 * the busy gate is the only thing that can refuse it.
 */
#[Group('real-db')]
class InvestmentPagingRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    /** The role of the process answering: set inside each forked child. */
    private string $role = 'parent';

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    private function keyOfToken(string $token): string
    {
        return substr($token, strlen(self::SECRET_PREFIX));
    }

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for the concurrency test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');
    }

    /** In a child: everything the application logs goes to the shared log as "log|{message}". */
    private function relayLogs(string $log): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $event) use ($log): void {
            self::logLine($log, 'log|'.$this->role.'|'.$event->message);
        });
    }

    /** @return list<array> $total entries of $account, newest first, ids "{$prefix}{n}", all dated two days ago */
    private function entriesOf(string $account, string $prefix, int $total, string $security): array
    {
        $date = Carbon::now()->subDays(2)->toDateString();
        $entries = [];
        for ($n = 1; $n <= $total; $n++) {
            $entries[] = PlaidResponses::investmentTransaction($prefix.$n, $account, $security, $date);
        }

        return $entries;
    }

    /**
     * Answer holdings from $holdings(key) and transactions from
     * $entries(key, role), a page at a time, logging each request as
     * "tx|{key}|{role}|{offset}" and sleeping $sleepMs in the answer.
     *
     * @param callable(string): array         $holdings
     * @param callable(string, string): array $entries every entry of the window, for the key and the asking role
     * @param null|callable(string, int): void $beforeAnswer called with the role and offset before a page is answered
     * @param null|callable(string): void      $afterAnswer called with the role after a page is answered
     */
    private function scriptPaging(string $log, callable $holdings, callable $entries, int $sleepMs, ?callable $beforeAnswer = null, ?callable $afterAnswer = null): void
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $keyOf = fn (RequestInterface $request) => $this->keyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($log, $keyOf, $holdings) {
            $key = $keyOf($request);
            self::logLine($log, 'holdings|'.$key.'|'.$this->role);

            return $holdings($key);
        });
        $plaid->routeAlways('/investments/transactions/get', function (RequestInterface $request) use ($log, $keyOf, $entries, $sleepMs, $beforeAnswer, $afterAnswer) {
            $key = $keyOf($request);
            $body = json_decode((string) $request->getBody(), true);
            $offset = (int) ($body['options']['offset'] ?? 0);
            $count = (int) ($body['options']['count'] ?? 500);
            self::logLine($log, 'tx|'.$key.'|'.$this->role.'|'.$offset);
            if ($beforeAnswer !== null) {
                $beforeAnswer($this->role, $offset);
            }
            usleep($sleepMs * 1000);
            $all = $entries($key, $this->role);
            $answer = PlaidResponses::investmentTransactions(
                array_slice($all, $offset, $count),
                count($all),
                [PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentSecurity('sec-shared', ['name' => 'Shared security', 'ticker_symbol' => 'SHR'])],
            );
            if ($afterAnswer !== null) {
                $afterAnswer($this->role);
            }

            return $answer;
        });
    }

    private function waitForFile(string $path, int $seconds = 40): void
    {
        $deadline = microtime(true) + $seconds;
        while (!is_file($path) && microtime(true) < $deadline) {
            usleep(5_000);
        }
        if (!is_file($path)) {
            throw new \RuntimeException('timed out waiting for '.basename($path));
        }
    }

    /** @return list<string> the lines of $log that start with $prefix */
    private function lines(string $log, string $prefix): array
    {
        return array_values(array_filter(self::readLines($log), fn (string $l) => str_starts_with($l, $prefix)));
    }

    private function assertNoDatabaseRefusalLogged(string $log): void
    {
        foreach ($this->lines($log, 'log|') as $line) {
            $this->assertStringNotContainsString('Illuminate\\Database', $line, 'a child met a database refusal');
        }
    }

    #[Test]
    public function a_second_run_cannot_claim_a_check_that_is_still_paging_even_after_the_first_claims_own_bound_has_passed(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->investmentLinkOnMariaDb('pg');
        $dir = $this->tempDir('plaid-investment-paging');
        $log = "{$dir}/calls.log";
        $t0 = Carbon::now()->startOfSecond();
        config([
            'plaid-integration.investments_min_interval_minutes' => 0,
            'plaid-integration.investments_run_seconds'          => 3600,
        ]);
        $this->assertSame(0, \ClarionApp\PlaidIntegration\Sync\InvestmentCheckClaims::intervalSeconds(), 'premise: the interval the claim reads is the runtime override, so only the busy gate can refuse the second claim');
        $bound = (int) config('plaid-integration.investments_transactions_timeout_seconds') + (int) config('plaid-integration.investments_http_connect_timeout_seconds') + 60;
        $this->assertLessThan(250, $bound, 'premise: the bound has passed 250 s after the claim');
        $this->assertGreaterThan(250 - 200, $bound, 'premise: but the last progress, 50 s earlier, is inside it');
        $entries = $this->entriesOf('acc-pg-brokerage', 'itx-pg-', 2000, 'sec-shared');
        $this->scriptPaging(
            $log,
            fn (string $key) => $this->holdingsBodyFor($key, 1, shared: 'sec-shared'),
            fn () => $entries,
            600,
            function (string $role, int $offset) use ($dir): void {
                if ($role === 'first' && $offset === 1000) {
                    touch("{$dir}/first-on-page-three");
                }
            },
            function (string $role): void {
                // The first run's clock moves 100 s with every page it is given, so the check keeps making progress.
                if ($role === 'first') {
                    Carbon::setTestNow(Carbon::now()->addSeconds(100));
                }
            },
        );

        $pids = [];
        try {
            $before = $this->deadlocks();
            $this->assertSame(0, DB::table('plaid_investment_checks')->count(), 'premise: never claimed');

            $pids['first'] = $this->forkChild($dir, 'first', function () use ($dir, $log, $t0) {
                $this->role = 'first';
                $this->relayLogs($log);
                Carbon::setTestNow($t0->copy());
                self::awaitGo($dir, 'first');

                return Artisan::call('plaid:check-investments');
            });
            $pids['second'] = $this->forkChild($dir, 'second', function () use ($dir, $log, $t0) {
                $this->role = 'second';
                $this->relayLogs($log);
                self::awaitGo($dir, 'second');
                $this->waitForFile("{$dir}/first-on-page-three");
                // 250 s in: the first claim's own bound has passed, its last progress (page two, 200 s in) has not.
                Carbon::setTestNow($t0->copy()->addSeconds(250));
                $row = DB::table('plaid_investment_checks')->first();
                if ($row === null || $row->state !== 'requesting') {
                    throw new \RuntimeException('the first run was not mid-read');
                }

                return Artisan::call('plaid:check-investments');
            });
            $this->releaseWhenReady($dir, ['first', 'second']);
            $this->waitForChildren($pids);

            foreach (['first', 'second'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
            }
            $this->assertSame(['holdings|pg|first'], $this->lines($log, 'holdings|'), 'one holdings request, the first run\'s: the second run was refused by the busy gate');
            $this->assertSame(
                ['tx|pg|first|0', 'tx|pg|first|500', 'tx|pg|first|1000', 'tx|pg|first|1500'],
                $this->lines($log, 'tx|'),
                'every page was asked by the first run, none by the second'
            );
            $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertNotNull($check->complete_through, 'the first run finished its read');
            $this->assertSame('idle', $check->state);
            $this->assertCount(1, self::claimTimesOf((string) $check->recent_requests), 'one claim in all');
            $this->assertSame(2000, DB::table('plaid_investment_transactions')->count(), 'every entry stored');
            $this->assertSame(2000, DB::table('plaid_investment_transactions')->distinct()->count('plaid_investment_transaction_id'), 'once each');
            $this->assertNoDatabaseRefusalLogged($log);
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
        } finally {
            $this->waitForChildren($pids);
            Carbon::setTestNow();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_stale_runs_late_page_is_refused_by_the_attempt_fence_once_a_newer_claim_has_taken_over(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->investmentLinkOnMariaDb('fn');
        $dir = $this->tempDir('plaid-investment-fence');
        $log = "{$dir}/calls.log";
        $t0 = Carbon::now()->startOfSecond();
        $served = $this->entriesOf('acc-fn-brokerage', 'itx-fn-', 600, 'sec-shared');
        $staleOnly = $this->entriesOf('acc-fn-brokerage', 'itx-stale-only-', 600, 'sec-shared');
        $this->scriptPaging(
            $log,
            fn (string $key) => $this->holdingsBodyFor($key, 1, shared: 'sec-shared'),
            fn (string $key, string $role) => $role === 'stale' ? $staleOnly : $served,
            50,
            function (string $role, int $offset) use ($dir): void {
                if ($role === 'stale' && $offset === 0) {
                    // Its claim lapses and a newer run finishes the whole window while this answer is in flight.
                    touch("{$dir}/stale-in-flight");
                    $deadline = microtime(true) + 40;
                    while (!is_file("{$dir}/newer-done") && microtime(true) < $deadline) {
                        usleep(5_000);
                    }
                }
            },
        );

        $pids = [];
        try {
            $before = $this->deadlocks();
            $pids['stale'] = $this->forkChild($dir, 'stale', function () use ($dir, $log, $t0) {
                $this->role = 'stale';
                $this->relayLogs($log);
                Carbon::setTestNow($t0->copy());
                self::awaitGo($dir, 'stale');

                return Artisan::call('plaid:check-investments');
            });
            $pids['newer'] = $this->forkChild($dir, 'newer', function () use ($dir, $log, $t0) {
                $this->role = 'newer';
                $this->relayLogs($log);
                self::awaitGo($dir, 'newer');
                $this->waitForFile("{$dir}/stale-in-flight");
                Carbon::setTestNow($t0->copy()->addHours(2));
                $exit = Artisan::call('plaid:check-investments');
                touch("{$dir}/newer-done");

                return $exit;
            });
            $this->releaseWhenReady($dir, ['stale', 'newer']);
            $this->waitForChildren($pids);

            foreach (['stale', 'newer'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
            }
            $this->assertSame(['holdings|fn|stale', 'holdings|fn|newer'], $this->lines($log, 'holdings|'), 'premise: the stale run asked first, the newer one took over');
            $this->assertContains('tx|fn|stale|0', $this->lines($log, 'tx|'), 'premise: the stale run\'s page was asked');
            $ids = DB::table('plaid_investment_transactions')->pluck('plaid_investment_transaction_id')->all();
            $this->assertCount(600, $ids, 'the newer run stored the window');
            $this->assertSame([], array_filter($ids, fn (string $id) => str_starts_with($id, 'itx-stale-only-')), 'nothing of the stale run\'s late page was written');
            $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertSame('idle', $check->state, 'the newer claim\'s state stands');
            $this->assertNotNull($check->complete_through);
            $this->assertCount(2, self::claimTimesOf((string) $check->recent_requests), 'two claims: the stale one and the newer one');
            $this->assertNoDatabaseRefusalLogged($log);
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
        } finally {
            $this->waitForChildren($pids);
            Carbon::setTestNow();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_stale_runs_late_page_is_refused_by_the_attempt_fence_while_the_newer_claim_is_still_reading(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $itemId = $this->investmentLinkOnMariaDb('fm');
        $dir = $this->tempDir('plaid-investment-fence-mid');
        $log = "{$dir}/calls.log";
        $t0 = Carbon::now()->startOfSecond();
        $served = $this->entriesOf('acc-fm-brokerage', 'itx-fm-', 600, 'sec-shared');
        $staleOnly = $this->entriesOf('acc-fm-brokerage', 'itx-stale-only-', 600, 'sec-shared');
        $this->scriptPaging(
            $log,
            fn (string $key) => $this->holdingsBodyFor($key, 1, shared: 'sec-shared'),
            fn (string $key, string $role) => $role === 'stale' ? $staleOnly : $served,
            50,
            function (string $role, int $offset) use ($dir): void {
                if ($offset !== 0) {
                    return;
                }
                if ($role === 'stale') {
                    // Its claim lapses and a newer run takes over; this answer is only given once the newer run is reading.
                    touch("{$dir}/stale-in-flight");
                    $this->waitForFile("{$dir}/newer-reading");
                } elseif ($role === 'newer') {
                    // The newer run is mid-read (its check row is `requesting`) until the stale run has been and gone.
                    touch("{$dir}/newer-reading");
                    $this->waitForFile("{$dir}/stale-done");
                }
            },
        );

        $pids = [];
        try {
            $before = $this->deadlocks();
            $pids['stale'] = $this->forkChild($dir, 'stale', function () use ($dir, $log, $t0) {
                $this->role = 'stale';
                $this->relayLogs($log);
                Carbon::setTestNow($t0->copy());
                self::awaitGo($dir, 'stale');
                $exit = Artisan::call('plaid:check-investments');
                touch("{$dir}/stale-done");

                return $exit;
            });
            $pids['newer'] = $this->forkChild($dir, 'newer', function () use ($dir, $log, $t0) {
                $this->role = 'newer';
                $this->relayLogs($log);
                self::awaitGo($dir, 'newer');
                $this->waitForFile("{$dir}/stale-in-flight");
                Carbon::setTestNow($t0->copy()->addHours(2));

                return Artisan::call('plaid:check-investments');
            });
            $this->releaseWhenReady($dir, ['stale', 'newer']);
            $this->waitForChildren($pids);

            foreach (['stale', 'newer'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
                $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
            }
            $this->assertSame(['holdings|fm|stale', 'holdings|fm|newer'], $this->lines($log, 'holdings|'), 'premise: the stale run asked first, the newer one took over');
            $this->assertContains('tx|fm|stale|0', $this->lines($log, 'tx|'), 'premise: the stale run\'s page was asked');
            $this->assertContains('tx|fm|newer|0', $this->lines($log, 'tx|'), 'premise: the newer run asked its first page while the stale one was in flight');
            $ids = DB::table('plaid_investment_transactions')->pluck('plaid_investment_transaction_id')->all();
            $this->assertCount(600, $ids, 'the newer run stored the window and nothing else');
            $this->assertSame([], array_filter($ids, fn (string $id) => str_starts_with($id, 'itx-stale-only-')), 'nothing of the stale run\'s late page was written while the newer claim was reading');
            $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertSame('idle', $check->state);
            $this->assertNotNull($check->complete_through, 'the newer run completed its read');
            $this->assertCount(2, self::claimTimesOf((string) $check->recent_requests), 'two claims: the stale one and the newer one');
            $this->assertNoDatabaseRefusalLogged($log);
            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
        } finally {
            $this->waitForChildren($pids);
            Carbon::setTestNow();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_of_one_owner_page_to_completion_at_once_with_one_shared_new_security_and_no_duplicate_row(): void
    {
        $this->requireFork();
        $this->ownerWithKeys();
        $ids = [];
        foreach (['aa', 'bb'] as $key) {
            $ids[$key] = $this->investmentLinkOnMariaDb($key);
        }
        $dir = $this->tempDir('plaid-investment-two-links');
        $log = "{$dir}/calls.log";
        $entries = [];
        foreach (['aa', 'bb'] as $key) {
            $entries[$key] = $this->entriesOf('acc-'.$key.'-brokerage', 'itx-'.$key.'-', 1200, 'sec-shared');
        }
        $this->scriptPaging(
            $log,
            fn (string $key) => $this->holdingsBodyFor($key, 1, shared: 'sec-shared'),
            fn (string $key) => $entries[$key],
            150,
        );

        $pids = [];
        try {
            $before = $this->deadlocks();
            foreach (['x', 'y'] as $role) {
                $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $log, $role) {
                    $this->role = $role;
                    $this->relayLogs($log);
                    self::awaitGo($dir, $role);

                    return Artisan::call('plaid:check-investments');
                });
            }
            $this->releaseWhenReady($dir, ['x', 'y']);
            $this->waitForChildren($pids);

            foreach (['x', 'y'] as $role) {
                $result = $this->childResult($dir, $role);
                $this->assertIsArray($result, "{$role} finished and reported");
                $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
                $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
            }
            $this->assertCount(2, $this->lines($log, 'holdings|'), 'one holdings request per link');
            foreach (['aa', 'bb'] as $key) {
                $offsets = array_map(fn (string $l) => (int) explode('|', $l)[3], $this->lines($log, 'tx|'.$key.'|'));
                sort($offsets);
                $this->assertSame([0, 500, 1000], $offsets, "{$key}: each page asked once");
                $this->assertSame(1200, DB::table('plaid_investment_transactions')->where('plaid_item_id', $ids[$key])->count(), "{$key}: every entry stored");
                $this->assertNotNull(DB::table('plaid_investment_checks')->where('plaid_item_id', $ids[$key])->value('complete_through'), "{$key}: the read completed");
            }
            $this->assertSame(2400, DB::table('plaid_investment_transactions')->distinct()->count('plaid_investment_transaction_id'), 'no duplicate, the unique index never hit');
            $this->assertSame(1, DB::table('plaid_securities')->where('id', DeterministicId::security($this->userId, 'sec-shared'))->count(), 'the owner\'s one shared security is one row');
            $this->assertSame(1, DB::table('plaid_securities')->count());
            $this->assertNoDatabaseRefusalLogged($log);
            $this->assertSame($before, $this->deadlocks(), 'no deadlock between the links');
        } finally {
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }
}
