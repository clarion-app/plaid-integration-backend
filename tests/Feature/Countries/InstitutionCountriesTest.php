<?php

namespace Tests\Feature\Countries;

use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DrivesCountryTokens;
use Tests\TestCase;

/**
 * The health command's institution lookup asks Plaid about the countries of the
 * links the user made at that institution, not about the setting. Links are
 * made through POST /items and the queued first download; the command runs
 * through Artisan against the stand-in and the real Guzzle client, and what is
 * read is the body Plaid received.
 */
class InstitutionCountriesTest extends TestCase
{
    use DrivesCountryTokens;

    private const T0 = '2026-12-07 09:00:00';

    private const MARKER = 'MARKER-PLAID-TEXT';

    /** @return array<string, array{0: ?string, 1: ?string, 2: list<string>}> link made under, setting now, countries asked for */
    public static function lookups(): array
    {
        return [
            'the default'                               => [null, null, ['US']],
            'US,GB with US,GB'                          => ['US,GB', 'US,GB', ['US', 'GB']],
            'a legacy link with CA'                     => ['LEGACY', 'CA', ['US']],
            'a link made under US,GB with the setting US' => ['US,GB', 'US', ['US', 'GB']],
        ];
    }

    #[DataProvider('lookups')]
    #[Test]
    public function the_institution_lookup_carries_the_countries_of_the_pairs_links(?string $madeUnder, ?string $setting, array $expected): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'one', $madeUnder === 'LEGACY' ? 'US' : $madeUnder);
        if ($madeUnder === 'LEGACY') {
            $this->makeLegacy($itemId);
        }
        config(['plaid-integration.country_codes' => $setting]);
        $this->scriptHealthy();
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));

        $lookups = $this->institutionLookupsOfOneRun();

        $this->assertCount(1, $lookups, 'one lookup for the pair');
        $this->assertSame($expected, $lookups[0]['country_codes'] ?? null);
        $this->assertSame(['client_id', 'secret', 'institution_id', 'country_codes', 'options'], array_keys($lookups[0]), 'key order');
    }

    /** @return array<string, int> Plaid calls per path made by the requests since $from */
    private function callsPerPath(int $from): array
    {
        $counts = [];
        foreach (array_slice($this->server()->requests(), $from) as $request) {
            $counts[$request['path']] = ($counts[$request['path']] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    #[Test]
    public function a_refused_institution_lookup_changes_nothing_and_leaves_no_text_of_plaids(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'one', 'US,GB');
        $this->scriptHealthy();

        // A healthy first check stores the institution and the link's health.
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));
        $from = count($this->server()->requests());
        $this->assertSame(0, $this->runHealthCheck());
        $reference = $this->callsPerPath($from);
        $this->assertSame([self::INSTITUTION_PATH => 1, '/item/get' => 1], $reference, 'premise: the default run makes one call of each');
        $institutionsBefore = DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(1, $institutionsBefore, 'premise: the institution is stored');
        $linkBefore = (array) DB::table('plaid_items')->where('id', $itemId)->first();
        $stateBefore = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();

        // Now Plaid refuses the lookup, in its own words, which name the field and carry the keys.
        $message = self::MARKER.' country_codes is not valid for secret '.self::SENTINEL_SECRET.' client '.self::SENTINEL_CLIENT_ID.' token '.self::SENTINEL_ACCESS_TOKEN;
        $display = self::MARKER.'-DISPLAY '.str_repeat('d', 300);
        $this->server()->scriptFor(self::INSTITUTION_PATH, [
            'mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_INSTITUTION',
            'error_message' => $message, 'display_message' => $display,
        ]);
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
        $this->travelTo(Carbon::parse(self::T0)->addDays(4));
        $from = count($this->server()->requests());

        $this->assertSame(0, $this->runHealthCheck(), 'a refused lookup never fails the command');

        $this->assertSame($reference, $this->callsPerPath($from), 'the same calls as the default run');
        $lookup = array_values(array_filter(array_slice($this->server()->requests(), $from), fn (array $r) => $r['path'] === self::INSTITUTION_PATH));
        $this->assertCount(1, $lookup);
        $this->assertSame(['US', 'GB'], $lookup[0]['body']['country_codes'] ?? null, 'the refused lookup asked for the link\'s countries');

        $this->assertSame($institutionsBefore, DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'the institution keeps its name, logo and status');
        $linkAfter = (array) DB::table('plaid_items')->where('id', $itemId)->first();
        // What the healthy /item/get of each run restamps; every column the refused lookup could touch is compared.
        $moving = ['health_checked_at', 'consented_products_at', 'updated_at'];
        $this->assertSame(array_diff_key($linkBefore, array_flip($moving)), array_diff_key($linkAfter, array_flip($moving)), 'the link\'s health columns are unchanged');
        $this->assertSame($stateBefore, (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first(), 'the link\'s status is unchanged');

        $polls = DB::table('plaid_institution_polls')->get();
        $this->assertCount(1, $polls);
        $this->assertSame('INVALID_INSTITUTION', $polls[0]->last_error_code);
        $this->assertSame(1, (int) $polls[0]->consecutive_failures);

        $everything = implode("\n", [
            json_encode(DB::table('plaid_items')->get()),
            json_encode(DB::table('plaid_institutions')->get()),
            json_encode(DB::table('plaid_item_health_polls')->get()),
            json_encode(DB::table('plaid_institution_polls')->get()),
            $this->actingAs($owner, 'api')->getJson($this->api('/items'))->getContent(),
            json_encode($broadcasts->broadcasts),
            $bridge->allPayloadText(),
            implode("\n", $logged),
        ]);
        $this->assertNotSame([], $logged, 'premise: the failure was logged');
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, self::SENTINEL_ACCESS_TOKEN, self::MARKER, 'is not valid for'] as $needle) {
            $this->assertStringNotContainsString($needle, $everything, "no row, response, log line, broadcast or bridged payload contains: {$needle}");
        }
    }

    /** @return array<string, array{0: string, 1: ?string, 2: list<string>}> */
    public static function pairs(): array
    {
        return [
            'US then a legacy link'  => ['US', 'LEGACY', ['US']],
            'GB then US,GB'          => ['GB', 'US,GB', ['GB', 'US']],
            'US,GB then GB'          => ['US,GB', 'GB', ['US', 'GB']],
        ];
    }

    /** @return list<string> */
    private function lookupCountriesAfter(int $days, string $institutionId = 'ins_fixture_1'): array
    {
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00')->addDays($days));
        $lookups = array_values(array_filter($this->institutionLookupsOfOneRun(), fn (array $b) => $b['institution_id'] === $institutionId));
        $this->assertNotSame([], $lookups, 'premise: the command looked the institution up');

        return $lookups;
    }

    #[DataProvider('pairs')]
    #[Test]
    public function the_list_is_the_same_whatever_the_setting_the_poll_order_or_the_other_links_around_it(string $first, string $second, array $expected): void
    {
        $owner = $this->ownerWithKeys();
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $one = $this->linkUnder($owner, 'one', $first);
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
        $two = $this->linkUnder($owner, 'two', $second === 'LEGACY' ? 'US' : $second);
        if ($second === 'LEGACY') {
            $this->makeLegacy($two);
        }
        // Links that must never contribute: another user's at the same bank, and this user's at another bank.
        $stranger = $this->ownerWithKeys();
        $this->linkUnder($stranger, 'stranger', 'DE');
        $this->linkUnder($owner, 'elsewhere', 'FR', 'ins_other');
        $this->scriptHealthy();

        $this->assertSame($expected, PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'asked directly');
        $this->assertSame(['DE'], PlaidCountries::forInstitution((string) $stranger->id, 'ins_fixture_1'), 'the other user\'s pair');
        $this->assertSame(['FR'], PlaidCountries::forInstitution((string) $owner->id, 'ins_other'), 'the other bank\'s pair');
        $this->assertSame(PlaidCountries::DEFAULT, PlaidCountries::forInstitution((string) $owner->id, 'ins_nobody'), 'a pair with no pollable link');

        foreach (['US', 'US,GB', 'CA', 'XX', null] as $n => $setting) {
            config(['plaid-integration.country_codes' => $setting]);
            $lookups = array_map(fn (array $b) => json_encode($b['country_codes']), $this->lookupCountriesAfter(2 * ($n + 1)));
            sort($lookups);
            $wanted = [json_encode($expected), json_encode(['DE'])];
            sort($wanted);
            $this->assertSame($wanted, $lookups, 'the two users\' pairs at the bank, under setting '.var_export($setting, true));
            $this->assertSame($expected, PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'asked directly under '.var_export($setting, true));
        }

        // The poll rows' order does not matter: the pair's check is due first, then last.
        foreach ([null, '2000-01-01 00:00:00'] as $due) {
            DB::table('plaid_institution_polls')->where('user_id', (string) $owner->id)->where('institution_id', 'ins_fixture_1')->update(['next_check_at' => $due]);
            DB::table('plaid_institution_polls')->where('institution_id', 'ins_other')->update(['next_check_at' => '1999-01-01 00:00:00']);
            $lookups = array_map(fn (array $b) => json_encode($b['country_codes']), $this->lookupCountriesAfter(20));
            $this->assertContains(json_encode($expected), $lookups, 'whatever the poll order');
        }
    }

    #[Test]
    public function two_links_made_in_the_same_second_are_listed_in_the_order_of_their_ids(): void
    {
        $owner = $this->ownerWithKeys();
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $one = $this->linkUnder($owner, 'one', 'GB');
        $two = $this->linkUnder($owner, 'two', 'DE');
        $this->assertSame(1, DB::table('plaid_items')->where('id', $one)->update(['created_at' => '2026-12-01 10:00:00']));
        $this->assertSame(1, DB::table('plaid_items')->where('id', $two)->update(['created_at' => '2026-12-01 10:00:00']));
        $byId = [$one => 'GB', $two => 'DE'];
        ksort($byId);

        $this->assertSame(array_values($byId), PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'));

        $this->scriptHealthy();
        $this->assertSame([array_values($byId)], array_map(fn (array $b) => $b['country_codes'], $this->lookupCountriesAfter(1)));
    }

    #[Test]
    public function links_are_listed_oldest_first_whatever_order_their_rows_were_written_in(): void
    {
        $owner = $this->ownerWithKeys();
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        $written = [];
        foreach (['GB' => '2026-12-03 10:00:00', 'DE' => '2026-12-01 10:00:00', 'FR' => '2026-12-02 10:00:00'] as $country => $createdAt) {
            $written[$country] = $this->linkUnder($owner, 'order-'.strtolower($country), $country);
            $this->assertSame(1, DB::table('plaid_items')->where('id', $written[$country])->update(['created_at' => $createdAt]));
        }

        $this->assertSame(['DE', 'FR', 'GB'], PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'oldest first, not in the order the rows were written');

        $this->scriptHealthy();
        $this->assertSame([['DE', 'FR', 'GB']], array_map(fn (array $b) => $b['country_codes'], $this->lookupCountriesAfter(1)));
    }

    #[Test]
    public function six_links_made_in_the_same_second_are_listed_in_the_order_of_their_ids(): void
    {
        $owner = $this->ownerWithKeys();
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $byId = [];
        foreach (['GB', 'DE', 'FR', 'IE', 'CA', 'ES'] as $country) {
            $id = $this->linkUnder($owner, 'same-'.strtolower($country), $country);
            $this->assertSame(1, DB::table('plaid_items')->where('id', $id)->update(['created_at' => '2026-12-01 10:00:00']));
            $byId[$id] = $country;
        }
        $this->assertCount(6, $byId, 'premise: six distinct links');
        ksort($byId);

        $this->assertSame(array_values($byId), PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'));
    }

    #[Test]
    public function a_disconnected_or_removed_link_does_not_contribute_and_does_again_once_restored(): void
    {
        $owner = $this->ownerWithKeys();
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
        $one = $this->linkUnder($owner, 'one', 'US');
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
        $two = $this->linkUnder($owner, 'two', 'GB');
        $this->scriptHealthy();
        $this->assertSame(['US', 'GB'], PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'premise: both contribute');

        $day = 0;
        foreach ([$one, $two] as $other) {
            // Disconnect the other link: only this one is left, so it is the representative.
            $left = $other === $one ? $two : $one;
            $mine = $left === $one ? ['US'] : ['GB'];
            $this->assertSame(1, DB::table('plaid_items')->where('id', $other)->update(['disconnected_at' => Carbon::now()]));
            $this->assertSame($mine, PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'a disconnected link does not contribute');
            $this->assertSame([$mine], array_map(fn (array $b) => $b['country_codes'], $this->lookupCountriesAfter($day += 2)));
            $this->assertSame(1, DB::table('plaid_items')->where('id', $other)->update(['disconnected_at' => null]));

            $this->assertSame(1, DB::table('plaid_items')->where('id', $other)->update(['deleted_at' => Carbon::now()]));
            $this->assertSame($mine, PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'a removed link does not contribute');
            $this->assertSame(1, DB::table('plaid_items')->where('id', $other)->update(['deleted_at' => null]));
        }

        $this->assertSame(['US', 'GB'], PlaidCountries::forInstitution((string) $owner->id, 'ins_fixture_1'), 'restored, both contribute again');
        $this->assertSame([['US', 'GB']], array_map(fn (array $b) => $b['country_codes'], $this->lookupCountriesAfter($day + 2)));
    }
}
