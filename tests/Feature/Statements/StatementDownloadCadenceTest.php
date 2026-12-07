<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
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
 * When a statement document is asked for again (G15, G16, FR-020): the
 * hourly-then-weekly ladder with its edges, refusals that are never
 * retried, a claim that lapses after 160 seconds, a stale attempt behind the
 * fence, a job that died mid-transfer, and a sign-in problem that sits
 * outside the ladder. Failures come from the stand-in through the real
 * client; every request is made by the real command and a real worker.
 */
class StatementDownloadCadenceTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';
    private const ONE = 'stmt-checking-2026-03';

    private const TRANSIENT = ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null];
    private const LOGIN = ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => null];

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

    /** A link with the one statement ONE listed, the stand-in answering downloads as $pdf. */
    private function oneStatementLink(array $pdf, float $timeout = 5.0): array
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $server = $this->downloadStandIn($pdf, $timeout);
        $this->listOnly($server, self::ONE);

        return [$itemId, $server];
    }

    private function runAt(int $seconds): void
    {
        $this->travelTo(Carbon::parse(self::T0)->addSeconds($seconds));
        $this->runStatementDownloads();
    }

    private function asked(PlaidStandInServer $server): int
    {
        return count($this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH));
    }

    private function row(): array
    {
        $row = $this->downloadRowOf($this->owner, self::ONE);
        $this->assertNotNull($row, 'premise: the download row exists');

        return $row;
    }

    private function at(array $row, string $column): int
    {
        $this->assertNotNull($row[$column], "premise: {$column} is set");

        return Carbon::parse($row[$column], 'UTC')->getTimestamp() - Carbon::parse(self::T0, 'UTC')->getTimestamp();
    }

    #[Test]
    public function a_temporary_failure_is_retried_after_an_hour_exactly_three_times_a_day_and_then_weekly(): void
    {
        [$itemId, $server] = $this->oneStatementLink(self::TRANSIENT);

        $this->runAt(0);
        $this->assertSame(1, $this->asked($server), 'asked once');
        $row = $this->row();
        $this->assertSame('retrying', $row['outcome']);
        $this->assertSame(1, (int) $row['attempts']);
        $this->assertSame(3600, $this->at($row, 'next_attempt_at'), 'due an hour after the attempt');
        $this->assertNotEmpty($row['message']);
        $this->assertLessThanOrEqual(255, strlen((string) $row['message']));
        $this->assertStringNotContainsStringIgnoringCase('INTERNAL', (string) $row['message'], 'a fixed sentence, not Plaid\'s text');
        $this->assertSame('waiting', $this->statementRowOf($this->owner, self::ONE)['document_state'], 'a retry publishes nothing');
        $shown = $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-checking')['statements'][0]['document'];
        $this->assertSame('retrying', $shown['state']);
        $this->assertSame($row['message'], $shown['message']);

        $this->runAt(3599);
        $this->assertSame(1, $this->asked($server), 'not one second early');
        $this->runAt(3600);
        $this->assertSame(2, $this->asked($server), 'due at exactly that second');
        $this->assertSame(7200, $this->at($this->row(), 'next_attempt_at'));

        $this->runAt(7199);
        $this->assertSame(2, $this->asked($server));
        $this->runAt(7200);
        $this->assertSame(3, $this->asked($server), 'the third attempt of the first 24 hours');
        $row = $this->row();
        $this->assertSame(3, (int) $row['attempts']);
        $this->assertSame(7200 + 7 * 86400, $this->at($row, 'next_attempt_at'), 'then seven days');

        $this->runAt(86399);
        $this->runAt(86400 + 3600);
        $this->assertSame(3, $this->asked($server), 'no fourth attempt in the first 24 hours or after');
        $this->runAt(7200 + 7 * 86400 - 1);
        $this->assertSame(3, $this->asked($server));
        $this->runAt(7200 + 7 * 86400);
        $this->assertSame(4, $this->asked($server), 'due again after the week');
        $this->assertSame(7200 + 14 * 86400, $this->at($this->row(), 'next_attempt_at'), 'and the week repeats');
        $this->assertNoFailedJobs();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function refusals(): array
    {
        return [
            'not a PDF' => [['mode' => 'statement_pdf', 'not_pdf' => 'html'], 'refused_not_pdf', StatementResource::NOT_PDF_MESSAGE],
            'too large' => [['mode' => 'statement_pdf', 'size' => 2097152], 'refused_too_large', StatementResource::TOO_LARGE_MESSAGE],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_refused_document_is_never_asked_for_again_automatically(array $pdf, string $state, string $sentence): void
    {
        config(['plaid-integration.statements_max_document_bytes' => 1048576]);
        [$itemId, $server] = $this->oneStatementLink($pdf);

        $this->runAt(0);
        $this->assertSame(1, $this->asked($server));
        $this->assertSame($state, $this->statementRowOf($this->owner, self::ONE)['document_state']);
        $row = $this->row();
        $this->assertSame('refused', $row['outcome']);
        $this->assertNull($row['next_attempt_at'], 'no next attempt');

        foreach ([3600, 86400, 8 * 86400, 60 * 86400] as $seconds) {
            $this->runAt($seconds);
        }

        $this->assertSame(1, $this->asked($server), 'never again');
        $this->assertSame($state, $this->statementRowOf($this->owner, self::ONE)['document_state']);
        $document = $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-checking')['statements'][0]['document'];
        $this->assertSame(['state' => 'refused', 'message' => $sentence, 'bytes' => null, 'stored_at' => null, 'openable' => false], $document);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_stale_attempt_is_refused_by_the_fence_and_its_file_deleted_while_the_newer_claim_stores_the_document(): void
    {
        $this->holdReservationsPastATransfer();
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $this->answerStatementsList($this->plaid, PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [PlaidResponses::statement('stmt-fence', 3, 2026, '2026-04-01')]),
        ]));
        $calls = 0;
        $this->answerStatementPdf($this->plaid, function (string $plaidId) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                // The first job is held in its transfer past its claim (160 s) and the unique lock (180 s).
                $this->travelTo(Carbon::now()->addSeconds(181));
                $this->runStatementCheck();
                $this->workStatementQueueOnce();
            }

            return PlaidResponses::statementPdf(2048, $plaidId);
        });

        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: the first job is queued');
        $this->workStatementQueueOnce();

        $this->assertSame(2, $calls, 'two attempts reached Plaid: the stale one and the newer one');
        $this->assertSame(['stmt-fence'], $this->plaidIdsInState('stored'), 'the document is stored once');
        $snapshot = $this->statementSnapshot($itemId);
        $this->assertCount(1, $snapshot['downloads']);
        $this->assertSame('stored', $snapshot['downloads'][0]['outcome']);
        $this->assertSame([$snapshot['downloads'][0]['file_name']], array_keys($snapshot['store']), 'the stale attempt\'s file was deleted: one file, the one the row names');
        $this->assertNull($snapshot['check']['download_attempt_id'], 'and the fields of the claim are cleared');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_job_killed_mid_transfer_leaves_no_stored_row_its_claim_lapses_at_160_and_its_file_goes_to_the_sweep(): void
    {
        [$itemId, $server] = $this->oneStatementLink(['mode' => 'statement_pdf']);
        $this->runStatementCheck();
        $this->clearQueueOnly();
        $statement = $this->statementRowOf($this->owner, self::ONE);

        // The killed process: it claimed, asked Plaid for the document (a real request), wrote part of
        // an encrypted file and died before recording anything.
        $attempt = (string) Str::uuid();
        (new \GuzzleHttp\Client(['timeout' => 5]))->post($server->url().self::STATEMENTS_DOWNLOAD_PATH, ['json' => ['statement_id' => self::ONE]]);
        $sink = $this->newSink($attempt, $statement['id']);
        $sink->begin($this->documentHeaders(null));
        $sink->write(PlaidResponses::statementPdf(70000, 'killed'));
        $partial = $this->statementStore()->path($attempt.'.cps');
        touch($partial, Carbon::now()->getTimestamp());
        DB::table('plaid_statement_downloads')->insert([
            'statement_id' => $statement['id'], 'plaid_item_id' => $itemId, 'attempt_id' => $attempt, 'attempts' => 1,
            'first_attempt_at' => Carbon::now(), 'last_attempt_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);
        DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->update([
            'download_attempt_id' => $attempt, 'download_statement_id' => $statement['id'], 'download_started_at' => Carbon::now(), 'download_queued_at' => null,
        ]);
        $this->assertSame([1], array_values($server->statementDownloads()), 'premise: Plaid saw the killed request');

        $this->runAt(159);
        $this->assertSame(1, $this->asked($server), 'at 159 s the claim is still busy: nothing asked');
        $this->assertSame([], $this->plaidIdsInState('stored'), 'and no stored row');

        $this->runAt(160);
        $this->assertSame(2, $this->asked($server), 'at 160 s it is free: the document is asked for once more');
        $this->assertSame([self::ONE], $this->plaidIdsInState('stored'), 'and this time stored');
        $this->assertSame(2, array_sum($server->statementDownloads()), 'two requests, one success');
        $this->assertFileExists($partial, 'the dead attempt\'s file is not yet old enough for the sweep');

        $this->travelTo(Carbon::parse(self::T0)->addMinutes(31));
        $this->runStatementCheck();
        $this->assertFileDoesNotExist($partial, 'swept as an orphan');
        $row = $this->row();
        $this->assertGreaterThan(0, $this->statementStore()->usage(), 'premise: usage counts the stored file');
        $this->assertSame([$row['file_name']], array_keys($this->storeListing()), 'only the stored document\'s file remains');
        $this->documentOf($this->owner, self::ONE)->assertOk();
    }

    #[Test]
    public function a_link_outcome_leaves_the_attempts_alone_and_after_a_real_repair_the_document_is_retried_an_hour_later_outside_the_ladder(): void
    {
        [$itemId, $server] = $this->oneStatementLink(self::TRANSIENT);
        foreach ([0, 3600, 7200] as $seconds) {
            $this->runAt($seconds);
        }
        $this->assertSame(3, $this->asked($server), 'premise: three temporary failures');
        $this->assertSame(3, (int) $this->row()['attempts']);

        $week = 7200 + 7 * 86400;
        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, self::LOGIN);
        $this->runAt($week);
        $this->assertSame(4, $this->asked($server), 'asked once more at the end of the week');
        $row = $this->row();
        $this->assertSame(3, (int) $row['attempts'], 'a sign-in outcome is not an attempt at the document: the count is unchanged');
        $this->assertSame($week + 3600, $this->at($row, 'next_attempt_at'), 'due an hour later, not a week');
        $this->assertSame('needs_attention', DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('status'), 'premise: a real item error');

        $this->runAt($week + 3600);
        $this->assertSame(4, $this->asked($server), 'while the link needs attention nothing is asked');

        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'repair'])->assertOk();
        DB::table('jobs')->where('payload', 'not like', '%DownloadStatementJob%')->delete();
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('status'), 'premise: repaired');

        $this->runAt($week + 3600 + 5);
        $this->assertSame([self::ONE], $this->plaidIdsInState('stored'), 'after the repair the document is retried at once, being long due, and stored');
        $this->assertSame(5, $this->asked($server));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function the_retry_after_a_repair_is_due_an_hour_after_the_sign_in_problem_and_not_before(): void
    {
        [$itemId, $server] = $this->oneStatementLink(self::TRANSIENT);
        foreach ([0, 3600, 7200] as $seconds) {
            $this->runAt($seconds);
        }
        $week = 7200 + 7 * 86400;
        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, self::LOGIN);
        $this->runAt($week);
        $this->assertSame('needs_attention', DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('status'), 'premise');
        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->travelTo(Carbon::parse(self::T0)->addSeconds($week + 60));
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'repair'])->assertOk();
        DB::table('jobs')->where('payload', 'not like', '%DownloadStatementJob%')->delete();
        $before = $this->asked($server);

        $this->runAt($week + 3599);
        $this->assertSame($before, $this->asked($server), 'one second before the hour: nothing, though the link is repaired');
        $this->runAt($week + 3600);
        $this->assertSame($before + 1, $this->asked($server), 'at the hour: asked');
        $this->assertSame([self::ONE], $this->plaidIdsInState('stored'));
    }

    /** Remove the queued job only: the test then sets up the claim itself. */
    private function clearQueueOnly(): void
    {
        DB::table('jobs')->delete();
        DB::table('cache_locks')->delete();
        DB::table('plaid_statement_checks')->update(['download_queued_at' => null]);
    }
}
