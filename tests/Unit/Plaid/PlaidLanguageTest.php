<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Plaid\PlaidLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The language of the sign-in flow, chosen from the browser's Accept-Language.
 */
class PlaidLanguageTest extends TestCase
{
    private const AGREED = ['da', 'nl', 'en', 'et', 'fr', 'de', 'ht', 'hi', 'it', 'lv', 'lt', 'nb', 'pl', 'pt', 'ro', 'es', 'sv', 'vi'];

    #[Test]
    public function the_lists_and_limits_are_exactly_the_agreed_values(): void
    {
        $this->assertSame(self::AGREED, PlaidLanguage::SUPPORTED);
        $this->assertSame('en', PlaidLanguage::FALLBACK);
        $this->assertSame(['no' => 'nb'], PlaidLanguage::ALIASES);
        $this->assertSame(1024, PlaidLanguage::MAX_HEADER_BYTES);
        $this->assertSame(32, PlaidLanguage::MAX_ENTRIES);
    }

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function headers(): array
    {
        return [
            'null'                       => [null, 'en'],
            'empty'                      => ['', 'en'],
            'fr'                         => ['fr', 'fr'],
            'fr-CA'                      => ['fr-CA', 'fr'],
            'fr_CA'                      => ['fr_CA', 'fr'],
            'FR-ca'                      => ['FR-ca', 'fr'],
            'es-MX'                      => ['es-MX', 'es'],
            'de-AT with q'               => ['de-AT,de;q=0.9', 'de'],
            'first supported'            => ['ja,fr;q=0.8', 'fr'],
            'unsupported only'           => ['ja', 'en'],
            'no is nb'                   => ['no', 'nb'],
            'nb-NO'                      => ['nb-NO', 'nb'],
            'nn has no alias'            => ['nn', 'en'],
            'symfony default'            => ['en-us,en;q=0.5', 'en'],
            'q order'                    => ['fr;q=0.5,de;q=0.9', 'de'],
            'ties keep header order'     => ['it;q=0.8,fr;q=0.8', 'it'],
            'q=0 skipped'                => ['fr;q=0,de', 'de'],
            'star skipped'               => ['*,fr;q=0.1', 'fr'],
            'star alone'                 => ['*', 'en'],
            'space in tag'               => ['f r,de;q=0.2', 'de'],
            'trailing hyphen'            => ['fr-,de;q=0.2', 'de'],
            'digits only'                => ['123,de;q=0.2', 'de'],
            'tag too long'               => ['toolongtag9,de;q=0.2', 'de'],
            'garbage after semicolon'    => ['fr;garbage,de;q=0.2', 'de'],
            'q above 1'                  => ['fr;q=1.5,de;q=0.2', 'de'],
            'q not a number'             => ['fr;q=abc,de;q=0.2', 'de'],
            'q with four decimals'       => ['fr;q=0.1234,de;q=0.2', 'de'],
        ];
    }

    #[DataProvider('headers')]
    #[Test]
    public function the_first_supported_language_by_preference_wins(?string $header, string $expected): void
    {
        $chosen = PlaidLanguage::choose($header);

        $this->assertSame($expected, $chosen);
        $this->assertContains($chosen, self::AGREED);
    }

    #[Test]
    public function a_header_over_1024_bytes_is_ignored_even_when_it_starts_with_a_supported_language(): void
    {
        $header = 'fr,'.str_repeat('x', 1025 - 3);
        $this->assertSame(1025, strlen($header));

        $this->assertSame('en', PlaidLanguage::choose($header));
    }

    #[Test]
    public function a_header_of_exactly_1024_bytes_is_still_read(): void
    {
        $header = 'fr;q=1,'.str_repeat('x', 1024 - 7);
        $this->assertSame(1024, strlen($header));

        $this->assertSame('fr', PlaidLanguage::choose($header));
    }

    #[Test]
    public function only_the_first_32_entries_are_considered(): void
    {
        $entries = array_fill(0, 32, 'ja');
        $this->assertSame('en', PlaidLanguage::choose(implode(',', [...$entries, 'fr'])), 'the 33rd entry is never read');
        $this->assertSame('fr', PlaidLanguage::choose(implode(',', [...array_fill(0, 31, 'ja'), 'fr'])), 'the 32nd is');
    }

    #[Test]
    public function invalid_utf8_gives_english(): void
    {
        $this->assertSame('en', PlaidLanguage::choose("fr,\xB1\x31"));
        $this->assertSame('en', PlaidLanguage::choose("\xFF\xFE"));
    }

    #[Test]
    public function the_header_text_never_appears_in_the_result_except_as_a_supported_code(): void
    {
        foreach (["<script>alert(1)</script>", "fr\r\nX-Injected: 1", 'xx-yy;q=0.9', str_repeat('a', 2000)] as $hostile) {
            $chosen = PlaidLanguage::choose($hostile);
            $this->assertContains($chosen, self::AGREED);
            $this->assertSame(2, strlen($chosen));
        }
    }
}
