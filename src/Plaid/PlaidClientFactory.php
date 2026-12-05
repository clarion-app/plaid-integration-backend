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

    /** STUB (spec 142): the real timeouts come in T020. */
    public function forBankFetch(PlaidCredential $credential): PlaidClient
    {
        return $this->forCredential($credential);
    }

    /** STUB (spec 142): the real timeouts come in T020. */
    public function forRealtimeBalance(PlaidCredential $credential): PlaidClient
    {
        return $this->forCredential($credential);
    }
}
