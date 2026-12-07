<?php

namespace Tests\Unit\Statements;

use ClarionApp\PlaidIntegration\Statements\DocumentCipher;
use ClarionApp\PlaidIntegration\Statements\DocumentRefused;
use ClarionApp\PlaidIntegration\Statements\StatementSink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\StreamInterface;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\HandlesStatementDocuments;
use Tests\TestCase;

/**
 * The write sink a document download is received into (research R4, G17-G19):
 * judges the answer's headers, counts and caps the bytes, finds the PDF header,
 * hashes everything and writes only encrypted chunks to its own file.
 */
class StatementSinkTest extends TestCase
{
    use HandlesStatementDocuments;

    private const CAP = 1048576;
    private const ATTEMPT = '55555555-5555-4555-8555-555555555555';
    private const STATEMENT = '66666666-6666-4666-8666-666666666666';

    protected function setUp(): void
    {
        parent::setUp();

        config(['plaid-integration.statements_max_document_bytes' => self::CAP]);
    }

    private function fileOf(): string
    {
        return (string) config('plaid-integration.statements_path').'/'.self::ATTEMPT.'.cps';
    }

    private function sink(): StatementSink
    {
        return $this->newSink(self::ATTEMPT, self::STATEMENT);
    }

    /** @return array<string, array{0: int}> */
    public static function errorStatuses(): array
    {
        return ['300' => [300], '400' => [400], '404' => [404], '500' => [500], '502' => [502]];
    }

    #[Test]
    public function the_sink_is_a_psr_stream_a_transfer_can_write_into(): void
    {
        $sink = $this->sink();

        $this->assertInstanceOf(StreamInterface::class, $sink);
        $this->assertTrue($sink->isWritable());
    }

    #[DataProvider('errorStatuses')]
    #[Test]
    public function an_error_status_keeps_the_body_up_to_64_kib_and_creates_no_file(int $status): void
    {
        $sink = $this->sink();
        $body = str_repeat('{"error_type":"X"}', 6000);
        $this->assertGreaterThan(65536, strlen($body), 'premise: the body is longer than the bound');

        $sink->begin($this->documentHeaders(strlen($body), $status));
        $taken = [];
        foreach (str_split($body, 8192) as $piece) {
            $taken[] = $sink->write($piece) === strlen($piece);
        }

        $this->assertNotContains(false, $taken, 'every write is accepted, so the transfer runs on');
        $this->assertSame(65536, strlen($sink->errorBody()));
        $this->assertSame(substr($body, 0, 65536), $sink->errorBody(), 'the first 64 KiB, the rest dropped');
        $this->assertNull($sink->verdict(), 'an error body is not a refused document');
        $this->assertSame([], $this->storedFileNames(), 'nothing was written to disk');
    }

    #[Test]
    public function a_short_error_body_is_kept_whole_and_an_oversize_length_header_is_not_a_refusal_on_an_error(): void
    {
        $sink = $this->sink();
        $json = '{"error_type":"ITEM_ERROR","error_code":"ITEM_LOGIN_REQUIRED"}';

        $sink->begin($this->documentHeaders(self::CAP + 1, 500));
        $this->assertSame(strlen($json), $sink->write($json));

        $this->assertSame($json, $sink->errorBody());
        $this->assertNull($sink->verdict());
        $this->assertSame([], $this->storedFileNames());
    }

    #[Test]
    public function a_content_length_above_the_cap_is_refused_before_any_byte(): void
    {
        $sink = $this->sink();

        try {
            $sink->begin($this->documentHeaders(self::CAP + 1));
            $this->fail('begin() must refuse a length above the cap');
        } catch (DocumentRefused) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('too_large', $sink->verdict());
        $this->assertNull($sink->result());
        $this->assertSame([], $this->storedFileNames(), 'no file was created');
        $this->assertSame(0, $sink->write(PlaidResponses::statementPdf(100)), 'nothing is taken afterwards');
    }

    #[Test]
    public function a_document_of_exactly_the_cap_is_taken_and_one_byte_more_is_not(): void
    {
        $exact = PlaidResponses::statementPdf(self::CAP, 'exact');
        $sink = $this->sink();
        $fed = $this->feedSink($sink, $exact, 65536);

        $this->assertNull($fed['refusedAt']);
        $this->assertNull($sink->verdict());
        $this->assertSame(self::CAP, $sink->result()['plaintextBytes'] ?? null, 'a document of exactly the cap is kept');

        $sink = $this->newSink('77777777-7777-4777-8777-777777777777', self::STATEMENT);
        $declared = $this->feedSink($sink, PlaidResponses::statementPdf(self::CAP, 'exact'), 65536, self::CAP);
        $this->assertNull($declared['refusedAt'], 'a Content-Length of exactly the cap is not refused');
    }

    #[Test]
    public function the_write_that_would_cross_the_cap_records_too_large_returns_zero_and_nothing_more_is_written(): void
    {
        $bytes = PlaidResponses::statementPdf(self::CAP + 1, 'over');
        $sink = $this->sink();

        $fed = $this->feedSink($sink, $bytes, 65536, null, declareLength: false);

        $this->assertNotNull($fed['refusedAt'], 'a write is refused');
        $this->assertSame(0, end($fed['returns']), 'the crossing write returns 0, which aborts a curl transfer');
        $this->assertSame('too_large', $sink->verdict());
        $this->assertNull($sink->result(), 'no result for a refused document');

        clearstatcache(true, $this->fileOf());
        $before = is_file($this->fileOf()) ? filesize($this->fileOf()) : 0;
        $this->assertSame(0, $sink->write('more bytes'), 'later writes take nothing');
        clearstatcache(true, $this->fileOf());
        $this->assertSame($before, is_file($this->fileOf()) ? filesize($this->fileOf()) : 0, 'and write nothing');

        $sink->abort();
        $this->assertSame([], $this->storedFileNames(), 'abort() leaves no file');
    }

    #[Test]
    public function a_single_byte_over_the_cap_in_a_one_byte_write_is_refused_too(): void
    {
        $sink = $this->sink();
        $sink->begin($this->documentHeaders(null));
        $this->assertSame(self::CAP, $sink->write(PlaidResponses::statementPdf(self::CAP, 'edge')));
        $this->assertNull($sink->verdict());

        $this->assertSame(0, $sink->write('x'));
        $this->assertSame('too_large', $sink->verdict());
        $sink->abort();
        $this->assertSame([], $this->storedFileNames());
    }

    /** @return array<string, array{0: string, 1: bool}> body, whether it is accepted */
    public static function headerCases(): array
    {
        $frame = fn (int $offset, int $total) => str_repeat('x', $offset).'%PDF-'.str_repeat('y', max(0, $total - $offset - 5));

        return [
            '%PDF- at offset 0'                          => [$frame(0, 3000), true],
            '%PDF- at offset 1,019 (ends at byte 1,024)' => [$frame(1019, 3000), true],
            '%PDF- at offset 1,020 (not entirely within)' => [$frame(1020, 3000), false],
            '%PDF- at offset 5,000'                      => [$frame(5000, 6000), false],
            'a body of 4 bytes'                          => ['%PDF', false],
            'an empty body'                              => ['', false],
            'an HTML page over 1,024 bytes'              => ['<html><body>'.str_repeat('Not a statement. ', 100).'</body></html>', false],
            'a short HTML page'                          => ['<html><body>Not a statement.</body></html>', false],
            'a JSON object'                              => ['{"error_code":"X","padding":"'.str_repeat('p', 1100).'"}', false],
            'a short JSON object'                        => ['{"statement":"not a document"}', false],
        ];
    }

    #[DataProvider('headerCases')]
    #[Test]
    public function a_document_is_judged_by_finding_the_pdf_header_within_its_first_1024_bytes_however_it_arrives(string $body, bool $accepted): void
    {
        foreach ([1, 7, 4096, 100000] as $step) {
            $attempt = sprintf('%08x-0000-4000-8000-%012x', $step, $step);
            $sink = $this->newSink($attempt, self::STATEMENT);

            $fed = $body === '' ? $this->feedSink($sink, '', 1) : $this->feedSink($sink, $body, $step);

            if ($accepted) {
                $this->assertNull($fed['refusedAt'], "writes of {$step} bytes are all taken");
                $this->assertNull($sink->verdict(), "writes of {$step} bytes: not refused");
                $this->assertSame(strlen($body), $sink->result()['plaintextBytes'] ?? null, "writes of {$step} bytes");
            } else {
                $this->assertSame('not_pdf', $sink->verdict(), "writes of {$step} bytes");
                $this->assertNull($sink->result());
                if ($fed['refusedAt'] !== null) {
                    $this->assertSame(0, end($fed['returns']), 'the write that finds it is not a PDF returns 0');
                }
                $sink->abort();
                $this->assertNotContains($attempt.'.cps', $this->storedFileNames(), 'the refused document leaves no file');
            }
        }
    }

    #[Test]
    public function every_byte_is_hashed_whatever_the_write_sizes(): void
    {
        $bytes = PlaidResponses::statementPdf(150000, 'hash-marker');

        foreach ([1, 777, 65536, 70000, 150000] as $step) {
            $attempt = sprintf('%08x-1111-4111-8111-%012x', $step, $step);
            $sink = $this->newSink($attempt, self::STATEMENT);

            $this->feedSink($sink, $bytes, $step);

            $result = $sink->result();
            $this->assertIsArray($result, "writes of {$step}");
            $this->assertSame(hash('sha256', $bytes), $result['sha256'] ?? null, "writes of {$step} bytes");
            $this->assertSame(strlen($bytes), $result['plaintextBytes'] ?? null);
            $this->assertGreaterThan(strlen($bytes), $result['fileBytes'] ?? 0, 'the file is the document plus its framing');
        }
    }

    #[Test]
    public function the_document_is_written_as_encrypted_chunks_to_the_attempts_own_file_with_private_modes(): void
    {
        $marker = 'MARKER-'.bin2hex(random_bytes(8));
        $bytes = PlaidResponses::statementPdf(200000, $marker);
        $previous = umask(0);

        try {
            $sink = $this->sink();
            $sink->begin($this->documentHeaders(strlen($bytes)));
            foreach (str_split($bytes, 30000) as $piece) {
                $this->assertSame(strlen($piece), $sink->write($piece));
                $this->assertNoPlaintextOnDisk([$marker], 'in the middle of the transfer');
            }
            $sink->finish();
        } finally {
            umask($previous);
        }

        $this->assertNoPlaintextOnDisk([$marker], 'after the transfer');
        $this->assertSame([self::ATTEMPT.'.cps'], $this->storedFileNames(), 'one file, named for the attempt');
        $this->assertSame(0600, fileperms($this->fileOf()) & 0777);
        $this->assertSame(0700, fileperms((string) config('plaid-integration.statements_path')) & 0777);

        $result = $sink->result();
        $this->assertSame(filesize($this->fileOf()), $result['fileBytes'] ?? null, 'fileBytes is the size on disk');
        $this->assertSame(
            $bytes,
            $this->app->make(DocumentCipher::class)->decrypt((string) file_get_contents($this->fileOf()), self::STATEMENT),
            'the finished file decrypts, with the statement id, to exactly the bytes written',
        );
    }

    #[Test]
    public function a_directory_that_refuses_writes_gives_write_failed_and_returns_zero(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('a read-only directory does not stop root');
        }

        $directory = $this->statementStore()->directory();
        chmod($directory, 0500);

        try {
            $sink = $this->sink();
            $sink->begin($this->documentHeaders(5000));
            $body = PlaidResponses::statementPdf(5000, 'readonly');

            $took = 0;
            foreach (str_split($body, 1000) as $piece) {
                $took = $sink->write($piece);
                if ($took === 0) {
                    break;
                }
            }
            $this->assertSame(0, $took, 'the write that cannot reach the disk returns 0');
            $this->assertSame('write_failed', $sink->verdict());
            $this->assertNull($sink->result());
            $sink->abort();
        } finally {
            chmod($directory, 0700);
        }

        $this->assertSame([], $this->storedFileNames(), 'nothing is left');
    }

    #[Test]
    public function abort_deletes_the_file_and_finish_after_abort_is_not_needed(): void
    {
        $sink = $this->sink();
        $sink->begin($this->documentHeaders(60000));
        $sink->write(PlaidResponses::statementPdf(60000, 'abort'));
        $this->assertSame([self::ATTEMPT.'.cps'], $this->storedFileNames(), 'premise: the file exists while the transfer runs');

        $sink->abort();

        $this->assertSame([], $this->storedFileNames());
    }

    #[Test]
    public function a_finished_sink_reports_exactly_the_result_shape_and_a_refused_one_reports_none(): void
    {
        $bytes = PlaidResponses::statementPdf(4096, 'shape');
        $sink = $this->sink();
        $this->feedSink($sink, $bytes, 1000);

        $result = $sink->result();
        $this->assertIsArray($result);
        $this->assertEqualsCanonicalizing(['plaintextBytes', 'fileBytes', 'sha256'], array_keys($result));
        $this->assertNull($sink->verdict());
    }
}
