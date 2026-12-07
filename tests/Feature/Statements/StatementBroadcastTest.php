<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\Events\PlaidStatementsChanged;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\RefreshesStatements;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * The live update after a statements write: Laravel's real broadcast pipeline
 * runs from the real `plaid:check-statements` and the real queued download
 * job; only the transport at its end is a recorder (or one that throws).
 * Plaid's answers come from the local stand-in through the real Guzzle client.
 *
 * `PlaidStatementsChanged {item_id}` follows, after the commit and never
 * before it, every write that changes a statement row or the status shown for
 * the link: a list, a document, a stop, a memo written or forgotten, a check
 * outcome, the "store is full" mark and a download in progress. A write that
 * changes nothing announces nothing, and a broadcaster that throws changes no
 * write, no response and no exit code.
 */
class StatementBroadcastTest extends TestCase
{
    use RefreshesStatements;

    private const EVENT = PlaidStatementsChanged::class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRefresh();
    }

    /** @return list<array{channels: list<string>, event: string, payload: array}> */
    private function events(RecordingBroadcaster $recorder): array
    {
        return array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === self::EVENT));
    }

    private function assertAnnouncement(array $event, string $itemId): void
    {
        $this->assertSame(['private-User.'.$this->owner->id], $event['channels'], 'on the owner\'s private channel only');
        $this->assertSame(['item_id' => $itemId], $event['payload'], 'the payload is exactly {item_id}');
    }

    /** @var list<array> what was true in the database at the moment each announcement was dispatched */
    private array $seen = [];

    /** Start recording, in $this->seen, what is true in the database at the moment each announcement is dispatched. */
    private function snapshotsAtEachEvent(string $itemId): void
    {
        $this->seen = [];
        Event::listen(self::EVENT, function () use ($itemId): void {
            $check = (array) DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
            $this->seen[] = [
                'level'        => DB::transactionLevel(),
                'statements'   => (int) DB::table('plaid_statements')->where('plaid_item_id', $itemId)->count(),
                'waiting'      => (int) DB::table('plaid_statements')->where('plaid_item_id', $itemId)->where('document_state', 'waiting')->count(),
                'stored'       => (int) DB::table('plaid_statements')->where('plaid_item_id', $itemId)->where('document_state', 'stored')->count(),
                'outcome'      => $check['outcome'] ?? null,
                'downloading'  => ($check['download_attempt_id'] ?? null) !== null,
                'storage_full' => ($check['storage_full_at'] ?? null) !== null,
                'memo'         => (int) DB::table('plaid_action_memos')->where('plaid_item_id', $itemId)->where('action', 'statements')->count(),
            ];
        });
    }

    // ---- T137: statement rows ---------------------------------------------------

    #[Test]
    public function a_list_that_created_rows_is_announced_once_after_its_commit(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->addStatement('acc-savings', 'stmt-2', '2026-11-01');
        $recorder = $this->recordBroadcasts();
        $seen = [];
        Event::listen(self::EVENT, function () use (&$seen, $id): void {
            $seen[] = ['level' => DB::transactionLevel(), 'rows' => (int) DB::table('plaid_statements')->where('plaid_item_id', $id)->count()];
        });

        $this->runAt(0);

        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $id)->count(), 'premise: two rows were created');
        $events = $this->events($recorder);
        $this->assertCount(1, $events, 'one announcement for the record');
        $this->assertAnnouncement($events[0], $id);
        $this->assertSame([['level' => 0, 'rows' => 2]], $seen, 'sent outside any transaction, after the rows were committed');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($recorder->broadcasts));
        $other = $this->makeUser();
        $this->assertStringNotContainsString('private-User.'.$other->id, json_encode($recorder->broadcasts));
    }

    #[Test]
    public function a_list_that_changed_nothing_is_not_announced(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->runAt(0);
        $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $id)->count(), 'premise: the row exists');
        $recorder = $this->recordBroadcasts();

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame(2, $this->listsAsked(), 'premise: the second list was made');
        $this->assertSame([], $this->events($recorder), 'the same answer announces nothing');
    }

    #[Test]
    public function a_list_that_brings_a_row_in_line_with_plaid_is_announced(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->runAt(0);
        $recorder = $this->recordBroadcasts();
        $this->server->changeStatements(['add' => $this->addedStatements, 'change' => ['stmt-1' => ['date_posted' => '2026-11-03']]]);

        $this->runAt(self::DAY_SECONDS);

        $this->assertSame('2026-11-03', substr((string) DB::table('plaid_statements')->where('plaid_item_id', $id)->value('posted_on'), 0, 10), 'premise: the date was brought in line');
        $events = $this->events($recorder);
        $this->assertCount(1, $events);
        $this->assertAnnouncement($events[0], $id);
    }

    #[Test]
    public function a_stored_document_is_announced_after_its_commit_and_the_claim_that_began_it_too(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->runAt(0);
        $recorder = $this->recordBroadcasts();
        $this->snapshotsAtEachEvent($id);

        $jobs = $this->runStatementDownloads();

        $this->assertSame(1, $jobs, 'premise: one download job ran');
        $this->assertSame(1, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: the document was stored');
        $events = $this->events($recorder);
        $this->assertCount(2, $events, 'one when the download began, one when its document was recorded');
        foreach ($events as $event) {
            $this->assertAnnouncement($event, $id);
        }
        $this->assertSame([0, 0], array_column($this->seen, 'level'), 'each is sent after its commit');
        $this->assertSame([true, false], array_column($this->seen, 'downloading'), 'the first shows the download in progress, the second its end');
        $this->assertSame([0, 1], array_column($this->seen, 'stored'), 'and only the second shows the document stored');
    }

    #[Test]
    public function a_check_stopped_by_its_run_budget_is_announced_when_it_changed_the_check(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->runAt(0);
        $recorder = $this->recordBroadcasts();
        $armed = true;
        Event::listen(TransactionCommitted::class, function () use (&$armed, $id): void {
            $row = DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->first();
            if ($armed && $row !== null && $row->state === 'requesting') {
                $armed = false;
                $this->travelTo(Carbon::now()->addSeconds((int) config('plaid-integration.statements_run_seconds') + 1));
            }
        });

        $this->runAt(self::DAY_SECONDS);

        $this->assertFalse($armed, 'premise: the claim was made and the budget used up after it');
        $this->assertSame('stopped', $this->checkRowOf($id)['outcome'], 'premise: the check was stopped');
        $this->assertSame(1, $this->listsAsked(), 'premise: no second list was made');
        $events = $this->events($recorder);
        $this->assertCount(1, $events, 'the stop changed the outcome and is announced');
        $this->assertAnnouncement($events[0], $id);
    }

    #[Test]
    public function a_broadcaster_that_throws_changes_no_write_no_response_and_no_exit_code(): void
    {
        $id = $this->refreshLink();
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->addStatement('acc-savings', 'stmt-2', '2026-11-01');
        $recorder = $this->recordBroadcasts(throws: true);

        $this->runAt(0);
        $jobs = $this->runStatementDownloads();

        $this->assertGreaterThan(0, $recorder->attempts, 'premise: the broadcaster was tried and threw');
        $this->assertSame(2, $jobs, 'both downloads ran');
        $this->assertNoFailedJobs();
        $this->assertSame('ok', $this->checkRowOf($id)['outcome'], 'the check is recorded');
        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $id)->where('document_state', 'stored')->count(), 'every row and document is committed');
        $this->assertSame(2, DB::table('plaid_statement_downloads')->where('plaid_item_id', $id)->where('outcome', 'stored')->count());
        $block = $this->statementLinkOf($this->owner, $id)['statements'];
        $this->assertSame('current', $block['state'], 'and the screen answers as if nothing had failed');
    }

    // ---- T137a: the link-level block ------------------------------------------------

    #[Test]
    public function a_plan_memo_written_by_a_failed_list_is_announced_after_its_commit_although_no_statement_changed(): void
    {
        $id = $this->refreshLink();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, StatementCases::table()['plan PRODUCT_NOT_ENABLED']['behaviour']);
        $recorder = $this->recordBroadcasts();
        $this->snapshotsAtEachEvent($id);

        $this->runAt(0);

        $this->assertSame(0, DB::table('plaid_statements')->count(), 'premise: no statement row exists');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'premise: the memo was written');
        $events = $this->events($recorder);
        $this->assertCount(1, $events);
        $this->assertAnnouncement($events[0], $id);
        $this->assertSame([0], array_column($this->seen, 'level'), 'sent after the commit');
        $this->assertSame([1], array_column($this->seen, 'memo'), 'when the memo was already stored');
    }

    #[Test]
    public function the_memo_forgotten_by_the_next_successful_list_is_announced(): void
    {
        $id = $this->refreshLink();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, StatementCases::table()['plan PRODUCT_NOT_ENABLED']['behaviour']);
        $this->runAt(0);
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->first();
        $this->assertNotNull($memo, 'premise: the memo is held');
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $recorder = $this->recordBroadcasts();
        $this->snapshotsAtEachEvent($id);
        $this->travelTo(Carbon::parse((string) $memo->retry_at));

        $this->runStatementCheck();

        $this->assertSame(0, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'premise: the memo was forgotten');
        $this->assertSame(0, DB::table('plaid_statements')->count(), 'and no statement row exists, so only the link block changed');
        $events = $this->events($recorder);
        $this->assertCount(1, $events);
        $this->assertAnnouncement($events[0], $id);
        $this->assertSame([0], array_column($this->seen, 'level'));
        $this->assertSame([0], array_column($this->seen, 'memo'), 'announced once the memo was gone');
    }

    #[Test]
    public function a_list_turning_failed_and_back_to_ok_is_announced_each_time_and_a_list_that_changes_nothing_never(): void
    {
        $id = $this->refreshLink();
        $this->runAt(0);
        $this->assertSame('ok', $this->checkRowOf($id)['outcome'], 'premise: ok');
        $recorder = $this->recordBroadcasts();
        $this->snapshotsAtEachEvent($id);

        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->serverFailure());
        $this->runAt(self::DAY_SECONDS);
        $this->assertSame('failed', $this->checkRowOf($id)['outcome'], 'premise: failed');
        $this->assertCount(1, $this->events($recorder), 'ok to failed is announced');

        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->runAt(self::DAY_SECONDS + 3601);
        $this->assertSame('ok', $this->checkRowOf($id)['outcome'], 'premise: ok again');
        $this->assertCount(2, $this->events($recorder), 'failed to ok is announced');
        foreach ($this->events($recorder) as $event) {
            $this->assertAnnouncement($event, $id);
        }
        $this->assertSame([0, 0], array_column($this->seen, 'level'), 'each after its commit');
        $this->assertSame(['failed', 'ok'], array_column($this->seen, 'outcome'), 'each when the new outcome was stored');

        $this->runAt(2 * self::DAY_SECONDS + 7200);
        $this->assertSame(3, $this->listsAsked() - 1, 'premise: a further routine list was made');
        $this->assertCount(2, $this->events($recorder), 'one that changes nothing is not announced');
    }

    #[Test]
    public function the_store_full_mark_set_by_the_claims_gate_and_cleared_by_a_stored_document_are_announced(): void
    {
        $id = $this->refreshLink();
        $cap = 1048576;
        config(['plaid-integration.statements_max_document_bytes' => $cap]);
        $overhead = 68 + 21 * ((int) ceil($cap / 65536) + 1);
        $this->addStatement('acc-checking', 'stmt-1', '2026-11-01');
        $this->runAt(0);
        config(['plaid-integration.statements_storage_bytes' => $cap + $overhead - 1]);
        $recorder = $this->recordBroadcasts();
        $this->snapshotsAtEachEvent($id);

        $this->at(60);
        $this->runStatementDownloads(1);

        $this->assertNotNull($this->checkRowOf($id)['storage_full_at'], 'premise: the gate marked the link full');
        $events = $this->events($recorder);
        $this->assertCount(1, $events, 'the mark is announced');
        $this->assertAnnouncement($events[0], $id);
        $this->assertTrue($this->seen[0]['storage_full'], 'with the mark stored');
        $this->assertSame(0, $this->seen[0]['level']);

        config(['plaid-integration.statements_storage_bytes' => 5368709120]);
        $this->at(120);
        $this->runStatementDownloads();

        $this->assertNull($this->checkRowOf($id)['storage_full_at'], 'premise: a stored document cleared the mark');
        $this->assertSame(1, DB::table('plaid_statements')->where('document_state', 'stored')->count());
        $last = $this->seen[count($this->seen) - 1];
        $this->assertFalse($last['storage_full'], 'the last announcement follows the clearing');
        $this->assertSame(1, $last['stored']);
        $this->assertSame(0, $last['level']);
        $this->assertGreaterThanOrEqual(3, count($this->seen), 'the claim and the record were announced as well');
    }

    #[Test]
    public function a_broadcaster_that_throws_changes_none_of_the_link_level_writes_or_the_outcome_of_the_job(): void
    {
        $id = $this->refreshLink();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, StatementCases::table()['plan PRODUCT_NOT_ENABLED']['behaviour']);
        $recorder = $this->recordBroadcasts(throws: true);

        $this->runAt(0);

        $this->assertGreaterThan(0, $recorder->attempts, 'premise: the broadcaster was tried and threw');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $id)->where('action', 'statements')->count(), 'the memo is committed');
        $this->assertSame('unavailable', $this->checkRowOf($id)['outcome'], 'and so is the outcome');
        $block = $this->statementLinkOf($this->owner, $id)['statements'];
        $this->assertSame('unavailable', $block['state'], 'the screen says what it says without a failing broadcaster');
        $this->assertNoFailedJobs();
    }
}
