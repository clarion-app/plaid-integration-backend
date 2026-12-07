<?php

namespace Tests\Unit\Statements;

use ClarionApp\PlaidIntegration\Statements\DocumentCipher;
use ClarionApp\PlaidIntegration\Statements\DocumentCipherException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The file format and key handling of encrypted statement documents (research
 * R6, G20, D21). The format is read back here with libsodium and HKDF directly,
 * so a cipher that only agrees with itself is caught.
 */
class DocumentCipherTest extends TestCase
{
    private const INFO = 'clarion:plaid-integration:statements:v1';
    private const STATEMENT = '33333333-3333-4333-8333-333333333333';
    private const OTHER_STATEMENT = '44444444-4444-4444-8444-444444444444';
    private const CHUNK = 65536;

    private string $rawKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rawKey = random_bytes(32);
        $this->useKeys($this->rawKey);
    }

    private function cipher(): DocumentCipher
    {
        return $this->app->make(DocumentCipher::class);
    }

    /** @param list<string> $previous raw keys */
    private function useKeys(string $current, array $previous = []): void
    {
        config([
            'app.key'           => 'base64:'.base64_encode($current),
            'app.previous_keys' => array_map(fn (string $key) => 'base64:'.base64_encode($key), $previous),
        ]);
    }

    /**
     * Read a file back the way the format says, with no help from the cipher.
     *
     * @return array{magic: string, keyId: string, salt: string, header: string, chunks: list<array{plain: string, tag: int, cipherLength: int}>, rest: string}
     */
    private function parse(string $file, string $rawKey, string $statementId): array
    {
        $this->assertGreaterThanOrEqual(68, strlen($file), 'a file is at least its 68-byte prefix');
        $magic = substr($file, 0, 4);
        $keyId = substr($file, 4, 8);
        $salt = substr($file, 12, 32);
        $header = substr($file, 44, 24);

        $key = hash_hkdf('sha256', $rawKey, 32, self::INFO, $salt);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);

        $chunks = [];
        $offset = 68;
        while ($offset < strlen($file)) {
            $this->assertGreaterThanOrEqual($offset + 4, strlen($file), 'a chunk starts with its 4-byte length');
            $length = unpack('N', substr($file, $offset, 4))[1];
            $offset += 4;
            $cipherText = substr($file, $offset, $length);
            $this->assertSame($length, strlen($cipherText), 'a chunk is as long as it says');
            $offset += $length;

            $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipherText, $statementId);
            $this->assertNotFalse($pulled, 'every chunk authenticates under the derived key with the statement id as additional data');
            $chunks[] = ['plain' => $pulled[0], 'tag' => $pulled[1], 'cipherLength' => $length];
        }

        return ['magic' => $magic, 'keyId' => $keyId, 'salt' => $salt, 'header' => $header, 'chunks' => $chunks, 'rest' => ''];
    }

    private function assertRefused(callable $attempt, string $why): void
    {
        try {
            $attempt();
        } catch (DocumentCipherException) {
            $this->addToAssertionCount(1);

            return;
        } catch (\Throwable $e) {
            $this->fail("{$why}: expected the cipher's own exception, got ".get_class($e).': '.$e->getMessage());
        }

        $this->fail("{$why}: the file was accepted");
    }

    /** @return array<string, array{0: int}> */
    public static function sizes(): array
    {
        return [
            '0 bytes'                   => [0],
            '1 byte'                    => [1],
            '65,536 bytes'              => [65536],
            '65,537 bytes'              => [65537],
            '3 x 65,536 + 5 bytes'      => [3 * 65536 + 5],
        ];
    }

    #[DataProvider('sizes')]
    #[Test]
    public function a_file_has_the_documented_layout_and_round_trips(int $size): void
    {
        $plain = $size === 0 ? '' : random_bytes($size);

        $file = $this->cipher()->encrypt($plain, self::STATEMENT);
        $read = $this->parse($file, $this->rawKey, self::STATEMENT);

        $this->assertSame('CPS1', $read['magic']);
        $this->assertSame(substr(hash('sha256', $this->rawKey, true), 0, 8), $read['keyId'], 'the key id is the first 8 bytes of the SHA-256 of the raw key');
        $this->assertSame(32, strlen($read['salt']));
        $this->assertSame(24, strlen($read['header']));
        $this->assertNotSame(str_repeat("\0", 32), $read['salt'], 'the salt is random');

        $this->assertNotSame([], $read['chunks'], 'even an empty document ends with a final chunk');
        $minimum = (int) ceil($size / self::CHUNK);
        $this->assertGreaterThanOrEqual($minimum, count($read['chunks']));
        $this->assertLessThanOrEqual($minimum + 1, count($read['chunks']), 'at most one extra chunk, for the final tag');

        $joined = '';
        foreach ($read['chunks'] as $i => $chunk) {
            $this->assertLessThanOrEqual(self::CHUNK, strlen($chunk['plain']), "chunk {$i} holds at most 65,536 plaintext bytes");
            $this->assertSame(strlen($chunk['plain']) + 17, $chunk['cipherLength'], "chunk {$i} is its plaintext plus 17 bytes");
            $isLast = $i === count($read['chunks']) - 1;
            $this->assertSame(
                $isLast ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
                $chunk['tag'],
                $isLast ? 'the last chunk carries the final tag' : "chunk {$i} is not final",
            );
            $joined .= $chunk['plain'];
        }
        $this->assertSame($plain, $joined, 'the independent reader recovers the plaintext');

        $this->assertSame($plain, $this->cipher()->decrypt($file, self::STATEMENT), 'and so does the cipher');
        $this->assertFalse(str_contains($file, substr($plain, 0, 32)) && $size >= 32, 'the plaintext is not in the file');
    }

    #[Test]
    public function two_encryptions_of_the_same_bytes_differ_and_each_key_comes_from_its_own_salt(): void
    {
        $plain = random_bytes(5000);

        $a = $this->cipher()->encrypt($plain, self::STATEMENT);
        $b = $this->cipher()->encrypt($plain, self::STATEMENT);

        $this->assertNotSame($a, $b);
        $this->assertNotSame(substr($a, 12, 32), substr($b, 12, 32), 'a new salt for every file');
        $this->assertSame($plain, $this->cipher()->decrypt($a, self::STATEMENT));
        $this->assertSame($plain, $this->cipher()->decrypt($b, self::STATEMENT));

        $keyA = hash_hkdf('sha256', $this->rawKey, 32, self::INFO, substr($a, 12, 32));
        $keyB = hash_hkdf('sha256', $this->rawKey, 32, self::INFO, substr($b, 12, 32));
        $this->assertNotSame($keyA, $keyB, 'two different salts give different keys');

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($a, 44, 24), $keyB);
        $firstLength = unpack('N', substr($a, 68, 4))[1];
        $this->assertFalse(
            sodium_crypto_secretstream_xchacha20poly1305_pull($state, substr($a, 72, $firstLength), self::STATEMENT),
            "file A does not open under file B's key",
        );
    }

    /** @return array<string, array{0: string}> */
    public static function damage(): array
    {
        return [
            'another key'                       => ['another_key'],
            'another statement id'              => ['another_statement'],
            'a flipped byte in the first chunk' => ['flip_first_chunk'],
            'a flipped byte in the last chunk'  => ['flip_last_chunk'],
            'a flipped byte in the salt'        => ['flip_salt'],
            'a flipped byte in the stream header' => ['flip_header'],
            'a flipped byte in a length prefix' => ['flip_length'],
            'a flipped byte in the key id'      => ['flip_key_id'],
            'a wrong magic'                     => ['magic'],
            'the last chunk removed'            => ['drop_last'],
            'a duplicated chunk'                => ['duplicate'],
            'two chunks swapped'                => ['reorder'],
            'a truncated header (10 bytes)'     => ['truncate_10'],
            'a truncated header (40 bytes)'     => ['truncate_40'],
            'a truncated header (67 bytes)'     => ['truncate_67'],
            'a file cut inside a chunk'         => ['cut_inside_chunk'],
            'an empty file'                     => ['empty'],
        ];
    }

    /** @return list<string> the chunks of $file, each with its length prefix */
    private function framedChunks(string $file): array
    {
        $chunks = [];
        $offset = 68;
        while ($offset < strlen($file)) {
            $length = unpack('N', substr($file, $offset, 4))[1];
            $chunks[] = substr($file, $offset, 4 + $length);
            $offset += 4 + $length;
        }

        return $chunks;
    }

    private function flip(string $file, int $position): string
    {
        $file[$position] = chr(ord($file[$position]) ^ 0x01);

        return $file;
    }

    #[DataProvider('damage')]
    #[Test]
    public function a_file_that_is_not_exactly_what_was_written_is_refused_with_the_ciphers_own_exception(string $damage): void
    {
        $plain = random_bytes(3 * self::CHUNK + 5);
        $file = $this->cipher()->encrypt($plain, self::STATEMENT);
        $this->assertSame($plain, $this->cipher()->decrypt($file, self::STATEMENT), 'premise: the undamaged file decrypts');
        $chunks = $this->framedChunks($file);
        $this->assertGreaterThanOrEqual(4, count($chunks), 'premise: the file has several chunks');
        $prefix = substr($file, 0, 68);

        $statementId = self::STATEMENT;
        switch ($damage) {
            case 'another_key':
                $this->useKeys(random_bytes(32));
                break;
            case 'another_statement':
                $statementId = self::OTHER_STATEMENT;
                break;
            case 'flip_first_chunk':
                $file = $this->flip($file, 68 + 4 + 10);
                break;
            case 'flip_last_chunk':
                $file = $this->flip($file, strlen($file) - 3);
                break;
            case 'flip_salt':
                $file = $this->flip($file, 20);
                break;
            case 'flip_header':
                $file = $this->flip($file, 50);
                break;
            case 'flip_length':
                $file = $this->flip($file, 68 + 3);
                break;
            case 'flip_key_id':
                $file = $this->flip($file, 6);
                break;
            case 'magic':
                $file = 'CPS2'.substr($file, 4);
                break;
            case 'drop_last':
                $file = $prefix.implode('', array_slice($chunks, 0, -1));
                break;
            case 'duplicate':
                $file = $prefix.$chunks[0].$chunks[1].$chunks[1].implode('', array_slice($chunks, 2));
                break;
            case 'reorder':
                $swapped = $chunks;
                [$swapped[1], $swapped[2]] = [$swapped[2], $swapped[1]];
                $file = $prefix.implode('', $swapped);
                break;
            case 'truncate_10':
                $file = substr($file, 0, 10);
                break;
            case 'truncate_40':
                $file = substr($file, 0, 40);
                break;
            case 'truncate_67':
                $file = substr($file, 0, 67);
                break;
            case 'cut_inside_chunk':
                $file = substr($file, 0, 68 + strlen($chunks[0]) + 100);
                break;
            case 'empty':
                $file = '';
                break;
        }

        $this->assertRefused(fn () => $this->cipher()->decrypt($file, $statementId), $damage);
    }

    #[Test]
    public function reading_a_file_by_stream_yields_it_in_chunks_and_a_file_without_its_final_tag_never_completes(): void
    {
        $plain = random_bytes(2 * self::CHUNK + 100);
        $file = $this->cipher()->encrypt($plain, self::STATEMENT);

        $path = $this->tempFile($file);
        $handle = fopen($path, 'rb');
        $received = '';
        foreach ($this->cipher()->decryptStream($handle, self::STATEMENT) as $piece) {
            $this->assertLessThanOrEqual(self::CHUNK, strlen($piece));
            $received .= $piece;
        }
        fclose($handle);
        $this->assertSame($plain, $received);

        $chunks = $this->framedChunks($file);
        $cut = $this->tempFile(substr($file, 0, 68).implode('', array_slice($chunks, 0, -1)));
        $handle = fopen($cut, 'rb');
        $finished = false;
        $this->assertRefused(function () use ($handle, &$finished) {
            foreach ($this->cipher()->decryptStream($handle, self::STATEMENT) as $piece) {
                // pieces before the end may arrive; the end must not
            }
            $finished = true;
        }, 'a stream with no final chunk');
        $this->assertFalse($finished, 'the stream never ran to a normal end');
        fclose($handle);
    }

    #[Test]
    public function the_key_is_found_by_key_id_among_the_current_and_the_previous_keys(): void
    {
        $plain = random_bytes(1000);
        $old = $this->rawKey;
        $file = $this->cipher()->encrypt($plain, self::STATEMENT);

        $newer = random_bytes(32);
        $this->useKeys($newer, [random_bytes(32), $old]);
        $this->assertSame($plain, $this->cipher()->decrypt($file, self::STATEMENT), 'a file written under the old key decrypts after rotation');

        $fresh = $this->cipher()->encrypt($plain, self::STATEMENT);
        $this->assertSame(substr(hash('sha256', $newer, true), 0, 8), substr($fresh, 4, 8), 'new files are written under the current key');

        $this->useKeys($newer, [random_bytes(32)]);
        $this->assertRefused(fn () => $this->cipher()->decrypt($file, self::STATEMENT), 'a key id that matches no key');

        $this->useKeys($newer);
        $this->assertRefused(fn () => $this->cipher()->decrypt($file, self::STATEMENT), 'the old key is gone');
        $this->assertSame($plain, $this->cipher()->decrypt($fresh, self::STATEMENT), 'files under the current key still read');
    }

    #[Test]
    public function an_app_key_without_the_base64_prefix_is_used_as_it_is(): void
    {
        $raw = 'plain-application-key-of-32-byte';
        config(['app.key' => $raw, 'app.previous_keys' => []]);
        $plain = random_bytes(300);

        $file = $this->cipher()->encrypt($plain, self::STATEMENT);

        $this->assertSame(substr(hash('sha256', $raw, true), 0, 8), substr($file, 4, 8));
        $joined = implode('', array_column($this->parse($file, $raw, self::STATEMENT)['chunks'], 'plain'));
        $this->assertSame($plain, $joined, 'the key itself, as written, is what the stream key is derived from');
        $this->assertSame($plain, $this->cipher()->decrypt($file, self::STATEMENT));
    }

    private function tempFile(string $bytes): string
    {
        // Encrypted bytes only: nothing here is a document's plaintext.
        $path = tempnam(sys_get_temp_dir(), 'plaid-cipher-test-');
        file_put_contents($path, $bytes);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }
}
