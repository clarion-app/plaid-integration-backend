<?php

namespace Tests\Support;

/**
 * Recording stand-in for the MultiChain service, adapted from
 * life-log-backend's tests/Support/RecordingMultiChain.php.
 *
 * Unlike life-log's, it also keeps the decoded entry ({tableName, tableData})
 * each publish carried, so a test can search payloads for secrets.
 */
class RecordingMultiChain
{
    /** @var list<array{stream: string, key: string, entry: array|null, raw: string}> */
    public array $published = [];

    public function publish($stream, $key, $value)
    {
        $json = @hex2bin((string) $value);
        $entry = $json === false ? null : json_decode($json, true);

        $this->published[] = [
            'stream' => (string) $stream,
            'key'    => (string) $key,
            'entry'  => is_array($entry) ? $entry : null,
            'raw'    => $json === false ? (string) $value : $json,
        ];

        return 'test-txid';
    }

    /** @return list<string> the streams published to, in order */
    public function streams(): array
    {
        return array_map(fn (array $p) => $p['stream'], $this->published);
    }

    /** @return list<array> the published payloads for one stream */
    public function payloadsFor(string $stream): array
    {
        return array_values(array_map(
            fn (array $p) => $p['entry'],
            array_filter($this->published, fn (array $p) => $p['stream'] === $stream)
        ));
    }

    /** Every published payload, JSON-encoded, for substring searches. */
    public function allPayloadText(): string
    {
        return implode("\n", array_map(fn (array $p) => $p['raw'], $this->published));
    }

    public function reset(): void
    {
        $this->published = [];
    }

    /**
     * Returns a hit so createStream() takes the already-exists path.
     */
    public function liststreams($stream)
    {
        return [['name' => $stream]];
    }

    public function __call($method, $arguments)
    {
        return null;
    }
}
