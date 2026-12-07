<?php

namespace ClarionApp\PlaidIntegration\Statements;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Where a statement download's body goes: a write-only PSR-7 stream that
 * Guzzle (curl, the stream handler or MockHandler) fills as the transfer
 * runs.
 *
 * begin() is the `on_headers` hook. An error status puts the sink in error
 * mode (the body is kept in memory up to 64 KiB, nothing touches the disk). A
 * success status announcing more than the size cap is refused before a byte
 * arrives. Otherwise bytes are counted, hashed, checked for a PDF header in
 * their first 1,024 bytes, and written as encrypted 64 KiB chunks; the
 * plaintext is held only in memory, never on disk. A refusal is recorded as
 * a verdict (`too_large`, `not_pdf`, `write_failed`) and write() returns 0,
 * which makes curl abort the transfer; transports that ignore the return
 * value are covered because the caller reads verdict() after the transfer.
 */
class StatementSink implements StreamInterface
{
    public const ERROR_BODY_MAX = 65536;

    private const HEAD_WINDOW = 1024;

    private const PDF_MARKER = '%PDF-';

    private ?string $verdict = null;

    private string $errorBody = '';

    private bool $errorMode = false;

    /** @var resource|null */
    private $file = null;

    private bool $fileFailed = false;

    private string $head = '';

    private bool $judged = false;

    private string $pending = '';

    private ?array $stream = null;

    private $hash = null;

    private int $plaintextBytes = 0;

    private int $fileBytes = 0;

    private ?array $result = null;

    public function __construct(
        private readonly StatementStore $store,
        private readonly DocumentCipher $cipher,
        private readonly string $attemptId,
        private readonly string $statementId,
    ) {
    }

    /** @throws DocumentRefused when the answer announces a document over the cap */
    public function begin(ResponseInterface $response): void
    {
        if ($response->getStatusCode() >= 300) {
            $this->errorMode = true;

            return;
        }

        $announced = trim($response->getHeaderLine('Content-Length'));
        if ($announced !== '' && ctype_digit($announced) && (int) $announced > $this->maxBytes()) {
            $this->verdict = 'too_large';

            throw new DocumentRefused('The document is over the size cap.');
        }
    }

    public function write(string $string): int
    {
        $length = strlen($string);

        if ($this->errorMode) {
            $room = self::ERROR_BODY_MAX - strlen($this->errorBody);
            if ($room > 0) {
                $this->errorBody .= substr($string, 0, $room);
            }

            return $length;
        }

        if ($this->verdict !== null) {
            return 0;
        }

        if ($this->plaintextBytes + $length > $this->maxBytes()) {
            $this->verdict = 'too_large';

            return 0;
        }

        $this->plaintextBytes += $length;
        $this->hash ??= hash_init('sha256');
        hash_update($this->hash, $string);

        if (!$this->judged) {
            $this->head .= $string;
            $at = strpos($this->head, self::PDF_MARKER);

            if ($at !== false && $at + strlen(self::PDF_MARKER) <= self::HEAD_WINDOW) {
                $this->judged = true;
                $string = $this->head;
                $this->head = '';
            } elseif (strlen($this->head) >= self::HEAD_WINDOW) {
                $this->verdict = 'not_pdf';
                $this->head = '';

                return 0;
            } else {
                return $length;
            }
        }

        return $this->emit($string) ? $length : 0;
    }

    /** End a good transfer: judge a short body, write the final chunk, flush and close. */
    public function finish(): void
    {
        if ($this->verdict === null && !$this->judged) {
            $this->verdict = 'not_pdf';
        }

        if ($this->verdict !== null) {
            $this->abort();

            return;
        }

        if ($this->file === null && !$this->openFile()) {
            $this->abort();

            return;
        }

        $this->put($this->cipher->chunk($this->stream, $this->pending, true));
        $this->pending = '';

        if ($this->verdict === null && $this->file !== null) {
            if (!fflush($this->file)) {
                $this->verdict = 'write_failed';
            } elseif (function_exists('fsync')) {
                @fsync($this->file);
            }
        }

        if ($this->verdict !== null) {
            $this->abort();

            return;
        }

        fclose($this->file);
        $this->file = null;
        $this->result = [
            'plaintextBytes' => $this->plaintextBytes,
            'fileBytes'      => $this->fileBytes,
            'sha256'         => hash_final($this->hash),
        ];
    }

    /** Close and delete the file, if any was started. */
    public function abort(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
        $this->file = null;
        $this->pending = '';
        $this->result = null;

        $path = $this->store->path($this->attemptId.'.cps');
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function verdict(): ?string
    {
        return $this->verdict;
    }

    /** @return array{plaintextBytes: int, fileBytes: int, sha256: string}|null null until finish() succeeds */
    public function result(): ?array
    {
        return $this->result;
    }

    /** The body of an error answer, at most 64 KiB. */
    public function errorBody(): string
    {
        return $this->errorBody;
    }

    private function maxBytes(): int
    {
        return (int) config('plaid-integration.statements_max_document_bytes', 26214400);
    }

    private function openFile(): bool
    {
        $this->store->directory();
        $path = $this->store->path($this->attemptId.'.cps');

        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            $this->verdict = 'write_failed';

            return false;
        }
        $this->file = $handle;
        @chmod($path, 0600);

        $this->stream = $this->cipher->start($this->statementId);
        $this->put($this->stream[0]);

        return $this->verdict === null;
    }

    private function emit(string $plaintext): bool
    {
        if ($this->file === null && !$this->openFile()) {
            return false;
        }

        $this->pending .= $plaintext;
        while ($this->verdict === null && strlen($this->pending) > DocumentCipher::CHUNK) {
            $this->put($this->cipher->chunk($this->stream, substr($this->pending, 0, DocumentCipher::CHUNK), false));
            $this->pending = substr($this->pending, DocumentCipher::CHUNK);
        }

        return $this->verdict === null;
    }

    private function put(string $bytes): void
    {
        $written = $this->file === null ? false : @fwrite($this->file, $bytes);
        if ($written !== strlen($bytes)) {
            $this->verdict = 'write_failed';

            return;
        }
        $this->fileBytes += $written;
    }

    public function __toString(): string
    {
        return '';
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return 0;
    }

    public function eof(): bool
    {
        return false;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
    }

    public function rewind(): void
    {
    }

    public function isWritable(): bool
    {
        return true;
    }

    public function isReadable(): bool
    {
        return false;
    }

    public function read(int $length): string
    {
        return '';
    }

    public function getContents(): string
    {
        return '';
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
