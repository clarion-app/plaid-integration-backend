<?php

namespace Tests\Feature\Countries;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

    // ---- the wider upgrade journey --------------------------------------

    /** The role of each link of the journey: its key stem and the countries its requests must carry. */
    private const JOURNEY_OWN = ['a' => ['US'], 'b' => ['US'], 'c' => ['US', 'GB']];

    /** @var array<string, string> link role => the key its fixtures carry */
    private array $journeyKeys = [];

    /** Start a run from nothing: a run must not see the links of the one before. */
    private function clearPlaidRows(): void
    {
        foreach (DB::select("select name from sqlite_master where type = 'table' and name like 'plaid\\_%' escape '\\'") as $table) {
            DB::table($table->name)->delete();
        }
        DB::table('jobs')->delete();
    }

    /** @return list<array> the accounts of a link as Plaid lists them, with the masks the link stored */
    private function journeyAccounts(string $key): array
    {
        $rows = DB::table('plaid_accounts')->where('plaid_account_id', 'like', 'acc-'.$key.'-%')->orderBy('plaid_account_id')->get();
        $this->assertCount(3, $rows, 'premise: the link has its three accounts');

        return $rows->map(fn ($row) => PlaidResponses::account(
            (string) $row->plaid_account_id,
            name: (string) $row->name,
            mask: $row->mask,
            type: (string) $row->type,
            subtype: $row->subtype,
        ))->all();
    }

    private function journeyKeyOf(object $request): string
    {
        $token = (string) (json_decode((string) $request->getBody(), true)['access_token'] ?? '');
        $this->assertStringStartsWith(self::SENTINEL_ACCESS_TOKEN.'-', $token, 'the request names a link of the journey');

        return substr($token, strlen(self::SENTINEL_ACCESS_TOKEN) + 1);
    }

    /** Every path the package may call on these links answers, the same way on every run. */
    private function journeyScript(array $keys): void
    {
        $plaid = $this->linkPlaid;
        $this->assertNotNull($plaid, 'premise: links were made first');
        $accounts = [];
        foreach ($keys as $key) {
            $accounts[$key] = $this->journeyAccounts($key);
        }
        $of = fn (object $request): string => $this->journeyKeyOf($request);

        $plaid->routeAlways('/transactions/sync', function ($request) {
            $body = json_decode((string) $request->getBody(), true);

            return PlaidResponses::syncPage(nextCursor: (string) ($body['cursor'] ?? 'cursor-none'));
        });
        $plaid->routeAlways('/accounts/get', fn ($request) => PlaidResponses::accountsGet($accounts[$of($request)]));
        $plaid->routeAlways('/accounts/balance/get', fn ($request) => PlaidResponses::balanceGet($accounts[$of($request)]));
        $plaid->routeAlways('/transactions/refresh', fn () => PlaidResponses::transactionsRefresh());
        $plaid->routeAlways('/transactions/recurring/get', fn () => PlaidResponses::recurringGet([], []));
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(), consentedProducts: ['liabilities', 'investments', 'statements', 'transactions']));
        $plaid->routeAlways('/institutions/get_by_id', function ($request) {
            $id = (string) (json_decode((string) $request->getBody(), true)['institution_id'] ?? '');

            return PlaidResponses::institution($id, products: ['liabilities', 'investments', 'statements', 'transactions']);
        });
        $plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());
        $plaid->routeAlways('/liabilities/get', fn ($request) => PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$of($request).'-card')]));
        $plaid->routeAlways('/investments/holdings/get', function ($request) use ($of) {
            $key = $of($request);
            $account = 'acc-'.$key.'-brokerage';
            $own = array_values(array_filter($this->journeyAccounts($key), fn (array $a) => $a['account_id'] === $account));

            return PlaidResponses::investmentHoldings(
                $own,
                [PlaidResponses::investmentHolding($account, 'sec-'.$key, ['quantity' => 2.0, 'institution_price' => 10.0, 'institution_value' => 20.0, 'cost_basis' => 16.0])],
                [PlaidResponses::investmentSecurity('sec-'.$key, ['name' => 'Security '.$key])],
            );
        });
        $plaid->routeAlways('/investments/transactions/get', fn () => PlaidResponses::investmentTransactions([], 0, [], []));
        $plaid->routeAlways('/statements/list', function ($request) use ($of) {
            $key = $of($request);
            $checking = array_values(array_filter($this->journeyAccounts($key), fn (array $a) => $a['subtype'] === 'checking'))[0];

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount($checking['account_id'], [PlaidResponses::statement('stmt-'.$key.'-2026-03', 3, 2026, '2026-04-01')], ['account_mask' => $checking['mask']]),
            ]);
        });
        $plaid->routeAlways('/statements/download', function ($request) {
            $bytes = PlaidResponses::statementPdf(2048, (string) (json_decode((string) $request->getBody(), true)['statement_id'] ?? ''));

            return new \GuzzleHttp\Psr7\Response(200, [
                'Content-Type'       => 'application/pdf',
                'Content-Length'     => (string) strlen($bytes),
                'Plaid-Content-Hash' => hash('sha256', $bytes),
            ], $bytes);
        });
        $plaid->bind($this->app);
    }

    /** Run $work against the stand-in, then give the scripted transport back. */
    private function viaStandIn(callable $work): mixed
    {
        $this->server()->bind($this->app);
        try {
            return $work();
        } finally {
            $this->assertNotNull($this->linkPlaid);
            $this->linkPlaid->bind($this->app);
        }
    }

    /** One token request of $mode for the link of $role; asserts the countries Plaid received are the link's own. */
    private function journeyToken(User $owner, string $itemId, string $role, array $body, array &$tokens): void
    {
        $this->viaStandIn(function () use ($owner, $itemId, $role, $body, &$tokens) {
            $this->tokenAnswers($this->okToken('link-sandbox-'.$role.'-'.(count($tokens) + 1)));
            $before = count($this->tokenBodies());
            $this->postToken($owner, ['item_id' => $itemId] + $body)->assertOk();
            $sent = array_slice($this->tokenBodies(), $before);
            $this->assertCount(1, $sent, 'one token call');
            $this->assertSame(self::JOURNEY_OWN[$role], $sent[0]['country_codes'] ?? null, "{$role}: ".json_encode($body));
            $tokens[] = $role.' '.json_encode($body).' '.json_encode($sent[0]['country_codes']);
        });
    }

    /** A consent step as the owner does it: its token, then its confirmation by one /item/get. */
    private function journeyConsent(User $owner, string $itemId, string $role, string $product, array $reported, array &$tokens): void
    {
        $this->viaStandIn(function () use ($owner, $itemId, $product, $reported) {
            $this->server()->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => $reported]);
        });
        $this->journeyToken($owner, $itemId, $role, ['mode' => 'consent', 'product' => $product], $tokens);
        $answer = $this->viaStandIn(fn () => $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => $product]));
        $answer->assertOk();
        $this->assertSame('granted', $answer->json('consent.outcome'), "{$role}: {$product} granted");
    }

    /** @return array<string, string> what a setting must never change about a link */
    private function journeyLinkState(string $itemId): array
    {
        $item = (array) DB::table('plaid_items')->where('id', $itemId)->first();
        $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();
        $this->assertNotEmpty($item);
        $this->assertNotEmpty($state);

        return [
            'status'             => (string) $state['status'],
            'attention_reason'   => (string) $state['attention_reason'],
            'country_codes'      => (string) $item['country_codes'],
            'consented_products' => (string) $item['consented_products'],
            'institution_id'     => (string) $item['institution_id'],
        ];
    }

    /**
     * The whole upgrade journey under the setting $later, from links made as
     * a user makes them. Returns what Plaid was asked after the setting
     * changed (normalised, so two runs compare) and what became of the links.
     *
     * @return array{plaid: list<string>, tokens: list<string>, lookups: list<string>, links: array<string, array<string, string>>, removal: array<string, mixed>}
     */
    private function journey(string $later, int $run): array
    {
        $this->travelTo(Carbon::parse(self::ROLLOUT_T0));
        $owner = $this->ownerWithKeys();
        $keys = ['a' => 'ja'.$run, 'b' => 'jb'.$run, 'c' => 'jc'.$run];
        $ids = [];
        $ids['a'] = $this->linkUnder($owner, $keys['a'], 'US', 'ins_ja'.$run);
        $ids['b'] = $this->linkUnder($owner, $keys['b'], 'US', 'ins_jb'.$run);
        $ids['c'] = $this->linkUnder($owner, $keys['c'], 'US,GB', 'ins_jc'.$run);
        $this->predateCountries($ids['a']);
        $this->predateCountries($ids['b']);
        $this->assertNull($this->storedCountriesOf($ids['a']), 'premise: a predates the setting');
        $this->assertNull($this->storedCountriesOf($ids['b']), 'premise: b predates the setting');
        $this->assertSame('US,GB', $this->storedCountriesOf($ids['c']), 'premise: c was made under US,GB');
        foreach ($ids as $itemId) {
            $this->predateHealth($itemId);
        }
        $tokens = [];

        // (b) needs attention through a real item error served by the stand-in.
        $this->viaStandIn(function () use ($ids) {
            $this->server()->scriptFor('/transactions/sync', [
                'mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED',
                'error_message' => 'sign in again for secret '.self::SENTINEL_SECRET,
            ]);
            $this->requestSync($ids['b']);
            $this->workQueueOnce();
            $this->assertNoFailedJobs();
        });
        $this->assertSame('needs_attention', $this->journeyLinkState($ids['b'])['status'], 'premise: b needs attention');

        // (a) holds liabilities and investments, granted by their consent steps under the default setting.
        $this->journeyScript(array_values($keys));
        config(['plaid-integration.country_codes' => 'US']);
        $this->journeyConsent($owner, $ids['a'], 'a', 'liabilities', ['liabilities', 'transactions'], $tokens);
        $this->journeyConsent($owner, $ids['a'], 'a', 'investments', ['investments', 'liabilities', 'transactions'], $tokens);
        $this->assertSame('investments,liabilities,transactions', $this->journeyLinkState($ids['a'])['consented_products']);
        $this->travel(2)->days();
        $this->runLiabilityCheck();
        $this->runInvestmentCheck();
        $this->assertGreaterThan(0, DB::table('plaid_liabilities')->where('plaid_item_id', $ids['a'])->count(), 'premise: a liability is stored');
        $this->assertGreaterThan(0, DB::table('plaid_investment_accounts')->where('plaid_item_id', $ids['a'])->count(), 'premise: a holding account is stored');
        $before = array_map(fn (string $id) => $this->journeyLinkState($id), $ids);

        // The administrator changes the setting.
        config(['plaid-integration.country_codes' => $later]);
        $from = count($this->linkPlaid->requests());
        $tokensFrom = count($tokens);

        // (a) takes statements; (b) is repaired; accounts tokens; (c) takes every product.
        $this->journeyConsent($owner, $ids['a'], 'a', 'statements', ['investments', 'liabilities', 'statements', 'transactions'], $tokens);
        $this->journeyToken($owner, $ids['b'], 'b', [], $tokens);
        $repair = $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$ids['b'].'/repaired'));
        $repair->assertOk();
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('active', $this->journeyLinkState($ids['b'])['status'], 'b was repaired');
        foreach (['a', 'b', 'c'] as $role) {
            $this->journeyToken($owner, $ids[$role], $role, ['mode' => 'accounts'], $tokens);
        }
        $this->journeyConsent($owner, $ids['b'], 'b', 'liabilities', ['liabilities', 'transactions'], $tokens);
        $this->journeyConsent($owner, $ids['c'], 'c', 'liabilities', ['liabilities', 'transactions'], $tokens);
        $this->journeyConsent($owner, $ids['c'], 'c', 'investments', ['investments', 'liabilities', 'transactions'], $tokens);
        $this->journeyConsent($owner, $ids['c'], 'c', 'statements', ['investments', 'liabilities', 'statements', 'transactions'], $tokens);

        // Downloads: the sweep, a requested download and a Refresh of every link.
        $this->runSweep(61, 61);
        foreach ($ids as $itemId) {
            $this->requestSync($itemId);
            $this->workQueueOnce();
            $this->assertNoFailedJobs();
        }

        // A bank fetch and its follow-up downloads, and a real-time balance.
        $this->travel(2)->days();
        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$ids['a'].'/bank-fetch'))->assertStatus(202);
        $this->runSweep(16);
        $this->assertNoFailedJobs();
        $checking = DB::table('plaid_accounts')->where('plaid_item_id', $ids['a'])->where('subtype', 'checking')->value('id');
        $this->assertNotNull($checking, 'premise: a has a checking account');
        $this->actingAs($owner, 'api')->postJson($this->api('/accounts/'.$checking.'/realtime-balance'))->assertStatus(202);
        $this->travel(5)->seconds();
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        // The product checks and the health check.
        $this->travel(2)->days();
        $this->runRecurringCheck();
        $this->runLiabilityCheck();
        $this->runInvestmentCheck();
        $this->runStatementCheck();
        $this->runStatementDownloads();
        $lookupsFrom = count($this->linkPlaid->requests());
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertNoFailedJobs();
        $statements = DB::table('plaid_statements')->where('plaid_item_id', $ids['a'])->count();
        $this->assertGreaterThan(0, $statements, 'premise: a statement of a was read');

        $after = array_map(fn (string $id) => $this->journeyLinkState($id), $ids);
        foreach ($ids as $role => $itemId) {
            $this->assertSame($before[$role]['country_codes'], $after[$role]['country_codes'], "{$role}: the setting never wrote a country");
            $this->assertSame($before[$role]['institution_id'], $after[$role]['institution_id'], "{$role}: the institution is as it was");
        }
        $this->assertSame('', $after['a']['country_codes'], 'a still has no stored country');
        $this->assertSame('', $after['b']['country_codes'], 'b still has no stored country');
        $this->assertSame('US,GB', $after['c']['country_codes'], 'c keeps what it was made under');
        foreach ($after as $role => $state) {
            $this->assertSame('active', $state['status'], "{$role} is active and downloading");
        }

        // Removal of (a): its rows go and Plaid is asked to drop it, whatever the setting.
        $removalFrom = count($this->linkPlaid->requests());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['a'].'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $removal = [];
        foreach (DB::select("select name from sqlite_master where type = 'table' and name like 'plaid\\_%' escape '\\'") as $table) {
            if (Schema::hasColumn($table->name, 'plaid_item_id')) {
                $rows = DB::table($table->name)->where('plaid_item_id', $ids['a']);
                if (Schema::hasColumn($table->name, 'deleted_at')) {
                    $rows->whereNull('deleted_at');
                }
                $removal[$table->name] = $rows->count();
            }
        }
        ksort($removal);
        $removal['item row'] = (int) DB::table('plaid_items')->where('id', $ids['a'])->whereNull('deleted_at')->count();

        $all = $this->linkPlaid->requests();
        $this->assertSame([], $this->linkPlaid->unscriptedCalls(), 'every call was scripted');
        $normalise = function (string $text) use ($keys, $owner): string {
            $text = str_replace([$keys['a'], $keys['b'], $keys['c'], (string) $owner->id], ['KEY-A', 'KEY-B', 'KEY-C', 'USER'], $text);
            $text = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', 'UUID', $text);

            return $text;
        };
        $plaid = [];
        foreach (array_slice($all, $from) as $request) {
            $body = $request['body'];
            unset($body['client_id'], $body['secret']);
            $plaid[] = $request['method'].' '.$request['path'].' '.$normalise((string) json_encode($body));
        }
        $lookups = [];
        foreach (array_slice($all, $lookupsFrom, $removalFrom - $lookupsFrom) as $request) {
            if ($request['path'] === self::INSTITUTION_PATH) {
                $lookups[] = $normalise((string) $request['body']['institution_id']).' '.json_encode($request['body']['country_codes'] ?? null);
            }
        }
        sort($plaid);
        sort($lookups);

        return [
            'plaid'   => $plaid,
            'tokens'  => array_map($normalise, array_slice($tokens, $tokensFrom)),
            'lookups' => $lookups,
            'links'   => array_map(fn (array $state) => array_map($normalise, $state), $after),
            'removal' => $removal,
        ];
    }

    #[Test]
    public function an_upgraded_installation_with_every_product_an_error_and_a_narrowed_setting_keeps_every_link_working(): void
    {
        $runs = [];
        foreach (['US', 'CA', 'US,GB'] as $run => $setting) {
            $this->clearPlaidRows();
            $runs[$setting] = $this->journey($setting, $run + 1);
        }

        $base = $runs['US'];
        $this->assertNotEmpty($base['plaid'], 'premise: Plaid was asked');
        $paths = array_unique(array_map(fn (string $line) => explode(' ', $line)[1], $base['plaid']));
        foreach (['/transactions/sync', '/accounts/get', '/transactions/refresh', '/accounts/balance/get', '/liabilities/get', '/investments/holdings/get',
            '/transactions/recurring/get', '/statements/list', '/statements/download', '/institutions/get_by_id', '/item/remove'] as $path) {
            $this->assertContains($path, $paths, "premise: the journey made a {$path} call");
        }
        $this->assertNotEmpty($base['tokens']);
        foreach (['CA', 'US,GB'] as $setting) {
            $this->assertSame($base['plaid'], $runs[$setting]['plaid'], "under {$setting} Plaid is asked what it is asked under the default: same paths, bodies and counts");
            $this->assertSame($base['tokens'], $runs[$setting]['tokens'], "under {$setting} every token carries the link's own countries");
            $this->assertSame($base['lookups'], $runs[$setting]['lookups'], "under {$setting} the institution check carries the links' own countries");
            $this->assertSame($base['links'], $runs[$setting]['links'], "under {$setting} no link changed because of it");
            $this->assertSame($base['removal'], $runs[$setting]['removal'], "under {$setting} removal leaves what it leaves under the default");
        }
        $this->assertSame(
            ['ins_KEY-A ["US"]', 'ins_KEY-B ["US"]', 'ins_KEY-C ["US","GB"]'],
            $base['lookups'],
            'each institution lookup carries the same countries as the tokens of the same link',
        );
        foreach (['plaid_accounts', 'plaid_liabilities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_statements', 'plaid_item_secrets', 'item row'] as $table) {
            $this->assertArrayHasKey($table, $base['removal']);
            $this->assertSame(0, $base['removal'][$table], "removal left no live {$table} row of the link");
        }
    }

    // ---- edge cases -----------------------------------------------------

    /** The countries of the last token request the stand-in saw. */
    private function lastTokenCountries(): mixed
    {
        $bodies = $this->tokenBodies();
        $this->assertNotEmpty($bodies, 'premise: a token was asked for');

        return $bodies[array_key_last($bodies)]['country_codes'] ?? null;
    }

    #[Test]
    public function a_setting_changed_between_the_token_and_the_link_completes_the_link_under_the_new_setting(): void
    {
        $this->travelTo(Carbon::parse(self::ROLLOUT_T0));
        $owner = $this->ownerWithKeys();
        config(['plaid-integration.country_codes' => 'US']);
        $this->tokenAnswers($this->okToken('link-sandbox-mid-1'), $this->okToken('link-sandbox-mid-2'));
        $this->postToken($owner)->assertOk()->assertJsonPath('link_token', 'link-sandbox-mid-1');
        $this->assertSame(['US'], $this->lastTokenCountries(), 'the token was created under US');

        // The administrator changes the setting while Link is open; Link then finishes.
        $itemId = $this->linkUnder($owner, 'mid', 'GB');

        $this->assertSame('GB', $this->storedCountriesOf($itemId), 'the link stores the setting at completion');
        $this->assertSame('active', $this->journeyLinkState($itemId)['status'], 'the link is completed as normal');
        $transactions = $this->actingAs($owner, 'api')->getJson($this->api('/transactions'));
        $transactions->assertOk();
        $this->assertCount(1, $transactions->json('data'), 'and it downloaded');
        $listed = $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $this->assertSame([$itemId], array_column($listed, 'id'));

        // Known limitation: its repair asks for the countries it stored, not the token's.
        $this->breakTheLogin($itemId);
        $this->tokenAnswers($this->okToken('link-sandbox-mid-repair'));
        $this->postToken($owner, ['item_id' => $itemId])->assertOk();
        $this->assertSame(['GB'], $this->lastTokenCountries(), 'pinned: the repair carries the countries stored at completion');
    }

    #[Test]
    public function a_link_whose_country_is_no_longer_offered_is_neither_removed_nor_hidden_nor_marked_and_can_be_repaired(): void
    {
        $this->travelTo(Carbon::parse(self::ROLLOUT_T0));
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'gone', 'US');
        $before = $this->journeyLinkState($itemId);
        $row = (array) DB::table('plaid_items')->where('id', $itemId)->first();

        config(['plaid-integration.country_codes' => 'GB']);

        $this->journeyScript(['gone']);
        $this->requestSync($itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->runSweep(61, 61);
        $this->assertNoFailedJobs();
        $syncs = array_filter($this->linkPlaid->requests(), fn (array $r) => $r['path'] === '/transactions/sync');
        $this->assertGreaterThanOrEqual(2, count($syncs), 'premise: the link downloaded again, by request and by the sweep');
        $this->assertSame($before, $this->journeyLinkState($itemId), 'nothing about its state moved');
        $this->assertNull(DB::table('plaid_items')->where('id', $itemId)->value('deleted_at'));
        $this->assertNull(DB::table('plaid_items')->where('id', $itemId)->value('disconnected_at'));
        $this->assertSame($row['health_problem'], DB::table('plaid_items')->where('id', $itemId)->value('health_problem'));
        $listed = $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $this->assertSame([$itemId], array_column($listed, 'id'), 'it is still listed');
        $this->assertSame('active', $listed[0]['status']);

        // It can be repaired, with its own country.
        $this->breakTheLogin($itemId);
        $this->assertSame('needs_attention', $this->journeyLinkState($itemId)['status'], 'premise: it needs a repair');
        $this->tokenAnswers($this->okToken('link-sandbox-gone-repair'));
        $this->postToken($owner, ['item_id' => $itemId])->assertOk();
        $this->assertSame(['US'], $this->lastTokenCountries(), 'the repair carries the link\'s own country, not GB');
        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'))->assertOk();
        $this->linkPlaid->bind($this->app);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('active', $this->journeyLinkState($itemId)['status'], 'repaired');
    }

    #[Test]
    public function another_node_shows_the_link_as_held_elsewhere_and_neither_repairs_nor_consents_nor_calls_plaid(): void
    {
        $this->travelTo(Carbon::parse(self::ROLLOUT_T0));
        $bridge = $this->enableRecordingBridge();
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'peer', 'US,GB');
        $published = $bridge->published;
        $this->assertNotEmpty($published, 'premise: the bridge recorded what node A wrote');
        $items = array_values(array_filter($bridge->payloadsFor('plaid_items'), fn (array $e) => ($e['tableData']['id'] ?? null) === $itemId));
        $this->assertNotEmpty($items, 'premise: the link was published');
        $this->assertSame('US,GB', $items[array_key_last($items)]['tableData']['country_codes'] ?? null, 'the published link carries its countries');

        // Node B: every plaid_ table empty, then only what the bridge delivers; the owner has keys of their own there.
        $this->clearPlaidRows();
        $this->assertSame(0, DB::table('plaid_items')->count());
        $this->plaid = $this->scriptPlaid();
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        foreach ($published as $entry) {
            $block = ['vout' => [['items' => [['data' => bin2hex($entry['raw'])]]]]];
            $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]));
        }
        $this->sentinelCredentials($owner);
        $this->assertSame('US,GB', $this->storedCountriesOf($itemId), 'premise: node B holds the link with its countries');
        $this->assertSame(0, DB::table('plaid_item_secrets')->count() + DB::table('plaid_item_sync_states')->count(), 'premise: node B holds no token and no sync state');

        $item = $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $this->assertSame($itemId, $item['id'], 'the link is shown');
        $this->assertArrayNotHasKey('country_codes', $item, 'its countries are not shown');

        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId])
            ->assertStatus(409)->assertJsonPath('error', 'link_unavailable');
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities'])
            ->assertStatus(409)->assertJsonPath('error', 'other_node');
        $this->assertSame(0, $this->plaid->requestCount(), 'node B asked Plaid for nothing');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function a_setting_with_an_unsupported_code_still_makes_a_link_with_the_supported_ones_and_it_downloads(): void
    {
        $this->travelTo(Carbon::parse(self::ROLLOUT_T0));
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, 'xx', 'US,XX');

        $this->assertSame('US', $this->storedCountriesOf($itemId), 'only the supported code is stored');
        $this->assertSame('active', $this->journeyLinkState($itemId)['status']);
        $this->assertCount(1, $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'), 'the first download ran');
        $this->linkPlaid->bind($this->app);
        $this->syncAgain($itemId, $this->linkPlaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-xx-2', 'acc-xx-checking')], nextCursor: 'cursor-xx-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $this->journeyAccounts('xx'));
        $this->assertCount(2, $this->actingAs($owner, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'), 'and so does the next');
        $bodies = array_map(fn (array $r) => $r['body'], array_filter($this->linkPlaid->requests(), fn (array $r) => $r['path'] === '/transactions/sync'));
        foreach ($bodies as $body) {
            $this->assertArrayNotHasKey('country_codes', $body);
        }
    }
}
