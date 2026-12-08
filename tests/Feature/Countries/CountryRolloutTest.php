<?php

namespace Tests\Feature\Countries;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DrivesCountryTokens;
use Tests\Feature\Concerns\RecordsCountryBodies;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * An installation that makes no country or language choice sends Plaid exactly
 * what it sent before the choice existed: every token and institution request
 * of every mode, with its keys in the same order. The recorded bodies in
 * tests/Support/Fixtures/countries/default-bodies.json were taken from the
 * code as it was before the choice existed and are never regenerated.
 */
class CountryRolloutTest extends TestCase
{
    use RecordsCountryBodies;
    use DrivesCountryTokens;

    private const ROLLOUT_T0 = '2026-12-07 09:00:00';

    #[Test]
    public function default_bodies_are_unchanged(): void
    {
        $path = __DIR__.'/../../Support/Fixtures/countries/default-bodies.json';
        $this->assertFileExists($path);
        $recorded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($recorded);
        $this->assertNotEmpty($recorded, 'the fixture holds scenarios');

        $now = $this->recordDefaultBodies();

        $this->assertSame(array_keys($recorded), array_keys($now), 'the same scenarios in the same order');
        foreach ($recorded as $scenario => $bodies) {
            $this->assertSame($bodies, $now[$scenario], "scenario {$scenario}: the bodies Plaid received");
            foreach ($bodies as $n => $body) {
                $this->assertSame(array_keys($body), array_keys($now[$scenario][$n]), "scenario {$scenario}, call {$n}: key order");
            }
        }
        $this->assertSame(
            json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'the whole record, key order included',
        );
    }

    /** @return array<string, array{0: mixed}> every way the administrator can leave the country choice at its default */
    public static function defaultForms(): array
    {
        return [
            'the key missing'        => ['<missing>'],
            'null'                   => [null],
            'an empty string'        => [''],
            'only separators'        => [' , '],
            'an empty list'          => [[]],
            'US'                     => ['US'],
            'a lower-case list of US' => [['us']],
        ];
    }

    #[DataProvider('defaultForms')]
    #[Test]
    public function every_form_of_the_default_setting_sends_the_recorded_bodies_in_every_mode(mixed $form): void
    {
        if ($form === '<missing>') {
            $all = config('plaid-integration');
            $this->assertArrayHasKey('country_codes', $all, 'premise: the key is there to remove');
            unset($all['country_codes']);
            config(['plaid-integration' => $all]);
            $this->assertArrayNotHasKey('country_codes', config('plaid-integration'));
        } else {
            config(['plaid-integration.country_codes' => $form]);
        }

        $recorded = json_decode((string) file_get_contents(__DIR__.'/../../Support/Fixtures/countries/default-bodies.json'), true);
        $this->assertIsArray($recorded);
        $now = $this->recordDefaultBodies();

        $this->assertSame(
            json_encode($recorded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'the bodies Plaid received, key order included',
        );

        // Asserted per mode as well, from what the stand-in received: the US and English, and nothing else.
        $modes = ['new link' => 'new_link_', 'repair' => 'repair', 'accounts' => 'accounts', 'consent' => 'consent_', 'institution check' => 'institution_check'];
        foreach ($modes as $mode => $prefix) {
            $scenarios = array_filter(array_keys($now), fn (string $name) => str_starts_with($name, $prefix));
            $this->assertNotSame([], $scenarios, "premise: scenarios of the {$mode} mode were recorded");
            foreach ($scenarios as $name) {
                foreach ($now[$name] as $n => $body) {
                    $this->assertArrayHasKey('country_codes', $body, "{$name} call {$n}");
                    $this->assertSame(['US'], $body['country_codes'], "{$mode}: {$name} call {$n} asks for the US");
                    if ($mode === 'institution check') {
                        $this->assertArrayNotHasKey('language', $body, 'the institution lookup carries no language');
                    } else {
                        $this->assertArrayHasKey('language', $body, "{$name} call {$n}");
                        $this->assertSame('en', $body['language'], "{$mode}: {$name} call {$n} is in English");
                    }
                }
            }
        }
    }

    /**
     * Run what the sweep, a requested download and a Refresh send for the
     * links of $keys and return the download bodies Plaid received, by path
     * and access token. Every download answers with the cursor it was given,
     * so a run under one setting is comparable with a run under another.
     *
     * @param list<string> $keys
     * @return array<string, list<array<string, mixed>>>
     */
    private function downloadsOf(array $keys, array $itemIds): array
    {
        $plaid = $this->linkPlaid;
        $this->assertNotNull($plaid, 'premise: links were made first');
        $plaid->bind($this->app);
        $accounts = [];
        foreach ($keys as $key) {
            $accounts[self::SENTINEL_ACCESS_TOKEN.'-'.$key] = [
                PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: '1000', type: 'credit', subtype: 'credit card'),
                PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: '1001', type: 'investment', subtype: 'brokerage'),
                PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: '1002', type: 'depository', subtype: 'checking'),
            ];
        }
        $plaid->routeAlways('/transactions/sync', function ($request) {
            $body = json_decode((string) $request->getBody(), true);

            return PlaidResponses::syncPage(nextCursor: (string) ($body['cursor'] ?? 'cursor-none'));
        });
        $plaid->routeAlways('/accounts/get', function ($request) use ($accounts) {
            $body = json_decode((string) $request->getBody(), true);
            $this->assertArrayHasKey($body['access_token'] ?? '', $accounts, 'the download names a known link');

            return PlaidResponses::accountsGet($accounts[$body['access_token']]);
        });
        $from = count($plaid->requests());

        $this->runSweep(61, 61);
        foreach ($itemIds as $itemId) {
            $this->requestSync($itemId);
            $this->workQueueOnce();
            $this->assertNoFailedJobs();
        }

        $seen = [];
        foreach (array_slice($plaid->requests(), $from) as $request) {
            if (in_array($request['path'], ['/transactions/sync', '/accounts/get'], true)) {
                $seen[$request['path']][] = $request['body'];
            }
        }
        $this->assertNotEmpty($seen['/transactions/sync'] ?? [], 'premise: downloads were made');
        $this->assertGreaterThanOrEqual(2 * count($itemIds), count($seen['/transactions/sync']), 'the sweep and the requested download each ran for every link');
        foreach ($seen as $path => $bodies) {
            usort($bodies, fn (array $a, array $b) => strcmp(json_encode($a), json_encode($b)));
            $seen[$path] = $bodies;
        }

        return $seen;
    }

    /** @return array<string, array<string, mixed>> the columns a change of the setting must never touch, per link */
    private function untouchedColumns(array $itemIds): array
    {
        $rows = [];
        foreach ($itemIds as $itemId) {
            $row = (array) DB::table('plaid_items')->where('id', $itemId)->first();
            $this->assertNotEmpty($row, 'premise: the link row exists');
            $rows[$itemId] = array_intersect_key($row, array_flip([
                'country_codes', 'institution_id', 'consent_expires_at', 'health_problem', 'bank_last_failure_at', 'repaired_at',
            ]));
            $this->assertCount(6, $rows[$itemId], 'every compared column exists');
            $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
            $this->assertNotEmpty($state, 'premise: the link has its sync state');
            $this->assertArrayHasKey('status', $state);
            $this->assertArrayHasKey('attention_reason', $state);
            $rows[$itemId] += ['status' => $state['status'], 'attention_reason' => $state['attention_reason']];
        }

        return $rows;
    }

    #[Test]
    public function links_from_before_the_setting_keep_working_when_it_changes(): void
    {
        $this->travelTo(Carbon::parse(self::ROLLOUT_T0));
        $owner = $this->ownerWithKeys();
        $keys = ['roll-a', 'roll-b'];
        $ids = [];
        foreach ($keys as $key) {
            $ids[$key] = $this->linkUnder($owner, $key, 'US');
            $this->predateCountries($ids[$key]);
            $this->assertNull($this->storedCountriesOf($ids[$key]), 'premise: the link predates the setting');
        }
        $itemIds = array_values($ids);

        // The same downloads under the default and under CA send the same bodies.
        config(['plaid-integration.country_codes' => 'US']);
        $underDefault = $this->downloadsOf($keys, $itemIds);
        $before = $this->untouchedColumns($itemIds);
        config(['plaid-integration.country_codes' => 'CA']);
        $underCanada = $this->downloadsOf($keys, $itemIds);

        $this->assertSame($underDefault, $underCanada, 'the sweep, the requested download and the Refresh send what they sent under the default');
        foreach ($underCanada as $path => $bodies) {
            foreach ($bodies as $body) {
                $this->assertArrayNotHasKey('country_codes', $body, "{$path} carries no country");
                $this->assertArrayNotHasKey('language', $body, "{$path} carries no language");
            }
        }

        // An accounts token carries the link's own country, not the setting's.
        $this->server()->bind($this->app);
        $this->tokenAnswers($this->okToken('link-sandbox-a'), $this->okToken('link-sandbox-b'));
        $this->postToken($owner, ['item_id' => $ids['roll-a'], 'mode' => 'accounts'])->assertOk();

        // The institution check carries the link's own country; a refusal changes nothing.
        $marker = 'ROLLOUT-REFUSAL';
        $healthy = fn () => ['mode' => 'ok_json', 'body' => PlaidResponses::itemGet(lastSuccess: '2026-12-06T08:00:00Z')['body']];
        $this->server()->scriptFor('/item/get', $healthy(), $healthy(), $healthy(), $healthy());
        $this->server()->scriptFor(self::INSTITUTION_PATH, ['mode' => 'ok_json', 'body' => PlaidResponses::institution('ins_fixture_1')['body']]);
        $this->travelTo(Carbon::now()->addDays(2));
        $lookups = $this->institutionLookupsOfOneRun();
        $this->assertCount(1, $lookups, 'one lookup for the pair');
        $this->assertSame(['US'], $lookups[0]['country_codes'] ?? null);
        $institutions = DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(1, $institutions, 'premise: the institution is stored');

        $this->server()->scriptFor(self::INSTITUTION_PATH, [
            'mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_INSTITUTION',
            'error_message' => $marker.' country_codes is not valid for secret '.self::SENTINEL_SECRET.' token '.self::SENTINEL_ACCESS_TOKEN,
        ]);
        $this->travelTo(Carbon::now()->addDays(4));
        $refused = $this->institutionLookupsOfOneRun();
        $this->assertCount(1, $refused);
        $this->assertSame(['US'], $refused[0]['country_codes'] ?? null, 'the refused lookup asked for the link\'s own country');
        $this->assertSame($institutions, DB::table('plaid_institutions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'the institution keeps its name, logo and status');
        $this->assertSame('INVALID_INSTITUTION', DB::table('plaid_institution_polls')->value('last_error_code'));

        // Nothing the setting could reach has moved, and the links are still listed.
        $this->assertSame($before, $this->untouchedColumns($itemIds), 'status, reason, countries and health columns are as they were');
        $listed = $this->actingAs($owner, 'api')->getJson($this->api('/items'));
        $listed->assertOk();
        $this->assertEqualsCanonicalizing($itemIds, array_column($listed->json('data'), 'id'), 'both links are listed');
        $this->assertStringNotContainsString($marker, $listed->getContent().json_encode(DB::table('plaid_items')->get()).json_encode(DB::table('plaid_institution_polls')->get()));

        // A link that needs a repair is repaired with its own country.
        $this->breakTheLogin($ids['roll-b']);
        $this->tokenAnswers($this->okToken('link-sandbox-repair'));
        $this->postToken($owner, ['item_id' => $ids['roll-b']])->assertOk();
        $tokens = $this->tokenBodies();
        $this->assertCount(2, $tokens, 'the accounts and the repair token');
        $this->assertSame(['US'], $tokens[0]['country_codes'] ?? null, 'accounts');
        $this->assertSame(['US'], $tokens[1]['country_codes'] ?? null, 'repair');
        foreach ($itemIds as $itemId) {
            $this->assertNull($this->storedCountriesOf($itemId), 'the setting never wrote a country to a legacy link');
        }
    }
}
