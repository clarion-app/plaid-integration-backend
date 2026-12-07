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
     * $updateProducts (ConsentProducts::updateShape()) is merged into an
     * update-mode body; $optionalProducts is sent as optional_products on a
     * new link only. $productOptions (ConsentProducts' per-product objects, such
     * as the statements date range) is merged into a new-link body right after
     * optional_products and never into an update. With none of them, the body
     * is exactly what it was.
     */
    public function createLinkToken(
        string $clientUserId,
        ?string $accessToken = null,
        bool $accountSelection = false,
        ?array $updateProducts = null,
        ?array $optionalProducts = null,
        ?array $productOptions = null,
    ): array {
        $body = [
            'client_name'   => 'Clarion',
            'language'      => 'en',
            'country_codes' => $this->countryCodes(),
            'user'          => ['client_user_id' => $clientUserId],
        ];

        if ($accessToken === null) {
            $body['products'] = ['transactions'];
            $body['transactions'] = ['days_requested' => self::DAYS_REQUESTED];
            if ($optionalProducts !== null && $optionalProducts !== []) {
                $body['optional_products'] = array_values($optionalProducts);
            }
            if ($productOptions !== null && $productOptions !== []) {
                $body += $productOptions;
            }
        } else {
            $body['access_token'] = $accessToken;
            if ($accountSelection) {
                $body['update'] = ['account_selection_enabled' => true];
            }
            if ($updateProducts !== null) {
                $body += $updateProducts;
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
            'options'      => ['include_original_description' => true],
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

    /** /item/get: consent expiry, the bank's last update times and the institution id. */
    public function getItem(string $accessToken): array
    {
        return $this->post('/item/get', ['access_token' => $accessToken]);
    }

    /** /institutions/get_by_id with the optional metadata and the status block. */
    public function getInstitutionById(string $institutionId): array
    {
        return $this->post('/institutions/get_by_id', [
            'institution_id' => $institutionId,
            'country_codes'  => $this->countryCodes(),
            'options'        => [
                'include_optional_metadata' => true,
                'include_status'            => true,
            ],
        ]);
    }

    /**
     * /transactions/refresh: asks Plaid to fetch from the bank now. A billed
     * call; no caller yet outside the on-demand writers (spec 142 R2).
     */
    public function refreshTransactions(string $accessToken): array
    {
        return $this->post('/transactions/refresh', ['access_token' => $accessToken]);
    }

    /**
     * /accounts/balance/get for one account: a real-time reading, a billed
     * call. min_last_updated_datetime is deliberately not sent (R1, D9).
     * Returns the exact strings for the matching account, or null when
     * Plaid's answer has no entry with that account_id.
     *
     * @return array{current: ?string, available: ?string}|null
     */
    public function getRealtimeBalance(string $accessToken, string $plaidAccountId): ?array
    {
        $answer = $this->post('/accounts/balance/get', [
            'access_token' => $accessToken,
            'options'      => ['account_ids' => [$plaidAccountId]],
        ]);

        foreach ((array) ($answer['accounts'] ?? []) as $account) {
            if (is_array($account) && ($account['account_id'] ?? null) === $plaidAccountId) {
                $balances = (array) ($account['balances'] ?? []);

                return [
                    'current'   => self::moneyOrNull($balances['current'] ?? null),
                    'available' => self::moneyOrNull($balances['available'] ?? null),
                ];
            }
        }

        return null;
    }

    /**
     * /transactions/recurring/get: the link's recurring streams. account_ids
     * is deliberately not sent (research R1, D12): Plaid then reports every
     * active account of the Item. Both amounts arrive as exact strings.
     */
    public function getRecurringStreams(string $accessToken): array
    {
        return $this->post('/transactions/recurring/get', ['access_token' => $accessToken]);
    }

    /**
     * /liabilities/get: the card and loan detail of the link. A billed call.
     * account_ids is deliberately not sent (research R1): an account closed
     * since the last download would turn the whole answer into an error.
     * Every number in LiabilityAnswer::EXACT_KEYS arrives as the exact string
     * Plaid sent.
     */
    public function getLiabilities(string $accessToken): array
    {
        return $this->post('/liabilities/get', ['access_token' => $accessToken], \ClarionApp\PlaidIntegration\Sync\LiabilityAnswer::EXACT_KEYS);
    }

    /**
     * /statements/list: every statement Plaid has extracted for the link,
     * with no date filter and no paging. Free.
     */
    public function listStatements(string $accessToken): array
    {
        return $this->post('/statements/list', ['access_token' => $accessToken]);
    }

    /**
     * /statements/refresh: asks Plaid to extract the statements posted between
     * two dates. Asynchronous (the answer is only a request id) and billed per
     * statement extracted.
     */
    public function refreshStatements(string $accessToken, string $startDate, string $endDate): array
    {
        return $this->post('/statements/refresh', [
            'access_token' => $accessToken,
            'start_date'   => $startDate,
            'end_date'     => $endDate,
        ]);
    }

    /**
     * /investments/holdings/get: every holding, security and investment
     * account of the link. A billed call. account_ids is deliberately not
     * sent: an account closed since the last download would
     * turn the whole answer into an error. Every number in
     * InvestmentAnswer::EXACT_KEYS arrives as the exact string Plaid sent.
     */
    public function getInvestmentHoldings(string $accessToken): array
    {
        return $this->post('/investments/holdings/get', ['access_token' => $accessToken], \ClarionApp\PlaidIntegration\Sync\InvestmentAnswer::EXACT_KEYS);
    }

    /**
     * /investments/transactions/get: one page of the link's investment
     * transactions between two dates. async_update and account_ids are
     * deliberately not sent. The page size is read from config.
     */
    public function getInvestmentTransactions(string $accessToken, string $startDate, string $endDate, int $offset): array
    {
        return $this->post('/investments/transactions/get', [
            'access_token' => $accessToken,
            'start_date'   => $startDate,
            'end_date'     => $endDate,
            'options'      => [
                'count'  => (int) config('plaid-integration.investments_page_size', 500),
                'offset' => $offset,
            ],
        ], \ClarionApp\PlaidIntegration\Sync\InvestmentAnswer::EXACT_KEYS);
    }

    private static function moneyOrNull(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /** @return list<string> */
    private function countryCodes(): array
    {
        return array_values((array) config('plaid-integration.country_codes', ['US']));
    }

    /** JSON keys whose numbers are money and must never become a PHP float. */
    private const MONEY_KEYS = ['amount', 'current', 'available', 'limit'];

    /**
     * json_decode() with every money number kept as the exact string Plaid
     * sent (research R7: amounts never pass through a PHP float). The number
     * after a money key (or after one of $exactKeys, for the one call that
     * names more) is quoted before decoding. A key inside a JSON string
     * value has escaped quotes, so it never matches.
     */
    private static function decode(string $raw, array $exactKeys = []): mixed
    {
        $keys = array_values(array_unique(array_merge(self::MONEY_KEYS, $exactKeys)));
        $pattern = '/"('.implode('|', $keys).')"(\s*):(\s*)(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}\]])/';
        $quoted = preg_replace($pattern, '"$1"$2:$3"$4"', $raw);

        return json_decode($quoted ?? $raw, true);
    }

    private function baseUrl(): string
    {
        return self::BASE_URLS[$this->credential->environment] ?? self::BASE_URLS['sandbox'];
    }

    /** @throws PlaidError */
    private function post(string $path, array $body, array $exactKeys = []): array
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

        $decoded = self::decode((string) $response->getBody(), $exactKeys);
        if (!is_array($decoded)) {
            throw new PlaidError(httpStatus: $response->getStatusCode(), errorCode: PlaidError::CODE_SERVER);
        }

        return $decoded;
    }
}
