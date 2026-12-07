<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The installation's country setting, read in one place: what is offered, what
 * is refused, how a link's own countries are stored and read back.
 */
class PlaidCountriesTest extends TestCase
{
    private const SUPPORTED = ['US', 'GB', 'ES', 'NL', 'FR', 'IE', 'CA', 'DE', 'IT', 'PL', 'DK', 'NO', 'SE', 'EE', 'LT', 'LV', 'PT', 'BE', 'AT', 'FI'];

    private function setting(mixed $value): void
    {
        config(['plaid-integration.country_codes' => $value]);
    }

    private function link(?string $stored): PlaidItem
    {
        $item = new PlaidItem();
        $item->setRawAttributes(['country_codes' => $stored]);

        return $item;
    }

    #[Test]
    public function the_lists_and_limits_are_exactly_the_agreed_values(): void
    {
        $this->assertSame(self::SUPPORTED, PlaidCountries::SUPPORTED);
        $this->assertSame(['US'], PlaidCountries::DEFAULT);
        $this->assertSame(64, PlaidCountries::MAX_TOKENS);
    }

    /** @return array<string, array{0: mixed, 1: list<string>}> */
    public static function validSettings(): array
    {
        return [
            'one lower-case code'     => ['us', ['US']],
            'comma list'              => ['US,GB', ['US', 'GB']],
            'space list'              => ['US GB', ['US', 'GB']],
            'mixed whitespace'        => [" us ,\tgb\n", ['US', 'GB']],
            'array'                   => [['us', 'GB'], ['US', 'GB']],
            'trailing comma'          => ['US,GB,', ['US', 'GB']],
            'doubled comma'           => ['US,,GB', ['US', 'GB']],
            'padded commas'           => [' US , gb ', ['US', 'GB']],
            'empty array entry'       => [['US', '', 'GB'], ['US', 'GB']],
            'repeats keep first'      => ['GB,US,gb', ['GB', 'US']],
            'exactly 64 tokens'       => [str_repeat('US,', 64), ['US']],
        ];
    }

    #[DataProvider('validSettings')]
    #[Test]
    public function a_setting_of_known_codes_is_valid_and_nothing_is_invalid(mixed $setting, array $expected): void
    {
        $this->setting($setting);

        $configured = PlaidCountries::configured();

        $this->assertSame($expected, $configured['valid']);
        $this->assertSame([], $configured['invalid']);
        $this->assertSame($expected, PlaidCountries::offered());
        $this->assertNull(PlaidCountries::newLinkRefusal());
    }

    /** @return array<string, array{0: mixed}> */
    public static function blankSettings(): array
    {
        return [
            'null'          => [null],
            'empty string'  => [''],
            'only commas'   => ['  , ,'],
            'empty array'   => [[]],
        ];
    }

    #[DataProvider('blankSettings')]
    #[Test]
    public function a_blank_setting_means_the_default_and_is_not_invalid(mixed $setting): void
    {
        $this->setting($setting);

        $this->assertSame(['valid' => ['US'], 'invalid' => []], PlaidCountries::configured());
        $this->assertSame(['US'], PlaidCountries::offered());
        $this->assertNull(PlaidCountries::newLinkRefusal());
    }

    #[Test]
    public function a_missing_key_means_the_default(): void
    {
        $all = config('plaid-integration');
        unset($all['country_codes']);
        config()->set('plaid-integration', $all);
        $this->assertArrayNotHasKey('country_codes', config('plaid-integration'));

        $this->assertSame(['valid' => ['US'], 'invalid' => []], PlaidCountries::configured());
    }

    /** @return array<string, array{0: mixed, 1: list<string>, 2: list<string>}> */
    public static function partlyInvalidSettings(): array
    {
        return [
            'unknown code'            => ['US,XX', ['US'], ['XX']],
            'three letters'           => ['USA', [], ['USA']],
            'integer entry'           => [['US', 1], ['US'], [1]],
            'null entry'              => [['US', null], ['US'], [null]],
            'nested array entry'      => [['US', ['US']], ['US'], [['US']]],
        ];
    }

    #[DataProvider('partlyInvalidSettings')]
    #[Test]
    public function unknown_codes_and_non_string_entries_are_invalid_and_never_offered(mixed $setting, array $valid, array $invalid): void
    {
        $this->setting($setting);

        $configured = PlaidCountries::configured();

        $this->assertSame($valid, $configured['valid']);
        $this->assertNotSame([], $configured['invalid'], 'something is reported invalid');
        $this->assertCount(count($invalid), $configured['invalid']);
        $this->assertSame($valid, PlaidCountries::offered());
        $this->assertSame(ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE, PlaidCountries::newLinkRefusal());
    }

    #[Test]
    public function an_unknown_code_is_reported_normalised(): void
    {
        $this->setting('us, xx');

        $this->assertSame(['XX'], PlaidCountries::configured()['invalid']);
    }

    #[Test]
    public function more_than_sixty_four_tokens_make_the_whole_setting_invalid(): void
    {
        $this->setting(str_repeat('US,', 65));

        $configured = PlaidCountries::configured();

        $this->assertSame([], $configured['valid']);
        $this->assertNotSame([], $configured['invalid']);
        $this->assertSame([], PlaidCountries::offered());
        $this->assertSame(ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE, PlaidCountries::newLinkRefusal());
    }

    #[Test]
    public function the_array_form_is_bounded_in_the_same_way(): void
    {
        $this->setting(array_fill(0, 65, 'US'));

        $this->assertSame([], PlaidCountries::configured()['valid']);
        $this->assertNotSame([], PlaidCountries::configured()['invalid']);
    }

    #[Test]
    public function an_all_invalid_setting_offers_nothing_and_is_refused(): void
    {
        $this->setting('XX,YY');

        $configured = PlaidCountries::configured();

        $this->assertSame([], $configured['valid']);
        $this->assertNotSame([], $configured['invalid']);
        $this->assertSame([], PlaidCountries::offered());
        $this->assertSame(ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE, PlaidCountries::newLinkRefusal());
    }

    #[Test]
    public function whenever_nothing_is_offered_a_new_link_is_refused_and_no_return_value_shows_the_invalid_tokens(): void
    {
        foreach (['XX', 'XX,YY', 'USA', str_repeat('QQ,', 70), 'GB,ZZ'] as $setting) {
            $this->setting($setting);

            if (PlaidCountries::offered() === []) {
                $this->assertNotNull(PlaidCountries::newLinkRefusal(), "'{$setting}' offers nothing, so it must be refused");
            }
            $shown = json_encode([PlaidCountries::offered(), PlaidCountries::forExistingLink($this->link('GB')), PlaidCountries::newLinkRefusal()]);
            foreach (['XX', 'YY', 'USA', 'QQ', 'ZZ'] as $bad) {
                $this->assertStringNotContainsString($bad, (string) $shown, "'{$bad}' must not appear in a return value");
            }
        }
    }

    #[Test]
    public function encode_joins_with_commas_and_gives_null_for_nothing(): void
    {
        $this->assertSame('US,GB', PlaidCountries::encode(['US', 'GB']));
        $this->assertNull(PlaidCountries::encode([]));
        $this->assertSame(59, strlen((string) PlaidCountries::encode(self::SUPPORTED)));
    }

    #[Test]
    public function decode_normalises_and_keeps_only_supported_codes(): void
    {
        $this->assertSame(['US', 'GB'], PlaidCountries::decode('US,GB'));
        $this->assertSame([], PlaidCountries::decode(null));
        $this->assertSame([], PlaidCountries::decode(''));
        $this->assertSame(['US', 'GB'], PlaidCountries::decode('us, xx ,GB'));
    }

    /** @return array<string, array{0: mixed, 1: ?string, 2: list<string>}> */
    public static function ruleTable(): array
    {
        return [
            'US, NULL'                          => ['US', null, ['US']],
            'US, US'                            => ['US', 'US', ['US']],
            'US,GB, US,GB'                      => ['US,GB', 'US,GB', ['US', 'GB']],
            'US,GB, US'                         => ['US,GB', 'US', ['US']],
            'US, US,GB (narrowed keeps GB)'     => ['US', 'US,GB', ['US', 'GB']],
            'GB, US,GB'                         => ['GB', 'US,GB', ['US', 'GB']],
            'CA, NULL'                          => ['CA', null, ['US']],
            'CA, US,GB'                         => ['CA', 'US,GB', ['US', 'GB']],
            'CA,US, GB'                         => ['CA,US', 'GB', ['GB']],
            'all invalid, GB'                   => ['XX,YY', 'GB', ['GB']],
            'empty, NULL'                       => ['', null, ['US']],
            'US, garbage'                       => ['US', 'xx', ['US']],
            'US, gb,xx,us (stored order)'       => ['US', 'gb,xx,us', ['GB', 'US']],
        ];
    }

    #[DataProvider('ruleTable')]
    #[Test]
    public function an_existing_link_sends_its_own_countries_whatever_the_setting(mixed $setting, ?string $stored, array $expected): void
    {
        $this->setting($setting);

        $result = PlaidCountries::forExistingLink($this->link($stored));

        $this->assertSame($expected, $result);
        $this->assertNotSame([], $result);
        $this->assertSame(array_values(array_unique($result)), $result, 'no repeats');
        $this->assertSame([], array_diff($result, self::SUPPORTED), 'every entry is supported');
    }

    #[Test]
    public function the_result_for_one_link_is_the_same_under_every_setting(): void
    {
        $results = [];
        foreach (['US', 'US,GB', 'GB', 'CA', 'XX', '', 'DE,FR,IT'] as $setting) {
            $this->setting($setting);
            $results[] = PlaidCountries::forExistingLink($this->link('US,GB'));
        }

        $this->assertSame(['US', 'GB'], $results[0]);
        $this->assertCount(1, array_unique(array_map('json_encode', $results)));
    }
}
