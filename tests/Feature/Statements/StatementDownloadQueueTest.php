<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * How a statement document is queued (G30): only through
 * SyncDispatcher::requestStatementDownload(), one job at most on the node
 * (queued or running), the job's identity, its payload and its staleness
 * guard. Documents come from the stand-in or from the scripted transport;
 * every job is run by a real worker.
 */
class StatementDownloadQueueTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function dispatcher(): SyncDispatcher
    {
        return $this->app->make(SyncDispatcher::class);
    }

    /** One consenting link whose list and downloads the stand-in answers. */
    private function oneLink(array $pdf = ['mode' => 'statement_pdf'], float $timeout = 5.0): array
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);

        return [$itemId, $this->downloadStandIn($pdf, $timeout)];
    }

    /** Empty the queue and the unique locks its jobs hold, as a worker that finished them would. */
    private function clearQueue(): void
    {
        DB::table('jobs')->delete();
        DB::table('cache_locks')->delete();
    }

    private function checkRow(string $itemId): array
    {
        $row = DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($row, 'premise: the check row exists');

        return (array) $row;
    }

    #[Test]
    public function a_download_job_is_queued_by_the_command_only_and_never_by_a_read_a_refresh_or_the_job_itself(): void
    {
        [$itemId, $server] = $this->oneLink();

        $this->listStatements($this->owner, allowEmpty: true);
        $this->statementLinkOf($this->owner, $itemId);
        $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$itemId.'/refresh'));
        $this->assertSame(0, $this->queuedDownloadJobs(), 'no read and no refresh queues a statement download');
        $this->assertSame([], $this->statementRequests($server), 'and none asked Plaid for statements');

        $this->runStatementCheck();
        $rows = $this->queuedDownloadRows();
        $this->assertCount(1, $rows, 'the command queued one');

        DB::table('jobs')->where('payload', 'like', '%SyncPlaidItemJob%')->delete();
        $this->workStatementQueueOnce();
        $this->assertSame(0, $this->queuedDownloadJobs(), 'after a job stored one of eight documents nothing is queued until the next command run');
        $this->assertCount(1, $this->plaidIdsInState('stored'));
        $this->assertSame(7, count($this->plaidIdsInState('waiting')), 'premise: seven are still waiting');
        $this->assertNoFailedJobs();

        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'the next run queued the next');
    }

    #[Test]
    public function the_job_carries_the_item_id_and_nothing_else(): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();

        $payload = json_decode((string) $this->firstDownloadRow()->payload, true);
        $serialized = (string) $payload['data']['command'];

        $this->assertStringContainsString($itemId, $serialized);
        foreach ([...self::STAND_IN_ORDER, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, (string) $this->owner->id] as $word) {
            $this->assertStringNotContainsString($word, $serialized, "the payload never holds {$word}");
        }
        $this->assertStringNotContainsString('statement_id', $serialized);
        $this->assertStringNotContainsString('attempt', $serialized);
    }

    #[Test]
    public function the_job_has_its_unique_id_its_lock_time_two_deliveries_and_the_statements_queue(): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();

        $row = $this->firstDownloadRow();
        $job = $this->jobCommandOf($row);

        $this->assertSame('plaid-statement:'.$itemId, $job->uniqueId());
        $this->assertSame(180, $this->uniqueForOf($job), 'the download job timeout plus sixty seconds');
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, $job);
        $this->assertSame(2, $job->tries, 'a second delivery runs (and does nothing) rather than failing the job');
        $this->assertSame(120, (int) $job->timeout);
        $this->assertFalse($job->failOnTimeout);
        $this->assertSame('default', $row->queue);
        $this->assertSame(2, json_decode((string) $row->payload, true)['maxTries']);
    }

    #[Test]
    public function the_queue_name_follows_the_setting(): void
    {
        [$itemId, $server] = $this->oneLink();
        config(['plaid-integration.statements_queue' => 'statements_only']);

        $this->runStatementCheck();

        $this->assertSame('statements_only', $this->firstDownloadRow()->queue);
        $this->workStatementQueueOnce();
        $this->assertCount(1, $this->plaidIdsInState('stored'), 'a worker of that queue ran it');
        $this->assertNoFailedJobs();
    }

    /** @return array<string, array{0: string}> */
    public static function unsyncable(): array
    {
        return ['needs_attention' => ['needs_attention'], 'removing' => ['removing'], 'disconnected' => ['disconnected']];
    }

    #[Test]
    #[DataProvider('unsyncable')]
    public function a_link_that_cannot_download_gets_no_job_from_the_dispatcher_or_the_command(string $status): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();
        $this->clearQueue();
        DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->update(['download_queued_at' => null]);
        $this->assertSame('queued', $this->dispatcher()->requestStatementDownload($itemId), 'premise: an active link is queued');
        $this->clearQueue();
        DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->update(['download_queued_at' => null]);

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => $status]);

        $this->assertSame('not_syncable', $this->dispatcher()->requestStatementDownload($itemId));
        $this->runStatementCheck();
        $this->assertSame(0, $this->queuedDownloadJobs());
        $this->assertNull($this->checkRow($itemId)['download_queued_at'], 'nothing was marked queued');
    }

    #[Test]
    public function a_link_whose_check_row_shows_a_download_within_160_seconds_gets_none_and_one_at_160(): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();
        $this->clearQueue();
        $statementId = (string) DB::table('plaid_statements')->where('plaid_item_id', $itemId)->value('id');
        $this->assertNotSame('', $statementId, 'premise: a statement is waiting');

        foreach ([['seconds' => 1, 'answer' => 'already_downloading'], ['seconds' => 159, 'answer' => 'already_downloading'], ['seconds' => 160, 'answer' => 'queued']] as $case) {
            $this->clearQueue();
            DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->update([
                'download_attempt_id'  => (string) Str::uuid(),
                'download_statement_id' => $statementId,
                'download_started_at'  => Carbon::now()->subSeconds($case['seconds']),
                'download_queued_at'   => null,
            ]);

            $this->assertSame($case['answer'], $this->dispatcher()->requestStatementDownload($itemId), "a download started {$case['seconds']} s ago");
            $this->assertSame($case['answer'] === 'queued' ? 1 : 0, $this->queuedDownloadJobs());
        }
    }

    #[Test]
    public function a_job_that_starts_120_seconds_after_it_was_queued_runs_and_at_121_does_nothing(): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise');

        $this->travelTo(Carbon::parse(self::T0)->addSeconds(120));
        $this->workStatementQueueOnce();
        $this->assertSame([1], array_values($server->statementDownloads()), 'at 120 s it ran and asked for one document');
        $this->assertCount(1, $this->plaidIdsInState('stored'));

        // A second job, queued by the next run, is let wait one second longer.
        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: the next job is queued');
        $this->travelTo(Carbon::now()->addSeconds(121));
        $this->workStatementQueueOnce();

        $this->assertSame(1, array_sum($server->statementDownloads()), 'at 121 s it asked for nothing');
        $this->assertCount(1, $this->plaidIdsInState('stored'));
        $this->assertSame(0, DB::table('jobs')->count(), 'and the queue row is gone');
        $this->assertNoFailedJobs();
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function outcomes(): array
    {
        return [
            'stored'   => [['mode' => 'statement_pdf']],
            'retrying' => [['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null]],
            'refused'  => [['mode' => 'statement_pdf', 'not_pdf' => 'html']],
            'link'     => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => null]],
            'timeout'  => [['mode' => 'statement_pdf', 'sleep_past_timeout' => 3]],
        ];
    }

    #[Test]
    #[DataProvider('outcomes')]
    public function no_outcome_leaves_a_failed_job_a_second_try_or_a_job_on_the_queue(array $behaviour): void
    {
        [$itemId, $server] = $this->oneLink($behaviour, 1.0);
        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: queued');
        $before = $this->firstDownloadRow()->id;

        $this->workStatementQueueOnce();

        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count(), 'the job is deleted, not released for a second try');
        $this->assertCount(1, $this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH), 'one request: the job was not tried again');
        $this->assertNotNull($before);
    }

    #[Test]
    public function a_queued_job_whose_link_was_removed_does_nothing_and_removal_clears_the_queued_mark(): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();
        $this->assertNotNull($this->checkRow($itemId)['download_queued_at'], 'premise: the request marked the link queued');

        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->assertStatus(202);
        while (DB::table('jobs')->count() > 0) {
            $this->workStatementQueueOnce();
        }

        $this->assertSame([], $server->statementDownloads(), 'no document was asked for');
        $this->assertSame(0, DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->whereNotNull('download_queued_at')->count(), 'the queued mark is cleared by removal');
        $this->assertNoFailedJobs();
    }

    /** One owner's three links of 14, 13 and 13 waiting statements, listed and downloaded through the scripted transport. */
    private function threeLinks(array &$observed): array
    {
        $ids = [];
        $sizes = ['a' => 14, 'b' => 13, 'c' => 13];
        foreach (array_keys($sizes) as $key) {
            $ids[$key] = $this->linkStatementsLink($this->owner, $this->plaid, $key);
        }
        $this->recordStatementConsent(array_values($ids));
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) use ($sizes) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $statements = [];
            for ($n = 1; $n <= $sizes[$key]; $n++) {
                $statements[] = PlaidResponses::statement("stmt-{$key}-{$n}", (($n - 1) % 12) + 1, 2024 + intdiv($n - 1, 12), sprintf('2024-%02d-28', (($n - 1) % 12) + 1));
            }

            return PlaidResponses::statementsList([PlaidResponses::statementAccount('acc-'.$key.'-checking', $statements)]);
        });
        $this->answerStatementPdf($this->plaid, function (string $plaidId) use (&$observed) {
            $observed[] = ['id' => $plaidId, 'jobs_during' => $this->queuedDownloadJobs()];
            if (count($observed) === 1) {
                // The command runs again while this job is held mid-transfer.
                $this->runStatementCheck();
                $observed[0]['jobs_after_command'] = $this->queuedDownloadJobs();
            }

            return PlaidResponses::statementPdf(2048, $plaidId);
        });

        return $ids;
    }

    #[Test]
    public function over_sixty_runs_across_three_links_two_statement_jobs_are_never_queued_or_running_at_once(): void
    {
        $observed = [];
        $ids = $this->threeLinks($observed);
        $this->assertSame(0, DB::table('plaid_statements')->count(), 'premise: nothing listed yet');
        $maxQueued = 0;

        for ($run = 1; $run <= 60; $run++) {
            $this->travelTo(Carbon::parse(self::T0)->addMinutes($run));
            $this->runStatementCheck();
            $queued = $this->queuedDownloadJobs();
            $maxQueued = max($maxQueued, $queued);
            $this->assertLessThanOrEqual(1, $queued, "run {$run}: after the command");
            if ($run % 3 === 0) {
                $this->runStatementCheck();
                $this->assertSame($queued, $this->queuedDownloadJobs(), "run {$run}: a second command run while one is queued queues nothing");
            }
            while ($this->queuedDownloadJobs() > 0) {
                $this->workStatementQueueOnce();
                $this->assertLessThanOrEqual(1, $this->queuedDownloadJobs(), "run {$run}: after a job step");
            }
        }

        $this->assertSame(1, $maxQueued, 'premise: a job was queued, never more than one');
        $this->assertNotEmpty($observed, 'premise: documents were downloaded');
        foreach ($observed as $seen) {
            $this->assertSame(1, $seen['jobs_during'], "{$seen['id']}: while it was held in transfer exactly its own job was on the queue");
        }
        $this->assertSame(1, $observed[0]['jobs_after_command'], 'a command run while a job is held mid-transfer queued nothing: already_queued');
        $this->assertSame(40, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'all forty documents stored over the runs');
        $asked = array_count_values(array_column($observed, 'id'));
        $this->assertCount(40, $asked);
        $this->assertSame([1], array_values(array_unique($asked)), 'each asked for once');
        foreach ($ids as $key => $itemId) {
            $this->assertGreaterThan(12, DB::table('plaid_statements')->where('plaid_item_id', $itemId)->where('document_state', 'stored')->count(), "link {$key}: all its documents were requested on later runs");
        }
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_queued_mark_lapses_after_180_seconds_and_the_older_job_then_does_nothing_when_it_runs(): void
    {
        [$itemId, $server] = $this->oneLink();
        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: the first job is queued and not worked');

        $this->travelTo(Carbon::parse(self::T0)->addSeconds(180));
        $this->assertSame('already_queued', $this->dispatcher()->requestStatementDownload($itemId), 'at 180 s the first is still pending');
        $this->assertSame(1, $this->queuedDownloadJobs());

        $this->travelTo(Carbon::parse(self::T0)->addSeconds(181));
        $this->assertSame('queued', $this->dispatcher()->requestStatementDownload($itemId), 'at 181 s it has lapsed and the next request goes through');
        $this->assertSame(2, $this->queuedDownloadJobs());
        $secondMark = Carbon::parse($this->checkRow($itemId)['download_queued_at'])->toDateTimeString();
        $this->assertSame(Carbon::now()->toDateTimeString(), $secondMark);

        $this->workStatementQueueOnce();
        $this->assertSame([], $server->statementDownloads(), 'the older job, past 120 s, did nothing');
        $this->assertSame($secondMark, Carbon::parse($this->checkRow($itemId)['download_queued_at'])->toDateTimeString(), 'and did not clear the newer mark');
        $this->assertSame(1, $this->queuedDownloadJobs());

        $this->workStatementQueueOnce();
        $this->assertSame(1, array_sum($server->statementDownloads()), 'the newer job downloaded one document');
        $this->assertNull($this->checkRow($itemId)['download_queued_at'], 'the claim cleared the queued mark');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_transaction_download_queued_behind_a_statement_job_runs_after_at_most_that_one_job(): void
    {
        [$itemId, $server] = $this->oneLink();
        $server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(nextCursor: 'cursor-queue', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet(PlaidResponses::statementAccountList())['body']]);

        $this->runStatementCheck();
        $this->requestSync($itemId);
        $this->runStatementCheck();
        $names = array_map(fn ($row) => (string) json_decode((string) $row->payload, true)['displayName'], DB::table('jobs')->orderBy('id')->get()->all());
        $this->assertCount(2, $names, 'a statement job and a transaction download, on the one queue');
        $this->assertStringContainsString('DownloadStatementJob', $names[0]);
        $this->assertStringContainsString('SyncPlaidItemJob', $names[1]);

        $this->workStatementQueueOnce();
        $this->assertSame(0, $this->queuedDownloadJobs());
        $this->runStatementCheck();
        $names = array_map(fn ($row) => (string) json_decode((string) $row->payload, true)['displayName'], DB::table('jobs')->orderBy('id')->get()->all());
        $this->assertStringContainsString('SyncPlaidItemJob', $names[0], 'the transaction download waited for one statement job, not for the next');
        $this->workStatementQueueOnce();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'only the next statement job remains');
        $this->assertNoFailedJobs();
    }
    #[Test]
    public function a_second_worker_given_the_reservation_of_a_job_still_in_its_transfer_does_nothing_and_fails_nothing(): void
    {
        // The queue's own retry_after (90 s here, as on a node) is shorter than the job's
        // 120 s timeout, so a transfer that runs past it hands the reservation to the next worker.
        $this->assertSame(90, (int) config('queue.connections.database.retry_after'), 'premise: the default reservation time');
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $this->answerStatementsList($this->plaid, PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [
                PlaidResponses::statement('stmt-held', 3, 2026, '2026-04-01'),
                PlaidResponses::statement('stmt-next', 2, 2026, '2026-03-01'),
            ]),
        ]));
        $asked = [];
        $failedMidTransfer = null;
        $this->answerStatementPdf($this->plaid, function (string $plaidId) use (&$asked, &$failedMidTransfer) {
            $asked[] = $plaidId;
            if (count($asked) === 1) {
                // Held in its transfer past the reservation: another worker takes the same job.
                $this->travelTo(Carbon::now()->addSeconds(95));
                // (Read here and asserted below: the job turns any exception of the transfer into a failure.)
                $failedMidTransfer = [$this->queuedDownloadJobs()];
                $this->workStatementQueueOnce();
                $failedMidTransfer[] = DB::table('failed_jobs')->pluck('exception')->all();
            }

            return PlaidResponses::statementPdf(2048, $plaidId);
        });

        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: one job queued');
        $this->workStatementQueueOnce();

        $this->assertNotNull($failedMidTransfer, 'premise: the transfer was held');
        $this->assertSame(1, $failedMidTransfer[0], 'premise: the running job was still on the queue');
        $this->assertSame([], $failedMidTransfer[1], 'the second worker failed nothing');
        $this->assertSame(['stmt-held'], $asked, 'Plaid was asked once, by the first worker only');
        $this->assertSame(['stmt-held'], $this->plaidIdsInState('stored'), 'the held document is stored once');
        $this->assertSame(['stmt-next'], $this->plaidIdsInState('waiting'), 'the re-delivered job downloaded nothing else');
        $this->assertSame(0, $this->queuedDownloadJobs(), 'nothing is left on the queue');
        $this->assertNull($this->checkRow($itemId)['download_attempt_id'], 'the claim of the first worker was recorded and cleared');
        $this->assertNoFailedJobs();
    }
}
