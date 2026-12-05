<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * A thin Guzzle client for the Plaid endpoints this package uses (research
 * R6; Plaid has no PHP library). `client_id` and `secret` travel in the JSON
 * body, as Plaid requires.
 *
 * Every Guzzle failure becomes a PlaidError (and nothing of Guzzle's
 * exception survives). Other exceptions are not caught. Each method returns
 * Plaid's decoded response body.
 *
 * The HTTP client's options (timeouts, handler) belong to whoever built it:
 * PlaidClientFactory, or a client bound in the container. No request
 * overrides them.
 */
class PlaidClient
{
    public const BASE_URLS = [
        'sandbox'    => 'https://sandbox.plaid.com',
        'production' => 'https://production.plaid.com',
    ];

    public const PLAID_VERSION = '2020-09-14';

    /** Two years of history on first link (spec FR-007, research R4). */
    public const DAYS_REQUESTED = 730;

    public function __construct(
        private readonly PlaidCredential $credential,
        private readonly ClientInterface $http,
    ) {
    }

    /**
     * /link/token/create. With $accessToken it is an update-mode token (no
     * products); $accountSelection also enables account selection (R11).
     */
    public function createLinkToken(string $clientUserId, ?string $accessToken = null, bool $accountSelection = false): array
    {
        $body = [
            'client_name'   => 'Clarion',
            'language'      => 'en',
            'country_codes' => array_values((array) config('plaid-integration.country_codes', ['US'])),
            'user'          => ['client_user_id' => $clientUserId],
        ];

        if ($accessToken === null) {
            $body['products'] = ['transactions'];
            $body['transactions'] = ['days_requested' => self::DAYS_REQUESTED];
        } else {
            $body['access_token'] = $accessToken;
            if ($accountSelection) {
                $body['update'] = ['account_selection_enabled' => true];
            }
        }

        $redirectUri = $this->credential->redirect_uri;
        if (is_string($redirectUri) && $redirectUri !== '') {
            $body['redirect_uri'] = $redirectUri;
        }

        return $this->post('/link/token/create', $body);
    }

    /** /item/public_token/exchange. */
    public function exchangePublicToken(string $publicToken): array
    {
        return $this->post('/item/public_token/exchange', ['public_token' => $publicToken]);
    }

    /** /transactions/sync, one page. A null cursor is omitted. */
    public function syncTransactions(string $accessToken, ?string $cursor): array
    {
        $body = [
            'access_token' => $accessToken,
            'count'        => (int) config('plaid-integration.page_size', 500),
        ];
        if ($cursor !== null && $cursor !== '') {
            $body['cursor'] = $cursor;
        }

        return $this->post('/transactions/sync', $body);
    }

    /** /accounts/get (free, cached; research R5). */
    public function getAccounts(string $accessToken): array
    {
        return $this->post('/accounts/get', ['access_token' => $accessToken]);
    }

    /** /item/remove. */
    public function removeItem(string $accessToken): array
    {
        return $this->post('/item/remove', ['access_token' => $accessToken]);
    }

    private function baseUrl(): string
    {
        return self::BASE_URLS[$this->credential->environment] ?? self::BASE_URLS['sandbox'];
    }

    /** @throws PlaidError */
    private function post(string $path, array $body): array
    {
        $payload = [
            'client_id' => (string) $this->credential->client_id,
            'secret'    => (string) $this->credential->secret,
        ] + $body;

        try {
            $response = $this->http->request('POST', $this->baseUrl().$path, [
                'json'        => $payload,
                'headers'     => ['Plaid-Version' => self::PLAID_VERSION],
                'http_errors' => true,
            ]);
        } catch (GuzzleException $e) {
            // Nothing of $e is kept: it carries the request, whose body holds
            // the secret and the access token.
            throw PlaidError::fromGuzzle($e);
        }

        if ($response->getStatusCode() >= 300) {
            throw PlaidError::fromResponse($response);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            throw new PlaidError(httpStatus: $response->getStatusCode(), errorCode: PlaidError::CODE_SERVER);
        }

        return $decoded;
    }
}
