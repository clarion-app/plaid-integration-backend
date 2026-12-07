<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Plaid\LinkLocale;
use Illuminate\Http\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The countries and language one token is created with.
 */
class LinkLocaleTest extends TestCase
{
    private function request(?string $acceptLanguage): Request
    {
        // Request::create() adds Symfony's own header when none is given, so
        // the header is always passed explicitly.
        $request = Request::create('/link-token', 'POST', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => (string) $acceptLanguage]);
        if ($acceptLanguage === null) {
            $request->headers->remove('Accept-Language');
        }

        return $request;
    }

    private function link(?string $stored): PlaidItem
    {
        $item = new PlaidItem();
        $item->setRawAttributes(['country_codes' => $stored]);

        return $item;
    }

    /** @return array<string, array{0: array, 1: string}> */
    public static function refused(): array
    {
        return [
            'empty list'            => [[], 'en'],
            'unknown country'       => [['XX'], 'en'],
            'lower-case country'    => [['us'], 'en'],
            'repeated country'      => [['US', 'US'], 'en'],
            'unknown language'      => [['US'], 'xx'],
            'empty language'        => [['US'], ''],
            'upper-case language'   => [['US'], 'EN'],
        ];
    }

    #[DataProvider('refused')]
    #[Test]
    public function the_constructor_refuses_anything_outside_the_lists(array $countries, string $language): void
    {
        $this->expectException(InvalidArgumentException::class);

        new LinkLocale($countries, $language);
    }

    #[Test]
    public function a_valid_pair_is_kept_as_given(): void
    {
        $locale = new LinkLocale(['GB', 'US'], 'fr');

        $this->assertSame(['GB', 'US'], $locale->countryCodes);
        $this->assertSame('fr', $locale->language);
    }

    #[Test]
    public function a_new_link_takes_the_offered_countries_and_the_browsers_language(): void
    {
        config(['plaid-integration.country_codes' => 'US,GB']);

        $locale = LinkLocale::forNewLink($this->request('fr-CA'));

        $this->assertSame(['US', 'GB'], $locale->countryCodes);
        $this->assertSame('fr', $locale->language);
    }

    #[Test]
    public function a_request_with_no_header_gives_english(): void
    {
        config(['plaid-integration.country_codes' => 'US']);

        $this->assertSame('en', LinkLocale::forNewLink($this->request(null))->language);
        $this->assertFalse($this->request(null)->headers->has('Accept-Language'), 'the header is really absent');
        $this->assertSame('en', LinkLocale::forNewLink($this->request(''))->language);
    }

    #[Test]
    public function an_existing_link_takes_its_own_countries_and_the_browsers_language(): void
    {
        config(['plaid-integration.country_codes' => 'CA']);
        $unmarked = LinkLocale::forExistingLink($this->link(null), $this->request('de'));
        $this->assertSame(['US'], $unmarked->countryCodes, 'CA is offered, the link has none stored');
        $this->assertSame('de', $unmarked->language);

        config(['plaid-integration.country_codes' => 'US,GB']);
        $narrow = LinkLocale::forExistingLink($this->link('US'), $this->request('es-MX'));
        $this->assertSame(['US'], $narrow->countryCodes, 'the setting is never combined with the link');
        $this->assertSame('es', $narrow->language);
    }

    #[Test]
    public function english_keeps_the_countries_and_sets_en(): void
    {
        $locale = new LinkLocale(['US', 'GB'], 'fr');

        $english = $locale->english();

        $this->assertSame(['US', 'GB'], $english->countryCodes);
        $this->assertSame('en', $english->language);
        $this->assertSame('fr', $locale->language, 'the original is unchanged');
    }

    #[Test]
    public function only_exactly_us_is_the_default_set(): void
    {
        $this->assertTrue((new LinkLocale(['US'], 'en'))->isDefaultCountries());
        $this->assertTrue((new LinkLocale(['US'], 'fr'))->isDefaultCountries());
        $this->assertFalse((new LinkLocale(['GB'], 'en'))->isDefaultCountries());
        $this->assertFalse((new LinkLocale(['US', 'GB'], 'en'))->isDefaultCountries());
        $this->assertFalse((new LinkLocale(['GB', 'US'], 'en'))->isDefaultCountries());
    }
}
