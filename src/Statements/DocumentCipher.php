<?php

namespace ClarionApp\PlaidIntegration\Statements;

use Generator;

/**
 * Encrypts and decrypts statement documents with libsodium's secretstream.
 *
 * File layout: `CPS1` (4 bytes), key id (8 bytes: the first 8 bytes of the
 * SHA-256 of the raw key), salt (32 random bytes), secretstream header (24
 * bytes), then chunks: a 4-byte big-endian length and the ciphertext of at
 * most 65,536 plaintext bytes (plus 17 bytes), the last chunk tagged FINAL.
 * The key is derived from the application key and the salt with HKDF; every
 * chunk's additional data is the statement's id, so a file moved to another
 * statement's row does not decrypt. A file without its final tag never
 * decrypts. Keys are read at each call from `app.key` and
 * `app.previous_keys`, so a key rotation keeps documents readable.
 */
class DocumentCipher
{
    public const MAGIC = 'CPS1';

    public const INFO = 'clarion:plaid-integration:statements:v1';

    public const CHUNK = 65536;

    public const PREFIX_BYTES = 68;

    private const TAG_MESSAGE = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;

    private const TAG_FINAL = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;

    /** Bytes a chunk adds to its plaintext: the length field and the tag and MAC. */
    private const CHUNK_OVERHEAD = 21;

    /**
     * Begin a stream: the bytes that open the file and the push state.
     *
     * @return array{0: string, 1: string, 2: string} the file prefix, the state, the additional data
     */
    public function start(string $statementId): array
    {
        $raw = $this->keys()[0] ?? throw new DocumentCipherException('No application key is set.');
        $salt = random_bytes(32);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->derive($raw, $salt));

        return [self::MAGIC.$this->keyId($raw).$salt.$header, $state, $statementId];
    }

    /** One chunk: its length field and ciphertext. */
    public function chunk(array &$stream, string $plaintext, bool $final): string
    {
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push(
            $stream[1],
            $plaintext,
            $stream[2],
            $final ? self::TAG_FINAL : self::TAG_MESSAGE,
        );

        return pack('N', strlen($cipher)).$cipher;
    }

    /** The most a file can exceed its plaintext, for a document of at most $plaintextBytes. */
    public static function overhead(int $plaintextBytes): int
    {
        return self::PREFIX_BYTES + self::CHUNK_OVERHEAD * ((int) ceil($plaintextBytes / self::CHUNK) + 1);
    }

    public function encrypt(string $plaintext, string $statementId): string
    {
        $stream = $this->start($statementId);
        $out = $stream[0];
        $pieces = $plaintext === '' ? [''] : str_split($plaintext, self::CHUNK);
        $last = count($pieces) - 1;
        foreach ($pieces as $index => $piece) {
            $out .= $this->chunk($stream, $piece, $index === $last);
        }

        return $out;
    }

    /** @throws DocumentCipherException */
    public function decrypt(string $file, string $statementId): string
    {
        $handle = fopen('php://memory', 'w+b');
        fwrite($handle, $file);
        rewind($handle);

        try {
            $plaintext = '';
            foreach ($this->decryptStream($handle, $statementId) as $piece) {
                $plaintext .= $piece;
            }

            return $plaintext;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Yield the plaintext chunk by chunk. A bad chunk, a missing final tag or
     * anything after the final tag throws, so a caller that needs "all or
     * nothing" must check the whole file first (StatementStore does).
     *
     * @param  resource  $handle
     * @return Generator<int, string>
     *
     * @throws DocumentCipherException
     */
    public function decryptStream($handle, string $statementId): Generator
    {
        $prefix = $this->readExactly($handle, self::PREFIX_BYTES);
        if ($prefix === null || substr($prefix, 0, 4) !== self::MAGIC) {
            throw new DocumentCipherException('Not a statement file.');
        }

        $keyId = substr($prefix, 4, 8);
        $salt = substr($prefix, 12, 32);
        $header = substr($prefix, 44, 24);

        $key = null;
        foreach ($this->keys() as $raw) {
            if (hash_equals($this->keyId($raw), $keyId)) {
                $key = $this->derive($raw, $salt);
                break;
            }
        }
        if ($key === null) {
            throw new DocumentCipherException('No key matches this file.');
        }

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $final = false;

        while (true) {
            $length = fread($handle, 4);
            if ($length === '' || $length === false) {
                break;
            }
            if ($final) {
                throw new DocumentCipherException('Data after the final chunk.');
            }
            if (strlen($length) !== 4) {
                throw new DocumentCipherException('Truncated chunk length.');
            }

            $size = unpack('N', $length)[1];
            if ($size < 17 || $size > self::CHUNK + 17) {
                throw new DocumentCipherException('Bad chunk length.');
            }

            $cipher = $this->readExactly($handle, $size);
            if ($cipher === null) {
                throw new DocumentCipherException('Truncated chunk.');
            }

            $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $statementId);
            if ($opened === false) {
                throw new DocumentCipherException('A chunk does not authenticate.');
            }
            if ($opened[1] === self::TAG_FINAL) {
                $final = true;
            }

            yield $opened[0];
        }

        if (!$final) {
            throw new DocumentCipherException('The file has no final chunk.');
        }
    }

    /** @param resource $handle */
    private function readExactly($handle, int $length): ?string
    {
        $data = '';
        while (strlen($data) < $length) {
            $piece = fread($handle, $length - strlen($data));
            if ($piece === false || $piece === '') {
                return null;
            }
            $data .= $piece;
        }

        return $data;
    }

    private function derive(string $raw, string $salt): string
    {
        return hash_hkdf('sha256', $raw, 32, self::INFO, $salt);
    }

    private function keyId(string $raw): string
    {
        return substr(hash('sha256', $raw, true), 0, 8);
    }

    /** @return list<string> the raw keys, the current one first */
    private function keys(): array
    {
        $keys = [];
        foreach (array_merge([config('app.key')], (array) config('app.previous_keys', [])) as $key) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
            if (is_string($raw) && $raw !== '') {
                $keys[] = $raw;
            }
        }

        return $keys;
    }
}
