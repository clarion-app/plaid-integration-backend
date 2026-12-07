<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\PlaidIntegration\Jobs\DownloadStatementJob;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tests\Support\PlaidStandInServer;

/**
 * Statement downloads on strict MariaDB: links whose accounts carry the
 * stand-in's own account ids, the stand-in Plaid bound as the container's
 * client (every forked child inherits it), forked workers and commands, and
 * a barrier the children meet at once their document has arrived, so their
 * records start together. The stand-in's per-statement count is what proves a
 * document was asked for once.
 *
 * For a RealDatabaseTestCase that also uses MakesHealthLinks, ConsentsOnMariaDb
 * and MakesStatementLinks.
 */
trait RunsStatementDownloadsOnMariaDb
{
    /** Plaid account ids of the stand-in's list, by the account suffix of a link made here. */
    private const STAND_IN_ACCOUNTS = [
        'checking'  => ['acc-checking', 'depository', 'checking', '0000'],
        'savings'   => ['acc-savings', 'depository', 'savings', '1111'],
        'card'      => ['acc-card', 'credit', 'credit card', '4444'],
        'brokerage' => ['acc-brokerage', 'investment', 'brokerage', '8801'],
    ];

    /** The stand-in statements each account has (the list's own ids), in download order. */
    protected const STAND_IN_STATEMENTS = [
        'checking'  => ['stmt-checking-2026-03', 'stmt-checking-2026-03-b', 'stmt-checking-2026-02', 'stmt-checking-2026-01'],
        'savings'   => ['stmt-savings-2026-03'],
        'card'      => ['stmt-card-2026-03'],
        'brokerage' => ['stmt-brokerage-2026-03'],
    ];

    /** Where a child that reached its barrier waits for the others: [dir, role, how many]. */
    protected ?array $barrier = null;

    protected ?PlaidStandInServer $standIn = null;

    /**
     * A consenting link of the current owner holding the named stand-in
     * accounts, whose Plaid account ids are the stand-in's.
     *
     * @param list<string> $suffixes keys of STAND_IN_ACCOUNTS
     */
    protected function standInLinkOnMariaDb(string $key, array $suffixes): string
    {
        $accounts = array_map(fn (string $suffix) => [$suffix, self::STAND_IN_ACCOUNTS[$suffix][1], self::STAND_IN_ACCOUNTS[$suffix][2], self::STAND_IN_ACCOUNTS[$suffix][3]], $suffixes);
        $itemId = $this->statementLinkOnMariaDb($key, 'statements,transactions', $accounts);
        foreach ($suffixes as $suffix) {
            $changed = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-'.$key.'-'.$suffix)
                ->update(['plaid_account_id' => self::STAND_IN_ACCOUNTS[$suffix][0]]);
            $this->assertSame(1, $changed, "premise: the {$suffix} account carries the stand-in's id");
        }

        return $itemId;
    }

    /** The stand-in, bound as the client; the caller stops it in a finally. */
    protected function startStandInOnMariaDb(array $pdf = ['mode' => 'statement_pdf', 'size' => 4096]): PlaidStandInServer
    {
        $server = PlaidStandInServer::start();
        $server->scriptFor('/statements/list', ['mode' => 'statements_list']);
        $server->scriptFor('/statements/download', $pdf);
        $server->bind($this->app, 10.0);
        $this->standIn = $server;

        return $server;
    }

    /**
     * Run the real list check until every consenting link has been listed (a
     * run may list fewer than all of them), then take away the download jobs
     * and queued marks the runs made.
     */
    protected function listStatementsOnMariaDb(): void
    {
        $wanted = DB::table('plaid_items')->where('consented_products', 'like', '%statements%')->count();
        $this->assertGreaterThan(0, $wanted, 'premise: a link has consented to statements');
        for ($run = 0; $run < 6 && DB::table('plaid_statement_checks')->whereNotNull('completed_at')->count() < $wanted; $run++) {
            $this->assertSame(0, Artisan::call('plaid:check-statements'), 'premise: the list check ran');
        }
        $this->assertSame($wanted, DB::table('plaid_statement_checks')->whereNotNull('completed_at')->count(), 'premise: every consenting link was listed');
        $this->clearDownloadQueue();
    }

    protected function clearDownloadQueue(): void
    {
        DB::table('jobs')->delete();
        // The array cache of this process still holds the uniqueness lock of each job the runs queued.
        foreach (DB::table('plaid_items')->pluck('id') as $itemId) {
            Cache::lock('laravel_unique_job:'.DownloadStatementJob::class.':plaid-statement:'.$itemId)->forceRelease();
        }
        DB::table('plaid_statement_checks')->update(['download_queued_at' => null]);
        DB::table('plaid_statement_store_locks')->where('name', 'queue')->delete();
    }

    protected function deadlockCount(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    protected function requireForkOnMariaDb(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlockCount(), 'premise: the engine reports its deadlock count');
    }

    /** Put $count download jobs for one link on the queue, as a queue worker would find them. */
    protected function pushDownloadJobs(string $itemId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            // The job is unique per link; a worker finding several is the case here, so its lock is let go first.
            Cache::lock('laravel_unique_job:'.DownloadStatementJob::class.':plaid-statement:'.$itemId)->forceRelease();
            DownloadStatementJob::dispatch($itemId);
        }
        $this->assertGreaterThanOrEqual($count, DB::table('jobs')->count(), 'premise: the jobs are queued');
    }

    /**
     * Make a child that has received a /statements/download or
     * /statements/list answer wait for $count children (itself included) to
     * have received theirs, before it carries on to record it. The wait is
     * bounded; the barrier is per child (set in the child before it works).
     *
     * @param list<string> $paths
     */
    protected function meetWhenAnswered(array $paths = ['/statements/download'], int $count = 2): void
    {
        $stack = $this->app->make(Client::class)->getConfig('handler');
        $this->assertInstanceOf(HandlerStack::class, $stack, 'premise: the bound client has a handler stack');
        $stack->push(function (callable $handler) use ($paths, $count) {
            return function (RequestInterface $request, array $options) use ($handler, $paths, $count) {
                return $handler($request, $options)->then(function ($response) use ($request, $paths, $count) {
                    if ($this->barrier !== null && in_array($request->getUri()->getPath(), $paths, true)) {
                        [$dir, $role] = $this->barrier;
                        $this->barrier = null;
                        self::meetAt($dir, 'answered', $role, $count);
                    }

                    return $response;
                });
            };
        }, 'meet-when-answered');
    }

    /** In a child: stop until $count files named "{prefix}-*" exist in $dir (bounded). */
    protected static function meetAt(string $dir, string $prefix, string $role, int $count = 2, float $seconds = 20.0): void
    {
        touch("{$dir}/{$prefix}-{$role}");
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            clearstatcache();
            if (count(glob("{$dir}/{$prefix}-*") ?: []) >= $count) {
                return;
            }
            usleep(5_000);
        }
    }

    /**
     * Fork one child per role at one barrier and wait for all. A role's work
     * is a callable returning a value; each child logs its error and warning
     * level messages to "{$dir}/errors-{role}".
     *
     * @param array<string, callable(): mixed> $work
     * @param bool $meet whether each child waits at the answer barrier (meetWhenAnswered) before recording
     *
     * @return array<string, mixed> role => the child's value
     */
    protected function forkTogether(string $dir, array $work, bool $meet = false): array
    {
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($work as $role => $callable) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $callable, $meet) {
                self::awaitGo($dir, $role);
                DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
                Log::listen(function (MessageLogged $event) use ($dir, $role) {
                    if (in_array($event->level, ['error', 'critical', 'warning', 'alert', 'emergency'], true)) {
                        file_put_contents("{$dir}/errors-{$role}", $event->message."\n", FILE_APPEND);
                    }
                });
                if ($meet) {
                    $this->barrier = [$dir, $role];
                }

                return $callable();
            });
        }
        try {
            $this->releaseWhenReady($dir, array_keys($work));
            $this->waitForChildren($pids);
        } finally {
            $this->waitForChildren($pids);
        }

        $values = [];
        foreach (array_keys($work) as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            $values[$role] = $result['value'];
        }

        return $values;
    }

    /** One real worker taking one job: what a forked child runs. */
    protected function workerCallable(): callable
    {
        return fn () => Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
    }

    /** @return list<string> the lines every child logged at error level or above */
    protected function childErrors(string $dir): array
    {
        $lines = [];
        foreach (glob("{$dir}/errors-*") ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $lines[] = basename($file).': '.$line;
            }
        }

        return $lines;
    }

    /** The files in this test's statements directory, by name. @return list<string> */
    protected function storeFileNames(): array
    {
        $names = [];
        if (is_dir($this->statementsPath)) {
            foreach (scandir($this->statementsPath) ?: [] as $name) {
                if (preg_match('/^[0-9a-f-]{36}\.cps$/', $name) === 1) {
                    $names[] = $name;
                }
            }
        }
        sort($names);

        return $names;
    }

    /**
     * The document half of the exactly-once proof: every statement Plaid was
     * asked for was asked for once, a file exists for every stored row and a
     * stored row for every file.
     *
     * @param list<string> $plaidIds the statements that must have been asked for
     */
    protected function assertAskedOnceAndFilesMatchRows(array $plaidIds): void
    {
        $counts = $this->standIn->statementDownloads();
        ksort($counts);
        $expected = array_fill_keys($plaidIds, 1);
        ksort($expected);
        $this->assertSame($expected, $counts, 'the stand-in counted exactly one download for every statement');

        $stored = DB::table('plaid_statement_downloads')->where('outcome', 'stored')->pluck('file_name')->all();
        sort($stored);
        $this->assertSame($stored, $this->storeFileNames(), 'one file per stored statement: no stored row without a file and no file without a stored row');
        $this->assertSame(count($plaidIds), DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'every statement is stored');
    }
}
