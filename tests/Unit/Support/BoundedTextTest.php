<?php

namespace Tests\Unit\Support;

use ClarionApp\PlaidIntegration\Support\BoundedText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * T010 — the single multibyte-safe cut every Plaid-supplied string goes
 * through before it is written (FR-033, research R7).
 */
class BoundedTextTest extends TestCase
{
    #[Test]
    public function a_value_within_the_bound_is_unchanged(): void
    {
        $this->assertSame('x', BoundedText::cut('x', 5));
        $this->assertSame('exact', BoundedText::cut('exact', 5));
    }

    #[Test]
    public function an_over_long_ascii_value_is_cut_to_the_bound(): void
    {
        $value = str_repeat('a', 600);

        $cut = BoundedText::cut($value, 512);

        $this->assertSame(512, mb_strlen($cut));
        $this->assertSame(str_repeat('a', 512), $cut);
    }

    #[Test]
    public function a_multibyte_value_is_cut_by_characters_without_splitting_a_code_point(): void
    {
        // 4-byte emoji and 3-byte CJK: a byte cut at 255 would land mid-character.
        $value = str_repeat('☕🍩咖啡', 200); // 800 characters, far more bytes

        $cut = BoundedText::cut($value, 255);

        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'), 'the cut split a code point');
        $this->assertSame(255, mb_strlen($cut));
        $this->assertSame(mb_substr($value, 0, 255), $cut);
    }

    #[Test]
    public function null_stays_null(): void
    {
        $this->assertNull(BoundedText::cut(null, 10));
    }

    #[DataProvider('values')]
    #[Test]
    public function the_result_is_never_longer_than_the_bound_in_characters(string $value, int $bound): void
    {
        $cut = BoundedText::cut($value, $bound);

        $this->assertLessThanOrEqual($bound, mb_strlen($cut));
        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'));
        $this->assertStringStartsWith($cut, $value);
    }

    public static function values(): array
    {
        return [
            'ascii 600 → 512'      => [str_repeat('b', 600), 512],
            'merchant 300 → 255'   => [str_repeat('M', 300), 255],
            'emoji 130 → 128'      => [str_repeat('🍩', 130), 128],
            'accented 20 → 16'     => [str_repeat('é', 20), 16],
            'mixed 1000 → 64'      => [str_repeat('Café ☕ 東京 ', 100), 64],
        ];
    }
}
