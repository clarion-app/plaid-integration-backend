<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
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
 * A removal with the data against the checks of other links, on strict
 * MariaDB, with real processes (forked `plaid:check-investments` runs and a
 * forked queue worker running the removal job) and the engine's own
 * deadlock counter.
 *
 * 1. Link A of an owner is removed with its data while that owner's link B
 *    records a holding of a security only A held until now. Three orders:
 *    the removal's clean-up first (it deletes the security, then B's record
 *    restores it), B's record first (the clean-up finds B's reference and
 *    keeps it), and the two overlapping (the removal holds the owner's lock
 *    while B's record waits for it). In every order the security ends live,
 *    with B's holding pointing at it, and nothing deadlocks.
 * 2. While one owner's link is removed with its data, the links of two other
 *    owners are claimed for the first time at once: no deadlock, both stored.
 */
#[Group('real-db')]
class InvestmentRemovalRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesInvestmentLinks;

    /** How long a child waits for the other at the point under test. */
    private const WAIT_SECONDS = 8.0;

    protected array $seedTables = [
        'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
        'plaid_investment_checks', 'plaid_investment_owner_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    private function counter(string $name): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE '{$name}'")->Value ?? -1);
    }

    private function requireFork(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');
    }

    private function keyOfRequest(RequestInterface $request): string
    {
        return substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
    }

    /**
     * Plaid's answers: link a holds sec-shared; b holds sec-bold1, and from
     * the moment the file "round2" exists also sec-shared (held until the file
     * "removed" exists when the file "hold-b" does); every other link holds one
     * security of its own. Transactions are an empty page.
     */
    private function script(string $dir): void
    {
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions([], 0, [], []));
        $plaid->routeAlways('/investments/holdings/get', function (RequestInterface $request) use ($dir) {
            $key = $this->keyOfRequest($request);
            self::logLine("{$dir}/calls.log", 'holdings|'.$key);

            if ($key === 'a') {
                return $this->holdingsBodyFor('a', 1, 1, 'a', 'sec-shared');
            }
            if ($key !== 'b') {
                if (is_file("{$dir}/hold-first-claims")) {
                    // Held after the claim until the other first claim has its answer too, so both records start together.
                    touch("{$dir}/answered-{$key}");
                    $deadline = microtime(true) + self::WAIT_SECONDS;
                    while (microtime(true) < $deadline && count(glob("{$dir}/answered-*") ?: []) < 2) {
                        usleep(5_000);
                    }
                    // The lock waits so far; the two first claims must not queue on each other afterwards.
                    file_put_contents("{$dir}/waits-{$key}", (string) $this->counter('Innodb_row_lock_waits'));
                    touch("{$dir}/claims-met");
                }

                return $this->holdingsBodyFor($key, 1, 1, $key);
            }
            $body = $this->holdingsBodyFor('b', 1, 1, 'bold');
            if (!is_file("{$dir}/round2")) {
                return $body;
            }
            touch("{$dir}/b-answered");
            if (is_file("{$dir}/hold-b")) {
                self::waitForFile("{$dir}/removed", self::WAIT_SECONDS);
            }
            $shared = $this->holdingsBodyFor('b', 1, 2, 'x', 'sec-shared');
            file_put_contents("{$dir}/shared-when-b-recorded", DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->whereNotNull('deleted_at')->exists() ? 'trashed' : 'live');
            $body['body']['holdings'][] = $shared['body']['holdings'][0];
            $body['body']['securities'][] = $shared['body']['securities'][0];

            return $body;
        });
    }

    /** Delete the link through the HTTP kernel as its owner; the removal job waits on the queue. */
    private function requestRemovalWithData(string $itemId): void
    {
        $this->actingAs($this->ownerUser(), 'api')
            ->deleteJson('/api/clarion-app/plaid-integration/items/'.$itemId.'?keep_data=false')
            ->assertStatus(202);
        $this->assertSame(1, DB::table('jobs')->count(), 'premise: the removal is queued');
    }

    private function runRemovalJob(): int
    {
        return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]);
    }

    /** In a child: log what the command logs at warning level or above to "{$dir}/errors-{$role}". */
    private static function logProblems(string $dir, string $role): void
    {
        Log::listen(function (MessageLogged $event) use ($dir, $role) {
            if (in_array($event->level, ['error', 'critical', 'warning'], true)) {
                file_put_contents("{$dir}/errors-{$role}", $event->message."\n", FILE_APPEND);
            }
        });
    }

    /**
     * @param array<string, callable(): mixed> $work one child per role
     */
    private function runChildren(string $dir, array $work): void
    {
        @unlink("{$dir}/go");
        $pids = [];
        foreach ($work as $role => $job) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $job) {
                self::awaitGo($dir, $role);
                DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
                self::logProblems($dir, $role);

                return $job();
            });
        }
        try {
            $this->releaseWhenReady($dir, array_keys($work));
            $this->waitForChildren($pids);
        } finally {
            $this->waitForChildren($pids);
        }
        foreach (array_keys($work) as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            $this->assertSame(0, $result['value'], "{$role}: exited 0");
        }
        foreach (glob("{$dir}/errors-*") ?: [] as $file) {
            $this->assertSame('', trim((string) file_get_contents($file)), basename($file).': nothing was logged as a failure (a duplicate-key or lock error is swallowed by the command and logged)');
        }
    }

    /** Link a (holds sec-shared) and link b (holds sec-bold1) of one owner, each asked once; b owed again; a's removal requested. */
    private function ownerWithTwoCheckedLinks(string $dir): array
    {
        $this->ownerWithKeys();
        $a = $this->investmentLinkOnMariaDb('a');
        $b = $this->investmentLinkOnMariaDb('b');
        $this->script($dir);
        $this->assertSame(0, Artisan::call('plaid:check-investments'));
        $this->assertSame(['sec-bold1' => null, 'sec-shared' => null], DB::table('plaid_securities')->orderBy('plaid_security_id')->pluck('deleted_at', 'plaid_security_id')->all(), 'premise: sec-shared is held by a alone, sec-bold1 by b');
        $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $a)->count(), 'premise: a\'s holdings are stored');
        $old = Carbon::now()->subHours(26);
        $this->assertSame(1, DB::table('plaid_investment_checks')->where('plaid_item_id', $b)->update(['requested_at' => $old, 'progress_at' => $old, 'completed_at' => $old, 'recent_requests' => '']), 'premise: b is owed again');
        touch("{$dir}/round2");
        $this->requestRemovalWithData($a);

        return [$a, $b];
    }

    public static function orders(): array
    {
        return [
            'the clean-up first'           => ['cleanup-first'],
            'the record first'             => ['record-first'],
            'the two overlapping'          => ['overlapping'],
        ];
    }

    #[DataProvider('orders')]
    #[Test]
    public function a_removal_with_the_data_of_one_link_and_the_record_of_a_holding_of_the_same_security_on_another_link_leave_the_security_live_with_the_references_in_every_order(string $order): void
    {
        $this->requireFork();
        $dir = $this->tempDir('plaid-investment-removal');
        [$a, $b] = $this->ownerWithTwoCheckedLinks($dir);
        $sharedId = DeterministicId::security($this->userId, 'sec-shared');
        if ($order === 'cleanup-first') {
            touch("{$dir}/hold-b");
        }

        try {
            $before = $this->deadlocks();
            $this->runChildren($dir, [
                'removal' => function () use ($dir, $order) {
                    if ($order === 'record-first') {
                        self::waitForFile("{$dir}/b-done", 20.0);
                    }
                    if ($order === 'overlapping') {
                        $held = false;
                        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, &$held) {
                            // Right after the removal takes the owner's lock: keep it while b's record arrives and queues behind it.
                            if ($held || !str_contains($query->sql, 'plaid_investment_owner_locks')) {
                                return;
                            }
                            $held = true;
                            touch("{$dir}/removal-holds-the-lock");
                            self::waitForFile("{$dir}/b-answered", self::WAIT_SECONDS);
                            usleep(1_500_000);
                        });
                    }
                    $exit = $this->runRemovalJob();
                    touch("{$dir}/removed");

                    return $exit;
                },
                'record' => function () use ($dir) {
                    $exit = Artisan::call('plaid:check-investments');
                    touch("{$dir}/b-done");

                    return $exit;
                },
            ]);

            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'the removal job did not fail');
            $this->assertTrue(PlaidItem::withTrashed()->findOrFail($a)->trashed(), 'a is removed');
            $this->assertSame([0, 1], [
                DB::table('plaid_investment_accounts')->where('plaid_item_id', $a)->whereNull('deleted_at')->count(),
                DB::table('plaid_investment_accounts')->where('plaid_item_id', $a)->whereNotNull('deleted_at')->count(),
            ], 'a\'s investment-account row is soft-deleted');

            $rows = DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->get();
            $this->assertCount(1, $rows, 'one row for the shared security');
            $this->assertSame($sharedId, $rows[0]->id, 'with its deterministic id');
            $this->assertNull($rows[0]->deleted_at, 'live: b\'s holding refers to it');
            $b1 = DB::table('plaid_investment_accounts')->where('plaid_item_id', $b)->whereNull('deleted_at')->get();
            $this->assertCount(1, $b1, 'b\'s holdings are stored');
            $this->assertContains($sharedId, array_column(json_decode((string) $b1[0]->holdings, true), 'security_id'), 'and name the shared security');
            $this->assertNull(DB::table('plaid_securities')->where('plaid_security_id', 'sec-bold1')->value('deleted_at'), 'b\'s other security is untouched');

            $seen = (string) @file_get_contents("{$dir}/shared-when-b-recorded");
            $this->assertNotSame('', $seen, 'premise: b recorded the second answer');
            if ($order === 'cleanup-first') {
                $this->assertSame('trashed', $seen, 'the clean-up had already deleted the security when b recorded: the record restored it');
            }
            if ($order === 'record-first') {
                $this->assertSame('live', $seen, 'b recorded before the clean-up: the clean-up kept it');
            }
            if ($order === 'overlapping') {
                $this->assertFileExists("{$dir}/removal-holds-the-lock", 'premise: the removal took the owner\'s lock while b was answered');
            }
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function while_one_owners_link_is_removed_with_its_data_the_links_of_two_other_owners_claimed_for_the_first_time_at_once_do_not_deadlock(): void
    {
        $this->requireFork();
        $dir = $this->tempDir('plaid-investment-removal-owners');
        $this->ownerWithKeys();
        $a = $this->investmentLinkOnMariaDb('a');
        $removingOwner = $this->ownerUser();
        $this->script($dir);
        $this->assertSame(0, Artisan::call('plaid:check-investments'));
        $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $a)->count(), 'premise: a\'s holdings are stored');
        $this->actingAs($removingOwner, 'api')->deleteJson('/api/clarion-app/plaid-integration/items/'.$a.'?keep_data=false')->assertStatus(202);

        $firstOwner = $this->userId;
        $this->ownerWithKeys();
        $x = $this->investmentLinkOnMariaDb('x');
        $this->ownerWithKeys();
        $y = $this->investmentLinkOnMariaDb('y');
        $this->assertNotSame($firstOwner, $this->userId, 'premise: three owners');
        $this->assertSame(0, DB::table('plaid_investment_checks')->whereIn('plaid_item_id', [$x, $y])->count(), 'premise: neither link was ever claimed');

        touch("{$dir}/hold-first-claims");
        try {
            $before = $this->deadlocks();
            $this->runChildren($dir, [
                'removal' => function () use ($dir) {
                    $held = false;
                    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, &$held) {
                        // Keep the removing owner's lock until both first claims have their answers.
                        if ($held || !str_contains($query->sql, 'plaid_investment_owner_locks')) {
                            return;
                        }
                        $held = true;
                        touch("{$dir}/removal-holds-the-lock");
                        self::waitForFile("{$dir}/claims-met", self::WAIT_SECONDS);
                    });

                    return $this->runRemovalJob();
                },
                'c1' => fn () => Artisan::call('plaid:check-investments'),
                'c2' => fn () => Artisan::call('plaid:check-investments'),
            ]);


            $this->assertSame($before, $this->deadlocks(), 'no deadlock');
            $this->assertCount(2, glob("{$dir}/answered-*") ?: [], 'premise: both first claims had their answers held until the other arrived');
            $atBarrier = array_map(fn (string $file) => (int) file_get_contents($file), glob("{$dir}/waits-*") ?: []);
            $this->assertCount(2, $atBarrier, 'premise: each first claim noted the lock waits when both answers were in');
            $this->assertSame(max($atBarrier), $this->counter('Innodb_row_lock_waits'), 'no lock wait between the two owners\' records, and none on the removing owner\'s lock (no gap lock)');
            $this->assertTrue(PlaidItem::withTrashed()->findOrFail($a)->trashed(), 'a is removed');
            foreach (['x' => $x, 'y' => $y] as $key => $itemId) {
                $check = DB::table('plaid_investment_checks')->where('plaid_item_id', $itemId)->first();
                $this->assertNotNull($check, "{$key}: a check row exists");
                $this->assertSame('idle', $check->state, "{$key}: the check finished");
                $this->assertNotNull($check->completed_at, "{$key}: and was recorded");
                $this->assertSame(1, DB::table('plaid_investment_accounts')->where('plaid_item_id', $itemId)->whereNull('deleted_at')->count(), "{$key}: its holdings are stored");
            }
            $counts = array_count_values(self::readLines("{$dir}/calls.log"));
            $this->assertSame(1, $counts['holdings|x'] ?? 0, 'x was asked once');
            $this->assertSame(1, $counts['holdings|y'] ?? 0, 'y was asked once');
            $this->assertFileExists("{$dir}/removal-holds-the-lock", 'premise: the removal held the owner\'s lock meanwhile');
        } finally {
            $this->removeDir($dir);
        }
    }
}
