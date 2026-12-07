<?php

namespace Tests\Feature\Countries;

use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DrivesCountryTokens;
use Tests\TestCase;

/**
 * The countries a new link's token asks Plaid for are the countries the
 * administrator offers, in the order of the first appearance of each code, and
 * the link made from that token stores them. Every request goes to the local
 * stand-in through the real Guzzle client; what is checked is the body Plaid
 * received.
 */
class NewLinkCountriesTest extends TestCase
{
    use DrivesCountryTokens;

    /** @return array<string, array{0: string|list<string>, 1: list<string>}> */
    public static function settings(): array
    {
        return [
            'a comma list'                      => ['US,GB', ['US', 'GB']],
            'a spaced string in another order'  => ['gb , us', ['GB', 'US']],
            'an array with a repeat and a case' => [['us', 'US', 'gb'], ['US', 'GB']],
            'an array of two'                   => [['US', 'GB'], ['US', 'GB']],
            'one other country'                 => ['gb', ['GB']],
        ];
    }

    #[DataProvider('settings')]
    #[Test]
    public function a_new_links_token_asks_for_the_offered_countries(string|array $setting, array $expected): void
    {
        config(['plaid-integration.country_codes' => $setting]);
        $owner = $this->ownerWithKeys();
        $this->tokenAnswers($this->okToken('link-sandbox-new-1'));

        $this->postToken($owner)->assertOk()->assertJsonPath('link_token', 'link-sandbox-new-1');

        $bodies = $this->tokenBodies();
        $this->assertCount(1, $bodies, 'one call');
        $this->assertSame($expected, $bodies[0]['country_codes'] ?? null);
        $this->assertSame(self::LEADING_KEYS, $this->leadingKeys($bodies[0]), 'the keys keep their order');
    }

    #[Test]
    public function every_call_of_one_click_carries_the_same_list_and_the_same_key_order(): void
    {
        config([
            'plaid-integration.country_codes'            => 'us, gb',
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
            'plaid-integration.statements_on_new_links'  => true,
        ]);
        $owner = $this->ownerWithKeys();
        // The refusal names no field, so it is read as a refusal for the plan and the ladder climbs.
        $this->tokenAnswers($this->refusal('INVALID_INPUT', 'INVALID_PRODUCT'), $this->refusal('INVALID_INPUT', 'INVALID_PRODUCT'), $this->okToken('link-sandbox-ladder'));

        $this->postToken($owner)->assertOk();

        $bodies = $this->tokenBodies();
        $this->assertGreaterThan(1, count($bodies), 'premise: the ladder made more than one call');
        foreach ($bodies as $n => $body) {
            $this->assertArrayHasKey('country_codes', $body, "call {$n}");
            $this->assertSame(['US', 'GB'], $body['country_codes'], "call {$n}: the same countries");
            $this->assertSame(self::LEADING_KEYS, $this->leadingKeys($body), "call {$n}: key order");
        }
    }

    #[Test]
    public function the_link_made_from_the_token_stores_the_countries_and_its_repair_carries_them(): void
    {
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'two', 'US,GB');
        $this->assertSame('US,GB', $this->storedCountriesOf($itemId));

        config(['plaid-integration.country_codes' => 'US']);
        $this->breakTheLogin($itemId);
        $this->tokenAnswers($this->okToken('link-sandbox-repair-1'));

        $this->postToken($owner, ['item_id' => $itemId])->assertOk()->assertJsonPath('link_token', 'link-sandbox-repair-1');

        $bodies = $this->tokenBodies();
        $this->assertCount(1, $bodies);
        $this->assertSame(['US', 'GB'], $bodies[0]['country_codes'] ?? null, 'the repair asks for the link\'s own countries');
        $this->assertSame(self::LEADING_KEYS, $this->leadingKeys($bodies[0]));
        $this->assertSame('access-sandbox-SENTINEL-137-two', $bodies[0]['access_token'] ?? null, 'premise: it is an update-mode token');
    }

    /** @return array<string, array{0: string|list<string>}> */
    public static function unsupported(): array
    {
        return [
            'a good code and an unknown one' => ['US,XX'],
            'only an unknown one'            => ['XX'],
            'an array with an unknown one'   => [['US', 'XX']],
        ];
    }

    #[DataProvider('unsupported')]
    #[Test]
    public function a_setting_with_an_unsupported_country_refuses_a_new_link_without_calling_plaid(string|array $setting): void
    {
        config(['plaid-integration.country_codes' => $setting]);
        $owner = $this->ownerWithKeys();
        $this->tokenAnswers($this->okToken());

        $response = $this->postToken($owner);

        $response->assertStatus(409);
        $response->assertExactJson(['error' => 'countries_unsupported', 'message' => ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE]);
        $this->assertSame([], $this->server()->requests(), 'Plaid was not called');
        $this->assertStringNotContainsString('XX', $response->getContent());
    }

    #[Test]
    public function a_user_with_no_keys_gets_credentials_missing_before_the_country_refusal(): void
    {
        config(['plaid-integration.country_codes' => 'XX']);
        $user = $this->makeUser();

        $this->postToken($user)->assertStatus(409)->assertExactJson(['error' => 'credentials_missing']);
        $this->assertSame([], $this->server()->requests());
    }
}
