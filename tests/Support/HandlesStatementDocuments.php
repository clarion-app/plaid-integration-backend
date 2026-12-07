<?php

namespace Tests\Support;

use ClarionApp\PlaidIntegration\Statements\StatementSink;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use GuzzleHttp\Psr7\Response;

/**
 * What the document tests share: a store and a sink from the container, a way
 * to push bytes through a sink in chosen pieces, the files the store holds, and
 * the proof that no plaintext ever reached a disk outside the statements
 * directory's encrypted files.
 *
 * Document bytes are made here only in memory. A test never writes them to a
 * file; the only files with document content are the encrypted ones the store
 * itself writes under the test's own temporary statements_path.
 */
trait HandlesStatementDocuments
{
    protected function statementStore(): StatementStore
    {
        return $this->app->make(StatementStore::class);
    }

    /** A sink writing `{store}/{attemptId}.cps` for $statementId (what the job does before the call). */
    protected function newSink(string $attemptId = '11111111-1111-4111-8111-111111111111', string $statementId = '22222222-2222-4222-8222-222222222222'): StatementSink
    {
        return $this->statementStore()->sink($attemptId, $statementId);
    }

    /** The headers of a successful document answer: a 200 with the length it will send. */
    protected function documentHeaders(?int $contentLength, int $status = 200): Response
    {
        return new Response($status, $contentLength === null ? [] : ['Content-Length' => (string) $contentLength]);
    }

    /**
     * Push $bytes through $sink the way a transfer would: begin() with the
     * headers, then write() in pieces of $step bytes, stopping when a write
     * takes less than it was given (the transfer would be aborted), then
     * finish() when nothing refused it.
     *
     * @return array{returns: list<int>, refusedAt: ?int} the value of each write, and the index of the first write that took less than it was given
     */
    protected function feedSink(StatementSink $sink, string $bytes, int $step = 65536, ?int $contentLength = null, bool $declareLength = true): array
    {
        $sink->begin($this->documentHeaders($declareLength ? ($contentLength ?? strlen($bytes)) : null));

        $returns = [];
        $refusedAt = null;
        $length = strlen($bytes);
        for ($offset = 0, $index = 0; $offset < $length; $offset += $step, $index++) {
            $piece = substr($bytes, $offset, $step);
            $took = $sink->write($piece);
            $returns[] = $took;
            if ($took !== strlen($piece)) {
                $refusedAt = $index;
                break;
            }
        }

        if ($refusedAt === null && $sink->verdict() === null) {
            $sink->finish();
        }

        return ['returns' => $returns, 'refusedAt' => $refusedAt];
    }

    /** @return list<string> the `.cps` file names in this test's statements directory (empty when it does not exist yet) */
    protected function storedFileNames(): array
    {
        $root = (string) config('plaid-integration.statements_path');
        $this->assertNotSame('', $root, 'premise: statements_path is set');
        if (!is_dir($root)) {
            return [];
        }

        $names = array_values(array_filter(scandir($root) ?: [], fn (string $name) => $name !== '.' && $name !== '..'));
        sort($names);

        return $names;
    }

    /**
     * The files whose bytes hold any of $needles, searched in this test's
     * statements directory (all of it) and in the system temporary directory
     * (two levels, files changed in the last ten minutes, up to 64 MiB, the
     * stand-in servers' own control files left out because they are the fake
     * Plaid's, not Clarion's).
     *
     * @param list<string> $needles
     * @param list<string> $storeOnlyNeedles looked for in the statements directory only
     * @return list<string>
     */
    protected function filesHolding(array $needles, array $storeOnlyNeedles = []): array
    {
        $found = [];
        $root = (string) config('plaid-integration.statements_path');

        $scan = function (string $path, array $words) use (&$found): void {
            $size = @filesize($path);
            if ($size === false || $size > 64 * 1024 * 1024 || !is_readable($path)) {
                return;
            }
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                return;
            }
            $tail = '';
            $hit = false;
            while (!$hit && !feof($handle)) {
                $window = $tail.(string) fread($handle, 1024 * 1024);
                foreach ($words as $word) {
                    $hit = $hit || str_contains($window, $word);
                }
                $tail = substr($window, -64);
            }
            fclose($handle);
            if ($hit) {
                $found[$path] = true;
            }
        };

        if ($root !== '' && is_dir($root)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $scan($file->getPathname(), array_merge($needles, $storeOnlyNeedles));
                }
            }
        }

        $temp = rtrim(sys_get_temp_dir(), '/');
        $recent = time() - 600;
        foreach (@scandir($temp) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, 'plaid-standin-')) {
                continue;
            }
            $path = $temp.'/'.$entry;
            if (is_link($path)) {
                continue;
            }
            if (is_file($path) && (int) @filemtime($path) >= $recent) {
                $scan($path, $needles);
            } elseif (is_dir($path) && !str_starts_with($path, $root.'/') && $path !== $root && (int) @filemtime($path) >= $recent) {
                foreach (@scandir($path) ?: [] as $inner) {
                    $innerPath = $path.'/'.$inner;
                    if ($inner !== '.' && $inner !== '..' && is_file($innerPath) && !is_link($innerPath) && (int) @filemtime($innerPath) >= $recent) {
                        $scan($innerPath, $needles);
                    }
                }
            }
        }

        return array_keys($found);
    }

    /** @param list<string> $markers */
    protected function assertNoPlaintextOnDisk(array $markers, string $when): void
    {
        $this->assertSame([], $this->filesHolding($markers, ['%PDF']), "no file holds document plaintext ({$when})");
    }
}
