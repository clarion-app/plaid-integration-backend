<?php

namespace Tests\Feature\Sync;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T048 — transient Plaid failures, produced by the real Guzzle client against
 * the php -S stand-in (CLAUDE.md), record the attempt and a plain message,
 * leave stored data alone, and schedule a retry for the sweep from
 * retry_ladder_minutes; the job never queues itself (research R2, R5, R6;
 * FR-023, SC-007; finding M1).
 */
class TransientFailureTest extends TestCase
{
    use LinksInstitutions;

    private const T0 = '2026-12-04 10:00:00';

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1'),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund'),
        ], $this->accounts());
        $this->assertSame('active', $this->state()->status, 'premise');

        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1')];
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
    }

    private function sweep(): void
    {
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
    }

    private function snapshot(): array
    {
        return PlaidTransaction::withTrashed()->orderBy('id')->get()
            ->map(fn (PlaidTransaction $t) => $t->getAttributes())->all();
    }

    /** @return int[] retry_ladder_minutes */
    private function ladder(): array
    {
        return array_values(config('plaid-integration.retry_ladder_minutes'));
    }

    /** Aim the real client at the stand-in (or at a closed port for null). */
    private function failWith(?array $behaviour): void
    {
        if ($behaviour === null) {
            PlaidStandInServer::bindRefused($this->app);

            return;
        }

        $server = $this->startPlaidStandIn();
        $server->script($behaviour);
        $server->bind($this->app);
    }

    /** A worker runs the queued job; a Plaid failure must not fail the job. */
    private function work(): void
    {
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    private function assertNoSentinelAnywhere(): void
    {
        $surfaces = ['log' => implode("\n", $this->logged)];
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts',
            'plaid_transactions', 'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }
        foreach ($surfaces as $where => $text) {
            foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'Plaid stand-in rejected'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text, "{$where} carries {$forbidden}");
            }
        }
    }

    public static function transientFailures(): array
    {
        return [
            '429 Plaid rate limit'     => [['mode' => 'rate_limited'], 'TRANSACTIONS_SYNC_LIMIT'],
            '429 without a Plaid body' => [['mode' => 'ok_json', 'status' => 429], 'rate_limited'],
            'HTML 502'                 => [['mode' => 'html_502'], 'server'],
            'timeout'                  => [['mode' => 'sleep_past_timeout', 'seconds' => 3], 'network'],
            'refused'                  => [null, 'network'],
            'INSTITUTION_DOWN'         => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INSTITUTION_ERROR', 'error_code' => 'INSTITUTION_DOWN'], 'INSTITUTION_DOWN'],
            'INSTITUTION_NOT_RESPONDING' => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INSTITUTION_ERROR', 'error_code' => 'INSTITUTION_NOT_RESPONDING'], 'INSTITUTION_NOT_RESPONDING'],
            'INSTITUTION_NOT_AVAILABLE' => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INSTITUTION_ERROR', 'error_code' => 'INSTITUTION_NOT_AVAILABLE'], 'INSTITUTION_NOT_AVAILABLE'],
            'INTERNAL_SERVER_ERROR'    => [['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR'], 'INTERNAL_SERVER_ERROR'],
        ];
    }

    #[DataProvider('transientFailures')]
    #[Test]
    public function a_transient_failure_records_the_attempt_and_schedules_a_retry_for_the_sweep(?array $behaviour, string $expectedCode): void
    {
        $rows = $this->snapshot();
        $cursor = $this->state()->cursor;

        $this->failWith($behaviour);
        $this->requestSync($this->itemId);
        $runAt = Carbon::now()->toDateTimeString();
        $this->work();

        $state = $this->state();
        $this->assertSame($runAt, $state->last_attempt_at?->toDateTimeString(), 'the attempt is recorded');
        $this->assertSame($expectedCode, $state->last_error_code);

        $message = $state->last_error_message;
        $this->assertIsString($message, 'a plain message is stored');
        $this->assertNotSame('', trim($message));
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        foreach ([$expectedCode === strtoupper($expectedCode) ? $expectedCode : null, '127.0.0.1', 'cURL', 'Guzzle',
            'The login details of this item have changed', 'Bad Gateway'] as $forbidden) {
            if ($forbidden !== null) {
                $this->assertStringNotContainsString($forbidden, $message, 'the message comes from a fixed table, not from Plaid or the transport (R6)');
            }
        }

        $this->assertSame('failed', $state->status);
        $this->assertSame(1, $state->retry_count, 'retry_count increments');
        $this->assertSame(
            Carbon::parse($runAt)->addMinutes($this->ladder()[0])->toDateTimeString(),
            $state->next_retry_at?->toDateTimeString(),
            'next_retry_at follows retry_ladder_minutes'
        );

        $this->assertSame($rows, $this->snapshot(), 'stored transactions are untouched (FR-023)');
        $this->assertSame($cursor, $state->cursor);
        $this->assertSame(0, DB::table('jobs')->count(), 'the job never queues itself');
        $this->assertNoSentinelAnywhere();

        $item = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $this->assertSame('failed', $item['status']);
        $this->assertSame($message, $item['message']);
    }

    #[Test]
    public function retries_follow_the_ladder_only_through_the_sweep_and_then_fall_back_to_the_interval(): void
    {
        // The hand-off from the ladder back to the interval is only observable when the
        // interval outlasts the whole ladder (1+5+15+60 min). With the hourly default the
        // interval has already passed when the ladder ends, so pin a longer one here.
        config(['plaid-integration.sync_interval_hours' => 6]);
        $this->failWith(['mode' => 'html_502']);
        $this->requestSync($this->itemId);

        foreach ($this->ladder() as $i => $minutes) {
            $runAt = Carbon::now();
            $this->work();

            $state = $this->state();
            $this->assertSame($i + 1, $state->retry_count, "failure ".($i + 1));
            $this->assertSame($runAt->copy()->addMinutes($minutes)->toDateTimeString(), $state->next_retry_at?->toDateTimeString(),
                "failure ".($i + 1)." schedules the retry {$minutes} minutes later");
            $this->assertSame(0, DB::table('jobs')->count(), 'the job never queues itself');

            // Not before it is due.
            $this->travelTo($state->next_retry_at->copy()->subSecond());
            $this->sweep();
            $this->assertSame(0, DB::table('jobs')->count(), 'no retry before next_retry_at');

            $this->travelTo($state->next_retry_at);
            $this->sweep();
            $this->assertSame(1, DB::table('jobs')->count(), 'the sweep queues the retry once it is due');
        }

        // The ladder is used up.
        $this->work();
        $state = $this->state();
        $this->assertSame('failed', $state->status);
        $this->assertNull($state->next_retry_at, 'after the ladder is exhausted next_retry_at is cleared');

        $this->travel(1)->minutes();
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'no more ladder retries');

        // The next interval-based run applies (sync_interval_hours after the last success).
        $due = Carbon::parse(self::T0)->addHours((int) config('plaid-integration.sync_interval_hours'));
        $this->travelTo($due->copy()->subMinute());
        $this->sweep();
        $this->assertSame(0, DB::table('jobs')->count(), 'not yet due by interval');
        $this->travelTo($due->copy()->addMinute());
        $this->sweep();
        $this->assertSame(1, DB::table('jobs')->count(), 'the interval-based run is queued');
    }

    #[Test]
    public function a_stale_unique_lock_left_by_a_killed_worker_does_not_block_the_next_dispatch(): void
    {
        // A dispatch takes the job's ShouldBeUnique lock; the worker that
        // reserved the job is killed, so the job row is gone and the lock is
        // never released.
        $this->requestSync($this->itemId);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('cache_locks')->where('key', 'like', '%laravel_unique_job:%')->count(), 'premise: the unique lock is held');
        DB::table('jobs')->delete();

        $this->travel((int) config('plaid-integration.lock_seconds') + 1)->seconds();
        $this->assertSame(
            \ClarionApp\PlaidIntegration\Sync\SyncDispatcher::QUEUED,
            $this->app->make(\ClarionApp\PlaidIntegration\Sync\SyncDispatcher::class)->request($this->itemId)
        );
        $this->assertSame(1, DB::table('jobs')->count(), 'uniqueFor = lock_seconds lets the next dispatch through (finding M1)');

        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-2')], $this->accounts());
        $this->assertSame('cursor-2', $this->state()->cursor, 'and it runs');
    }

    #[Test]
    public function a_later_success_resets_the_retry_count_clears_the_error_and_sets_active(): void
    {
        $this->failWith(['mode' => 'html_502']);
        $this->requestSync($this->itemId);
        $this->work();
        $failed = $this->state();
        $this->assertSame(1, $failed->retry_count, 'premise: one failure');
        $this->assertNotNull($failed->next_retry_at, 'premise: a retry is scheduled');

        $this->plaid->bind($this->app);
        $this->travelTo($failed->next_retry_at);
        $this->sweep();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-2')], $this->accounts());

        $state = $this->state();
        $this->assertSame('active', $state->status);
        $this->assertSame(0, $state->retry_count);
        $this->assertNull($state->last_error_code);
        $this->assertNull($state->last_error_message);
        $this->assertNull($state->next_retry_at);
        $this->assertSame(Carbon::now()->toDateTimeString(), $state->last_success_at?->toDateTimeString());

        $item = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['message']);
    }
}
