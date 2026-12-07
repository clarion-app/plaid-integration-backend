<?php

namespace Tests\Feature\Countries;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DrivesCountryTokens;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * A link keeps asking Plaid for the countries it was made under, whatever the
 * setting says now: repair, accounts and consent tokens, and the institution
 * check of a pair with that one link, all carry the link's own list. A link
 * from before the countries were kept (nothing stored) is a US link. Links are
 * made through POST /items and the queued first download; every request goes
 * to the stand-in through the real Guzzle client and is read from what it saw.
 */
class UpdateModeCountriesTest extends TestCase
{
    use DrivesCountryTokens;

    private const T0 = '2026-12-07 09:00:00';

    /** @return array<string, array{0: ?string, 1: list<string>}> the setting a link is made under (null: made before the countries were kept) and its own countries */
    private static function kinds(): array
    {
        return [
            'made under US'    => ['US', ['US']],
            'made under US,GB' => ['US,GB', ['US', 'GB']],
            'made under GB'    => ['GB', ['GB']],
            'a legacy link'    => [null, ['US']],
        ];
    }

    /** @return list<string|list<string>> */
    private static function laterSettings(): array
    {
        return ['US', 'US,GB', 'GB', 'CA', 'XX'];
    }

    /** @return array<string, array{0: ?string, 1: list<string>, 2: string}> */
    public static function matrix(): array
    {
        $cases = [];
        foreach (self::kinds() as $kind => [$madeUnder, $own]) {
            foreach (self::laterSettings() as $later) {
                $cases["{$kind}, then {$later}"] = [$madeUnder, $own, $later];
            }
        }

        return $cases;
    }

    private function link(string $key, ?string $madeUnder): array
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, $key, $madeUnder ?? 'US');
        if ($madeUnder === null) {
            $this->makeLegacy($itemId);
            $this->assertNull($this->storedCountriesOf($itemId));
        } else {
            $this->assertSame($madeUnder, $this->storedCountriesOf($itemId), 'premise: the link keeps what it was made under');
        }

        return [$owner, $itemId];
    }

    #[DataProvider('matrix')]
    #[Test]
    public function accounts_consent_the_institution_check_and_repair_all_carry_the_links_own_countries(?string $madeUnder, array $own, string $later): void
    {
        [$owner, $itemId] = $this->link('matrix', $madeUnder);
        config(['plaid-integration.country_codes' => $later]);
        $this->tokenAnswers($this->okToken('link-sandbox-a'), $this->okToken('link-sandbox-b'));

        $this->postToken($owner, ['item_id' => $itemId, 'mode' => 'accounts'])->assertOk();
        $this->postToken($owner, ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities'])->assertOk();

        $this->scriptHealthy();
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));
        $lookups = $this->institutionLookupsOfOneRun();
        $this->assertCount(1, $lookups, 'one institution lookup for the pair');

        $this->breakTheLogin($itemId);
        $this->tokenAnswers($this->okToken('link-sandbox-d'));
        $this->postToken($owner, ['item_id' => $itemId])->assertOk();

        $tokens = $this->tokenBodies();
        $this->assertCount(3, $tokens, 'accounts, consent and repair made one call each');
        $this->assertSame($own, $tokens[0]['country_codes'] ?? null, 'accounts');
        $this->assertSame($own, $tokens[1]['country_codes'] ?? null, 'consent');
        $this->assertSame($own, $tokens[2]['country_codes'] ?? null, 'repair');
        $this->assertSame($own, $lookups[0]['country_codes'] ?? null, 'the institution check of the pair\'s only link');
        foreach ($tokens as $n => $body) {
            $this->assertSame(self::LEADING_KEYS, $this->leadingKeys($body), "call {$n}: key order");
        }
    }

    #[Test]
    public function a_link_made_under_gb_never_takes_a_country_its_institution_lists(): void
    {
        [$owner, $itemId] = $this->link('gb', 'GB');
        config(['plaid-integration.country_codes' => 'US']);
        $this->server()->scriptFor('/item/get', ['mode' => 'ok_json', 'body' => PlaidResponses::itemGet(lastSuccess: '2026-12-06T08:00:00Z')['body']]);
        $institution = PlaidResponses::institution('ins_fixture_1', overrides: ['institution' => ['country_codes' => ['GB', 'IE']]]);
        $this->assertSame(['GB', 'IE'], $institution['body']['institution']['country_codes'], 'premise: the institution lists Ireland as well');
        $this->server()->scriptFor(self::INSTITUTION_PATH, ['mode' => 'ok_json', 'body' => $institution['body']]);
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));
        $this->assertSame([['GB']], array_map(fn (array $b) => $b['country_codes'] ?? null, $this->institutionLookupsOfOneRun()));
        $this->assertSame('GB', $this->storedCountriesOf($itemId), 'the check did not widen the link');

        $this->breakTheLogin($itemId);
        $this->tokenAnswers($this->okToken('link-sandbox-gb'));
        $this->postToken($owner, ['item_id' => $itemId])->assertOk();

        $this->assertSame([['GB']], array_map(fn (array $b) => $b['country_codes'] ?? null, $this->tokenBodies()));
        foreach ($this->server()->requests() as $request) {
            if (array_key_exists('country_codes', $request['body'])) {
                $this->assertNotContains('IE', $request['body']['country_codes'], $request['path'].' never asks for Ireland');
            }
        }
    }

    /** @return array<string, array{0: ?string}> */
    public static function usLinks(): array
    {
        return ['made under US' => ['US'], 'a legacy link' => [null]];
    }

    #[DataProvider('usLinks')]
    #[Test]
    public function a_us_link_under_a_wider_setting_still_takes_every_product_consent_with_us_only(?string $madeUnder): void
    {
        [$owner, $itemId] = $this->link('consent', $madeUnder);
        config(['plaid-integration.country_codes' => 'US,GB']);
        $products = ['liabilities', 'statements', 'investments'];
        $this->tokenAnswers(...array_map(fn (string $p) => $this->okToken('link-sandbox-'.$p), $products));

        foreach ($products as $product) {
            $response = $this->postToken($owner, ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product]);
            $response->assertOk()->assertJsonPath('link_token', 'link-sandbox-'.$product);
        }

        $bodies = $this->tokenBodies();
        $this->assertCount(3, $bodies);
        foreach ($bodies as $n => $body) {
            $this->assertSame(['US'], $body['country_codes'] ?? null, "consent call {$n}");
        }
        $this->assertStringNotContainsString('GB', json_encode($bodies), 'GB is in no recorded body');

        $steps = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->pluck('state', 'product')->all();
        ksort($steps);
        $this->assertSame(['investments' => 'started', 'liabilities' => 'started', 'statements' => 'started'], $steps);
        $this->assertSame(0, DB::table('plaid_product_refusals')->count(), 'no product refusal is written');
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'no action memo is written');
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string}> an invalid setting now, a link made under a valid one */
    public static function invalidNow(): array
    {
        $cases = [];
        $invalid = ['a good code and an unknown one' => 'US,XX', 'only an unknown one' => 'XX', 'sixty-five tokens' => implode(',', array_fill(0, 65, 'US'))];
        foreach (['US' => ['US'], 'GB' => ['GB']] as $madeUnder => $own) {
            foreach ($invalid as $label => $setting) {
                $cases["made under {$madeUnder}, now {$label}"] = [$madeUnder, $own, $setting];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidNow')]
    #[Test]
    public function repair_accounts_and_consent_of_an_existing_link_still_work_while_the_setting_is_invalid(string $madeUnder, array $own, string $setting): void
    {
        [$owner, $itemId] = $this->link('invalid', $madeUnder);
        config(['plaid-integration.country_codes' => $setting]);
        $this->tokenAnswers($this->okToken('link-sandbox-a'), $this->okToken('link-sandbox-c'), $this->okToken('link-sandbox-r'));

        $this->postToken($owner, ['item_id' => $itemId, 'mode' => 'accounts'])->assertOk()->assertJsonPath('link_token', 'link-sandbox-a');
        $this->postToken($owner, ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities'])->assertOk()->assertJsonPath('link_token', 'link-sandbox-c');
        $this->breakTheLogin($itemId);
        $this->postToken($owner, ['item_id' => $itemId])->assertOk()->assertJsonPath('link_token', 'link-sandbox-r');

        $bodies = $this->tokenBodies();
        $this->assertCount(3, $bodies, 'one call each');
        foreach ($bodies as $n => $body) {
            $this->assertArrayHasKey('country_codes', $body, "call {$n}");
            $this->assertSame($own, $body['country_codes'], "call {$n}: the link's own countries");
        }
        $this->assertStringNotContainsString('XX', json_encode($bodies), 'XX is in no body');
    }
}
