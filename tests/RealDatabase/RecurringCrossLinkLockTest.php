<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 143 reconciliation (T102; research R8, contracts/recurring-checks.md
 * preamble): two DIFFERENT links never deadlock each other on strict MariaDB.
 *
 * Writers of one link serialise at that link's sync-state lock, but two links
 * share the index gaps of plaid_recurring_checks and plaid_recurring_streams.
 * A transaction that runs SELECT ... FOR UPDATE on a row that does not exist
 * yet takes a gap lock, and its INSERT then needs that gap free: two such
 * transactions for two links in one gap deadlock, and InnoDB rolls one back.
 * The claim therefore inserts the check row first, and the record step reads
 * a link's streams without a locking read (the sync-state lock already
 * serialises every writer of them).
 *
 * Both sides are real `plaid:check-recurring` runs in forked processes. Each
 * child stops once, right after the statement under test, until the other
 * child has run the same statement for the other link, so the two
 * transactions overlap exactly there. The first link's sync-state row is held
 * by whichever child got it, so the other child's claim of that link gives up
 * after a short lock wait and moves on to the second link (that one logged
 * failure is expected). A deadlock is read from the engine's own counter.
 */
#[Group('real-db')]
class RecurringCrossLinkLockTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const KEYS = ['x1', 'x2'];

    /** How long a child waits for the other at the statement under test. */
    private const MEET_SECONDS = 20.0;

    protected array $seedTables = ['plaid_accounts', 'plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos'];

    /** A link whose first history is complete; with $asked, last asked two hours ago with a change since. */
    private function link(string $key, bool $asked): string
    {
        $itemId = $this->makeLink($key, 'ins_'.$key);
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update([
            'update_status'           => 'HISTORICAL_UPDATE_COMPLETE',
            'transactions_change_seq' => 1,
        ]);

        $account = new PlaidAccount();
        $account->forceFill([
            'id' => DeterministicId::account($this->userId, 'acc-'.$key), 'user_id' => $this->userId, 'plaid_item_id' => $itemId,
            'plaid_account_id' => 'acc-'.$key, 'name' => 'Fixture Checking', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking',
            'currency_code' => 'USD', 'currency_is_official' => true, 'current_balance' => '110.0000', 'available_balance' => '100.0000',
            'balance_updated_at' => Carbon::now()->subHour(),
        ])->save();

        if ($asked) {
            $twoHoursAgo = Carbon::now()->subHours(2)->startOfSecond();
            DB::table('plaid_recurring_checks')->insert([
                'id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => $this->userId, 'state' => 'idle',
                'requested_at' => $twoHoursAgo, 'received_at' => $twoHoursAgo, 'claimed_change_seq' => 0, 'seen_change_seq' => 0,
                'outcome' => 'ok', 'created_at' => $twoHoursAgo, 'updated_at' => $twoHoursAgo,
            ]);
        }

        return $itemId;
    }

    private function deadlocks(): int
    {
        return (int) (DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value ?? -1);
    }

    /**
     * Fork one `plaid:check-recurring` per role. Each child, the first time a
     * statement matching $at has run, marks it and waits for another child's
     * mark, then carries on.
     *
     * @param callable(string): bool $at
     * @param list<string> $roles
     */
    private function runMeetingAt(string $dir, array $roles, callable $at): void
    {
        $pids = [];
        foreach ($roles as $role) {
            $pids[$role] = $this->forkChild($dir, $role, function () use ($dir, $role, $at) {
                self::awaitGo($dir, $role);
                // A claim of a link the other child holds gives up quickly.
                DB::statement('SET SESSION innodb_lock_wait_timeout = 3');
                $met = false;
                Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($dir, $role, $at, &$met) {
                    if ($met || !$at($query->sql)) {
                        return;
                    }
                    $met = true;
                    touch("{$dir}/at-{$role}");
                    $deadline = microtime(true) + self::MEET_SECONDS;
                    while (microtime(true) < $deadline) {
                        clearstatcache();
                        if (count(glob("{$dir}/at-*") ?: []) >= 2) {
                            return;
                        }
                        usleep(5_000);
                    }
                });

                return Artisan::call('plaid:check-recurring');
            });
        }
        $this->releaseWhenReady($dir, $roles);
        $this->waitForChildren($pids);

        foreach ($roles as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? ''));
            $this->assertSame(0, $result['value'], "{$role}: the command exited 0");
        }
        $this->assertCount(2, glob("{$dir}/at-*") ?: [], 'premise: both children reached the statement under test, one link each');
    }

    /** Streams answers that name only new streams, one per link, logged per access token. */
    private function scriptStreams(string $log): void
    {
        $keyOf = fn (RequestInterface $request) => substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/transactions/recurring/get', function (RequestInterface $request) use ($keyOf, $log) {
            $key = $keyOf($request);
            self::logLine($log, 'streams|'.$key);

            return PlaidResponses::recurringGet([], [
                PlaidResponses::stream(['stream_id' => 'STREAM-'.$key.'-A', 'account_id' => 'acc-'.$key, 'description' => 'BILL A '.$key, 'transaction_ids' => []]),
                PlaidResponses::stream(['stream_id' => 'STREAM-'.$key.'-B', 'account_id' => 'acc-'.$key, 'description' => 'BILL B '.$key, 'transaction_ids' => []]),
            ]);
        });
    }

    private function preconditions(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }
        $this->assertGreaterThanOrEqual(0, $this->deadlocks(), 'premise: the engine reports its deadlock count');
    }

    /** @param array<string, string> $ids */
    private function assertEachAskedOnceAndRecorded(string $log, array $ids, string $why): void
    {
        $counts = array_count_values(self::readLines($log));
        foreach ($ids as $key => $itemId) {
            $this->assertSame(1, $counts['streams|'.$key] ?? 0, "{$key}: asked exactly once ({$why})");
            $check = DB::table('plaid_recurring_checks')->where('plaid_item_id', $itemId)->first();
            $this->assertNotNull($check, "{$key}: a check row exists");
            $this->assertSame(['idle', 'ok'], [$check->state, $check->outcome], "{$key}: the answer was recorded ({$why})");
            $this->assertSame(2, DB::table('plaid_recurring_streams')->where('plaid_item_id', $itemId)->count(), "{$key}: both new streams stored");
        }
    }

    #[Test]
    public function two_links_claimed_for_the_first_time_at_the_same_moment_do_not_deadlock_on_the_check_rows(): void
    {
        $this->preconditions();
        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->link($key, asked: false);
        }
        $this->assertSame(0, DB::table('plaid_recurring_checks')->count(), 'premise: neither link has a check row yet');

        $dir = $this->tempDir('plaid-recurring-crosslink-claim');
        $log = "{$dir}/calls.log";
        $this->scriptStreams($log);
        try {
            $before = $this->deadlocks();
            // Right after the claim reads its check row FOR UPDATE.
            $this->runMeetingAt($dir, ['c1', 'c2'], fn (string $sql) => str_contains($sql, 'plaid_recurring_checks') && str_contains($sql, 'for update'));

            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links were claimed together');
            $this->assertEachAskedOnceAndRecorded($log, $ids, 'claimed together');
        } finally {
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_whose_answers_bring_new_streams_record_at_the_same_moment_without_a_deadlock(): void
    {
        $this->preconditions();
        $this->ownerWithKeys();
        $ids = [];
        foreach (self::KEYS as $key) {
            $ids[$key] = $this->link($key, asked: true);
        }
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count(), 'premise: no stream is stored yet');

        $dir = $this->tempDir('plaid-recurring-crosslink-record');
        $log = "{$dir}/calls.log";
        $this->scriptStreams($log);
        try {
            $before = $this->deadlocks();
            // Right after the record step reads the answer's streams by id.
            $this->runMeetingAt($dir, ['r1', 'r2'], fn (string $sql) => str_contains($sql, 'plaid_recurring_streams')
                && preg_match('/[`"]id[`"] in \(/', $sql) === 1);

            $this->assertSame($before, $this->deadlocks(), 'no deadlock while two links recorded new streams together');
            $this->assertEachAskedOnceAndRecorded($log, $ids, 'recorded together');
        } finally {
            $this->removeDir($dir);
        }
    }
}
