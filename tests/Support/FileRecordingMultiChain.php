<?php

namespace Tests\Support;

/**
 * A MultiChain stand-in whose publishes survive forked processes: every
 * publish appends one JSON line (time, stream, decoded entry) to a shared
 * file under an exclusive lock, so the order of lines is the order in which
 * the processes published.
 */
class FileRecordingMultiChain extends RecordingMultiChain
{
    public function __construct(private readonly string $path)
    {
    }

    public function publish($stream, $key, $value)
    {
        $json = @hex2bin((string) $value);
        $entry = $json === false ? null : json_decode($json, true);

        file_put_contents($this->path, json_encode([
            'at'     => microtime(true),
            'stream' => (string) $stream,
            'entry'  => is_array($entry) ? $entry : null,
        ])."\n", FILE_APPEND | LOCK_EX);

        return parent::publish($stream, $key, $value);
    }

    /** @return list<array{at: float, stream: string, entry: ?array}> every publish by every process, in order */
    public function allPublishes(): array
    {
        clearstatcache(true, $this->path);
        $lines = is_file($this->path) ? file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(fn (string $line) => json_decode($line, true), $lines ?: []);
    }
}
