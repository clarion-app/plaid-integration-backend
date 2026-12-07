<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\RealDatabase\Concerns\RunsStatementDownloadsOnMariaDb;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * A removal with the data against statement downloads and list records, on
 * strict MariaDB with real processes (a forked queue worker holding a document
 * mid-body at the stand-in Plaid, a forked `plaid:check-statements` holding
 * its list, queue workers running the removal jobs) and the engine's own
 * deadlock counter.
 *
 * 1. A link removed with its data while its document is held mid-body, in both
 *    commit orders (the removal first, the document first): no non-trashed
 *    statement row, no download row and no file of the link is left, the
 *    finishing download does not bring a row back, and another owner's stored
 *    document is intact.
 * 2. A link removed with its data against its own list record, in both orders:
 *    nothing of the link is left alive, and a list that arrives after the
 *    removal writes nothing.
 * 3. Two owners' links removed and downloading at once: no deadlock, nothing
 *    of either left.
 */
#[Group('real-db')]
class StatementRemovalRaceTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks, RunsStatementDownloadsOnMariaDb;

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
        'jobs', 'failed_jobs',
    ];

    private const HELD = ['mode' => 'statement_pdf', 'size' => 8192, 'pause_mid_body' => 1024];

    private function keyOfRequest(RequestInterface $request): string
    {
        return substr((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''), strlen(self::SECRET_PREFIX));
    }

    private function requestRemovalWithData(string $itemId, string $ownerId): void
    {
        $this->userId = $ownerId;
        $this->actingAs($this->ownerUser(), 'api')
            ->deleteJson('/api/clarion-app/plaid-integration/items/'.$itemId.'?keep_data=false')
            ->assertStatus(202);
    }

    private function runRemovalJob(): int
    {
        return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]);
    }

    /** The removal jobs still waiting, worked one at a time by this process. */
    private function finishRemovalJobs(): void
    {
        for ($i = 0; $i < 6 && DB::table('jobs')->whereNull('reserved_at')->count() > 0; $i++) {
            $this->runRemovalJob();
        }
    }

    /** Wait until the stand-in has been asked for $count different documents. */
    private function waitForDownloads(PlaidStandInServer $server, int $count): void
    {
        for ($waited = 0; $waited < 400 && count($server->statementDownloads()) < $count; $waited++) {
            usleep(50_000);
        }
        $this->assertCount($count, $server->statementDownloads(), 'premise: the documents are being downloaded');
    }

    private function liveRows(string $itemId): int
    {
        return DB::table('plaid_statements')->where('plaid_item_id', $itemId)->whereNull('deleted_at')->count();
    }

    private function trashedRows(string $itemId): int
    {
        return DB::table('plaid_statements')->where('plaid_item_id', $itemId)->whereNotNull('deleted_at')->count();
    }

    /** @param array<string, int> $pids */
    private function assertWorkersFinished(string $dir, array $pids, array $roles): void
    {
        foreach ($roles as $role) {
            $result = $this->childResult($dir, $role);
            $this->assertIsArray($result, "{$role} finished and reported");
            $this->assertTrue($result['ok'], "{$role}: ".($result['error'] ?? 'no deadlock, no lock timeout'));
            $this->assertSame(0, $result['value'], "{$role}: exited 0");
        }
    }

    private function forkWorker(string $dir, string $role): int
    {
        return $this->forkChild($dir, $role, function () use ($dir, $role) {
            self::awaitGo($dir, $role);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

            return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => 'default']);
        });
    }

    public static function orders(): array
    {
        return [
            'the removal first'  => ['removal-first'],
            'the document first' => ['document-first'],
        ];
    }

    #[DataProvider('orders')]
    #[Test]
    public function a_removal_with_the_data_and_a_document_held_mid_body_leave_no_row_and_no_file_of_the_link_in_either_order_and_another_owners_document_intact(string $order): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $owner = $this->userId;
        $a = $this->standInLinkOnMariaDb('ra', ['checking']);
        $this->ownerWithKeys();
        $b = $this->standInLinkOnMariaDb('rb', ['savings']);
        $dir = $this->tempDir('plaid-statement-removal-download');
        $server = $this->startStandInOnMariaDb();

        $pids = [];
        try {
            $this->listStatementsOnMariaDb();
            $this->assertSame(5, DB::table('plaid_statements')->count(), 'premise: four statements of a and one of b');
            // Another owner's document is stored before anything is held.
            $this->pushDownloadJobs($b, 1);
            $this->assertSame(0, $this->runRemovalJob(), 'premise: a worker took the job');
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $b)->where('document_state', 'stored')->count(), 'premise: b\'s document is stored');
            $bFiles = $this->storeFileNames();
            $this->assertCount(1, $bFiles, 'premise: one file');
            $server->scriptFor('/statements/download', self::HELD);
            $this->pushDownloadJobs($a, 1);
            $before = $this->deadlockCount();

            $pids['worker'] = $this->forkWorker($dir, 'worker');
            $this->releaseWhenReady($dir, ['worker']);
            $this->waitForDownloads($server, 2);
            $this->assertSame(0, DB::table('plaid_statements')->where('plaid_item_id', $a)->where('document_state', 'stored')->count(), 'premise: nothing of a is stored yet');

            if ($order === 'removal-first') {
                $this->requestRemovalWithData($a, $owner);
                $this->assertSame(0, $this->runRemovalJob(), 'the removal job ran');
                $this->assertSame([0, 4], [$this->liveRows($a), $this->trashedRows($a)], 'premise: the removal has soft-deleted a\'s statements while the document is still coming');
                $server->releasePause();
                $this->waitForChildren($pids);
            } else {
                $server->releasePause();
                $this->waitForChildren($pids);
                $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $a)->where('document_state', 'stored')->count(), 'premise: the document was stored');
                $this->assertCount(2, $this->storeFileNames(), 'premise: and its file is there');
                $this->requestRemovalWithData($a, $owner);
                $this->assertSame(0, $this->runRemovalJob(), 'the removal job ran');
            }

            $this->assertWorkersFinished($dir, $pids, ['worker']);
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no job failed');
            $this->assertTrue(PlaidItem::withTrashed()->findOrFail($a)->trashed(), 'a is removed');
            $this->assertSame([0, 4], [$this->liveRows($a), $this->trashedRows($a)], 'no non-trashed statement row of a, and the finishing download did not bring one back');
            $this->assertSame(0, DB::table('plaid_statements')->where('plaid_item_id', $a)->where('document_state', 'stored')->whereNull('deleted_at')->count());
            $this->assertSame(0, DB::table('plaid_statement_downloads')->where('plaid_item_id', $a)->count(), 'no download row of a');
            $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $a)->first();
            $this->assertNotNull($check, 'premise: a has its check row');
            $this->assertSame([null, null, null, null], [$check->download_attempt_id, $check->download_statement_id, $check->download_started_at, $check->download_queued_at], 'which holds no download');
            $this->assertSame($bFiles, $this->storeFileNames(), 'no file of a is left, and b\'s is');
            $this->assertSame(1, $this->liveRows($b), 'b keeps its statement');
            $this->assertSame(1, DB::table('plaid_statement_downloads')->where('plaid_item_id', $b)->where('outcome', 'stored')->count(), 'and its download row');
            $this->assertSame($bFiles, DB::table('plaid_statement_downloads')->where('plaid_item_id', $b)->pluck('file_name')->all(), 'which names its file');
            $this->assertSame(1, DB::table('plaid_statements')->where('plaid_item_id', $b)->where('document_state', 'stored')->count());
        } finally {
            $server->releasePause();
            $this->waitForChildren($pids);
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function a_document_arriving_after_the_removal_was_requested_but_before_its_job_ran_is_not_stored_and_its_file_is_deleted(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $owner = $this->userId;
        $a = $this->standInLinkOnMariaDb('rq', ['checking']);
        $dir = $this->tempDir('plaid-statement-removal-requested');
        $server = $this->startStandInOnMariaDb();

        $pids = [];
        try {
            $this->listStatementsOnMariaDb();
            $server->scriptFor('/statements/download', self::HELD);
            $this->pushDownloadJobs($a, 1);
            $before = $this->deadlockCount();

            $pids['worker'] = $this->forkWorker($dir, 'worker');
            $this->releaseWhenReady($dir, ['worker']);
            $this->waitForDownloads($server, 1);

            // The removal is asked for (the link is `removing`), but its job has not run.
            $this->requestRemovalWithData($a, $owner);
            $this->assertSame('removing', DB::table('plaid_item_sync_states')->where('plaid_item_id', $a)->value('status'), 'premise: the link is being removed');
            $this->assertSame(1, DB::table('jobs')->whereNull('reserved_at')->count(), 'premise: the removal job is waiting');
            $this->assertSame(4, $this->liveRows($a), 'premise: nothing of the link is removed yet');

            $server->releasePause();
            $this->waitForChildren($pids);
            $this->assertWorkersFinished($dir, $pids, ['worker']);

            $this->assertSame(0, DB::table('plaid_statements')->where('plaid_item_id', $a)->where('document_state', 'stored')->count(), 'the finished download stored nothing for a link that is being removed');
            $this->assertSame(0, DB::table('plaid_statement_downloads')->where('plaid_item_id', $a)->where('outcome', 'stored')->count());
            $this->assertSame([], $this->storeFileNames(), 'and its file is already gone');
            $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $a)->first();
            $this->assertNotNull($check);
            $this->assertNull($check->download_attempt_id, 'the claim is released');

            $this->assertSame(0, $this->runRemovalJob(), 'the removal job ran');
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([0, 4], [$this->liveRows($a), $this->trashedRows($a)]);
            $this->assertSame([], $this->storeFileNames());
        } finally {
            $server->releasePause();
            $this->waitForChildren($pids);
            $server->stop();
            $this->removeDir($dir);
        }
    }

    #[DataProvider('orders')]
    #[Test]
    public function a_removal_with_the_data_and_the_same_links_list_record_leave_nothing_alive_in_either_order_and_a_list_after_the_removal_writes_nothing(string $order): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $owner = $this->userId;
        $c = $this->statementLinkOnMariaDb('rc');
        $dir = $this->tempDir('plaid-statement-removal-list');

        $plaid = ScriptedPlaidTransport::make();
        $plaid->bind($this->app);
        $plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());
        $plaid->routeAlways('/statements/list', function (RequestInterface $request) use ($dir) {
            $key = $this->keyOfRequest($request);
            self::logLine("{$dir}/calls.log", 'list|'.$key);
            touch("{$dir}/list-held");
            self::waitForFile("{$dir}/go-on", 40.0);

            return $this->statementsBodyFor($key);
        });

        $pids = [];
        try {
            $before = $this->deadlockCount();
            $pids['check'] = $this->forkChild($dir, 'check', function () use ($dir) {
                self::awaitGo($dir, 'check');
                DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

                return Artisan::call('plaid:check-statements');
            });
            $this->releaseWhenReady($dir, ['check']);
            $this->assertTrue(self::waitForFile("{$dir}/list-held", 40.0), 'premise: the check is inside its list');
            $this->assertSame('requesting', DB::table('plaid_statement_checks')->where('plaid_item_id', $c)->value('state'), 'premise: it holds its claim');

            if ($order === 'removal-first') {
                $this->requestRemovalWithData($c, $owner);
                $this->assertSame(0, $this->runRemovalJob(), 'the removal job ran while the list was held');
                touch("{$dir}/go-on");
                $this->waitForChildren($pids);
            } else {
                touch("{$dir}/go-on");
                $this->waitForChildren($pids);
                $this->assertSame(1, $this->liveRows($c), 'premise: the list was recorded');
                // The record asked for the document; this test is not about downloads, so the request is taken away.
                $this->clearDownloadQueue();
                $this->requestRemovalWithData($c, $owner);
                $this->assertSame(0, $this->runRemovalJob(), 'the removal job ran');
            }

            $this->assertWorkersFinished($dir, $pids, ['check']);
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no job failed');
            $this->assertTrue(PlaidItem::withTrashed()->findOrFail($c)->trashed(), 'the link is removed');
            $this->assertSame(0, $this->liveRows($c), 'no non-trashed statement row');
            $this->assertSame($order === 'removal-first' ? 0 : 1, $this->trashedRows($c), $order === 'removal-first' ? 'the list that arrived after the removal wrote nothing, not even a trashed row' : 'the recorded statement was soft-deleted');
            $this->assertSame(0, DB::table('plaid_statement_downloads')->where('plaid_item_id', $c)->count());
            $this->assertSame([], $this->storeFileNames(), 'and there is no file');
            $this->assertSame(['list|rc'], self::readLines("{$dir}/calls.log"), 'the list was asked once');
            $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $c)->first();
            $this->assertSame([null, null, null, null], [$check->download_attempt_id, $check->download_statement_id, $check->download_started_at, $check->download_queued_at]);
            if ($order === 'removal-first') {
                $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome], 'the late record was stopped');
            }
        } finally {
            touch("{$dir}/go-on");
            $this->waitForChildren($pids);
            $this->removeDir($dir);
        }
    }

    #[Test]
    public function two_links_of_two_owners_removed_with_their_data_while_their_documents_download_at_once_do_not_deadlock_and_leave_nothing(): void
    {
        $this->requireForkOnMariaDb();
        $this->ownerWithKeys();
        $ownerA = $this->userId;
        $a = $this->standInLinkOnMariaDb('r2a', ['checking']);
        $this->ownerWithKeys();
        $ownerB = $this->userId;
        $b = $this->standInLinkOnMariaDb('r2b', ['savings']);
        $dir = $this->tempDir('plaid-statement-removal-two');
        $server = $this->startStandInOnMariaDb(self::HELD);

        $pids = [];
        try {
            $this->listStatementsOnMariaDb();
            $this->assertSame(5, DB::table('plaid_statements')->count(), 'premise: five statements');
            $this->pushDownloadJobs($a, 1);
            $this->pushDownloadJobs($b, 1);
            $before = $this->deadlockCount();

            $pids['workerA'] = $this->forkWorker($dir, 'workerA');
            $pids['workerB'] = $this->forkWorker($dir, 'workerB');
            $this->releaseWhenReady($dir, ['workerA', 'workerB']);
            $this->waitForDownloads($server, 2);
            $this->requestRemovalWithData($a, $ownerA);
            $this->requestRemovalWithData($b, $ownerB);
            $this->assertSame(2, DB::table('jobs')->whereNull('reserved_at')->count(), 'premise: both removals are queued behind the held downloads');

            $removals = [];
            foreach (['removeA', 'removeB'] as $role) {
                $removals[$role] = $this->forkChild($dir, $role, function () use ($dir, $role) {
                    self::awaitGo($dir, $role);
                    DB::statement('SET SESSION innodb_lock_wait_timeout = 10');

                    return Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]);
                });
            }
            $this->releaseWhenReady($dir, ['removeA', 'removeB']);
            $this->waitForChildren($removals);
            $this->finishRemovalJobs();
            $server->releasePause();
            $this->waitForChildren($pids);

            $this->assertWorkersFinished($dir, $pids, ['workerA', 'workerB']);
            $this->assertWorkersFinished($dir, $removals, ['removeA', 'removeB']);
            $this->assertSame($before, $this->deadlockCount(), 'no deadlock');
            $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->map(fn ($e) => strtok((string) $e, "\n"))->all(), 'no job failed');
            foreach (['a' => $a, 'b' => $b] as $key => $itemId) {
                $this->assertTrue(PlaidItem::withTrashed()->findOrFail($itemId)->trashed(), "{$key} is removed");
                $this->assertSame(0, $this->liveRows($itemId), "{$key}: no non-trashed statement row");
                $this->assertSame(0, DB::table('plaid_statement_downloads')->where('plaid_item_id', $itemId)->count(), "{$key}: no download row");
            }
            $this->assertSame(5, DB::table('plaid_statements')->whereNotNull('deleted_at')->count(), 'every statement is soft-deleted');
            $this->assertSame([], $this->storeFileNames(), 'and no file is left');
            $this->assertSame(0, DB::table('plaid_statements')->where('document_state', 'stored')->whereNull('deleted_at')->count());
        } finally {
            $server->releasePause();
            $this->waitForChildren($pids);
            $server->stop();
            $this->removeDir($dir);
        }
    }
}
