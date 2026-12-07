<?php

namespace Tests\Feature\Statements;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidStatementsChanged;
use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsStatements;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * Each Plaid answer to /statements/download, and every way a document can
 * fail to be stored, produced by the package's real Guzzle client against the
 * local Plaid stand-in: the download row's outcome, sentence and next
 * attempt, the memo and its period, the link's own state, the files left on
 * disk, the retry bounds and the link's ordinary download. Every error answer
 * echoes the request's secret and access token and carries 300 characters of
 * display_message. The job under test is the real DownloadStatementJob, run
 * by a real worker.
 *
 * One statement is listed, so the other statements of a link never take the
 * attempts these tests count. Already pinned elsewhere and not repeated:
 * - a document announced or streamed over the cap, a lying length, each non-document answer,
 *   a wrong or malformed digest, a cut transfer and a store that refuses writes leave no file and no
 *   stored row (StatementDocumentLimitsTest);
 * - three hourly retries a day and then weekly, a refused document never asked again, a link outcome that
 *   leaves the attempts alone (StatementDownloadCadenceTest);
 * - the sink keeping only the first 64 KiB of an error body (StatementSinkTest, PlaidClientTest).
 */
class StatementDownloadFailurePathTest extends TestCase
{
    use FailsStatements;

    private const ONE = 'stmt-checking-old';

    private const CAP = 1048576;

    protected function setUp(): void
    {
        parent::setUp();

        config(['plaid-integration.statements_max_document_bytes' => self::CAP]);
        $this->setUpFailLink(second: false);
    }

    public static function everyCase(): array
    {
        return StatementCases::names();
    }

    public static function retriedCases(): array
    {
        return StatementCases::names(['keys', 'temporary', 'not_ready']);
    }

    public static function linkCases(): array
    {
        return StatementCases::names(['link']);
    }

    /** The first check at T0: the list recorded and the one document queued, not yet asked for. */
    private function listed(): void
    {
        $this->at(0);
        $this->runStatementCheck();
        $this->assertSame(1, $this->listsAsked(), 'premise: the list was asked');
        $this->assertSame([self::ONE], DB::table('plaid_statements')->pluck('plaid_statement_id')->all(), 'premise: one statement is waiting');
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: its download is queued');
        $this->assertSame(0, $this->downloadsAsked(), 'premise: nothing has been downloaded');
    }

    private function downloadRow(): array
    {
        $row = $this->downloadRowOf($this->owner, self::ONE);
        $this->assertNotNull($row, 'premise: the attempt left a download row');

        return $row;
    }

    private function documentBlock(): array
    {
        return $this->documentBlockOf(self::CHECKING, self::ONE);
    }

    /** What a case must leave in the download row: [outcome, message, attempts, next-attempt offset in seconds or null, memo kind or null]. */
    private function expectedRow(array $case, ?string $linkSentence): array
    {
        if (($case['behaviour']['mode'] ?? '') === 'ok_json') {
            return ['refused', StatementResource::NOT_PDF_MESSAGE, 1, null, null];
        }
        if ($case['kind'] === 'link') {
            return ['retrying', $linkSentence, 0, 3600, null];
        }
        if ($case['kind'] === 'unavailable') {
            return ['retrying', $case['sentence'][1], 1, $case['hours'] * 3600 + 1, $case['memo']];
        }

        return ['retrying', $case['sentence'][1], 1, 3600, null];
    }

    /** G12, G13, FR-024, US5.4: each download answer, as the owner sees it, and what it leaves untouched. */
    #[DataProvider('everyCase')]
    #[Test]
    public function each_download_answer_gives_its_sentence_and_changes_only_the_download_row_and_the_memo(string $name): void
    {
        $case = StatementCases::table()[$name];
        $isLink = $case['kind'] === 'link';
        $second = null;
        if ($isLink) {
            $this->plaid->bind($this->app);
            $second = $this->linkStatementsLink($this->owner, $this->plaid, 'second');
            $this->server->scriptFor('/transactions/sync', $case['behaviour']);
            $this->server->scriptFor('/accounts/get', $case['behaviour']);
            $this->server->bind($this->app, 2.0);
            $this->requestSync($second);
            $this->workQueueOnce();
            $this->assertNotSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $second)->value('status'), 'premise: the second link met the answer');
            $this->server->bind($this->app, 2.0);
        }
        $this->observe();
        $this->listed();
        $t0 = $this->t0->getTimestamp();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $record = DB::table('plaid_items')->where('id', $this->itemId)->value('consented_products');
        $this->recorder->reset();

        $this->bindDownloadFailure($case);
        $this->workStatementQueueOnce();

        $this->assertSame($case['behaviour'] === null ? 0 : 1, $this->downloadsAsked(), 'the real client sent one request to the stand-in');
        $this->assertStandInAnswerCarriedTheText($case, self::STATEMENTS_DOWNLOAD_PATH);
        [$outcome, $message, $attempts, $next, $memoKind] = $this->expectedRow($case, $isLink ? $this->problemOf($second)['last_error_message'] : null);
        $row = $this->downloadRow();
        $this->assertSame($outcome, $row['outcome'], "download outcome for {$name}");
        $this->assertSame($message, $row['message'], "the sentence for {$name}");
        $this->assertNotNull($message);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $row['message']));
        $this->assertSame($attempts, (int) $row['attempts'], 'attempts');
        $this->assertSame($next === null ? null : $t0 + $next, $row['next_attempt_at'] === null ? null : Carbon::parse((string) $row['next_attempt_at'])->getTimestamp(), 'next_attempt_at');
        $this->assertNull($row['file_name']);
        $this->assertNull($row['stored_at']);
        $this->assertSame([], $this->storeListing(), 'no file, and no .cps byte, is left behind');
        $this->assertSame(0, DB::table('plaid_statement_downloads')->where('outcome', 'stored')->count());

        // The memo: only "not available" makes one, from the claim plus one second.
        $memo = $this->memoRow();
        if ($memoKind === null) {
            $this->assertNull($memo, 'nothing else is remembered');
        } else {
            $this->assertNotNull($memo, 'a not-available answer is remembered');
            $this->assertSame([$case['memo'], $case['sentence'][1], $case['code']], [$memo->kind, $memo->message, $memo->last_error_code]);
            $this->assertSame($t0 + $case['hours'] * 3600 + 1, $this->retryAtOf($memo), 'retry_at is the claim + the period + 1 s');
        }
        $this->assertSame(0, DB::table('plaid_product_refusals')->count());

        // The statement and the check row.
        $block = $this->documentBlock();
        // An answer that disconnects the link deletes its secret here; the design's table then says "elsewhere".
        $noSecret = $isLink && $this->problemOf($second)['secrets'] === 0;
        $this->assertSame(
            $outcome === 'refused' ? ['refused', StatementResource::NOT_PDF_MESSAGE, false]
                : ($noSecret ? ['elsewhere', StatementResource::ELSEWHERE_WAITING_MESSAGE, false] : ['retrying', $message, false]),
            [$block['state'], $block['message'], $block['openable']],
            'the statement screen shows the document sentence'
        );
        $check = $this->checkRowOf($this->itemId);
        $this->assertSame([null, null, null], [$check['download_attempt_id'], $check['download_statement_id'], $check['download_started_at']], 'the download claim is released');
        $this->assertSame('ok', $check['outcome'], 'the list is still the last list');
        $view = $this->statementsView();
        $this->assertFalse($view['downloading']);
        if ($isLink) {
            $this->assertSame($this->problemOf($second), $this->problemOf($this->itemId), 'the link\'s state is what an ordinary download writes');
            $this->assertSame(['paused', StatementCases::PAUSED_LINK], [$view['state'], $view['message']]);
            $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId));
        } else {
            $this->assertSame($linkBefore['sync_state'], $this->linkSnapshot($this->itemId)['sync_state'], 'the link\'s sync-state row is byte-identical');
            $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'and so is everything else of the link');
            $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class));
            $expectedState = $memoKind === null ? ['current', null, null, false] : [$case['state'], $case['reason'], $case['sentence'][1], $case['offered']];
            $this->assertSame($expectedState, [$view['state'], $view['reason'], $view['message'], $view['consent_offered']]);
        }
        $this->assertSame($record, DB::table('plaid_items')->where('id', $this->itemId)->value('consented_products'), 'the record is never written from a download answer');
        $announced = $this->broadcastsOf(PlaidStatementsChanged::class);
        $this->assertNotEmpty($announced);
        $this->assertSame(array_fill(0, count($announced), ['item_id' => $this->itemId]), $announced, 'only the link id is announced');
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertNoFailedJobs();

        if ($isLink) {
            // A paused link is asked nothing, however long it waits.
            $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
            $this->server->bind($this->app, 2.0);
            $this->travelTo($this->t0->copy()->addDays(3));
            $this->runStatementCheck();
            $this->assertSame(0, $this->queuedDownloadJobs(), 'no download is queued for a link that cannot download');

            return;
        }

        // The link's own download still works.
        $this->downloadViaStandIn($this->itemId, 'cursor-after-failed-document');
        $this->assertSame('cursor-after-failed-document', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('cursor'));

        // Nothing is asked again inside the hour (inside the memo's period for a refusal); a refused document, never.
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->server->bind($this->app, 2.0);
        $asked = $this->downloadsAsked();
        foreach ([300, 900, 1800, 3300, 3599] as $second) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->runStatementDownloads();
        }
        $this->assertSame($asked, $this->downloadsAsked(), 'nothing is asked inside the hour');
        $this->assertSame([], $this->storeListing());

        $this->travelTo($this->t0->copy()->addSeconds(3600));
        $this->runStatementDownloads();
        $retried = $outcome === 'retrying' && $memoKind === null;
        $this->assertSame($asked + ($retried ? 1 : 0), $this->downloadsAsked(), $retried ? 'asked once, at exactly the hour' : 'a refused document or a remembered refusal is not asked yet');
        if ($retried) {
            $this->assertSame([self::ONE], $this->plaidIdsInState('stored'), 'and stored');
            $this->assertSame(['stored', null], [$this->documentBlock()['state'], $this->documentBlock()['message']]);
        }
    }

    /** Documents that cannot be stored, for reasons of Clarion's own: nothing is kept and the retry bounds hold. */
    public static function documents(): array
    {
        return [
            'a transfer cut off after 2 KiB'      => [['mode' => 'statement_pdf', 'truncate_after' => 2048], 'retrying', StatementCases::UNREACHABLE['download']],
            'a document over the cap'             => [['mode' => 'statement_pdf', 'size' => 2 * self::CAP], 'refused', StatementResource::TOO_LARGE_MESSAGE],
            'a chunked document over the cap'     => [['mode' => 'statement_pdf', 'size' => 2 * self::CAP, 'no_content_length' => true], 'refused', StatementResource::TOO_LARGE_MESSAGE],
            'an HTML page'                        => [['mode' => 'statement_pdf', 'not_pdf' => 'html'], 'refused', StatementResource::NOT_PDF_MESSAGE],
            'a JSON body on 200'                  => [['mode' => 'statement_pdf', 'not_pdf' => 'json200'], 'refused', StatementResource::NOT_PDF_MESSAGE],
            'an empty body'                       => [['mode' => 'statement_pdf', 'not_pdf' => 'empty'], 'refused', StatementResource::NOT_PDF_MESSAGE],
            'a digest that does not match'        => [['mode' => 'statement_pdf', 'wrong_hash' => true], 'retrying', StatementCases::PLAIN['download']],
            'a 400 with a 1 MiB JSON body'        => [['mode' => 'plaid_error_padded', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_FIELD', 'padding_bytes' => 1048576], 'retrying', StatementCases::PLAIN['download']],
            'a 500 with a 1 MiB JSON body'        => [['mode' => 'plaid_error_padded', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'padding_bytes' => 1048576], 'retrying', StatementCases::UNREACHABLE['download']],
        ];
    }

    #[DataProvider('documents')]
    #[Test]
    public function a_document_that_cannot_be_stored_keeps_nothing_and_says_why_in_one_plain_sentence(array $answer, string $outcome, string $sentence): void
    {
        $this->observe();
        $this->listed();
        $t0 = $this->t0->getTimestamp();
        $linkBefore = $this->linkSnapshot($this->itemId);
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, $answer);
        $this->server->bind($this->app, 5.0);

        $this->workStatementQueueOnce();

        $this->assertSame(1, $this->downloadsAsked());
        if (str_starts_with($answer['mode'], 'plaid_error')) {
            $this->assertStandInAnswerCarriedTheText(['behaviour' => $answer], self::STATEMENTS_DOWNLOAD_PATH);
        }
        $row = $this->downloadRow();
        $this->assertSame($outcome, $row['outcome']);
        $this->assertSame($sentence, $row['message'], 'a constant sentence, never Plaid\'s text');
        $this->assertSame($outcome === 'refused' ? null : $t0 + 3600, $row['next_attempt_at'] === null ? null : Carbon::parse((string) $row['next_attempt_at'])->getTimestamp(), 'a refusal is final; a failure is asked again in an hour');
        $this->assertSame([], $this->storeListing(), 'no file and no .cps byte is left behind');
        $this->assertSame([], $this->plaidIdsInState('stored'));
        $this->assertSame($outcome === 'refused' ? ['refused', $sentence, false] : ['retrying', $sentence, false], [$this->documentBlock()['state'], $this->documentBlock()['message'], $this->documentBlock()['openable']]);
        $this->assertNull($this->memoRow(), 'nothing is remembered');
        $this->assertSame($linkBefore, $this->linkSnapshot($this->itemId), 'the link is byte-identical');
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertNoFailedJobs();

        // The link's own download still works.
        $this->downloadViaStandIn($this->itemId, 'cursor-after-failed-document');
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('status'));

        // A refusal is never asked again; a failure at most once an hour.
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->server->bind($this->app, 5.0);
        $this->travelTo($this->t0->copy()->addSeconds(3599));
        $this->runStatementDownloads();
        $this->assertSame(1, $this->downloadsAsked(), 'nothing inside the hour');
        $this->travelTo($this->t0->copy()->addDays(2));
        $this->runStatementDownloads();
        $this->assertSame($outcome === 'refused' ? 1 : 2, $this->downloadsAsked(), $outcome === 'refused' ? 'a refused document is never asked for again' : 'a failed one is asked for once more, and then stored');
    }

    /** FR-024, FR-029: a store directory that refuses writes is a temporary failure; the next attempt after it is repaired stores the document. */
    #[Test]
    public function a_store_that_refuses_writes_fails_plainly_and_the_next_attempt_after_repair_stores_the_document(): void
    {
        $this->observe();
        $this->listed();
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->server->bind($this->app, 5.0);
        $directory = $this->statementStore()->directory();
        chmod($directory, 0500);
        try {
            $this->assertFalse(is_writable($directory), 'premise: the disk refuses writes');
            $this->workStatementQueueOnce();
        } finally {
            chmod($directory, 0700);
        }

        $row = $this->downloadRow();
        $this->assertSame(['retrying', StatementCases::PLAIN['download'], 1], [$row['outcome'], $row['message'], (int) $row['attempts']]);
        $this->assertSame($this->t0->getTimestamp() + 3600, Carbon::parse((string) $row['next_attempt_at'])->getTimestamp());
        $this->assertSame([], $this->storeListing());
        $this->assertNull($this->memoRow());
        $this->assertSame('active', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('status'));
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();

        $this->travelTo($this->t0->copy()->addSeconds(3601));
        $this->runStatementDownloads();
        $this->assertSame([self::ONE], $this->plaidIdsInState('stored'), 'stored once the disk accepts writes');
    }

    /** FR-029: only the first 64 KiB of an error body is ever read, so a mebibyte of JSON costs no memory beyond a small one. */
    #[Test]
    public function an_error_body_of_a_mebibyte_costs_no_more_memory_than_a_small_one(): void
    {
        $this->listed();
        $growth = function (int $bytes): int {
            $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'plaid_error_padded', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_FIELD', 'padding_bytes' => $bytes]);
            $this->server->bind($this->app, 5.0);
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $this->workStatementQueueOnce();

            return memory_get_peak_usage() - $before;
        };
        $small = $growth(100);
        $this->assertSame('retrying', $this->downloadRow()['outcome'], 'premise: the small answer was a failed attempt');
        $this->travelTo($this->t0->copy()->addSeconds(3601));
        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: the retry is queued');
        $large = $growth(1048576);

        $this->assertSame(2, $this->downloadsAsked(), 'premise: both answers reached the stand-in');
        $this->assertGreaterThan(1048576, strlen((string) $this->server->lastResponseBody()), 'premise: the stand-in sent over a mebibyte');
        $this->assertLessThan(262144, $large - $small, "a 1 MiB body added {$large} - {$small} bytes of peak memory; only 64 KiB of it may be read");
    }

    /** G-memo for the document request: one document's plan refusal holds every other document of the link off. */
    #[Test]
    public function a_plan_refusal_of_one_document_holds_the_links_other_waiting_document_off_while_the_memo_lives(): void
    {
        $this->addStatement(self::SAVINGS, 'stmt-savings-new', Carbon::now()->subDays(2)->toDateString());
        $this->at(0);
        $this->runStatementCheck();
        $this->assertSame(2, DB::table('plaid_statements')->where('document_state', 'waiting')->count(), 'premise: two documents wait');
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: a download is queued');

        $this->bindDownloadFailure(StatementCases::table()['plan INVALID_PRODUCT']);
        $this->workStatementQueueOnce();

        $this->assertSame(1, $this->downloadsAsked(), 'premise: the first document was refused for the plan');
        $this->assertSame(1, DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'statements')->count(), 'premise: the plan memo is live');
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->server->bind($this->app, 2.0);

        foreach ([3700, 7400, 11100, 20000, 40000, 80000] as $seconds) {
            $this->at($seconds);
            $this->runStatementCheck();
            $this->assertSame(0, $this->queuedDownloadJobs(), "no download is queued {$seconds} seconds in, inside the memo's 24 hours");
        }
        $this->assertSame(1, $this->downloadsAsked(), 'the other document was never asked for while the memo lived');
        $this->assertSame(0, DB::table('plaid_statements')->where('document_state', 'stored')->count());
    }
}
