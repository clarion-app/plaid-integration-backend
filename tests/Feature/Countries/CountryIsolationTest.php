<?php

namespace Tests\Feature\Countries;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DrivesCountryTokens;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * The country setting reaches new links and nothing else. A link made the
 * ordinary way under the default setting is then driven through everything the
 * package does with it (downloads, the checks, the on-demand actions, every
 * read route, removal) once with the default setting and once with an
 * unusual one: the answers and the calls Plaid receives must be the same, and
 * the institution lookup must carry the link's own countries.
 */
class CountryIsolationTest extends TestCase
{
    use DrivesCountryTokens;

    private const T0 = '2026-12-07 09:00:00';

    /** @return array<string, array{0: string|list<string>}> */
    public static function settings(): array
    {
        return [
            'an unsupported code beside a good one' => ['US,XX'],
            'another country only'                  => ['CA'],
            'sixty-five tokens'                     => [implode(',', array_fill(0, 65, 'US'))],
        ];
    }

    private function answer(array $response): callable
    {
        return fn () => $response;
    }

    /** Every Plaid path answers the same way on every run; nothing the package may call is left unscripted. */
    private function scriptEverything(string $key): void
    {
        $plaid = $this->linkPlaid;
        $this->assertNotNull($plaid, 'premise: a link was made first');
        $accounts = [
            PlaidResponses::account('acc-'.$key.'-card', name: 'Fixture card', mask: '1111', type: 'credit', subtype: 'credit card'),
            PlaidResponses::account('acc-'.$key.'-brokerage', name: 'Fixture brokerage', mask: '2222', type: 'investment', subtype: 'brokerage'),
            PlaidResponses::account('acc-'.$key.'-checking', name: 'Fixture checking', mask: '3333', type: 'depository', subtype: 'checking'),
        ];
        $plaid->routeAlways('/transactions/sync', $this->answer(PlaidResponses::syncPage(nextCursor: 'cursor-quiet')));
        $plaid->routeAlways('/accounts/get', $this->answer(PlaidResponses::accountsGet($accounts)));
        $plaid->routeAlways('/accounts/balance/get', $this->answer(PlaidResponses::balanceGet($accounts)));
        $plaid->routeAlways('/item/get', $this->answer(PlaidResponses::itemGet(lastSuccess: '2026-12-06T08:00:00Z')));
        $plaid->routeAlways('/institutions/get_by_id', $this->answer(PlaidResponses::institution('ins_fixture_1')));
        $plaid->routeAlways('/transactions/refresh', $this->answer(PlaidResponses::transactionsRefresh()));
        $plaid->routeAlways('/transactions/recurring/get', $this->answer(PlaidResponses::recurringGet([], [])));
        $plaid->routeAlways('/item/remove', $this->answer(PlaidResponses::itemRemove()));
        foreach (['/liabilities/get', '/investments/holdings/get', '/investments/transactions/get', '/statements/list', '/statements/download'] as $path) {
            $plaid->routeAlways($path, $this->answer(PlaidResponses::error('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED')));
        }
        $plaid->bind($this->app);
    }

    private function normalise(string $text, string $key, User $owner): string
    {
        $text = str_replace([$key, (string) $owner->id], ['KEY', 'USER'], $text);
        $text = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', 'UUID', $text);

        return (string) preg_replace('/("mask":")\d{4}/', '$1MMMM', $text);
    }

    /** The structure of a JSON answer: keys, types and list lengths, never ids or order-dependent values. */
    private function shape(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return ['list', count($value), $value === [] ? null : $this->shape($value[0])];
            }
            ksort($value);

            return array_map(fn ($v) => $this->shape($v), $value);
        }

        return get_debug_type($value);
    }

    /**
     * Link the way spec 137 does under the default setting, then change the
     * setting and drive everything. Returns what Plaid was asked and what each
     * route answered.
     *
     * @param string|list<string> $setting
     * @return array{plaid: list<string>, http: array<string, mixed>, institution: list<list<string>>}
     */
    private function drive(string $key, string|array $setting): array
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->ownerWithKeys();
        $itemId = $this->linkUnder($owner, $key, 'US');
        $this->assertSame('US', $this->storedCountriesOf($itemId));
        $this->scriptEverything($key);
        $from = count($this->linkPlaid->requests());
        $http = [];

        config(['plaid-integration.country_codes' => $setting]);

        // Downloads: a requested one, then the sweep.
        $this->requestSync($itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->runSweep(3);
        $this->assertNoFailedJobs();

        // The health check and its institution lookup.
        $this->predateHealth($itemId);
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));
        $this->assertSame(0, $this->runHealthCheck());

        // The other checks and the logo work.
        $this->predateRecurring($itemId);
        $this->runRecurringCheck();
        $this->runLiabilityCheck();
        $this->runInvestmentCheck();
        $this->runStatementCheck();
        $this->runLogoWork(5);
        $this->assertNoFailedJobs();

        // On-demand actions.
        $this->travel(2)->days();
        $accountId = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->orderBy('plaid_account_id')->value('id');
        $this->assertNotNull($accountId, 'premise: the link has an account');
        $post = $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$itemId.'/bank-fetch'));
        $http['POST bank-fetch'] = [$post->getStatusCode(), $this->shape($post->json())];
        $post = $this->actingAs($owner, 'api')->postJson($this->api('/accounts/'.$accountId.'/realtime-balance'));
        $http['POST realtime-balance'] = [$post->getStatusCode(), $this->shape($post->json())];

        // Every read route.
        $statementId = (string) DB::table('plaid_statements')->value('id');
        $reads = ['credentials', 'items', 'items/'.$itemId, 'transactions', 'recurring', 'investments', 'investments/transactions', 'statements',
            'recurring/00000000-0000-4000-8000-000000000001', 'logos/00000000-0000-4000-8000-000000000002', 'statements/00000000-0000-4000-8000-000000000003/document'];
        if ($statementId !== '') {
            $reads[] = 'statements/'.$statementId.'/document';
        }
        foreach ($reads as $path) {
            $response = $this->actingAs($owner, 'api')->getJson($this->api('/'.$path));
            $http['GET '.$this->normalise($path, $key, $owner)] = [$response->getStatusCode(), $this->shape($response->json())];
        }

        // Removal.
        $response = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId));
        $http['DELETE items'] = [$response->getStatusCode(), $this->shape($response->json())];
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $requests = array_slice($this->linkPlaid->requests(), $from);
        $this->assertSame([], $this->linkPlaid->unscriptedCalls(), 'every call was scripted');
        $lookups = array_values(array_map(fn (array $r) => $r['body']['country_codes'] ?? [], array_filter($requests, fn (array $r) => $r['path'] === self::INSTITUTION_PATH)));

        return [
            'plaid' => array_map(function (array $r) use ($key, $owner) {
                $body = $r['body'];
                unset($body['client_id'], $body['secret']);

                return $r['method'].' '.$r['path'].' '.$this->normalise((string) json_encode($body), $key, $owner);
            }, $requests),
            'http' => $http,
            'institution' => $lookups,
        ];
    }

    /** @param string|list<string> $setting */
    #[DataProvider('settings')]
    #[Test]
    public function an_unusual_setting_changes_nothing_a_link_does_after_it_is_made(string|array $setting): void
    {
        $base = $this->drive('base', 'US');
        $this->assertNotSame([], $base['plaid'], 'premise: the run made Plaid calls');
        $this->assertNotSame([], $base['institution'], 'premise: the health check looked the institution up');

        $other = $this->drive('other', $setting);

        $this->assertSame($base['plaid'], $other['plaid'], 'the same calls with the same bodies');
        $this->assertSame($base['http'], $other['http'], 'the same answers');
        $this->assertSame($base['institution'], $other['institution']);
        foreach ($other['institution'] as $countries) {
            $this->assertSame(['US'], $countries, 'the institution lookup carries the link\'s own countries');
        }
    }

    /** @param string|list<string> $setting */
    #[DataProvider('settings')]
    #[Test]
    public function the_provider_boots_with_an_unusual_setting_and_asserts_nothing_about_it(string|array $setting): void
    {
        config(['plaid-integration.country_codes' => $setting]);
        $provider = $this->app->getProvider(PlaidIntegrationServiceProvider::class);
        $this->assertNotNull($provider, 'premise: the package provider is registered');

        $provider->boot();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function the_application_boots_and_serves_with_an_unusual_setting(): void
    {
        foreach (['US,XX', 'CA'] as $setting) {
            config(['plaid-integration.country_codes' => $setting]);
            $owner = $this->ownerWithKeys();
            $this->actingAs($owner, 'api')->getJson($this->api('/credentials'))->assertOk();
            $this->actingAs($owner, 'api')->getJson($this->api('/items'))->assertOk();
        }
    }
}
