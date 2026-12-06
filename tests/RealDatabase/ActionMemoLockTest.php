<?php

namespace Tests\RealDatabase;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Spec 142 reconciliation (T094; research R8 "Memo", R11 lock order, FR-030):
 * recording a "not available" memo must not deadlock against another link's
 * memo write on strict MariaDB.
 *
 * A memo row is per link and action, and every writer of one link holds that
 * link's sync-state lock, but two DIFFERENT links share the memo table's index
 * gaps. A write that first runs SELECT ... FOR UPDATE on a memo that does not
 * exist yet takes a gap lock, and its INSERT then needs that gap free: two such
 * writes for two links in one gap deadlock, and InnoDB rolls one back.
 *
 * The other writer is played by the parent's own connection, so the
 * interleaving is deterministic: it holds a gap lock in the memo index (and is
 * the heavier transaction), the owner's POST /items/{id}/bank-fetch runs in a
 * forked child and meets PRODUCTS_NOT_SUPPORTED, and once the child's memo
 * write waits, the parent inserts another link's memo into the same gap. The
 * fetch must still answer 200 `unavailable` and keep its memo.
 */
#[Group('real-db')]
class ActionMemoLockTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const STEP_SECONDS = 25.0;

    /** Low keys, so the link's memo and the parent's last one fall in the gap above them. */
    private const PADDING = 20;

    private const OTHER_LINK = 'ffffffff-ffff-4fff-bfff-fffffffffffe';
    private const PROBE_LINK = 'ffffffff-ffff-4fff-bfff-ffffffffffff';

    protected array $seedTables = ['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos'];

    private function waitFor(callable $condition, float $seconds = self::STEP_SECONDS): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            // INNODB_TRX serves a cached copy to a reader back within 100 ms.
            usleep(200_000);
        }

        return (bool) $condition();
    }

    private function lockWaiters(PDO $pdo): int
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetchColumn();
    }

    /** One padding memo row with a low plaid_item_id. */
    private static function paddingRow(string $userId, int $n): string
    {
        return sprintf(
            "('%s', '%s', '%s', 'bank_fetch', 'plan', 'padding', NOW(), NOW() + INTERVAL 1 DAY, NULL, NOW(), NOW())",
            (string) \Illuminate\Support\Str::uuid(),
            sprintf('00000000-0000-4000-8000-%012d', $n),
            $userId
        );
    }

    #[Test]
    public function a_not_available_answer_keeps_its_memo_while_another_link_writes_one_into_the_same_gap(): void
    {
        $this->assertReady();
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->fail('pcntl and posix are required for this test');
        }

        $userId = $this->ownerWithKeys();
        $itemId = $this->makeLink('memo-gap', 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);
        $this->assertGreaterThan(sprintf('00000000-0000-4000-8000-%012d', self::PADDING), $itemId, 'premise: the link sorts above the padding');
        $this->assertLessThan(self::OTHER_LINK, $itemId, 'premise: and below the other link');

        $user = new User();
        $user->forceFill(['id' => $userId, 'name' => 'Real DB User', 'email' => $userId.'@example.test']);

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/transactions/refresh', fn () => PlaidResponses::error('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'));

        $dir = $this->tempDir('plaid-memo-gap');
        $lock = self::pdoFor($this->spec, $this->spec->database);
        $watch = self::pdoFor($this->spec, $this->spec->database);
        $problem = null;
        $parentDeadlocked = false;
        $open = false;
        $pids = [];
        try {
            // The other writer: heavier (it inserted rows), holding a gap lock
            // between the padding and the top of the index.
            $lock->beginTransaction();
            $open = true;
            $rows = [];
            for ($n = 1; $n <= self::PADDING; $n++) {
                $rows[] = self::paddingRow($userId, $n);
            }
            $lock->exec('INSERT INTO plaid_action_memos (id, plaid_item_id, user_id, action, kind, message, answered_at, retry_at, last_error_code, created_at, updated_at) VALUES '.implode(', ', $rows));
            $lock->query("SELECT id FROM plaid_action_memos WHERE plaid_item_id = '".self::PROBE_LINK."' AND action = 'bank_fetch' FOR UPDATE")->fetchAll();

            $pids['f'] = $this->forkChild($dir, 'f', function () use ($dir, $user, $itemId) {
                self::awaitGo($dir, 'f');
                $response = $this->actingAs($user, 'api')->postJson('/api/clarion-app/plaid-integration/items/'.$itemId.'/bank-fetch');

                return ['status' => $response->status(), 'outcome' => $response->json('data.bank_fetch.outcome'), 'error' => substr((string) $response->json('message'), 0, 160)];
            });
            $this->releaseWhenReady($dir, ['f']);

            if (!$this->waitFor(fn () => $this->lockWaiters($watch) >= 1)) {
                $problem = 'the fetch never waited on the memo index';
            } else {
                try {
                    $lock->exec(sprintf(
                        "INSERT INTO plaid_action_memos (id, plaid_item_id, user_id, action, kind, message, answered_at, retry_at, last_error_code, created_at, updated_at) VALUES ('%s', '%s', '%s', 'bank_fetch', 'plan', 'other link', NOW(), NOW() + INTERVAL 1 DAY, NULL, NOW(), NOW())",
                        (string) \Illuminate\Support\Str::uuid(),
                        self::OTHER_LINK,
                        $userId
                    ));
                } catch (PDOException $e) {
                    $parentDeadlocked = true;
                }
            }
        } finally {
            if ($open) {
                try {
                    $lock->rollBack();
                } catch (PDOException) {
                    // Already rolled back as a deadlock victim.
                }
            }
            touch("{$dir}/go");
            $this->waitForChildren($pids);
        }

        try {
            $this->assertNull($problem, (string) $problem);
            $result = $this->childResult($dir, 'f');
            $this->assertIsArray($result, 'the fetch finished and reported');
            $this->assertTrue($result['ok'], 'the fetch ran: '.($result['error'] ?? ''));
            $this->assertFalse($parentDeadlocked, 'premise: the parent, the heavier transaction, was not the victim');
            $this->assertSame(200, $result['value']['status'], 'the fetch answered 200, not a deadlock: '.($result['value']['error'] ?? ''));
            $this->assertSame('unavailable', $result['value']['outcome']);
            $memo = \Illuminate\Support\Facades\DB::table('plaid_action_memos')->where('plaid_item_id', $itemId)->where('action', 'bank_fetch')->first();
            $this->assertNotNull($memo, 'the memo is kept');
            $this->assertSame('institution', $memo->kind);
            $fetch = \Illuminate\Support\Facades\DB::table('plaid_bank_fetches')->where('plaid_item_id', $itemId)->first();
            $this->assertSame('ended', $fetch->state);
            $this->assertSame('unavailable', $fetch->outcome);
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('plaid_action_memos')->count(), 'only the link\'s memo is left');
        } finally {
            $this->removeDir($dir);
        }
    }
}
