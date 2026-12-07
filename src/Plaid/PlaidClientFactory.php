<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use GuzzleHttp\Client;
use Illuminate\Contracts\Container\Container;

/**
 * Builds a PlaidClient for one user's keys.
 *
 * A GuzzleHttp\Client bound in the container is used as it is (the test
 * seam, life-log's ScriptedGoogleTransport convention). Otherwise a new one
 * is made with the configured timeouts.
 */
class PlaidClientFactory
{
    public function __construct(private readonly Container $app)
    {
    }

    public function forCredential(PlaidCredential $credential): PlaidClient
    {
        $http = $this->app->bound(Client::class)
            ? $this->app->make(Client::class)
            : new Client([
                'timeout'         => (float) config('plaid-integration.http_timeout_seconds', 30),
                'connect_timeout' => (float) config('plaid-integration.http_connect_timeout_seconds', 10),
            ]);

        return new PlaidClient($credential, $http);
    }

    /** A client with the short health-check timeouts (a container-bound Client is used as it is). */
    public function forHealthChecks(PlaidCredential $credential): PlaidClient
    {
        $http = $this->app->bound(Client::class)
            ? $this->app->make(Client::class)
            : new Client([
                'timeout'         => (float) config('plaid-integration.health_http_timeout_seconds', 10),
                'connect_timeout' => (float) config('plaid-integration.health_http_connect_timeout_seconds', 5),
            ]);

        return new PlaidClient($credential, $http);
    }

    /** A client with the fetch-from-the-bank timeouts (a container-bound Client is used as it is). */
    public function forBankFetch(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'bank_fetch_http_timeout_seconds', 10, 'bank_fetch_http_connect_timeout_seconds', 5);
    }

    /** A client with the real-time balance timeouts (a container-bound Client is used as it is). */
    public function forRealtimeBalance(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'balance_http_timeout_seconds', 60, 'balance_http_connect_timeout_seconds', 5);
    }

    /** A client with the recurring-streams timeouts (a container-bound Client is used as it is). */
    public function forRecurringStreams(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'recurring_http_timeout_seconds', 30, 'recurring_http_connect_timeout_seconds', 10);
    }

    /** A client with the liabilities timeouts (a container-bound Client is used as it is). */
    public function forLiabilities(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'liabilities_http_timeout_seconds', 30, 'liabilities_http_connect_timeout_seconds', 10);
    }

    /** A client with the investments holdings timeouts (a container-bound Client is used as it is). */
    public function forInvestmentHoldings(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'investments_holdings_timeout_seconds', 30, 'investments_http_connect_timeout_seconds', 10);
    }

    /** A client with the investments transactions timeouts; the first read may wait for Plaid's extraction. */
    public function forInvestmentTransactions(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'investments_transactions_timeout_seconds', 150, 'investments_http_connect_timeout_seconds', 10);
    }

    /** A client with the statements list timeouts (a container-bound Client is used as it is). */
    public function forStatements(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'statements_list_timeout_seconds', 30, 'statements_http_connect_timeout_seconds', 10);
    }

    /** A client with the statements refresh timeouts, its own key so that the refresh never shares the list's limit. */
    public function forStatementRefresh(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'statements_refresh_timeout_seconds', 30, 'statements_http_connect_timeout_seconds', 10);
    }

    /** A client with the statement download timeouts (a container-bound Client is used as it is). */
    public function forStatementDownload(PlaidCredential $credential): PlaidClient
    {
        return $this->withTimeouts($credential, 'statements_download_timeout_seconds', 90, 'statements_http_connect_timeout_seconds', 10);
    }

    private function withTimeouts(PlaidCredential $credential, string $timeoutKey, int $timeout, string $connectKey, int $connect): PlaidClient
    {
        $http = $this->app->bound(Client::class)
            ? $this->app->make(Client::class)
            : new Client([
                'timeout'         => (float) config('plaid-integration.'.$timeoutKey, $timeout),
                'connect_timeout' => (float) config('plaid-integration.'.$connectKey, $connect),
            ]);

        return new PlaidClient($credential, $http);
    }
}
