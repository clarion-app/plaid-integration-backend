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
    use \Tests\Support\HandlesStatementDocuments;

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

    // Spec 142 (research R1; contracts/api.md §Outbound): the two billed calls.

    #[Test]
    public function refresh_transactions_posts_the_keys_and_the_access_token_and_nothing_else(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::transactionsRefresh()]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->refreshTransactions(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/transactions/refresh'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $request['body']);
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertIsArray($answer);
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function get_realtime_balance_asks_for_one_account_and_sends_no_minimum_update_time(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 110.5, available: 100.25)])]);

        $this->clientFor($this->sentinelCredentials($user))->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1');

        $this->assertSame(['/accounts/balance/get'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
            'options'      => ['account_ids' => ['acc-1']],
        ], $request['body'], 'exactly these keys: no min_last_updated_datetime (D9)');
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function get_realtime_balance_returns_exactly_current_and_available_of_the_requested_account(): void
    {
        $user = $this->makeUser();
        $this->scriptPlaid([PlaidResponses::balanceGet([
            PlaidResponses::account('acc-other', current: 999.5, available: 888.5, limit: '5000.00'),
            PlaidResponses::account('acc-1', name: 'Wanted', current: 110.5, available: 100.25, limit: '2500.00'),
        ])]);

        $balance = $this->clientFor($this->sentinelCredentials($user))->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1');

        $this->assertSame(['current' => '110.5', 'available' => '100.25'], $balance, 'strings, the requested account only, nothing else read');
    }

    #[Test]
    public function get_realtime_balance_keeps_a_19_digit_amount_exact(): void
    {
        $user = $this->makeUser();
        $answer = PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 0, available: 0)]);
        $answer['body'] = str_replace(
            ['"available":0', '"current":0'],
            ['"available":1234567890123456789', '"current":9876543210987654321.25'],
            json_encode($answer['body'])
        );
        $this->assertStringContainsString('"current":9876543210987654321.25', $answer['body'], 'premise: the wire carries the exact token');
        $this->scriptPlaid([$answer]);

        $balance = $this->clientFor($this->sentinelCredentials($user))->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1');

        $this->assertSame(['current' => '9876543210987654321.25', 'available' => '1234567890123456789'], $balance);
    }

    #[Test]
    public function get_realtime_balance_reads_an_omitted_or_null_available_as_null(): void
    {
        $user = $this->makeUser();
        $omitted = PlaidResponses::account('acc-1', current: 110.5);
        unset($omitted['balances']['available']);
        $this->scriptPlaid([
            PlaidResponses::balanceGet([$omitted]),
            PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 110.5, available: null)]),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $this->assertSame(['current' => '110.5', 'available' => null], $client->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1'), 'omitted');
        $this->assertSame(['current' => '110.5', 'available' => null], $client->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1'), 'null');
    }

    #[Test]
    public function get_realtime_balance_returns_null_when_the_answer_does_not_hold_the_account(): void
    {
        $user = $this->makeUser();
        $this->scriptPlaid([
            PlaidResponses::balanceGet([]),
            PlaidResponses::balanceGet([PlaidResponses::account('acc-other', current: 5.5, available: 5.5)]),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $this->assertNull($client->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1'), 'an empty accounts list');
        $this->assertNull($client->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1'), 'only other accounts');
    }

    #[Test]
    public function an_error_answer_to_either_billed_call_throws_a_sanitised_plaid_error_with_the_token_code(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([
            PlaidResponses::error('ITEM_ERROR', 'PRODUCT_NOT_ENABLED', str_repeat('d', 300), 400, 'echo '.self::SENTINEL_SECRET.' '.self::SENTINEL_ACCESS_TOKEN),
            PlaidResponses::error('RATE_LIMIT_EXCEEDED', 'BALANCE_LIMIT', null, 429, 'echo '.self::SENTINEL_SECRET),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        foreach ([
            fn () => $client->refreshTransactions(self::SENTINEL_ACCESS_TOKEN),
            fn () => $client->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1'),
        ] as $i => $call) {
            try {
                $call();
                $this->fail('call '.$i.' should have thrown a PlaidError');
            } catch (PlaidError $e) {
                $this->assertSame(['PRODUCT_NOT_ENABLED', 'BALANCE_LIMIT'][$i], $e->errorCode);
                $this->assertStringNotContainsString(self::SENTINEL_SECRET, (string) $e);
                $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, (string) $e);
            }
        }
        $this->assertSame(['/transactions/refresh', '/accounts/balance/get'], $transport->paths());
    }

    #[Test]
    public function the_bank_fetch_and_realtime_balance_clients_carry_their_own_timeouts(): void
    {
        config([
            'plaid-integration.bank_fetch_http_timeout_seconds'         => 10,
            'plaid-integration.bank_fetch_http_connect_timeout_seconds' => 5,
            'plaid-integration.balance_http_timeout_seconds'            => 60,
            'plaid-integration.balance_http_connect_timeout_seconds'    => 5,
            'plaid-integration.http_timeout_seconds'                    => 30,
            'plaid-integration.http_connect_timeout_seconds'            => 10,
        ]);
        $credential = $this->sentinelCredentials($this->makeUser());
        $factory = $this->app->make(PlaidClientFactory::class);

        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };

        $this->assertEquals([10, 5], $timeouts($factory->forBankFetch($credential)), 'a fetch holds a web request, so it is short');
        $this->assertEquals([60, 5], $timeouts($factory->forRealtimeBalance($credential)), 'a reading runs in a queued job');
        $this->assertEquals([30, 10], $timeouts($factory->forCredential($credential)), 'downloads keep theirs');
    }

    #[Test]
    public function the_billed_call_clients_use_a_container_bound_client_as_they_are(): void
    {
        $user = $this->makeUser();
        $credential = $this->sentinelCredentials($user);
        $transport = $this->scriptPlaid([
            PlaidResponses::transactionsRefresh(),
            PlaidResponses::balanceGet([PlaidResponses::account('acc-1', current: 1.5, available: 1.5)]),
        ]);
        $factory = $this->app->make(PlaidClientFactory::class);

        $factory->forBankFetch($credential)->refreshTransactions(self::SENTINEL_ACCESS_TOKEN);
        $factory->forRealtimeBalance($credential)->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'acc-1');

        $this->assertSame(['/transactions/refresh', '/accounts/balance/get'], $transport->paths(), 'the bound client carried both requests');
    }

    // Spec 143 (research R1, R15; contracts/api.md §Outbound): the recurring streams call.

    private const RECURRING_USER = '8a6f2c1e-0d4b-4f7a-9c3e-143000000042';

    #[Test]
    public function get_recurring_streams_posts_the_keys_and_the_access_token_and_nothing_else(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::recurringGet(
            [PlaidResponses::stream(['stream_id' => 'in-1'])],
            [PlaidResponses::stream(['stream_id' => 'out-1'])],
        )]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/transactions/recurring/get'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $request['body'], 'no account_ids and no options (D12)');
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertSame('2020-09-14', PlaidClient::PLAID_VERSION);
        $this->assertSame('in-1', $answer['inflow_streams'][0]['stream_id'] ?? null, 'the decoded body is returned');
        $this->assertSame('out-1', $answer['outflow_streams'][0]['stream_id'] ?? null);
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function get_recurring_streams_keeps_every_amount_an_exact_string_a_19_digit_one_included(): void
    {
        $user = $this->makeUser();
        $answer = PlaidResponses::recurringGet(
            [PlaidResponses::stream(['stream_id' => 'in-1'])],
            [PlaidResponses::stream(['stream_id' => 'out-1', 'average_amount' => ['amount' => 15.99], 'last_amount' => ['amount' => 16.0]])],
        );
        $answer['body'] = str_replace(
            ['"amount":-2500.5,"iso_currency_code":"USD","unofficial_currency_code":null},"last_amount"', '"amount":-2500.5,"iso_currency_code":"USD","unofficial_currency_code":null},"first_date"'],
            ['"amount":1234567890123456789,"iso_currency_code":"USD","unofficial_currency_code":null},"last_amount"', '"amount":9876543210987654321.25,"iso_currency_code":"USD","unofficial_currency_code":null},"first_date"'],
            json_encode($answer['body'])
        );
        $this->assertStringContainsString('"amount":9876543210987654321.25', $answer['body'], 'premise: the wire carries the exact token');
        $this->scriptPlaid([$answer]);

        $body = $this->clientFor($this->sentinelCredentials($user))->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame('1234567890123456789', $body['inflow_streams'][0]['average_amount']['amount'] ?? null);
        $this->assertSame('9876543210987654321.25', $body['inflow_streams'][0]['last_amount']['amount'] ?? null);
        $this->assertSame('15.99', $body['outflow_streams'][0]['average_amount']['amount'] ?? null, 'strings, never floats');
        $this->assertSame('16', $body['outflow_streams'][0]['last_amount']['amount'] ?? null, 'a whole number stays as it came');
    }

    #[Test]
    public function an_error_answer_to_the_recurring_call_throws_a_sanitised_plaid_error_with_the_token_code(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([
            PlaidResponses::error('ITEM_ERROR', 'PRODUCT_NOT_READY', str_repeat('d', 300), 400, 'echo '.self::SENTINEL_SECRET.' '.self::SENTINEL_ACCESS_TOKEN),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        try {
            $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('the call should have thrown a PlaidError');
        } catch (PlaidError $e) {
            $this->assertSame('PRODUCT_NOT_READY', $e->errorCode);
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, (string) $e);
            $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, (string) $e);
        }
        $this->assertSame(['/transactions/recurring/get'], $transport->paths(), 'the request was made');
    }

    #[Test]
    public function the_recurring_client_carries_its_own_timeouts_and_defaults_to_thirty_and_ten(): void
    {
        $this->assertSame(30, config('plaid-integration.recurring_http_timeout_seconds'), 'the shipped default');
        $this->assertSame(10, config('plaid-integration.recurring_http_connect_timeout_seconds'), 'the shipped default');
        config([
            'plaid-integration.http_timeout_seconds'                    => 45,
            'plaid-integration.http_connect_timeout_seconds'            => 12,
            'plaid-integration.recurring_http_timeout_seconds'          => 25,
            'plaid-integration.recurring_http_connect_timeout_seconds'  => 7,
        ]);
        $credential = $this->sentinelCredentials($this->makeUser());
        $factory = $this->app->make(PlaidClientFactory::class);

        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };

        $this->assertEquals([25, 7], $timeouts($factory->forRecurringStreams($credential)), 'its own keys, not the download ones');
        $this->assertEquals([45, 12], $timeouts($factory->forCredential($credential)), 'downloads keep theirs');
    }

    #[Test]
    public function the_recurring_client_uses_a_container_bound_client_as_it_is(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::recurringGet([], [])]);

        $answer = $this->app->make(PlaidClientFactory::class)
            ->forRecurringStreams($this->sentinelCredentials($user))
            ->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/transactions/recurring/get'], $transport->paths(), 'the bound client carried the request');
        $this->assertSame([], $answer['inflow_streams'] ?? null);
        $this->assertSame([], $answer['outflow_streams'] ?? null);
    }

    #[Test]
    public function the_stand_in_recurring_mode_answers_a_body_the_parser_accepts_with_three_streams(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'recurring_streams']);
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forRecurringStreams($this->sentinelCredentials($this->makeUser()));

        $body = $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/transactions/recurring/get'], array_map(fn (array $r) => $r['path'], $server->requests()), 'the real Guzzle client reached the stand-in');
        $parsed = \ClarionApp\PlaidIntegration\Sync\RecurringAnswer::parse($body, self::RECURRING_USER);
        $this->assertIsArray($parsed, 'the body is a valid streams answer');
        $this->assertCount(3, $parsed, 'one inflow salary stream and two outflow streams');
        $this->assertSame(['inflow', 'outflow', 'outflow'], array_values(array_map(fn (array $s) => $s['direction'] ?? null, $parsed)));
        foreach ($parsed as $stream) {
            $this->assertNotSame('[]', $stream['transaction_ids'] ?? '[]', 'each stream has transaction ids');
            $this->assertNotNull($stream['average_currency_code'] ?? null);
            $this->assertNotNull($stream['last_currency_code'] ?? null);
        }
    }

    #[Test]
    public function the_stand_in_serves_its_options_long_text_and_given_ids(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'recurring_streams', 'long_text' => true, 'transaction_ids' => ['txn-x-1', 'txn-x-2', 'txn-x-3']]);
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forRecurringStreams($this->sentinelCredentials($this->makeUser()));

        $body = $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);

        $first = $body['inflow_streams'][0] ?? [];
        $this->assertSame(600, mb_strlen((string) ($first['description'] ?? '')), 'the description is 600 characters');
        $this->assertGreaterThan(600, strlen((string) ($first['description'] ?? '')), 'and multibyte');
        $this->assertSame(['txn-x-1', 'txn-x-2', 'txn-x-3'], $first['transaction_ids'] ?? null);
    }

    #[Test]
    public function path_keyed_control_answers_one_path_from_its_own_list_while_another_keeps_the_list_form(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'ok_json', 'body' => ['item' => ['item_id' => 'item-from-the-list-form']]]);
        $server->scriptFor(
            '/transactions/recurring/get',
            ['mode' => 'plaid_error', 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCT_NOT_READY'],
            ['mode' => 'recurring_streams'],
        );
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forRecurringStreams($this->sentinelCredentials($this->makeUser()));

        try {
            $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('the first answer for the recurring path is its error');
        } catch (PlaidError $e) {
            $this->assertSame('PRODUCT_NOT_READY', $e->errorCode, 'a real PlaidError from the stand-in');
        }
        $this->assertSame('item-from-the-list-form', $client->getItem(self::SENTINEL_ACCESS_TOKEN)['item']['item_id'] ?? null, 'another path keeps answering from the list form');

        $second = $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);
        $third = $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);
        $this->assertCount(1, $second['inflow_streams'] ?? [], 'then its own next behaviour');
        $this->assertCount(1, $third['inflow_streams'] ?? [], 'the last behaviour is kept for every later request');
        $this->assertSame('item-from-the-list-form', $client->getItem(self::SENTINEL_ACCESS_TOKEN)['item']['item_id'] ?? null, 'and the other path is unchanged');

        $this->assertSame(
            ['/transactions/recurring/get', '/item/get', '/transactions/recurring/get', '/transactions/recurring/get', '/item/get'],
            array_map(fn (array $r) => $r['path'], $server->requests())
        );
    }

    #[Test]
    public function a_list_form_control_file_becomes_the_star_key_when_a_path_is_scripted(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'rate_limited']);
        $server->scriptFor('/transactions/recurring/get', ['mode' => 'recurring_streams']);
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forRecurringStreams($this->sentinelCredentials($this->makeUser()));

        try {
            $client->getItem(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('the earlier list form still answers every other path');
        } catch (PlaidError $e) {
            $this->assertSame('TRANSACTIONS_SYNC_LIMIT', $e->errorCode, 'the stand-in rate_limited answer');
        }

        $answer = $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN);

        $this->assertCount(1, $answer['inflow_streams'] ?? [], 'the keyed path answers from its own list');
        $this->assertSame(['/item/get', '/transactions/recurring/get'], array_map(fn (array $r) => $r['path'], $server->requests()));
    }

    // The liabilities call and the link token's product arguments.

    private const LIABILITIES_USER = '8a6f2c1e-0d4b-4f7a-9c3e-144000000042';

    #[Test]
    public function get_liabilities_posts_the_keys_and_the_access_token_and_nothing_else(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::liabilitiesGet([PlaidResponses::creditLiability('acc-card')])]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->getLiabilities(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/liabilities/get'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $request['body'], 'no options and no account_ids');
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertSame('acc-card', $answer['liabilities']['credit'][0]['account_id'] ?? null, 'the decoded body is returned');
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function get_liabilities_keeps_every_number_the_exact_string_plaid_sent(): void
    {
        $user = $this->makeUser();
        $answer = PlaidResponses::liabilitiesGet(
            [PlaidResponses::creditLiability('acc-card', [
                'aprs'                  => [['apr_percentage' => '__A__', 'apr_type' => 'purchase_apr', 'balance_subject_to_apr' => '__B__', 'interest_charge_amount' => 0]],
                'last_payment_amount'   => '__C__',
                'last_statement_balance' => '__D__',
                'minimum_payment_amount' => '__E__',
            ])],
            [PlaidResponses::studentLiability('acc-student', ['interest_rate_percentage' => '__F__'])],
            [PlaidResponses::mortgageLiability('acc-mortgage', ['interest_rate' => ['percentage' => '__G__', 'type' => 'fixed']])],
        );
        $answer['body'] = strtr(json_encode($answer['body']), [
            '"__A__"' => '15.2412345678',
            '"__B__"' => '123456789012345.6789',
            '"__C__"' => '0',
            '"__D__"' => '-12.5',
            '"__E__"' => '1e-5',
            '"__F__"' => '5.25',
            '"__G__"' => '3.875',
        ]);
        $this->assertStringContainsString('"minimum_payment_amount":1e-5', $answer['body'], 'premise: the wire carries the exact token');
        $this->scriptPlaid([$answer]);

        $body = $this->clientFor($this->sentinelCredentials($user))->getLiabilities(self::SENTINEL_ACCESS_TOKEN);

        $credit = $body['liabilities']['credit'][0] ?? [];
        $this->assertSame('15.2412345678', $credit['aprs'][0]['apr_percentage'] ?? null);
        $this->assertSame('123456789012345.6789', $credit['aprs'][0]['balance_subject_to_apr'] ?? null);
        $this->assertSame('0', $credit['last_payment_amount'] ?? null);
        $this->assertSame('-12.5', $credit['last_statement_balance'] ?? null);
        $this->assertSame('1e-5', $credit['minimum_payment_amount'] ?? null, 'an exponent form stays text');
        $this->assertSame('5.25', $body['liabilities']['student'][0]['interest_rate_percentage'] ?? null);
        $this->assertSame('3.875', $body['liabilities']['mortgage'][0]['interest_rate']['percentage'] ?? null, 'percentage is an exact key for liabilities');
    }

    #[Test]
    public function an_error_answer_to_the_liabilities_call_throws_a_sanitised_plaid_error_with_the_token_code(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([
            PlaidResponses::error('ITEM_ERROR', 'NO_LIABILITY_ACCOUNTS', str_repeat('d', 300), 400, 'echo '.self::SENTINEL_SECRET.' '.self::SENTINEL_ACCESS_TOKEN),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        try {
            $client->getLiabilities(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('the call should have thrown a PlaidError');
        } catch (PlaidError $e) {
            $this->assertSame('NO_LIABILITY_ACCOUNTS', $e->errorCode);
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, (string) $e);
            $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, (string) $e);
        }
        $this->assertSame(['/liabilities/get'], $transport->paths(), 'the request was made');
    }

    #[Test]
    public function the_liabilities_client_carries_its_own_timeouts_and_defaults_to_thirty_and_ten(): void
    {
        $this->assertSame(30, config('plaid-integration.liabilities_http_timeout_seconds'), 'the shipped default');
        $this->assertSame(10, config('plaid-integration.liabilities_http_connect_timeout_seconds'), 'the shipped default');
        config([
            'plaid-integration.http_timeout_seconds'                     => 45,
            'plaid-integration.http_connect_timeout_seconds'             => 12,
            'plaid-integration.liabilities_http_timeout_seconds'         => 25,
            'plaid-integration.liabilities_http_connect_timeout_seconds' => 7,
        ]);
        $credential = $this->sentinelCredentials($this->makeUser());
        $factory = $this->app->make(PlaidClientFactory::class);

        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };

        $this->assertEquals([25, 7], $timeouts($factory->forLiabilities($credential)), 'its own keys, not the download ones');
        $this->assertEquals([45, 12], $timeouts($factory->forCredential($credential)), 'downloads keep theirs');
    }

    #[Test]
    public function the_liabilities_client_uses_a_container_bound_client_as_it_is(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::liabilitiesGet()]);

        $answer = $this->app->make(PlaidClientFactory::class)
            ->forLiabilities($this->sentinelCredentials($user))
            ->getLiabilities(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/liabilities/get'], $transport->paths(), 'the bound client carried the request');
        $this->assertArrayHasKey('liabilities', $answer);
    }

    #[Test]
    public function the_other_endpoints_decode_exactly_as_before_and_percentage_stays_a_float_there(): void
    {
        $user = $this->makeUser();

        $sync = ['added' => [['transaction_id' => 't1', 'amount' => 12.5, 'percentage' => 1.5, 'ratio' => 0.25]], 'modified' => [], 'removed' => [], 'has_more' => false, 'next_cursor' => 'c', 'transactions_update_status' => 'NOT_READY'];
        $accounts = ['accounts' => [['account_id' => 'a1', 'balances' => ['available' => 5, 'current' => 7.25, 'limit' => 5000, 'percentage' => 2.5, 'ratio' => 1.75]]], 'item' => ['item_id' => 'i']];
        $recurring = ['inflow_streams' => [['stream_id' => 's1', 'average_amount' => ['amount' => -2500.5], 'percentage' => 3.5, 'weight' => 0.5]], 'outflow_streams' => []];
        $item = ['item' => ['item_id' => 'i', 'percentage' => 4.5, 'weight' => 1.25], 'status' => ['transactions' => ['last_successful_update' => null]]];
        $balance = ['accounts' => [['account_id' => 'a1', 'balances' => ['available' => 5.5, 'current' => 7, 'percentage' => 6.5, 'ratio' => 0.125]]]];

        $this->scriptPlaid([
            ['status' => 200, 'body' => $sync],
            ['status' => 200, 'body' => $accounts],
            ['status' => 200, 'body' => $recurring],
            ['status' => 200, 'body' => $item],
            ['status' => 200, 'body' => $balance],
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $this->assertSame(
            ['added' => [['transaction_id' => 't1', 'amount' => '12.5', 'percentage' => 1.5, 'ratio' => 0.25]]] + $sync,
            $client->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null),
            '/transactions/sync: the amount is the exact string, the percentage a float'
        );
        $this->assertSame(
            ['accounts' => [['account_id' => 'a1', 'balances' => ['available' => '5', 'current' => '7.25', 'limit' => '5000', 'percentage' => 2.5, 'ratio' => 1.75]]], 'item' => ['item_id' => 'i']],
            $client->getAccounts(self::SENTINEL_ACCESS_TOKEN),
            '/accounts/get'
        );
        $this->assertSame(
            ['inflow_streams' => [['stream_id' => 's1', 'average_amount' => ['amount' => '-2500.5'], 'percentage' => 3.5, 'weight' => 0.5]], 'outflow_streams' => []],
            $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN),
            '/transactions/recurring/get'
        );
        $this->assertSame($item, $client->getItem(self::SENTINEL_ACCESS_TOKEN), '/item/get');
        $balances = $client->getRealtimeBalance(self::SENTINEL_ACCESS_TOKEN, 'a1');
        $this->assertSame(['current' => '7', 'available' => '5.5'], $balances, '/accounts/balance/get still returns exactly current and available as strings');
    }

    #[Test]
    public function a_new_link_token_with_no_new_argument_is_byte_identical_to_before(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))->createLinkToken($user->id);

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'products', 'transactions'], array_keys($body), 'exactly today\'s keys, in today\'s order');
        $this->assertArrayNotHasKey('optional_products', $body);
        $this->assertArrayNotHasKey('additional_consented_products', $body);
        $this->assertArrayNotHasKey('required_if_supported_products', $body);
        $this->assertSame(['transactions'], $body['products'] ?? null);
    }

    #[Test]
    public function a_new_link_token_can_ask_for_an_optional_product_without_touching_products(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))->createLinkToken($user->id, optionalProducts: ['liabilities']);

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(['transactions'], $body['products'] ?? null, 'the required product is unchanged');
        $this->assertSame(['liabilities'], $body['optional_products'] ?? null);
        $this->assertSame(730, $body['transactions']['days_requested'] ?? null);
        $this->assertArrayNotHasKey('required_if_supported_products', $body, 'only optional_products is asked for, never a conditional product');
        $this->assertArrayNotHasKey('additional_consented_products', $body);
        $this->assertArrayNotHasKey('access_token', $body);
    }

    #[Test]
    public function an_update_token_for_a_consent_step_sends_the_additional_consented_products_and_no_products(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))->createLinkToken(
            $user->id,
            self::SENTINEL_ACCESS_TOKEN,
            false,
            updateProducts: \ClarionApp\PlaidIntegration\Plaid\ConsentProducts::updateShape('liabilities'),
        );

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $body['access_token'] ?? null);
        $this->assertSame(['liabilities'], $body['additional_consented_products'] ?? null);
        $this->assertArrayNotHasKey('products', $body, 'Plaid wants additional_consented_products, not products');
        $this->assertArrayNotHasKey('optional_products', $body);
        $this->assertArrayNotHasKey('update', $body);
    }

    #[Test]
    public function an_update_token_without_the_new_arguments_is_unchanged(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->clientFor($this->sentinelCredentials($user))->createLinkToken($user->id, self::SENTINEL_ACCESS_TOKEN, true);

        $body = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(['account_selection_enabled' => true], $body['update'] ?? null);
        foreach (['products', 'optional_products', 'additional_consented_products', 'required_if_supported_products'] as $key) {
            $this->assertArrayNotHasKey($key, $body, $key);
        }
    }

    #[Test]
    public function the_stand_in_liabilities_mode_answers_a_body_the_parser_accepts_with_three_accounts(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'liabilities']);
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forLiabilities($this->sentinelCredentials($this->makeUser()));

        $body = $client->getLiabilities(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/liabilities/get'], array_map(fn (array $r) => $r['path'], $server->requests()), 'the real Guzzle client reached the stand-in');
        $parsed = \ClarionApp\PlaidIntegration\Sync\LiabilityAnswer::parse($body, self::LIABILITIES_USER);
        $this->assertIsArray($parsed, 'the body is a valid liabilities answer');
        $this->assertCount(3, $parsed, 'one card, one student loan and one mortgage');
        $this->assertSame(['credit', 'student', 'mortgage'], array_values(array_map(fn (array $v) => $v['kind'] ?? null, $parsed)));
        $this->assertCount(3, json_decode(array_values($parsed)[0]['aprs'], true), 'the card has three APRs, two of them special');
        $this->assertSame(['purchase_apr', 'special', 'special'], array_column(json_decode(array_values($parsed)[0]['aprs'], true), 'type'));
    }

    #[Test]
    public function the_stand_in_liabilities_mode_serves_its_options(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(
            ['mode' => 'liabilities', 'only' => ['credit'], 'aprs' => 17, 'account_ids' => ['credit' => 'acc-other']],
            ['mode' => 'liabilities', 'odd_numbers' => true],
            ['mode' => 'liabilities', 'long_text' => true],
        );
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forLiabilities($this->sentinelCredentials($this->makeUser()));

        $first = $client->getLiabilities(self::SENTINEL_ACCESS_TOKEN);
        $this->assertSame('acc-other', $first['liabilities']['credit'][0]['account_id'] ?? null);
        $this->assertCount(17, $first['liabilities']['credit'][0]['aprs'] ?? []);
        $this->assertArrayHasKey('student', $first['liabilities']);
        $this->assertNull($first['liabilities']['student'], '`only` leaves the other arrays JSON null');
        $this->assertNull($first['liabilities']['mortgage']);

        $odd = $client->getLiabilities(self::SENTINEL_ACCESS_TOKEN);
        $this->assertSame('15.2412345678', $odd['liabilities']['credit'][0]['aprs'][0]['apr_percentage'] ?? null);
        $this->assertSame('1e-5', $odd['liabilities']['student'][0]['interest_rate_percentage'] ?? null);
        $this->assertSame('-1.5E+2', $odd['liabilities']['student'][0]['last_payment_amount'] ?? null);
        $this->assertSame('12345678901234567890', $odd['liabilities']['student'][0]['origination_principal_amount'] ?? null);
        $this->assertSame('999999999999999.99995', $odd['liabilities']['student'][0]['outstanding_interest_amount'] ?? null);
        $this->assertSame('9999.9999995', $odd['liabilities']['mortgage'][0]['interest_rate']['percentage'] ?? null);

        $long = $client->getLiabilities(self::SENTINEL_ACCESS_TOKEN);
        $this->assertSame(600, mb_strlen((string) ($long['liabilities']['student'][0]['loan_name'] ?? '')));
        $this->assertGreaterThan(600, strlen((string) ($long['liabilities']['student'][0]['loan_name'] ?? '')), 'multibyte');
        $this->assertSame(600, mb_strlen((string) ($long['liabilities']['mortgage'][0]['loan_term'] ?? '')));
    }

    #[Test]
    public function the_stand_in_item_get_mode_answers_the_scripted_product_lists(): void
    {
        $server = $this->startPlaidStandIn();
        $server->script(
            ['mode' => 'item_get', 'consented_products' => ['liabilities', 'transactions'], 'products' => ['transactions'], 'billed_products' => ['transactions'], 'available_products' => ['investments']],
            ['mode' => 'item_get', 'omit' => ['item.billed_products']],
            ['mode' => 'item_get', 'long_list' => true],
        );
        $server->bind($this->app);
        $client = $this->app->make(PlaidClientFactory::class)->forHealthChecks($this->sentinelCredentials($this->makeUser()));

        $first = $client->getItem(self::SENTINEL_ACCESS_TOKEN);
        $this->assertSame(['liabilities', 'transactions'], $first['item']['consented_products'] ?? null);
        $this->assertSame(['transactions'], $first['item']['products'] ?? null);
        $this->assertSame(['transactions'], $first['item']['billed_products'] ?? null);
        $this->assertSame(['investments'], $first['item']['available_products'] ?? null);

        $omitted = $client->getItem(self::SENTINEL_ACCESS_TOKEN);
        $this->assertArrayNotHasKey('billed_products', $omitted['item']);
        $this->assertArrayNotHasKey('consented_products', $omitted['item']);

        $long = $client->getItem(self::SENTINEL_ACCESS_TOKEN);
        $this->assertGreaterThan(255, strlen(implode(',', $long['item']['consented_products'] ?? [])));
    }

    #[Test]
    public function the_item_and_institution_fixtures_are_byte_identical_with_no_new_argument(): void
    {
        $item = PlaidResponses::itemGet();
        $this->assertSame(['transactions'], $item['body']['item']['billed_products']);
        $this->assertSame([], $item['body']['item']['available_products']);
        $this->assertArrayNotHasKey('products', $item['body']['item']);
        $this->assertArrayNotHasKey('consented_products', $item['body']['item']);
        $this->assertSame(
            ['item_id', 'institution_id', 'institution_name', 'available_products', 'billed_products', 'consent_expiration_time', 'error', 'update_type', 'webhook'],
            array_keys($item['body']['item'])
        );

        $granted = PlaidResponses::itemGet(products: ['transactions'], billedProducts: ['liabilities'], consentedProducts: ['liabilities', 'transactions'], availableProducts: ['investments']);
        $this->assertSame(['liabilities', 'transactions'], $granted['body']['item']['consented_products']);
        $this->assertSame(['transactions'], $granted['body']['item']['products']);
        $this->assertSame(['liabilities'], $granted['body']['item']['billed_products']);
        $this->assertSame(['investments'], $granted['body']['item']['available_products']);

        $institution = PlaidResponses::institution();
        $this->assertSame(['transactions'], $institution['body']['institution']['products']);
        $this->assertSame(['liabilities', 'transactions'], PlaidResponses::institution(products: ['liabilities', 'transactions'])['body']['institution']['products']);
    }

    // The two investments calls.

    #[Test]
    public function get_investment_holdings_posts_the_keys_and_the_access_token_and_no_options(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::investmentHoldings(
            PlaidResponses::investmentAccountList(),
            [PlaidResponses::investmentHolding('acc-brokerage', 'sec-1')],
            [PlaidResponses::investmentSecurity('sec-1')],
        )]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->getInvestmentHoldings(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/investments/holdings/get'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $request['body'], 'no options and no account_ids: a closed account would turn the answer into an error');
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertSame('acc-brokerage', $answer['holdings'][0]['account_id'] ?? null, 'the decoded body is returned');
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function get_investment_transactions_posts_the_window_and_the_page_and_nothing_else(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([
            PlaidResponses::investmentTransactions([], 0, [], []),
            PlaidResponses::investmentTransactions([], 0, [], []),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $client->getInvestmentTransactions(self::SENTINEL_ACCESS_TOKEN, '2024-12-06', '2026-12-06', 0);
        config(['plaid-integration.investments_page_size' => 250]);
        $client->getInvestmentTransactions(self::SENTINEL_ACCESS_TOKEN, '2026-11-06', '2026-12-06', 750);

        $this->assertSame(['/investments/transactions/get', '/investments/transactions/get'], $transport->paths());
        [$first, $second] = $transport->requests();
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
            'start_date'   => '2024-12-06',
            'end_date'     => '2026-12-06',
            'options'      => ['count' => 500, 'offset' => 0],
        ], $first['body'], 'the page size is investments_page_size (500 by default); no async_update, no account_ids');
        $this->assertSame(['count' => 250, 'offset' => 750], $second['body']['options'], 'the page size is read from config at each call');
        $this->assertSame('2026-11-06', $second['body']['start_date']);
        foreach ([$first, $second] as $request) {
            $this->assertArrayNotHasKey('async_update', $request['body']['options']);
            $this->assertArrayNotHasKey('account_ids', $request['body']['options']);
            $this->assertArrayNotHasKey('account_ids', $request['body']);
        }
    }

    #[Test]
    public function the_two_investment_calls_keep_every_exact_key_number_the_exact_string_plaid_sent(): void
    {
        $user = $this->makeUser();
        $holdings = PlaidResponses::investmentHoldings(
            PlaidResponses::investmentAccountList(),
            [PlaidResponses::investmentHolding('acc-brokerage', 'sec-1', [
                'quantity' => '__Q__', 'institution_price' => '__P__', 'institution_value' => '__V__', 'cost_basis' => '__C__',
            ])],
            [PlaidResponses::investmentSecurity('sec-1')],
        );
        $holdings['body'] = strtr(json_encode($holdings['body']), [
            '"__Q__"' => '0.0000000092', '"__P__"' => '0.12345678901', '"__V__"' => '1e-7', '"__C__"' => '-12.5',
        ]);
        $this->assertStringContainsString('"institution_value":1e-7', $holdings['body'], 'premise: the wire carries the exact token');

        $transactions = PlaidResponses::investmentTransactions(
            [PlaidResponses::investmentTransaction('itx-1', 'acc-brokerage', 'sec-1', '2026-12-01', [
                'quantity' => '__Q__', 'price' => '__P__', 'fees' => '__F__', 'amount' => '__A__',
            ])],
            1,
            [],
            [],
        );
        $transactions['body'] = strtr(json_encode($transactions['body']), [
            '"__Q__"' => '12345678901234567890123', '"__P__"' => '0.12345678905', '"__F__"' => '0', '"__A__"' => '0.000412',
        ]);
        $this->scriptPlaid([$holdings, $transactions]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $held = $client->getInvestmentHoldings(self::SENTINEL_ACCESS_TOKEN)['holdings'][0];
        $this->assertSame('0.0000000092', $held['quantity']);
        $this->assertSame('0.12345678901', $held['institution_price'], 'an 11-decimal price keeps every digit');
        $this->assertSame('1e-7', $held['institution_value'], 'an exponent form stays text');
        $this->assertSame('-12.5', $held['cost_basis']);

        $made = $client->getInvestmentTransactions(self::SENTINEL_ACCESS_TOKEN, '2026-01-01', '2026-12-06', 0)['investment_transactions'][0];
        $this->assertSame('12345678901234567890123', $made['quantity'], 'a 23-digit quantity keeps every digit');
        $this->assertSame('0.12345678905', $made['price']);
        $this->assertSame('0', $made['fees']);
        $this->assertSame('0.000412', $made['amount'], 'amount stays exact through the money keys');
    }

    #[Test]
    public function a_number_after_one_of_the_new_keys_stays_a_float_on_every_other_endpoint(): void
    {
        $user = $this->makeUser();
        $extra = ['price' => 1.5, 'quantity' => 2.25, 'fees' => 0.5, 'institution_price' => 3.5, 'institution_value' => 4.5, 'cost_basis' => 5.5];
        $answers = [
            'sync'      => PlaidResponses::syncPage(),
            'accounts'  => PlaidResponses::accountsGet([PlaidResponses::account('acc-1')]),
            'liab'      => PlaidResponses::liabilitiesGet(),
            'item'      => PlaidResponses::itemGet(),
            'recurring' => PlaidResponses::recurringGet([], []),
        ];
        foreach ($answers as $label => $answer) {
            $answers[$label]['body'] = $answer['body'] + $extra;
        }
        $this->scriptPlaid(array_values($answers));
        $client = $this->clientFor($this->sentinelCredentials($user));

        $bodies = [
            'sync'      => $client->syncTransactions(self::SENTINEL_ACCESS_TOKEN, null),
            'accounts'  => $client->getAccounts(self::SENTINEL_ACCESS_TOKEN),
            'liab'      => $client->getLiabilities(self::SENTINEL_ACCESS_TOKEN),
            'item'      => $client->getItem(self::SENTINEL_ACCESS_TOKEN),
            'recurring' => $client->getRecurringStreams(self::SENTINEL_ACCESS_TOKEN),
        ];
        foreach ($bodies as $label => $body) {
            foreach ($extra as $key => $value) {
                $this->assertArrayHasKey($key, $body, "{$label}: {$key}");
                $this->assertSame($value, $body[$key], "{$label}: {$key} is decoded exactly as before (a float)");
            }
        }
    }

    #[Test]
    public function the_investment_clients_carry_their_own_timeouts_and_default_to_thirty_and_one_hundred_fifty(): void
    {
        $this->assertSame(30, config('plaid-integration.investments_holdings_timeout_seconds'), 'the shipped default');
        $this->assertSame(150, config('plaid-integration.investments_transactions_timeout_seconds'), 'the shipped default');
        $this->assertSame(10, config('plaid-integration.investments_http_connect_timeout_seconds'), 'the shipped default');

        $credential = $this->sentinelCredentials($this->makeUser());
        $factory = $this->app->make(PlaidClientFactory::class);
        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };

        config([
            'plaid-integration.http_timeout_seconds'                       => 45,
            'plaid-integration.http_connect_timeout_seconds'               => 12,
            'plaid-integration.liabilities_http_timeout_seconds'           => 25,
        ]);
        $this->assertEquals([30, 10], $timeouts($factory->forInvestmentHoldings($credential)));
        $this->assertEquals([150, 10], $timeouts($factory->forInvestmentTransactions($credential)));

        config([
            'plaid-integration.investments_holdings_timeout_seconds'     => 22,
            'plaid-integration.investments_transactions_timeout_seconds' => 90,
            'plaid-integration.investments_http_connect_timeout_seconds' => 6,
        ]);
        $this->assertEquals([22, 6], $timeouts($factory->forInvestmentHoldings($credential)), 'read from config at each call');
        $this->assertEquals([90, 6], $timeouts($factory->forInvestmentTransactions($credential)));

        $this->assertEquals([45, 12], $timeouts($factory->forCredential($credential)), 'downloads keep theirs');
        $this->assertEquals([25, 10], $timeouts($factory->forLiabilities($credential)), 'liabilities keep theirs');
    }

    #[Test]
    public function the_investment_clients_use_a_container_bound_client_as_they_are(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([
            PlaidResponses::investmentHoldings([], [], []),
            PlaidResponses::investmentTransactions([], 0, [], []),
        ]);
        $factory = $this->app->make(PlaidClientFactory::class);
        $credential = $this->sentinelCredentials($user);

        $factory->forInvestmentHoldings($credential)->getInvestmentHoldings(self::SENTINEL_ACCESS_TOKEN);
        $factory->forInvestmentTransactions($credential)->getInvestmentTransactions(self::SENTINEL_ACCESS_TOKEN, '2026-01-01', '2026-12-06', 0);

        $this->assertSame(['/investments/holdings/get', '/investments/transactions/get'], $transport->paths(), 'the bound client carried both requests');
    }

    #[Test]
    public function the_stand_in_investment_modes_answer_bodies_the_real_client_decodes_with_exact_numbers(): void
    {
        $server = $this->startPlaidStandIn();
        $server->scriptFor('/investments/holdings/get', ['mode' => 'investment_holdings', 'odd_numbers' => true]);
        $server->scriptFor('/investments/transactions/get', ['mode' => 'investment_transactions', 'total' => 3, 'odd_numbers' => true]);
        $server->bind($this->app, 5.0);
        $factory = $this->app->make(PlaidClientFactory::class);
        $credential = $this->sentinelCredentials($this->makeUser());

        $holdings = $factory->forInvestmentHoldings($credential)->getInvestmentHoldings(self::SENTINEL_ACCESS_TOKEN);
        $transactions = $factory->forInvestmentTransactions($credential)->getInvestmentTransactions(self::SENTINEL_ACCESS_TOKEN, '2026-01-01', '2026-12-06', 0);

        $this->assertSame(['/investments/holdings/get', '/investments/transactions/get'], array_map(fn (array $r) => $r['path'], $server->requests()), 'the real Guzzle client reached the stand-in');
        $this->assertSame('0', $holdings['holdings'][0]['quantity']);
        $this->assertSame('999999999999999999.9999995', $holdings['holdings'][1]['institution_value']);
        $this->assertSame('1e-7', $transactions['investment_transactions'][0]['fees']);
        $this->assertSame('-12.5', $transactions['investment_transactions'][0]['amount']);
        $this->assertSame(3, $transactions['total_investment_transactions']);
        $this->assertSame(0, $server->requests()[1]['body']['options']['offset'], 'the stand-in logs the request body');
        $this->assertSame('2026-01-01', $server->requests()[1]['body']['start_date']);
    }

    // ---- Statements ----

    #[Test]
    public function list_statements_posts_the_keys_and_the_access_token_and_nothing_else(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [PlaidResponses::statement('stmt-1', 3, 2026, '2026-04-01')]),
        ])]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->listStatements(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame(['/statements/list'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
        ], $request['body']);
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertSame('stmt-1', $answer['accounts'][0]['statements'][0]['statement_id'] ?? null, 'the decoded body is returned');
        $this->assertSame(3, $answer['accounts'][0]['statements'][0]['month'] ?? null, 'a month stays an integer');
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function refresh_statements_posts_the_keys_the_access_token_and_the_two_dates(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([['status' => 200, 'body' => ['request_id' => 'req-refresh-1']]]);

        $answer = $this->clientFor($this->sentinelCredentials($user))->refreshStatements(self::SENTINEL_ACCESS_TOKEN, '2026-10-01', '2026-12-05');

        $this->assertSame(['/statements/refresh'], $transport->paths());
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
            'start_date'   => '2026-10-01',
            'end_date'     => '2026-12-05',
        ], $transport->lastRequest()['body']);
        $this->assertSame('req-refresh-1', $answer['request_id'] ?? null);
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);
    }

    #[Test]
    public function an_error_answer_to_the_list_or_refresh_call_throws_a_sanitised_plaid_error_with_the_code(): void
    {
        $user = $this->makeUser();
        $this->scriptPlaid([
            PlaidResponses::error('ITEM_ERROR', 'PRODUCT_NOT_READY', 'a display message', 400),
            PlaidResponses::error('INVALID_INPUT', 'INVALID_API_KEYS', 'a display message', 401),
        ]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        foreach ([['listStatements', [self::SENTINEL_ACCESS_TOKEN], 'PRODUCT_NOT_READY'], ['refreshStatements', [self::SENTINEL_ACCESS_TOKEN, '2026-10-01', '2026-12-05'], 'INVALID_API_KEYS']] as [$method, $arguments, $code]) {
            try {
                $client->{$method}(...$arguments);
                $this->fail("{$method} must throw");
            } catch (PlaidError $e) {
                $this->assertSame($code, $e->errorCode, $method);
                $this->assertStringNotContainsString(self::SENTINEL_SECRET, (string) json_encode([$e->getMessage(), $e->errorCode]), $method);
            }
        }
    }

    #[Test]
    public function the_statements_clients_carry_their_own_timeouts_and_default_to_thirty_and_ten(): void
    {
        $this->assertSame(30, config('plaid-integration.statements_list_timeout_seconds'), 'the shipped default');
        $this->assertSame(30, config('plaid-integration.statements_refresh_timeout_seconds'), 'the shipped default');
        $this->assertSame(10, config('plaid-integration.statements_http_connect_timeout_seconds'), 'the shipped default');

        $credential = $this->sentinelCredentials($this->makeUser());
        $factory = $this->app->make(PlaidClientFactory::class);
        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };

        config(['plaid-integration.http_timeout_seconds' => 45, 'plaid-integration.http_connect_timeout_seconds' => 12]);
        $this->assertEquals([30, 10], $timeouts($factory->forStatements($credential)));
        $this->assertEquals([30, 10], $timeouts($factory->forStatementRefresh($credential)));

        config([
            'plaid-integration.statements_list_timeout_seconds'      => 22,
            'plaid-integration.statements_refresh_timeout_seconds'   => 17,
            'plaid-integration.statements_http_connect_timeout_seconds' => 6,
        ]);
        $this->assertEquals([22, 6], $timeouts($factory->forStatements($credential)), 'the list client reads its own key at each call');
        $this->assertEquals([17, 6], $timeouts($factory->forStatementRefresh($credential)), 'the refresh client times out at 17 while the list stays 22');

        $this->assertEquals([45, 12], $timeouts($factory->forCredential($credential)), 'downloads keep theirs');
        $this->assertEquals([30, 10], $timeouts($factory->forInvestmentHoldings($credential)), 'investments keep theirs');
    }

    #[Test]
    public function the_statements_clients_use_a_container_bound_client_as_they_are(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([
            PlaidResponses::statementsList([]),
            ['status' => 200, 'body' => ['request_id' => 'req-refresh-1']],
        ]);
        $factory = $this->app->make(PlaidClientFactory::class);
        $credential = $this->sentinelCredentials($user);

        $factory->forStatements($credential)->listStatements(self::SENTINEL_ACCESS_TOKEN);
        $factory->forStatementRefresh($credential)->refreshStatements(self::SENTINEL_ACCESS_TOKEN, '2026-10-01', '2026-12-05');

        $this->assertSame(['/statements/list', '/statements/refresh'], $transport->paths(), 'the bound client carried both requests');
    }

    /** @return array<string, array{0: array<string, mixed>}> arguments of createLinkToken() that exist on main */
    public static function existingLinkTokenArguments(): array
    {
        return [
            'a new link'                         => [[]],
            'a new link with an optional product' => [['optionalProducts' => ['liabilities']]],
            'a new link with two optional products' => [['optionalProducts' => ['liabilities', 'investments']]],
            'an update with account selection'   => [['accessToken' => self::SENTINEL_ACCESS_TOKEN, 'accountSelection' => true]],
            'an update for liabilities'          => [['accessToken' => self::SENTINEL_ACCESS_TOKEN, 'updateProducts' => ['additional_consented_products' => ['liabilities']]]],
            'an update for investments'          => [['accessToken' => self::SENTINEL_ACCESS_TOKEN, 'updateProducts' => ['additional_consented_products' => ['investments']]]],
        ];
    }

    #[DataProvider('existingLinkTokenArguments')]
    #[Test]
    public function a_link_token_body_is_byte_identical_with_product_options_null_or_empty(array $arguments): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate(), PlaidResponses::linkTokenCreate(), PlaidResponses::linkTokenCreate()]);
        $client = $this->clientFor($this->sentinelCredentials($user, redirectUri: 'https://clarion.test/oauth-return'));

        $client->createLinkToken($user->id, ...$arguments);
        $client->createLinkToken($user->id, ...$arguments, productOptions: null);
        $client->createLinkToken($user->id, ...$arguments, productOptions: []);

        $bodies = array_map(fn ($body) => json_encode($body), $transport->bodiesFor('/link/token/create'));
        $this->assertCount(3, $bodies);
        $this->assertSame($bodies[0], $bodies[1], 'null is the same bytes');
        $this->assertSame($bodies[0], $bodies[2], 'an empty list is the same bytes');
    }

    #[Test]
    public function product_options_for_statements_are_merged_after_optional_products_and_nothing_else_changes(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate(), PlaidResponses::linkTokenCreate()]);
        $client = $this->clientFor($this->sentinelCredentials($user));
        $options = ['statements' => ['start_date' => '2024-12-05', 'end_date' => '2026-12-05']];

        $client->createLinkToken($user->id, optionalProducts: ['liabilities', 'investments']);
        $client->createLinkToken($user->id, optionalProducts: ['liabilities', 'investments', 'statements'], productOptions: $options);

        [$without, $with] = $transport->bodiesFor('/link/token/create');
        $this->assertSame(['transactions'], $with['products'], 'the required product is unchanged');
        $this->assertSame(['liabilities', 'investments', 'statements'], $with['optional_products']);
        $this->assertSame($options['statements'], $with['statements']);
        $this->assertSame(['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user', 'products', 'transactions', 'optional_products', 'statements'], array_keys($with), 'the statements object comes right after optional_products');
        $this->assertSame(array_slice(array_keys($without), 0, 9), array_slice(array_keys($with), 0, 9), 'everything before it is as without');
        $this->assertArrayNotHasKey('statements', $without);
    }

    #[Test]
    public function product_options_never_reach_an_update_mode_body_and_the_update_shape_is_merged_as_before(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate(), PlaidResponses::linkTokenCreate()]);
        $client = $this->clientFor($this->sentinelCredentials($user));
        $shape = ['products' => ['statements'], 'statements' => ['start_date' => '2024-12-05', 'end_date' => '2026-12-05']];

        $client->createLinkToken($user->id, self::SENTINEL_ACCESS_TOKEN, false, updateProducts: $shape);
        $client->createLinkToken($user->id, self::SENTINEL_ACCESS_TOKEN, false, updateProducts: $shape, productOptions: ['statements' => ['start_date' => '1999-01-01', 'end_date' => '1999-01-02']]);

        [$plain, $withOptions] = $transport->bodiesFor('/link/token/create');
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $plain['access_token']);
        $this->assertSame(['statements'], $plain['products'], 'the update shape supplies products for statements');
        $this->assertSame($shape['statements'], $plain['statements']);
        $this->assertSame($plain, $withOptions, 'product options are for a new link only');
        $this->assertArrayNotHasKey('additional_consented_products', $plain, 'Plaid refuses statements there');
        $this->assertArrayNotHasKey('optional_products', $plain);
    }

    // ---- Statement documents (T037; research R4, D10-D13) ----

    private const DOWNLOAD_ID = 'plaid-statement-0001';
    private const DOWNLOAD_ROW = '22222222-2222-4222-8222-222222222222';

    private function downloadClient(): PlaidClient
    {
        return $this->app->make(PlaidClientFactory::class)->forStatementDownload($this->sentinelCredentials($this->makeUser()));
    }

    /**
     * The stand-in with a real Guzzle client bound to it. $received is filled
     * with the body bytes curl handed over for the last request.
     */
    private function documentStandIn(float $timeout = 30.0, ?int &$received = null): \Tests\Support\PlaidStandInServer
    {
        $server = $this->startPlaidStandIn();
        $server->bind($this->app, $timeout, ['on_stats' => function (\GuzzleHttp\TransferStats $stats) use (&$received) {
            $received = (int) ($stats->getHandlerStats()['size_download'] ?? 0);
        }]);

        return $server;
    }

    private function downloadRequests(\Tests\Support\PlaidStandInServer $server): int
    {
        return count(array_filter($server->requests(), fn (array $r) => $r['path'] === '/statements/download'));
    }

    private function assertNoSecretsIn(PlaidError $e): void
    {
        $text = json_encode([$e->getMessage(), $e->errorCode, $e->errorType, $e->displayMessage, $e->requestId, $e->httpStatus]);
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $text, 'the error carries no part of the request or of Plaid error_message');
        }
    }

    #[Test]
    public function download_statement_posts_the_keys_the_access_token_and_the_statement_id_with_the_usual_headers_and_fills_the_sink(): void
    {
        $user = $this->makeUser();
        $pdf = PlaidResponses::statementPdf(5000, 'request-shape');
        $hash = hash('sha256', $pdf);
        $transport = $this->scriptPlaid([]);
        $transport->push(new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($pdf), 'Plaid-Content-Hash' => $hash], $pdf));
        $sink = $this->newSink();

        $returned = $this->clientFor($this->sentinelCredentials($user))->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertSame(['/statements/download'], $transport->paths());
        $request = $transport->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('sandbox.plaid.com', $request['host']);
        $this->assertSame([
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'access_token' => self::SENTINEL_ACCESS_TOKEN,
            'statement_id' => self::DOWNLOAD_ID,
        ], $request['body'], 'the keys travel in the body, as for every other call');
        $this->assertSame([PlaidClient::PLAID_VERSION], $request['headers']['Plaid-Version'] ?? null);
        $this->assertStringContainsString('application/json', implode(',', $request['headers']['Content-Type'] ?? []));
        $transport->assertNoSecretInRequestsExcept([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN]);

        $this->assertSame($hash, $returned, 'the validated Plaid-Content-Hash header comes back');
        $this->assertNull($sink->verdict());
        $this->assertSame(strlen($pdf), $sink->result()['plaintextBytes'] ?? null, 'the body landed in the sink');
        $this->assertSame($hash, $sink->result()['sha256'] ?? null);
    }

    #[Test]
    public function a_scripted_answer_whose_content_length_is_over_the_cap_is_refused_in_on_headers_and_no_byte_reaches_the_sink(): void
    {
        config(['plaid-integration.statements_max_document_bytes' => 1048576]);
        $user = $this->makeUser();
        $pdf = PlaidResponses::statementPdf(1048577, 'scripted-over');
        $transport = $this->scriptPlaid([]);
        $transport->push(new \GuzzleHttp\Psr7\Response(200, ['Content-Length' => (string) strlen($pdf), 'Plaid-Content-Hash' => hash('sha256', $pdf)], $pdf));
        $sink = $this->newSink();

        $this->clientFor($this->sentinelCredentials($user))->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertSame('too_large', $sink->verdict(), 'the method returns normally and the sink holds the verdict');
        $this->assertNull($sink->result());
        $this->assertSame([], $this->storedFileNames(), 'no file was made');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> stand-in options, whether the header is returned */
    public static function hashHeaders(): array
    {
        $hex = str_repeat('ab', 32);

        return [
            'lower-case hex'          => [['hash_header' => $hex], true],
            'upper-case hex'          => [['hash_header' => strtoupper($hex)], true],
            'the real digest'         => [[], true],
            '63 characters'           => [['hash_header' => substr($hex, 0, 63)], false],
            '65 characters'           => [['hash_header' => $hex.'a'], false],
            '64 characters, not hex'  => [['hash_header' => str_repeat('g', 64)], false],
            'base64 of the digest'    => [['base64_hash' => true], false],
            'no header'               => [['omit_hash' => true], false],
        ];
    }

    #[DataProvider('hashHeaders')]
    #[Test]
    public function the_content_hash_is_returned_only_when_the_header_is_64_hex_characters_and_the_body_is_stored_either_way(array $options, bool $returned): void
    {
        $server = $this->documentStandIn();
        $server->script(['mode' => 'statement_pdf', 'size' => 4096] + $options);
        $sink = $this->newSink();

        $hash = $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        if ($returned) {
            $this->assertIsString($hash);
            $this->assertMatchesRegularExpression('/^[0-9a-fA-F]{64}$/', $hash);
        } else {
            $this->assertNull($hash, 'a header that is not 64 hex characters is treated as absent');
        }
        $this->assertNull($sink->verdict());
        $this->assertSame(4096, $sink->result()['plaintextBytes'] ?? null, 'a body is never refused for its header');
    }

    #[Test]
    public function a_twenty_mebibyte_document_is_never_held_in_memory_whole(): void
    {
        $marker = 'MEM-'.bin2hex(random_bytes(6));
        $size = 20 * 1024 * 1024;
        $server = $this->documentStandIn(60.0);
        $server->script(['mode' => 'statement_pdf', 'size' => $size, 'marker' => $marker]);
        $client = $this->downloadClient();
        $sink = $this->newSink();

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $hash = $client->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
        $growth = memory_get_peak_usage() - $before;

        $this->assertLessThan(8 * 1024 * 1024, $growth, 'the process peak grew by '.round($growth / 1048576, 1).' MiB for a 20 MiB document');
        $this->assertNull($sink->verdict());
        $this->assertSame($size, $sink->result()['plaintextBytes'] ?? null);
        $this->assertSame($hash, $sink->result()['sha256'] ?? null, 'the digest of what was written is the digest Plaid sent');
        $this->assertSame(hash('sha256', $server->downloadedBytes(self::DOWNLOAD_ID)), $sink->result()['sha256']);
    }

    #[Test]
    public function a_content_length_over_the_cap_rejects_the_transfer_in_on_headers_before_any_body_byte(): void
    {
        config(['plaid-integration.statements_max_document_bytes' => 1048576]);
        $received = null;
        $server = $this->documentStandIn(30.0, $received);
        $server->script(['mode' => 'statement_pdf', 'size' => 4 * 1048576]);
        $sink = $this->newSink();

        $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertSame('too_large', $sink->verdict());
        $this->assertSame(0, $received, 'curl handed over no body byte: the transfer was rejected once the headers were read');
        $this->assertSame([], $this->storedFileNames());
        $this->assertSame(1, $server->statementDownloads()[self::DOWNLOAD_ID] ?? 0, 'Plaid was asked once');
    }

    #[Test]
    public function with_no_content_length_the_transfer_is_cut_soon_after_the_cap(): void
    {
        config(['plaid-integration.statements_max_document_bytes' => 1048576]);
        $received = null;
        $server = $this->documentStandIn(30.0, $received);
        $server->script(['mode' => 'statement_pdf', 'size' => 8 * 1048576, 'no_content_length' => true]);
        $sink = $this->newSink();

        $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertSame('too_large', $sink->verdict());
        $this->assertGreaterThan(0, $received, 'premise: the bytes came, since nothing announced them');
        $this->assertLessThan(1048576 + 65536, $received, 'fewer than the cap plus 64 KiB were received of 8 MiB');
        $this->assertSame([], $this->storedFileNames(), 'the partial file is gone');
    }

    #[Test]
    public function a_content_length_that_lies_low_is_judged_by_the_bytes_that_arrive(): void
    {
        config(['plaid-integration.statements_max_document_bytes' => 1048576]);
        $server = $this->documentStandIn();
        $size = 1572864;
        $server->script(['mode' => 'statement_pdf', 'size' => $size, 'lie_content_length' => true]);
        $sink = $this->newSink();

        $hash = $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertNull($sink->verdict(), 'the announced length is under the cap, so the transfer starts');
        $this->assertSame(intdiv($size, 2), $sink->result()['plaintextBytes'] ?? null, 'what is kept is what arrived, counted by the sink');
        $this->assertNotSame($hash, $sink->result()['sha256'] ?? null, 'the digest of what arrived is not the digest of the whole document, which the caller will see');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function plaidFailures(): array
    {
        return [
            'ITEM_LOGIN_REQUIRED'          => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED']],
            'PRODUCT_NOT_READY'            => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCT_NOT_READY']],
            'PRODUCTS_NOT_SUPPORTED'       => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED']],
            'ADDITIONAL_CONSENT_REQUIRED'  => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ADDITIONAL_CONSENT_REQUIRED']],
            'INVALID_API_KEYS'             => [['mode' => 'plaid_error', 'status' => 401, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_API_KEYS']],
            'RATE_LIMIT_EXCEEDED'          => [['mode' => 'rate_limited', 'error_code' => 'RATE_LIMIT']],
            'INTERNAL_SERVER_ERROR'        => [['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'INSTITUTION_DOWN'             => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'INSTITUTION_DOWN']],
            'an unknown code'              => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'BRAND_NEW_ERROR', 'error_code' => 'SOMETHING_NEW']],
            'no display message'           => [['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => null]],
            'an HTML 502'                  => [['mode' => 'html_502']],
        ];
    }

    #[DataProvider('plaidFailures')]
    #[Test]
    public function a_plaid_failure_to_a_download_is_the_same_plaid_error_a_json_call_gives_for_the_same_answer(array $answer): void
    {
        $server = $this->documentStandIn();
        $server->scriptFor('/accounts/get', $answer)->scriptFor('/statements/download', $answer);
        $client = $this->downloadClient();

        try {
            $client->getAccounts(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('premise: the JSON call fails for this answer');
        } catch (PlaidError $expected) {
        }

        $sink = $this->newSink();
        try {
            $client->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
            $this->fail('a Plaid failure must be thrown as a PlaidError');
        } catch (PlaidError $actual) {
            $this->assertSame($expected->httpStatus, $actual->httpStatus);
            $this->assertSame($expected->errorType, $actual->errorType);
            $this->assertSame($expected->errorCode, $actual->errorCode);
            $this->assertSame($expected->requestId, $actual->requestId);
            $this->assertSame($expected->displayMessage, $actual->displayMessage);
            $this->assertLessThanOrEqual(255, mb_strlen((string) $actual->displayMessage));
            $this->assertNoSecretsIn($actual);
        }

        $this->assertNull($sink->verdict(), 'a Plaid failure is not a refused document');
        $this->assertSame([], $this->storedFileNames(), 'nothing was kept');
        $this->assertSame(1, $this->downloadRequests($server), 'one request, no retry');
    }

    #[Test]
    public function a_one_mebibyte_error_body_is_read_for_at_most_64_kib_and_a_cut_json_body_is_a_server_failure(): void
    {
        $server = $this->documentStandIn();
        $server->scriptFor('/statements/download', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => str_repeat('A', 1048576)]);
        $sink = $this->newSink();

        try {
            $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
            $this->fail('a 500 must throw');
        } catch (PlaidError $e) {
            $this->assertSame(PlaidError::CODE_SERVER, $e->errorCode, 'the cut makes the body unparsable, so the status decides');
            $this->assertSame(500, $e->httpStatus);
            $this->assertNoSecretsIn($e);
        }

        $this->assertSame(65536, strlen($sink->errorBody()), 'the sink kept exactly the first 64 KiB of a body of over a mebibyte');
        $this->assertSame([], $this->storedFileNames());
    }

    #[Test]
    public function a_large_error_body_under_64_kib_is_still_classified_and_its_display_message_cut(): void
    {
        $server = $this->documentStandIn();
        $server->scriptFor('/statements/download', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => str_repeat('B', 40000)]);
        $sink = $this->newSink();

        try {
            $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
            $this->fail('a 400 must throw');
        } catch (PlaidError $e) {
            $this->assertSame('ITEM_LOGIN_REQUIRED', $e->errorCode);
            $this->assertSame('ITEM_ERROR', $e->errorType);
            $this->assertSame(255, mb_strlen((string) $e->displayMessage), 'the display message is cut as for any other call');
            $this->assertNoSecretsIn($e);
        }
        $this->assertGreaterThan(40000, strlen($sink->errorBody()));
        $this->assertLessThan(65536, strlen($sink->errorBody()));
    }

    #[Test]
    public function a_connection_dropped_part_way_through_the_body_is_a_network_failure_and_the_partial_file_is_deleted(): void
    {
        $server = $this->documentStandIn();
        $server->script(['mode' => 'statement_pdf', 'size' => 1048576, 'truncate_after' => 300000]);
        $sink = $this->newSink();

        try {
            $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
            $this->fail('a truncated body must throw');
        } catch (PlaidError $e) {
            $this->assertSame(PlaidError::CODE_NETWORK, $e->errorCode);
            $this->assertNull($e->httpStatus);
            $this->assertNoSecretsIn($e);
        }

        $this->assertNull($sink->verdict());
        $this->assertSame([], $this->storedFileNames(), 'the partial document was deleted');
    }

    #[Test]
    public function a_refused_connection_and_a_timeout_are_network_failures_with_nothing_written(): void
    {
        \Tests\Support\PlaidStandInServer::bindRefused($this->app);
        $sink = $this->newSink();
        try {
            $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
            $this->fail('a refused connection must throw');
        } catch (PlaidError $e) {
            $this->assertSame(PlaidError::CODE_NETWORK, $e->errorCode);
            $this->assertNoSecretsIn($e);
        }
        $this->assertSame([], $this->storedFileNames());

        $server = $this->documentStandIn(1.0);
        $server->script(['mode' => 'statement_pdf', 'size' => 4096, 'sleep_past_timeout' => 3]);
        $slow = $this->newSink('33333333-3333-4333-8333-333333333333');
        try {
            $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $slow);
            $this->fail('a timeout must throw');
        } catch (PlaidError $e) {
            $this->assertSame(PlaidError::CODE_NETWORK, $e->errorCode);
            $this->assertNoSecretsIn($e);
        }
        $this->assertSame([], $this->storedFileNames());
    }

    /** @return array<string, array{0: string}> */
    public static function notDocuments(): array
    {
        return ['an HTML page' => ['html'], 'a JSON object with status 200' => ['json200'], 'an empty body' => ['empty']];
    }

    #[DataProvider('notDocuments')]
    #[Test]
    public function a_200_that_is_not_a_pdf_is_a_verdict_on_the_sink_and_never_a_server_failure(string $kind): void
    {
        $server = $this->documentStandIn();
        $server->script(['mode' => 'statement_pdf', 'not_pdf' => $kind]);
        $sink = $this->newSink();

        $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertSame('not_pdf', $sink->verdict(), 'the method returns normally; the caller reads the verdict');
        $this->assertNull($sink->result());
        $this->assertSame([], $this->storedFileNames(), 'nothing is kept');
    }

    #[Test]
    public function a_wrong_hash_header_is_returned_for_the_caller_to_compare_and_the_client_does_not_judge_it(): void
    {
        $server = $this->documentStandIn();
        $server->script(['mode' => 'statement_pdf', 'size' => 4096, 'wrong_hash' => true]);
        $sink = $this->newSink();

        $hash = $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $hash);
        $this->assertNull($sink->verdict());
        $this->assertNotSame($hash, $sink->result()['sha256'] ?? null, 'the two digests differ and both are available');
    }

    #[Test]
    public function a_download_does_not_change_how_the_same_client_decodes_a_json_answer_afterwards(): void
    {
        $server = $this->documentStandIn();
        $server->scriptFor('/statements/download', ['mode' => 'statement_pdf', 'size' => 4096]);
        $server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => ['accounts' => [['account_id' => 'acc-1']], 'request_id' => 'req-after']]);
        $client = $this->downloadClient();

        $client->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $this->newSink());
        $accounts = $client->getAccounts(self::SENTINEL_ACCESS_TOKEN);

        $this->assertSame('acc-1', $accounts['accounts'][0]['account_id'] ?? null);
        $this->assertSame('req-after', $accounts['request_id'] ?? null);
        $this->assertSame(['/statements/download', '/accounts/get'], array_column($server->requests(), 'path'));
    }

    #[Test]
    public function the_download_client_carries_its_own_timeouts_and_defaults_to_ninety_and_ten(): void
    {
        $this->assertSame(90, config('plaid-integration.statements_download_timeout_seconds'), 'the shipped default');
        $this->assertSame(10, config('plaid-integration.statements_http_connect_timeout_seconds'), 'the shipped default');

        $credential = $this->sentinelCredentials($this->makeUser());
        $factory = $this->app->make(PlaidClientFactory::class);
        $timeouts = function (PlaidClient $client): array {
            $http = (new \ReflectionProperty(PlaidClient::class, 'http'))->getValue($client);

            return [$http->getConfig('timeout'), $http->getConfig('connect_timeout')];
        };

        config(['plaid-integration.http_timeout_seconds' => 45, 'plaid-integration.http_connect_timeout_seconds' => 12]);
        $this->assertEquals([90, 10], $timeouts($factory->forStatementDownload($credential)));

        config(['plaid-integration.statements_download_timeout_seconds' => 120, 'plaid-integration.statements_http_connect_timeout_seconds' => 7]);
        $this->assertEquals([120, 7], $timeouts($factory->forStatementDownload($credential)), 'its own keys, read at each call');
        $this->assertEquals([45, 12], $timeouts($factory->forCredential($credential)), 'other calls keep theirs');
        $this->assertEquals([30, 7], $timeouts($factory->forStatements($credential)), 'the list client keeps its own timeout');
    }

    #[Test]
    public function the_download_client_uses_a_container_bound_client_as_it_is(): void
    {
        $user = $this->makeUser();
        $pdf = PlaidResponses::statementPdf(2048, 'bound');
        $transport = $this->scriptPlaid([]);
        $transport->push(new \GuzzleHttp\Psr7\Response(200, ['Content-Length' => (string) strlen($pdf)], $pdf));
        $sink = $this->newSink();

        $this->app->make(PlaidClientFactory::class)->forStatementDownload($this->sentinelCredentials($user))->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);

        $this->assertSame(['/statements/download'], $transport->paths(), 'the bound client carried the request');
        $this->assertSame(2048, $sink->result()['plaintextBytes'] ?? null);
    }

    /** @return array<string, array{0: mixed}> */
    public static function unreadableMessages(): array
    {
        return [
            'null'    => [null],
            'integer' => [123],
            'array'   => [['country_codes']],
        ];
    }

    #[DataProvider('unreadableMessages')]
    #[Test]
    public function an_error_message_that_is_not_a_string_names_no_field(mixed $message): void
    {
        $transport = $this->scriptPlaid([]);
        $transport->push(['status' => 400, 'body' => ['error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD', 'error_message' => $message, 'request_id' => 'req-x']]);
        $client = $this->clientFor($this->sentinelCredentials($this->makeUser()));

        try {
            $client->getItem(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('expected a PlaidError');
        } catch (PlaidError $e) {
            $this->assertSame('INVALID_FIELD', $e->errorCode);
            $this->assertSame([], $e->namedFields);
        }
    }

    #[Test]
    public function the_fields_are_matched_in_any_case_and_listed_in_a_fixed_order(): void
    {
        $transport = $this->scriptPlaid([]);
        $transport->push(['status' => 400, 'body' => ['error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD', 'error_message' => 'the LANGUAGE and then Country_Codes are wrong', 'request_id' => 'req-x']]);
        $client = $this->clientFor($this->sentinelCredentials($this->makeUser()));

        try {
            $client->getItem(self::SENTINEL_ACCESS_TOKEN);
            $this->fail('expected a PlaidError');
        } catch (PlaidError $e) {
            $this->assertSame(['country_codes', 'language'], $e->namedFields);
        }
    }

    #[Test]
    public function an_error_built_directly_names_no_field(): void
    {
        $e = new PlaidError(400, 'INVALID_REQUEST', 'INVALID_FIELD', 'req-x', 'a display message');

        $this->assertSame([], $e->namedFields);
    }

    #[Test]
    public function a_statement_download_error_of_another_type_names_no_field(): void
    {
        $transport = $this->scriptPlaid([]);
        $transport->push(new \GuzzleHttp\Psr7\Response(400, ['Content-Type' => 'application/json'], json_encode([
            'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'error_message' => 'country_codes and language', 'request_id' => 'req-x',
        ])));
        $sink = $this->newSink();

        try {
            $this->downloadClient()->downloadStatement(self::SENTINEL_ACCESS_TOKEN, self::DOWNLOAD_ID, $sink);
            $this->fail('expected a PlaidError');
        } catch (PlaidError $e) {
            $this->assertSame('ITEM_LOGIN_REQUIRED', $e->errorCode);
            $this->assertSame([], $e->namedFields);
        }
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> the shape of the call, and the keys of its body */
    public static function localeShapes(): array
    {
        $head = ['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user'];

        return [
            'a new link'                         => [[], [...$head, 'products', 'transactions']],
            'a new link with optional products'  => [['optionalProducts' => ['liabilities', 'investments', 'statements'], 'productOptions' => ['statements' => ['start_date' => '2024-12-05', 'end_date' => '2026-12-05']]], [...$head, 'products', 'transactions', 'optional_products', 'statements']],
            'an update-mode token'               => [['accessToken' => self::SENTINEL_ACCESS_TOKEN], [...$head, 'access_token']],
            'an update-mode token with accounts' => [['accessToken' => self::SENTINEL_ACCESS_TOKEN, 'accountSelection' => true], [...$head, 'access_token', 'update']],
            'a consent token'                    => [['accessToken' => self::SENTINEL_ACCESS_TOKEN, 'updateProducts' => ['additional_consented_products' => ['liabilities']]], [...$head, 'access_token', 'additional_consented_products']],
        ];
    }

    #[DataProvider('localeShapes')]
    #[Test]
    public function a_locale_sets_the_language_and_the_countries_of_every_shape_of_token_and_changes_nothing_else(array $arguments, array $keys): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate(), PlaidResponses::linkTokenCreate()]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $client->createLinkToken($user->id, ...$arguments);
        $client->createLinkToken($user->id, ...$arguments, locale: new \ClarionApp\PlaidIntegration\Plaid\LinkLocale(['GB', 'FR'], 'fr'));

        [$plain, $localised] = $transport->bodiesFor('/link/token/create');
        $this->assertSame('fr', $localised['language'] ?? null);
        $this->assertSame(['GB', 'FR'], $localised['country_codes'] ?? null);
        $this->assertSame($keys, array_keys($localised), 'the keys and their order are unchanged');
        $this->assertSame($keys, array_keys($plain), 'premise: the same call without a locale has those keys');
        $this->assertSame(
            array_diff_key($plain, ['language' => 1, 'country_codes' => 1]),
            array_diff_key($localised, ['language' => 1, 'country_codes' => 1]),
            'nothing but the language and the countries differs',
        );
    }

    #[Test]
    public function an_institution_lookup_carries_the_list_it_is_given_and_keeps_its_key_order(): void
    {
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::institution('ins_x')]);

        $this->clientFor($this->sentinelCredentials($user))->getInstitutionById('ins_x', ['CA', 'US']);

        $body = $transport->bodiesFor('/institutions/get_by_id')[0] ?? [];
        $this->assertSame(['CA', 'US'], $body['country_codes'] ?? null);
        $this->assertSame(['client_id', 'secret', 'institution_id', 'country_codes', 'options'], array_keys($body));
    }

    #[Test]
    public function with_no_locale_and_no_list_an_all_invalid_setting_asks_for_the_us_in_english(): void
    {
        config(['plaid-integration.country_codes' => 'XX']);
        $user = $this->makeUser();
        $transport = $this->scriptPlaid([PlaidResponses::linkTokenCreate(), PlaidResponses::institution('ins_x')]);
        $client = $this->clientFor($this->sentinelCredentials($user));

        $client->createLinkToken($user->id);
        $client->getInstitutionById('ins_x');

        $token = $transport->bodiesFor('/link/token/create')[0] ?? [];
        $this->assertSame(['US'], $token['country_codes'] ?? null);
        $this->assertSame('en', $token['language'] ?? null);
        $this->assertSame(['US'], $transport->bodiesFor('/institutions/get_by_id')[0]['country_codes'] ?? null);
    }
}
