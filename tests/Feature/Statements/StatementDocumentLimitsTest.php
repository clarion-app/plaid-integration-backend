<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
use ClarionApp\PlaidIntegration\Statements\DocumentCipher;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\CountingStatementStore;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The size cap, the PDF check, the digest, a truncated transfer and a disk
 * that refuses writes (G17-G19, FR-024, SC-011), through the queued job and
 * the stand-in's real HTTP answers. One statement is listed per link unless
 * a test says otherwise; the cap is 1 MiB so oversized answers stay small.
 */
class StatementDocumentLimitsTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';
    private const ONE = 'stmt-checking-2026-03';
    private const CAP = 1048576;

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private CountingStatementStore $counting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        config(['plaid-integration.statements_max_document_bytes' => self::CAP]);
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->app->singleton(StatementStore::class, fn ($app) => $this->counting = new CountingStatementStore($app->make(DocumentCipher::class)));
    }

    /** One link, one listed statement, downloads answered as $pdf. */
    private function link(array $pdf, float $timeout = 5.0): PlaidStandInServer
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $server = $this->downloadStandIn($pdf, $timeout);
        $this->listOnly($server, self::ONE);

        return $server;
    }

    private function state(): string
    {
        return (string) $this->statementRowOf($this->owner, self::ONE)['document_state'];
    }

    private function documentBlock(): array
    {
        return $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-checking')['statements'][0]['document'];
    }

    private function assertNothingKept(string $why): void
    {
        $this->assertSame([], $this->storeListing(), "{$why}: nothing on disk");
        $this->assertSame(0, DB::table('plaid_statement_downloads')->where('outcome', 'stored')->count(), "{$why}: no stored row");
    }

    #[Test]
    public function a_document_announced_over_the_cap_is_refused_before_a_body_byte_is_read_and_nothing_is_kept(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'size' => 2 * self::CAP]);

        $this->runStatementDownloads();

        $this->assertSame('refused_too_large', $this->state());
        $this->assertSame([0], $this->counting->received(), 'the sink was offered no body byte at all');
        $this->assertNothingKept('too large');
        $this->assertSame('refused', $this->downloadRowOf($this->owner, self::ONE)['outcome']);
        $this->assertSame(StatementResource::TOO_LARGE_MESSAGE, $this->documentBlock()['message']);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_chunked_document_over_the_cap_is_refused_having_received_less_than_the_cap_plus_64_kib(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'size' => 4 * self::CAP, 'no_content_length' => true]);

        $this->runStatementDownloads();

        $this->assertSame('refused_too_large', $this->state());
        $received = $this->counting->received();
        $this->assertCount(1, $received);
        $this->assertGreaterThan(self::CAP, $received[0], 'premise: the transfer ran past the cap before it was stopped');
        $this->assertLessThan(self::CAP + 65536, $received[0], 'and was stopped within 64 KiB of it');
        $this->assertNothingKept('chunked too large');
    }

    #[Test]
    public function a_content_length_that_lies_low_is_judged_by_the_bytes_that_arrive_not_refused_for_size_and_not_kept_with_the_wrong_digest(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'size' => intdiv(3 * self::CAP, 2), 'lie_content_length' => true]);

        $this->runStatementDownloads();

        $this->assertNotSame('refused_too_large', $this->state(), 'the announced length was under the cap');
        $row = $this->downloadRowOf($this->owner, self::ONE);
        $this->assertNotNull($row, 'premise: the attempt was recorded');
        $this->assertSame('retrying', $row['outcome'], 'what arrived does not match Plaid\'s digest of the whole document');
        $this->assertNothingKept('a lying length');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function notDocuments(): array
    {
        return [
            'an HTML page'        => [['mode' => 'statement_pdf', 'not_pdf' => 'html']],
            'a JSON body on 200'  => [['mode' => 'statement_pdf', 'not_pdf' => 'json200']],
            'an empty body'       => [['mode' => 'statement_pdf', 'not_pdf' => 'empty']],
        ];
    }

    #[Test]
    #[DataProvider('notDocuments')]
    public function an_answer_that_is_not_a_pdf_is_refused_with_its_sentence_and_never_asked_for_again(array $pdf): void
    {
        $server = $this->link($pdf);

        $this->runStatementDownloads();
        $this->travelTo(Carbon::now()->addDays(30));
        $this->runStatementDownloads();

        $this->assertSame('refused_not_pdf', $this->state());
        $this->assertCount(1, $this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH), 'asked for once');
        $this->assertSame(StatementResource::NOT_PDF_MESSAGE, $this->documentBlock()['message']);
        $this->assertNothingKept('not a PDF');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_pdf_marker_at_offset_1000_is_still_a_pdf_and_is_stored(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'pdf_offset' => 1000]);

        $this->runStatementDownloads();

        $this->assertSame('stored', $this->state());
        $this->assertSame(hash('sha256', $server->downloadedBytes(self::ONE)), hash('sha256', $this->servedBytes($this->documentOf($this->owner, self::ONE))));
    }

    #[Test]
    public function a_digest_that_does_not_match_is_a_temporary_failure_that_keeps_nothing(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'wrong_hash' => true]);

        $this->runStatementDownloads();

        $row = $this->downloadRowOf($this->owner, self::ONE);
        $this->assertNotNull($row, 'premise: the attempt was recorded');
        $this->assertSame('retrying', $row['outcome']);
        $this->assertSame(1, (int) $row['attempts'], 'and counted as an attempt');
        $this->assertSame('waiting', $this->state());
        $this->assertNothingKept('a wrong digest');
    }

    #[Test]
    public function a_digest_that_is_not_64_hex_characters_is_treated_as_absent_and_the_document_is_stored(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'base64_hash' => true]);

        $this->runStatementDownloads();

        $this->assertSame('stored', $this->state(), 'a base64 digest is not 64 hex characters, so there is none to compare');
        $this->assertSame(hash('sha256', $server->downloadedBytes(self::ONE)), hash('sha256', $this->servedBytes($this->documentOf($this->owner, self::ONE))));
    }

    #[Test]
    public function a_transfer_cut_off_part_way_is_a_temporary_failure_that_keeps_nothing(): void
    {
        $server = $this->link(['mode' => 'statement_pdf', 'size' => 200000, 'truncate_after' => 50000]);

        $this->runStatementDownloads();

        $this->assertSame('retrying', $this->downloadRowOf($this->owner, self::ONE)['outcome'] ?? null);
        $this->assertSame('waiting', $this->state());
        $this->assertNothingKept('a truncated transfer');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_store_directory_that_refuses_writes_is_a_temporary_failure_that_keeps_nothing(): void
    {
        $server = $this->link(['mode' => 'statement_pdf']);
        $directory = $this->statementStore()->directory();
        chmod($directory, 0500);
        try {
            $this->assertFalse(is_writable($directory), 'premise: the disk refuses writes');

            $this->runStatementDownloads();

            $this->assertSame('retrying', $this->downloadRowOf($this->owner, self::ONE)['outcome'] ?? null);
            $this->assertSame('waiting', $this->state());
            $this->assertSame(0, DB::table('plaid_statement_downloads')->where('outcome', 'stored')->count());
        } finally {
            chmod($directory, 0700);
        }
        $this->assertSame([], $this->storeListing(), 'and no partial file was left');
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_refused_document_does_not_stop_the_other_statements_of_the_link(): void
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $server = $this->downloadStandIn(['mode' => 'statement_pdf', 'not_pdf' => 'html']);
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $this->assertSame(['refused_not_pdf'], array_column(DB::table('plaid_statements')->where('document_state', '!=', 'waiting')->get()->all(), 'document_state'), 'premise: the first is refused');

        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->runStatementDownloads();

        $this->assertCount(7, $this->plaidIdsInState('stored'), 'the other seven are stored');
        $this->assertCount(1, $this->plaidIdsInState('refused_not_pdf'));
    }

    #[Test]
    public function with_the_digest_check_off_a_wrong_digest_is_stored_and_served_but_a_non_pdf_is_still_refused_and_switching_it_back_on_refuses_again(): void
    {
        config(['plaid-integration.statements_verify_content_hash' => false]);
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $server = $this->downloadStandIn(['mode' => 'statement_pdf', 'wrong_hash' => true]);
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $first = self::STAND_IN_ORDER[0];
        $this->assertSame(['stored'], array_column(DB::table('plaid_statements')->where('document_state', '!=', 'waiting')->get()->all(), 'document_state'), 'premise: stored with a wrong digest');
        $this->assertSame(hash('sha256', $server->downloadedBytes($first)), hash('sha256', $this->servedBytes($this->documentOf($this->owner, $first))), 'served byte for byte');

        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf', 'not_pdf' => 'html']);
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $second = self::STAND_IN_ORDER[1];
        $this->assertSame('refused_not_pdf', $this->statementRowOf($this->owner, $second)['document_state'], 'the switch affects only the digest');

        config(['plaid-integration.statements_verify_content_hash' => true]);
        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf', 'wrong_hash' => true]);
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $third = self::STAND_IN_ORDER[2];
        $this->assertSame('retrying', $this->downloadRowOf($this->owner, $third)['outcome'] ?? null, 'back on: a wrong digest is a temporary failure again');
        $this->assertSame('waiting', $this->statementRowOf($this->owner, $third)['document_state']);
    }
}
