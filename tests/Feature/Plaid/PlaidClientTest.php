<?php

namespace Tests\Feature\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T014 — the requests the real PlaidClient builds (research R6, R11;
 * contracts/api.md §POST /link-token). Only the HTTP responses are scripted.
 */
class PlaidClientTest extends TestCase
{
    private function clientFor(PlaidCredential $credential): PlaidClient
    {
        return $this->app->make(PlaidClientFactory::class)->forCredential($credential);
    }

    public static function environments(): array
    {
        return [
            'sandbox'    => ['sandbox', 'sandbox.plaid.com'],
            'production' => ['production', 'production.plaid.com'],
        ];
    }

    #[DataProvider('environments')]
    #[Test]
    public function every_method_posts_to_its_path_on_the_credentials_environment_with_the_keys_in_the_body(string $environment, string $host): void
    {
        $user = $this->makeUser();
        $credential = $this->sentinelCredentials($user, $environment);
        $transport = $this->scriptPlaid([
            PlaidResponses::linkTokenCreate(),
            PlaidResponses::publicTokenExchange(),
            PlaidResponses::syncPage(),
            PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]),
            PlaidResponses::itemRemove(),
        ]);
        $client = $this->clientFor($credential);

        $client->createLinkToken($user->id);
        $client->exchangePublicToken('public-sandbox-fixture-0001');
        $client->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null);
        $client->getAccounts(self::SENTINEL_ACCESS_TOKEN);
        $client->removeItem(self::SENTINEL_ACCESS_TOKEN);

        $requests = $transport->requests();
        $this->assertCount(5, $requests);
        $this->assertSame([
            '/link/token/create',
            '/item/public_token/exchange',
            '/transactions/sync',
            '/accounts/get',
            '/item/remove',
        ], $transport->paths());

        foreach ($requests as $request) {
            $this->assertSame('POST', $request['method']);
            $this->assertSame('https', parse_url($request['url'], PHP_URL_SCHEME));
            $this->assertSame($host, $request['host']);
            $this->assertSame(self::SENTINEL_CLIENT_ID, $request['body']['client_id'] ?? null);
            $this->assertSame(self::SENTINEL_SECRET, $request['body']['secret'] ?? null);
            $this->assertStringContainsString('application/json', implode(',', $request['headers']['Content-Type'] ?? []));
        }

        $this->assertSame('public-sandbox-fixture-0001', $requests[1]['body']['public_token'] ?? null);
        foreach ([2, 3, 4] as $i) {
            $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $requests[$i]['body']['access_token'] ?? null);
        }

        // Secrets travel only in the body fields Plaid requires.
        $transport->assertNoSecretInRequestsExcept(
            [self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN],
            ['client_id', 'secret', 'access_token']
        );
    }

    #[Test]
    public function the_methods_return_plaids_decoded_response(): void
    {
        $user = $this->makeUser();
        $this->scriptPlaid([
            PlaidResponses::linkTokenCreate('link-sandbox-fixture-0042', '2026-12-04T15:00:00Z'),
            PlaidResponses::publicTokenExchange(self::SENTINEL_ACCESS_TOKEN, 'item-fixture-0042'),
            PlaidResponses::syncPage(hasMore: true, nextCursor: 'cursor-fixture-42', updateStatus: 'NOT_READY'),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $link = $client->createLinkToken($user->id);
        $exchange = $client->exchangePublicToken('public-sandbox-fixture-0042');
        $page = $client->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null);

        $this->assertSame('link-sandbox-fixture-0042', $link['link_token'] ?? null);
        $this->assertSame('2026-12-04T15:00:00Z', $link['expiration'] ?? null);
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $exchange['access_token'] ?? null);
        $this->assertSame('item-fixture-0042', $exchange['item_id'] ?? null);
        $this->assertTrue($page['has_more'] ?? null);
        $this->assertSame('cursor-fixture-42', $page['next_cursor'] ?? null);
        $this->assertSame('NOT_READY', $page['transactions_update_status'] ?? null);
    }

    #[Test]
    public function a_new_link_token_carries_the_documented_fields(): void
    {
        config(['plaid-integration.country_codes' => ['US', 'CA']]);
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))->createLinkToken($user->id);

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame($user->id, $body['user']['client_user_id'] ?? null);
        $this->assertSame(['transactions'], $body['products'] ?? null);
        $this->assertSame(730, $body['transactions']['days_requested'] ?? null);
        $this->assertSame(['US', 'CA'], $body['country_codes'] ?? null);
        $this->assertSame('en', $body['language'] ?? null);
        $this->assertSame('Clarion', $body['client_name'] ?? null);
        $this->assertArrayNotHasKey('redirect_uri', $body, 'redirect_uri is sent only when stored');
        $this->assertArrayNotHasKey('access_token', $body);
        $this->assertArrayNotHasKey('update', $body);
        $this->assertArrayNotHasKey('webhook', $body, 'no webhook until R2 adds one');
    }

    #[Test]
    public function the_default_country_codes_are_us(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))->createLinkToken($user->id);

        $this->assertSame(['US'], $transport->bodiesFor('/link/token/create')[0]['country_codes'] ?? null);
    }

    #[Test]
    public function a_stored_redirect_uri_is_sent(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);
        $credential = $this->sentinelCredentials($user, 'production', 'https://clarion.example.test/clarion-app/plaid-integration/oauth-return');

        $this->clientFor($credential)->createLinkToken($user->id);

        $this->assertSame(
            'https://clarion.example.test/clarion-app/plaid-integration/oauth-return',
            $transport->bodiesFor('/link/token/create')[0]['redirect_uri'] ?? null
        );
    }

    #[Test]
    public function update_mode_sends_the_access_token_and_no_products(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))
            ->createLinkToken($user->id, self::SENTINEL_ACCESS_TOKEN);

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $body['access_token'] ?? null);
        $this->assertArrayNotHasKey('products', $body);
        $this->assertArrayNotHasKey('update', $body, 'repair mode does not ask for account selection');
        $this->assertSame($user->id, $body['user']['client_user_id'] ?? null);
    }

    #[Test]
    public function update_mode_with_account_selection_enables_it(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))
            ->createLinkToken($user->id, self::SENTINEL_ACCESS_TOKEN, true);

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $body['access_token'] ?? null);
        $this->assertArrayNotHasKey('products', $body);
        $this->assertTrue($body['update']['account_selection_enabled'] ?? null);
    }

    #[Test]
    public function sync_sends_the_configured_page_size_and_omits_a_null_cursor(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::syncPage()]);

        $this->clientFor($this->sentinelCredentials($user))->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null);

        $body = $transport->bodiesFor('/transactions/sync')[0] ?? [];
        $this->assertSame(500, config('plaid-integration.page_size'), 'the default page size is 500');
        $this->assertSame(500, $body['count'] ?? null);
        $this->assertArrayNotHasKey('cursor', $body);
    }

    #[Test]
    public function sync_reads_the_page_size_from_config_and_sends_a_stored_cursor(): void
    {
        config(['plaid-integration.page_size' => 250]);
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::syncPage()]);

        $this->clientFor($this->sentinelCredentials($user))->syncTransactions(self::SENTINEL_ACCESS_TOKEN, 'cursor-fixture-7');

        $body = $transport->bodiesFor('/transactions/sync')[0] ?? [];
        $this->assertSame(250, $body['count'] ?? null);
        $this->assertSame('cursor-fixture-7', $body['cursor'] ?? null);
    }

    #[Test]
    public function get_item_posts_the_keys_and_the_access_token_to_item_get_with_the_pinned_version(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::itemGet('2027-01-01T00:00:00Z')]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->getItem(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/item/get'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $request['body']);
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertSame('2020-09-14', PlaidClient::PLAID_VERSION);
        $this->assertSame('2027-01-01T00:00:00Z', $answer['item']['consent_expiration_time'] ?? null, 'the decoded body is returned');
    }

    #[Test]
    public function get_institution_by_id_posts_the_id_the_country_codes_and_the_status_options(): void
    {
        config(['plaid-integration.country_codes' => ['US', 'CA']]);
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::institution('ins_fixture_9')]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->getInstitutionById('ins_fixture_9');

        $this->assertSame(['/institutions/get_by_id'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame([
            'client_id'      => self::SENTINEL_CLIENT_ID,
            'secret'         => self::SENTINEL_SECRET,
            'institution_id' => 'ins_fixture_9',
            'country_codes'  => ['US', 'CA'],
            'options'        => ['include_optional_metadata' => true, 'include_status' => true],
        ], $request['body']);
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertSame('ins_fixture_9', $answer['institution']['institution_id'] ?? null);
    }

    #[Test]
    public function the_link_token_and_the_institution_lookup_send_the_same_configured_country_codes(): void
    {
        config(['plaid-integration.country_codes' => ['US', 'CA']]);
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate(), PlaidResponses::institution()]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $client->createLinkToken($user->id);
        $client->getInstitutionById('ins_fixture_1');

        $this->assertSame(['US', 'CA'], $transport->bodiesFor('/link/token/create')[0]['country_codes'] ?? null);
        $this->assertSame(['US', 'CA'], $transport->bodiesFor('/institutions/get_by_id')[0]['country_codes'] ?? null);
    }

    #[Test]
    public function a_plaid_error_from_either_new_call_becomes_a_sanitised_plaid_error(): void
    {
        $user = $this->makeUser();
        $this->scriptPlaid([
            PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', str_repeat('d', 300), 400, 'echo '.self::SENTINEL_SECRET.' '.self::SENTINEL_ACCESS_TOKEN),
            PlaidResponses::error('INVALID_INPUT', 'INVALID_INSTITUTION', null, 400, 'echo '.self::SENTINEL_SECRET),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        foreach ([
            fn () => $client->getItem(self::SENTINEL_ACCESS_TOKEN),
            fn () => $client->getInstitutionById('ins_nope'),
        ] as $i => $call) {
            try {
                $call();
                $this->fail('call '.$i.' should have thrown a PlaidError');
            } catch (PlaidError $e) {
                $this->assertSame(['ITEM_LOGIN_REQUIRED', 'INVALID_INSTITUTION'][$i], $e->errorCode);
                $this->assertLessThanOrEqual(255, mb_strlen((string) $e->displayMessage));
                $this->assertStringNotContainsString(self::SENTINEL_SECRET, (string) $e);
                $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, (string) $e);
            }
        }
    }

    #[Test]
    public function the_health_check_client_uses_the_health_timeouts(): void
    {
        config([
            'plaid-integration.health_http_timeout_seconds'         => 7,
            'plaid-integration.health_http_connect_timeout_seconds' => 3,
            'plaid-integration.http_timeout_seconds'                => 30,
            'plaid-integration.http_connect_timeout_seconds'        => 10,
        ]);
        $credential = $this->sentinelCredentials($this->makeUser());

        $health = $this->app->make(PlaidClientFactory::class)->forHealthChecks($credential);
        $download = $this->app->make(PlaidClientFactory::class)->forCredential($credential);

        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };
        $this->assertEquals([7, 3], $timeouts($health), 'health checks use the short timeouts');
        $this->assertEquals([30, 10], $timeouts($download), 'downloads keep theirs');
    }

    #[Test]
    public function the_health_check_client_uses_a_container_bound_client_as_it_is(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::itemGet()]);

        $this->app->make(PlaidClientFactory::class)
            ->forHealthChecks($this->sentinelCredentials($user))
            ->getItem(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/item/get'], $transport->paths(), 'the bound client carried the request');
    }
}
