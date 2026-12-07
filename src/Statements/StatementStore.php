<?php

namespace ClarionApp\PlaidIntegration\Statements;

use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The private directory that holds the encrypted documents of this node.
 *
 * Files are named `{attempt id}.cps`, written under that name from the first
 * byte and never renamed: a file no stored download row names is not a stored
 * document. The directory is made 0700 and files 0600, whatever the umask.
 */
class StatementStore
{
    private const NAME = '/^[0-9a-f-]{36}\.cps$/';

    public function __construct(private readonly DocumentCipher $cipher)
    {
    }

    public function directory(): string
    {
        $directory = rtrim((string) config('plaid-integration.statements_path'), '/');

        if (!is_dir($directory)) {
            $previous = umask(0077);
            try {
                @mkdir($directory, 0700, true);
            } finally {
                umask($previous);
            }
            if (is_dir($directory)) {
                @chmod($directory, 0700);
            }
        }

        return $directory;
    }

    public function path(?string $name = null): string
    {
        return $this->directory().($name === null ? '' : '/'.$name);
    }

    public function sink(string $attemptId, string $statementId): StatementSink
    {
        return new StatementSink($this, $this->cipher, $attemptId, $statementId);
    }

    /** The encrypted bytes on disk of the documents this node holds. */
    public function usage(): int
    {
        return (int) DB::table('plaid_statement_downloads')->where('outcome', 'stored')->sum('file_bytes');
    }

    /** Whether the file decrypts completely for this statement. Never throws. */
    public function verify(string $name, string $statementId): bool
    {
        $handle = $this->open($name);
        if ($handle === null) {
            return false;
        }

        try {
            foreach ($this->cipher->decryptStream($handle, $statementId) as $piece) {
                unset($piece);
            }

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The plaintext in pieces of at most 64 KiB. The whole file is checked
     * first, so nothing is released for a file that fails; a caller that has
     * just verified it passes $verified to skip the second pass.
     *
     * @return Generator<int, string>
     *
     * @throws DocumentCipherException
     */
    public function stream(string $name, string $statementId, bool $verified = false): Generator
    {
        if (!$verified && !$this->verify($name, $statementId)) {
            throw new DocumentCipherException('The stored document cannot be read.');
        }

        $handle = $this->open($name);
        if ($handle === null) {
            throw new DocumentCipherException('The stored document cannot be read.');
        }

        try {
            yield from $this->cipher->decryptStream($handle, $statementId);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Remove the named files. Only names of the store's own shape are touched.
     *
     * @param  list<string>  $names
     */
    public function delete(array $names): void
    {
        foreach ($names as $name) {
            if (is_string($name) && preg_match(self::NAME, $name) === 1) {
                @unlink($this->path($name));
            }
        }
    }

    /**
     * Delete the store's files that no download row names and that are older
     * than the orphan age. Nothing else in the directory is touched.
     *
     * @return int how many files were deleted
     */
    public function sweepOrphans(Carbon $now): int
    {
        $directory = rtrim((string) config('plaid-integration.statements_path'), '/');
        if (!is_dir($directory)) {
            return 0;
        }

        $cutoff = $now->copy()->subMinutes((int) config('plaid-integration.statements_orphan_minutes', 30))->getTimestamp();
        $candidates = [];
        foreach (scandir($directory) ?: [] as $name) {
            if (preg_match(self::NAME, $name) !== 1) {
                continue;
            }
            $path = $directory.'/'.$name;
            $modified = is_file($path) && !is_link($path) ? filemtime($path) : false;
            if ($modified !== false && $modified < $cutoff) {
                $candidates[] = $name;
            }
        }

        $deleted = 0;
        foreach (array_chunk($candidates, 500) as $names) {
            $named = DB::table('plaid_statement_downloads')->whereIn('file_name', $names)->pluck('file_name')->all();
            $orphans = array_values(array_diff($names, $named));
            $this->delete($orphans);
            $deleted += count($orphans);
        }

        return $deleted;
    }

    /** @return resource|null */
    private function open(string $name)
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $path = $this->path($name);
        if (!is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'rb');

        return $handle === false ? null : $handle;
    }
}
