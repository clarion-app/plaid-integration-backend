<?php

namespace Tests\Support\Fixtures;

/**
 * Plaid response builders using Plaid's documented field names (research R4,
 * https://plaid.com/docs/api/). Every builder returns
 * ['status' => int, 'body' => array], the shape ScriptedPlaidTransport::push()
 * and PlaidStandInServer's ok_json take.
 *
 * Tokens here are fixture strings, never real token formats beyond the
 * sentinels named in tasks.md.
 */
final class PlaidResponses
{
    public static function linkTokenCreate(
        string $linkToken = 'link-sandbox-fixture-0001',
        string $expiration = '2026-12-04T14:00:00Z',
    ): array {
        return self::ok([
            'link_token' => $linkToken,
            'expiration' => $expiration,
            'request_id' => 'req-link-token-1',
        ]);
    }

    public static function publicTokenExchange(
        string $accessToken = 'access-sandbox-SENTINEL-137',
        string $itemId = 'item-fixture-0001',
    ): array {
        return self::ok([
            'access_token' => $accessToken,
            'item_id'      => $itemId,
            'request_id'   => 'req-exchange-1',
        ]);
    }

    /**
     * One /transactions/sync page.
     *
     * @param list<array> $added    transaction() results
     * @param list<array> $modified transaction() results
     * @param list<array|string> $removed transaction ids or ['transaction_id' => …]
     * @param list<array> $accounts account() results (Plaid sends these; the package ignores them, R5)
     */
    public static function syncPage(
        array $added = [],
        array $modified = [],
        array $removed = [],
        array $accounts = [],
        bool $hasMore = false,
        string $nextCursor = 'cursor-fixture-1',
        string $updateStatus = 'HISTORICAL_UPDATE_COMPLETE',
    ): array {
        return self::ok([
            'accounts'                    => $accounts,
            'added'                       => $added,
            'modified'                    => $modified,
            'removed'                     => array_map(
                fn ($r) => is_array($r) ? $r : ['transaction_id' => $r, 'account_id' => null],
                $removed
            ),
            'has_more'                    => $hasMore,
            'next_cursor'                 => $nextCursor,
            'transactions_update_status'  => $updateStatus,
            'request_id'                  => 'req-sync-'.$nextCursor,
        ]);
    }

    /** /accounts/get. */
    public static function accountsGet(array $accounts, string $itemId = 'item-fixture-0001', string $institutionId = 'ins_fixture_1'): array
    {
        return self::ok([
            'accounts'   => $accounts,
            'item'       => [
                'item_id'                 => $itemId,
                'institution_id'          => $institutionId,
                'available_products'      => [],
                'billed_products'         => ['transactions'],
                'consent_expiration_time' => null,
                'error'                   => null,
                'update_type'             => 'background',
                'webhook'                 => '',
            ],
            'request_id' => 'req-accounts-get-1',
        ]);
    }

    /**
     * /accounts/get with each account's `balances.limit` written as the exact
     * JSON token given, so a number Plaid sends as an integer (5000), a
     * fraction, an exponent (5e3) or a 20-digit value reaches the client
     * the way the wire carries it. A null token leaves the key out.
     *
     * @param list<array> $accounts PlaidResponses::account() results
     * @param array<string, string|null> $rawLimits account id => raw JSON token
     */
    public static function accountsGetWithRawLimits(array $accounts, array $rawLimits, string $itemId = 'item-fixture-0001'): array
    {
        $tokens = [];
        foreach ($accounts as $i => $account) {
            $id = $account['account_id'];
            if (!array_key_exists($id, $rawLimits)) {
                continue;
            }
            if ($rawLimits[$id] === null) {
                unset($accounts[$i]['balances']['limit']);
                continue;
            }
            $placeholder = '__RAW_LIMIT_'.$i.'__';
            $accounts[$i]['balances']['limit'] = $placeholder;
            $tokens['"'.$placeholder.'"'] = $rawLimits[$id];
        }
        $response = self::accountsGet(array_values($accounts), $itemId);
        $response['body'] = strtr(json_encode($response['body']), $tokens);

        return $response;
    }

    /**
     * /item/get as Plaid sends it. A null time is sent as JSON null (Plaid's
     * "not reported" / "no expiry"); to leave a key out of the body, name its
     * dotted path in $omit (for example 'item.consent_expiration_time').
     * $overrides is merged recursively over the body after $omit is applied.
     *
     * @param list<string> $omit dotted paths to remove
     */
    public static function itemGet(
        ?string $consentExpiresAt = null,
        ?string $lastSuccess = null,
        ?string $lastFailure = null,
        string $institutionId = 'ins_fixture_1',
        array $overrides = [],
        array $omit = [],
        ?array $products = null,
        ?array $billedProducts = null,
        ?array $consentedProducts = null,
        ?array $availableProducts = null,
    ): array {
        $body = [
            'item'       => [
                'item_id'                 => 'item-fixture-0001',
                'institution_id'          => $institutionId,
                'institution_name'        => 'Plaid Side Name',
                'available_products'      => $availableProducts ?? [],
                'billed_products'         => $billedProducts ?? ['transactions'],
                'consent_expiration_time' => $consentExpiresAt,
                'error'                   => null,
                'update_type'             => 'background',
                'webhook'                 => '',
            ],
            'status'     => [
                'transactions' => [
                    'last_successful_update' => $lastSuccess,
                    'last_failed_update'     => $lastFailure,
                ],
            ],
            'request_id' => 'req-item-get-1',
        ];

        if ($products !== null) {
            $body['item']['products'] = $products;
        }
        if ($consentedProducts !== null) {
            $body['item']['consented_products'] = $consentedProducts;
        }

        foreach ($omit as $path) {
            self::forget($body, explode('.', $path));
        }

        return self::ok(array_replace_recursive($body, $overrides));
    }

    /**
     * /institutions/get_by_id as Plaid sends it. Its health incident carries a
     * title that must never be stored. Name the dotted path of a key in $omit
     * to leave it out of the body (for example 'institution.status').
     *
     * @param list<string> $omit dotted paths to remove
     */
    public static function institution(
        string $id = 'ins_fixture_1',
        ?string $name = 'First Platypus Bank',
        ?string $url = 'https://www.platypus.example',
        ?bool $oauth = false,
        ?string $transactionsStatus = 'HEALTHY',
        ?string $loginsStatus = 'HEALTHY',
        array $overrides = [],
        array $omit = [],
        ?string $logo = null,
        ?array $products = null,
    ): array {
        $status = [];
        if ($transactionsStatus !== null) {
            $status['transactions_updates'] = [
                'status'             => $transactionsStatus,
                'last_status_change' => '2026-12-05T01:00:00Z',
                'breakdown'          => ['success' => 0.95, 'error_plaid' => 0.03, 'error_institution' => 0.02],
            ];
        }
        if ($loginsStatus !== null) {
            $status['item_logins'] = [
                'status'             => $loginsStatus,
                'last_status_change' => '2026-12-05T01:00:00Z',
                'breakdown'          => ['success' => 0.99, 'error_plaid' => 0.0, 'error_institution' => 0.01],
            ];
        }
        $status['health_incidents'] = [[
            'start_date'      => '2026-12-05T00:00:00Z',
            'end_date'        => null,
            'title'           => 'SENTINEL-INCIDENT-TITLE: transactions are delayed',
            'incident_updates' => [['description' => 'SENTINEL-INCIDENT-UPDATE', 'status' => 'INVESTIGATING', 'updated_date' => '2026-12-05T00:30:00Z']],
        ]];

        $body = [
            'institution' => [
                'institution_id'  => $id,
                'name'            => $name,
                'products'        => $products ?? ['transactions'],
                'country_codes'   => ['US'],
                'url'             => $url,
                'primary_color'   => '#003366',
                'logo'            => $logo,
                'routing_numbers' => [],
                'oauth'           => $oauth,
                'status'          => $status,
            ],
            'request_id'  => 'req-institution-1',
        ];

        foreach ($omit as $path) {
            self::forget($body, explode('.', $path));
        }

        return self::ok(array_replace_recursive($body, $overrides));
    }

    private static function forget(array &$array, array $path): void
    {
        $key = array_shift($path);
        if ($path === []) {
            unset($array[$key]);

            return;
        }
        if (isset($array[$key]) && is_array($array[$key])) {
            self::forget($array[$key], $path);
        }
    }

    /** /transactions/refresh: Plaid accepts the request and fetches from the bank on its own. */
    public static function transactionsRefresh(): array
    {
        return self::ok(['request_id' => 'req-transactions-refresh-1']);
    }

    /**
     * /accounts/balance/get as Plaid sends it. A balance may leave `available`
     * out (a null value is sent as JSON null; to leave the key out, build the
     * account with account() and unset it).
     *
     * @param list<array> $accounts account() results
     */
    public static function balanceGet(array $accounts, string $itemId = 'item-fixture-0001'): array
    {
        return self::ok([
            'accounts'   => $accounts,
            'item'       => [
                'item_id'                 => $itemId,
                'institution_id'          => 'ins_fixture_1',
                'available_products'      => [],
                'billed_products'         => ['transactions'],
                'consent_expiration_time' => null,
                'error'                   => null,
                'update_type'             => 'background',
                'webhook'                 => '',
            ],
            'request_id' => 'req-balance-get-1',
        ]);
    }

    public static function itemRemove(): array
    {
        return self::ok(['request_id' => 'req-item-remove-1']);
    }

    /** A Plaid error body (https://plaid.com/docs/errors/). */
    public static function error(
        string $type,
        string $code,
        ?string $displayMessage = null,
        int $status = 400,
        string $errorMessage = 'fixture error message',
    ): array {
        return [
            'status' => $status,
            'body'   => [
                'error_type'      => $type,
                'error_code'      => $code,
                'error_message'   => $errorMessage,
                'display_message' => $displayMessage,
                'request_id'      => 'req-error-'.strtolower($code),
                'causes'          => [],
                'status'          => $status,
                'documentation_url' => 'https://plaid.com/docs/errors/',
                'suggested_action'  => null,
            ],
        ];
    }

    /** One transaction object as /transactions/sync returns it. */
    public static function transaction(
        string $transactionId,
        string $accountId,
        float|int $amount = 42.15,
        string $date = '2026-12-01',
        string $name = 'Fixture Coffee Shop',
        ?string $merchantName = 'Fixture Coffee',
        bool $pending = false,
        ?string $pendingTransactionId = null,
        ?string $isoCurrencyCode = 'USD',
        ?string $unofficialCurrencyCode = null,
        ?string $authorizedDate = null,
        ?string $categoryPrimary = 'FOOD_AND_DRINK',
        ?string $categoryDetailed = 'FOOD_AND_DRINK_COFFEE',
        array $detail = [],
        ?string $logoUrl = null,
    ): array {
        $entry = [
            'transaction_id'           => $transactionId,
            'account_id'               => $accountId,
            'amount'                   => $amount,
            'iso_currency_code'        => $isoCurrencyCode,
            'unofficial_currency_code' => $unofficialCurrencyCode,
            'date'                     => $date,
            'authorized_date'          => $authorizedDate,
            'datetime'                 => null,
            'authorized_datetime'      => null,
            'name'                     => $name,
            'merchant_name'            => $merchantName,
            'merchant_entity_id'       => null,
            'logo_url'                 => $logoUrl,
            'website'                  => null,
            'payment_channel'          => 'in store',
            'pending'                  => $pending,
            'pending_transaction_id'   => $pendingTransactionId,
            'account_owner'            => null,
            'transaction_code'         => null,
            'transaction_type'         => 'place',
            'location'                 => [],
            'payment_meta'             => [],
            'counterparties'           => [],
            'category'                 => null,
            'category_id'              => null,
            'personal_finance_category' => $categoryPrimary === null && $categoryDetailed === null ? null : [
                'primary'          => $categoryPrimary,
                'detailed'         => $categoryDetailed,
                'confidence_level' => 'VERY_HIGH',
            ],
        ];

        // Plaid-shaped detail keys (website, location, payment_meta, ...) replace
        // the matching entry keys; with none given the entry is the spec 137 shape.
        return array_replace($entry, $detail);
    }

    /**
     * One Plaid-shaped detail block with every value present, for
     * transaction(..., detail: ...). The logo URLs are sentinels: they are
     * stored but must never appear in an API response or an assistant answer.
     */
    public static function fullDetail(): array
    {
        return [
            'payment_channel'           => 'online',
            'website'                   => 'fixturecoffee.example',
            'merchant_entity_id'        => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd',
            'personal_finance_category' => [
                'primary'          => 'FOOD_AND_DRINK',
                'detailed'         => 'FOOD_AND_DRINK_COFFEE',
                'confidence_level' => 'HIGH',
            ],
            'datetime'                  => '2026-12-01T10:15:30Z',
            'authorized_datetime'       => '2026-12-01T09:00:00Z',
            'check_number'              => '1042',
            'account_owner'             => 'Pat Example',
            'original_description'      => 'FIXTURE COFFEE #12 SEATTLE WA 4521',
            'logo_url'                  => 'https://plaid-merchant-logos.plaid.com/fixture_coffee_1.png',
            'personal_finance_category_icon_url' => 'https://plaid-category-icons.plaid.com/PFC_FOOD_AND_DRINK.png',
            'location'                  => [
                'address'      => '12 Pike Street',
                'city'         => 'Seattle',
                'region'       => 'WA',
                'postal_code'  => '98101',
                'country'      => 'US',
                'lat'          => 47.608013,
                'lon'          => -122.335167,
                'store_number' => '12',
            ],
            'payment_meta'              => [
                'reference_number'  => 'REF-0001',
                'ppd_id'            => 'PPD-0001',
                'payee'             => 'Fixture Coffee Ltd',
                'payer'             => 'Pat Example',
                'by_order_of'       => 'Pat Example Trust',
                'payment_method'    => 'ACH',
                'payment_processor' => 'Fixture Processor',
                'reason'            => 'Morning coffee',
            ],
            'counterparties'            => [
                [
                    'name'             => 'Fixture Coffee',
                    'type'             => 'merchant',
                    'website'          => 'fixturecoffee.example',
                    'logo_url'         => 'https://plaid-merchant-logos.plaid.com/fixture_coffee_2.png',
                    'entity_id'        => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd',
                    'confidence_level' => 'VERY_HIGH',
                ],
                [
                    'name'             => 'Fixture Pay',
                    'type'             => 'payment_app',
                    'website'          => 'fixturepay.example',
                    'logo_url'         => 'https://plaid-merchant-logos.plaid.com/fixture_pay_1.png',
                    'entity_id'        => null,
                    'confidence_level' => 'MEDIUM',
                ],
            ],
        ];
    }

    /** One account object as /accounts/get (and /transactions/sync) return it. */
    public static function account(
        string $accountId,
        string $name = 'Fixture Checking',
        ?string $mask = '0000',
        string $type = 'depository',
        ?string $subtype = 'checking',
        float|int|null $current = 110.0,
        float|int|null $available = 100.0,
        ?string $isoCurrencyCode = 'USD',
        ?string $unofficialCurrencyCode = null,
        ?string $officialName = null,
        ?string $limit = null,
    ): array {
        return [
            'account_id'    => $accountId,
            'balances'      => [
                'available'                => $available,
                'current'                  => $current,
                'limit'                    => $limit,
                'iso_currency_code'        => $isoCurrencyCode,
                'unofficial_currency_code' => $unofficialCurrencyCode,
            ],
            'mask'          => $mask,
            'name'          => $name,
            'official_name' => $officialName,
            'type'          => $type,
            'subtype'       => $subtype,
        ];
    }

    /** Override value for stream(): leave that key out of the stream. */
    public const OMIT = '__omit__';

    /**
     * One Plaid recurring stream as /transactions/recurring/get returns it
     * (spec 143 research R1). Amounts are JSON numbers, as on the wire.
     * $overrides replaces top-level keys; for the nested objects
     * (average_amount, last_amount, personal_finance_category) only the keys
     * named are replaced, so ['average_amount' => ['amount' => 5]] keeps the
     * currency. A list (transaction_ids) is replaced whole. A value of
     * PlaidResponses::OMIT leaves the key out.
     */
    public static function stream(array $overrides = []): array
    {
        $stream = [
            'stream_id'                 => 'stream-fixture-1',
            'account_id'                => 'acc-1',
            'description'               => 'ACME PAYROLL',
            'merchant_name'             => 'Acme Payroll',
            'frequency'                 => 'MONTHLY',
            'personal_finance_category' => [
                'primary'          => 'INCOME',
                'detailed'         => 'INCOME_WAGES',
                'confidence_level' => 'HIGH',
            ],
            'average_amount'            => [
                'amount'                   => -2500.5,
                'iso_currency_code'        => 'USD',
                'unofficial_currency_code' => null,
            ],
            'last_amount'               => [
                'amount'                   => -2500.5,
                'iso_currency_code'        => 'USD',
                'unofficial_currency_code' => null,
            ],
            'first_date'                => '2026-01-01',
            'last_date'                 => '2026-11-01',
            'predicted_next_date'       => '2026-12-01',
            'is_active'                 => true,
            'status'                    => 'MATURE',
            'transaction_ids'           => ['txn-stream-1-a', 'txn-stream-1-b'],
            // Fields the package ignores (R1): they must never reach a stored row.
            'category'                  => ['Transfer', 'Payroll'],
            'is_user_modified'          => false,
            'last_user_modified_datetime' => null,
            'updated_datetime'          => '2026-12-02T10:00:00Z',
        ];

        foreach ($overrides as $key => $value) {
            if ($value === self::OMIT) {
                unset($stream[$key]);
            } elseif (is_array($value) && isset($stream[$key]) && is_array($stream[$key]) && !array_is_list($stream[$key])) {
                $stream[$key] = array_replace($stream[$key], $value);
            } else {
                $stream[$key] = $value;
            }
        }

        return $stream;
    }

    /**
     * /transactions/recurring/get as Plaid sends it.
     *
     * @param list<array> $inflow  stream() results
     * @param list<array> $outflow stream() results
     */
    public static function recurringGet(array $inflow, array $outflow): array
    {
        return self::ok([
            'inflow_streams'   => $inflow,
            'outflow_streams'  => $outflow,
            'updated_datetime' => '2026-12-02T10:00:00Z',
            'request_id'       => 'req-recurring-get-1',
        ]);
    }

    /**
     * One credit entry of /liabilities/get /liabilities/get: every field Plaid
     * sends. The default carries three APRs: a purchase APR and two
     * `special` entries with different rates.
     */
    public static function creditLiability(string $accountId, array $overrides = []): array
    {
        return array_replace([
            'account_id'                => $accountId,
            'aprs'                      => [
                ['apr_percentage' => 15.24, 'apr_type' => 'purchase_apr', 'balance_subject_to_apr' => 1200.00, 'interest_charge_amount' => 15.21],
                ['apr_percentage' => 0.0, 'apr_type' => 'special', 'balance_subject_to_apr' => 300.5, 'interest_charge_amount' => 0.0],
                ['apr_percentage' => 9.99, 'apr_type' => 'special', 'balance_subject_to_apr' => 80.0, 'interest_charge_amount' => 0.66],
            ],
            'is_overdue'                => false,
            'last_payment_amount'       => 120.0,
            'last_payment_date'         => '2026-11-20',
            'last_statement_issue_date' => '2026-11-28',
            'last_statement_balance'    => 1542.33,
            'minimum_payment_amount'    => 35.0,
            'next_payment_due_date'     => '2026-12-23',
        ], $overrides);
    }

    /** One student loan entry of /liabilities/get, with every sensitive field present. */
    public static function studentLiability(string $accountId, array $overrides = []): array
    {
        return array_replace([
            'account_id'                    => $accountId,
            'account_number'                => 'SENTINEL-STUDENT-ACCOUNT-NUMBER',
            'disbursement_dates'            => ['2024-09-01', '2025-01-15'],
            'expected_payoff_date'          => '2034-06-30',
            'guarantor'                     => 'SENTINEL-GUARANTOR',
            'interest_rate_percentage'      => 5.25,
            'is_overdue'                    => false,
            'last_payment_amount'           => 250.0,
            'last_payment_date'             => '2026-11-15',
            'last_statement_balance'        => 18250.4,
            'last_statement_issue_date'     => '2026-11-01',
            'loan_name'                     => 'Fixture Direct Loan',
            'loan_status'                   => ['end_date' => '2034-06-30', 'type' => 'repayment'],
            'minimum_payment_amount'        => 250.0,
            'next_payment_due_date'         => '2026-12-15',
            'origination_date'              => '2024-09-01',
            'origination_principal_amount'  => 20000.0,
            'outstanding_interest_amount'   => 310.75,
            'payment_reference_number'      => 'SENTINEL-PAYMENT-REFERENCE',
            'repayment_plan'                => ['description' => 'Standard repayment', 'type' => 'standard'],
            'sequence_number'               => 'SENTINEL-SEQUENCE',
            'servicer_address'              => [
                'city' => 'SENTINEL-SERVICER-CITY', 'country' => 'US', 'postal_code' => '99999',
                'region' => 'ZZ', 'street' => 'SENTINEL-SERVICER-STREET',
            ],
            'ytd_interest_paid'             => 812.5,
            'ytd_principal_paid'            => 1900.25,
        ], $overrides);
    }

    /** One mortgage entry of /liabilities/get, with every sensitive field present. */
    public static function mortgageLiability(string $accountId, array $overrides = []): array
    {
        return array_replace([
            'account_id'                    => $accountId,
            'account_number'                => 'SENTINEL-MORTGAGE-ACCOUNT-NUMBER',
            'current_late_fee'              => 0.0,
            'escrow_balance'                => 2450.1,
            'has_pmi'                       => true,
            'has_prepayment_penalty'        => false,
            'interest_rate'                 => ['percentage' => 3.875, 'type' => 'fixed'],
            'last_payment_amount'           => 1850.0,
            'last_payment_date'             => '2026-12-01',
            'loan_term'                     => '30 year',
            'loan_type_description'         => 'conventional',
            'maturity_date'                 => '2051-01-01',
            'next_monthly_payment'          => 1850.0,
            'next_payment_due_date'         => '2027-01-01',
            'origination_date'              => '2021-01-01',
            'origination_principal_amount'  => 350000.0,
            'past_due_amount'               => 0.0,
            'property_address'              => [
                'city' => 'SENTINEL-PROPERTY-CITY', 'country' => 'CA', 'postal_code' => 'Z9Z9Z9',
                'region' => 'ZZ', 'street' => 'SENTINEL-PROPERTY-STREET',
            ],
            'ytd_interest_paid'             => 11800.0,
            'ytd_principal_paid'            => 9400.0,
        ], $overrides);
    }

    /**
     * /liabilities/get as Plaid sends it. A null argument sends that array as
     * JSON null (an Item with no such liability); the accounts and item of the
     * answer are the parts the package ignores.
     *
     * @param list<array>|null $credit   creditLiability() results
     * @param list<array>|null $student  studentLiability() results
     * @param list<array>|null $mortgage mortgageLiability() results
     */
    public static function liabilitiesGet(?array $credit = null, ?array $student = null, ?array $mortgage = null): array
    {
        return self::ok([
            'accounts'    => [],
            'item'        => [
                'item_id'                 => 'item-fixture-0001',
                'institution_id'          => 'ins_fixture_1',
                'available_products'      => [],
                'billed_products'         => ['transactions'],
                'consent_expiration_time' => null,
                'error'                   => null,
                'update_type'             => 'background',
                'webhook'                 => '',
            ],
            'liabilities' => [
                'credit'   => $credit,
                'student'  => $student,
                'mortgage' => $mortgage,
            ],
            'request_id'  => 'req-liabilities-get-1',
        ]);
    }

    /**
     * /accounts/get for a link with a credit card, a student loan, a
     * mortgage and a checking account (Plaid account ids acc-card,
     * acc-student, acc-mortgage, acc-checking).
     */
    public static function liabilityAccounts(): array
    {
        return self::accountsGet(self::liabilityAccountList());
    }

    /** @return list<array> the four account() results behind liabilityAccounts() */
    public static function liabilityAccountList(): array
    {
        return [
            self::account('acc-card', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card', current: 1542.33, available: 3457.67, limit: '5000'),
            self::account('acc-student', name: 'Fixture Student Loan', mask: '5555', type: 'loan', subtype: 'student', current: 18250.4, available: null),
            self::account('acc-mortgage', name: 'Fixture Mortgage', mask: '6666', type: 'loan', subtype: 'mortgage', current: 300000.0, available: null, isoCurrencyCode: 'CAD'),
            self::account('acc-checking', name: 'Fixture Checking', mask: '7777'),
        ];
    }

    /**
     * One security as /investments/holdings/get lists it. Every field Plaid
     * sends is present, the licensed and the never-kept ones with a sentinel
     * value, so a test can prove none of them is stored or served.
     */
    public static function investmentSecurity(string $securityId, array $overrides = []): array
    {
        return array_replace([
            'security_id'             => $securityId,
            'name'                    => 'Fixture Index Fund',
            'ticker_symbol'           => 'FIXF',
            'type'                    => 'etf',
            'subtype'                 => 'SENTINEL-SECURITY-SUBTYPE',
            'is_cash_equivalent'      => false,
            'close_price'             => 777.123,
            'close_price_as_of'       => '2026-12-04',
            'update_datetime'         => '2026-12-04T21:00:00Z',
            'iso_currency_code'       => 'USD',
            'unofficial_currency_code' => null,
            'isin'                    => 'SENTINEL-ISIN',
            'cusip'                   => 'SENTINEL-CUSIP',
            'sedol'                   => 'SENTINEL-SEDOL',
            'institution_security_id' => 'SENTINEL-INSTITUTION-SECURITY',
            'institution_id'          => 'SENTINEL-INSTITUTION-ID',
            'proxy_security_id'       => 'SENTINEL-PROXY-SECURITY',
            'figi'                    => 'SENTINEL-FIGI',
            'cfi_code'                => 'SENTINEL-CFI',
            'market_identifier_code'  => 'SENTINEL-MIC',
            'sector'                  => 'SENTINEL-SECTOR',
            'industry'                => 'SENTINEL-INDUSTRY',
            'option_contract'         => ['contract_type' => 'call', 'expiration_date' => '2027-01-15', 'strike_price' => 100, 'underlying_security_ticker' => 'SENTINEL-UNDERLYING'],
            'fixed_income'            => ['yield_rate' => ['percentage' => 4.5, 'type' => 'coupon'], 'maturity_date' => '2030-01-01', 'face_value' => 1000],
        ], $overrides);
    }

    /**
     * One holding as /investments/holdings/get lists it (a holding has no id
     * of its own). A null $securityId sends `security_id: null`.
     */
    public static function investmentHolding(string $accountId, ?string $securityId, array $overrides = []): array
    {
        return array_replace([
            'account_id'                 => $accountId,
            'security_id'                => $securityId,
            'quantity'                   => 12.5,
            'institution_price'          => 101.25,
            'institution_price_as_of'    => '2026-12-04',
            'institution_price_datetime' => '2026-12-04T21:00:00Z',
            'institution_value'          => 1265.625,
            'cost_basis'                 => 1000.0,
            'iso_currency_code'          => 'USD',
            'unofficial_currency_code'   => null,
            'vested_quantity'            => 99.5,
            'vested_value'               => 99999.5,
            'tax_lots'                   => [['quantity' => 1, 'cost_basis' => 1, 'acquisition_date' => '2020-01-01', 'sentinel' => 'SENTINEL-TAX-LOT']],
        ], $overrides);
    }

    /**
     * /investments/holdings/get.
     *
     * @param list<array> $accounts   account() results
     * @param list<array> $holdings   investmentHolding() results
     * @param list<array> $securities investmentSecurity() results
     */
    public static function investmentHoldings(array $accounts, array $holdings, array $securities): array
    {
        return self::ok([
            'accounts'                    => $accounts,
            'holdings'                    => $holdings,
            'securities'                  => $securities,
            'item'                        => self::investmentItem(),
            'is_investments_fallback_item' => false,
            'request_id'                  => 'req-investments-holdings-1',
        ]);
    }

    /** One investment transaction as /investments/transactions/get lists it. */
    public static function investmentTransaction(string $id, string $accountId, ?string $securityId, string $date, array $overrides = []): array
    {
        return array_replace([
            'investment_transaction_id' => $id,
            'account_id'                => $accountId,
            'security_id'               => $securityId,
            'date'                      => $date,
            'transaction_datetime'      => $date.'T15:30:00Z',
            'name'                      => 'BUY Fixture Index Fund',
            'quantity'                  => 2.5,
            'amount'                    => 252.5,
            'price'                     => 101.0,
            'fees'                      => 0.0,
            'type'                      => 'buy',
            'subtype'                   => 'buy',
            'iso_currency_code'         => 'USD',
            'unofficial_currency_code'  => null,
            'cancel_transaction_id'     => 'SENTINEL-CANCEL-TRANSACTION',
        ], $overrides);
    }

    /**
     * /investments/transactions/get.
     *
     * @param list<array> $rows       investmentTransaction() results (this page)
     * @param int         $total      total_investment_transactions
     * @param list<array> $accounts   account() results
     * @param list<array> $securities investmentSecurity() results
     */
    public static function investmentTransactions(array $rows, int $total, array $accounts, array $securities): array
    {
        return self::ok([
            'investment_transactions'        => $rows,
            'total_investment_transactions' => $total,
            'accounts'                       => $accounts,
            'securities'                     => $securities,
            'item'                           => self::investmentItem(),
            'request_id'                     => 'req-investments-transactions-1',
        ]);
    }

    /**
     * /accounts/get for a link with a brokerage account, a retirement
     * account, a crypto account, a checking account and a credit card (Plaid
     * account ids acc-brokerage, acc-401k, acc-crypto, acc-checking, acc-card).
     */
    public static function investmentAccounts(): array
    {
        return self::accountsGet(self::investmentAccountList());
    }

    /** @return list<array> the five account() results behind investmentAccounts() */
    public static function investmentAccountList(): array
    {
        return [
            self::account('acc-brokerage', name: 'Fixture Brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 25000.5, available: null),
            self::account('acc-401k', name: 'Fixture 401k', mask: '8802', type: 'investment', subtype: '401k', current: 98000.0, available: null),
            self::account('acc-crypto', name: 'Fixture Crypto', mask: '8803', type: 'investment', subtype: 'crypto exchange', current: 0.5, available: null, isoCurrencyCode: null, unofficialCurrencyCode: 'BTC'),
            self::account('acc-checking', name: 'Fixture Checking', mask: '7777'),
            self::account('acc-card', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card', current: 100.0, available: 900.0, limit: '1000'),
        ];
    }

    /**
     * One statement entry of /statements/list. `month` and `year` are JSON
     * integers (Plaid documents them as integers) and `date_posted` a date or
     * null. $overrides replaces keys.
     */
    public static function statement(string $id, ?int $month, ?int $year, ?string $datePosted, array $overrides = []): array
    {
        return array_replace([
            'statement_id' => $id,
            'month'        => $month,
            'year'         => $year,
            'date_posted'  => $datePosted,
        ], $overrides);
    }

    /**
     * One account entry of /statements/list, with every field Plaid sends for
     * it. The official name carries a sentinel full account number, so a test
     * can prove it is never stored or served.
     *
     * @param list<array> $statements statement() results
     */
    public static function statementAccount(string $accountId, array $statements, array $overrides = []): array
    {
        return array_replace([
            'account_id'            => $accountId,
            'account_mask'          => '0000',
            'account_name'          => 'Fixture Checking',
            'account_official_name' => 'Fixture Checking SENTINEL-FULL-NUMBER-123456789012',
            'account_subtype'       => 'checking',
            'account_type'          => 'depository',
            'statements'            => $statements,
        ], $overrides);
    }

    /**
     * /statements/list: the item and institution Plaid names, the accounts and
     * a request id.
     *
     * @param list<array> $accounts statementAccount() results
     */
    public static function statementsList(array $accounts): array
    {
        return self::ok([
            'item_id'          => 'item-fixture-0001',
            'institution_id'   => 'ins_fixture_1',
            'institution_name' => 'SENTINEL-STATEMENT-INSTITUTION-NAME',
            'accounts'         => $accounts,
            'request_id'       => 'req-statements-list-1',
        ]);
    }

    /**
     * /accounts/get for a link with a checking account (acc-checking), a
     * savings account (acc-savings), a card (acc-card), a second checking
     * account that a test closes (acc-closed), a brokerage account
     * (acc-brokerage) and a loan (acc-loan).
     */
    public static function statementAccounts(): array
    {
        return self::accountsGet(self::statementAccountList());
    }

    /** @return list<array> the six account() results behind statementAccounts() */
    public static function statementAccountList(): array
    {
        return [
            self::account('acc-checking', name: 'Fixture Checking', mask: '0000', type: 'depository', subtype: 'checking'),
            self::account('acc-savings', name: 'Fixture Savings', mask: '1111', type: 'depository', subtype: 'savings'),
            self::account('acc-card', name: 'Fixture Card', mask: '4444', type: 'credit', subtype: 'credit card', current: 100.0, available: 900.0, limit: '1000'),
            self::account('acc-closed', name: 'Fixture Old Checking', mask: '2222', type: 'depository', subtype: 'checking'),
            self::account('acc-brokerage', name: 'Fixture Brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 25000.5, available: null),
            self::account('acc-loan', name: 'Fixture Loan', mask: '9901', type: 'loan', subtype: 'student', current: 5000.0, available: null),
        ];
    }

    /**
     * Bytes of a statement document: `%PDF-1.7`, the marker, deterministic
     * filler up to exactly $bytes (at least the length of the frame), and
     * `%%EOF`. The same bytes come from the stand-in's statement_pdf mode for
     * the same size and marker.
     */
    public static function statementPdf(int $bytes, string $marker = ''): string
    {
        $head = "%PDF-1.7\n%".$marker."\n";
        $tail = "\n%%EOF\n";
        $fill = max(0, $bytes - strlen($head) - strlen($tail));
        $body = '';
        $block = "0123456789abcdef-statement-fixture-line\n";
        while (strlen($body) < $fill) {
            $body .= $block;
        }

        return $head.substr($body, 0, $fill).$tail;
    }

    private static function investmentItem(): array
    {
        return [
            'item_id'                 => 'item-fixture-0001',
            'institution_id'          => 'ins_fixture_1',
            'available_products'      => [],
            'billed_products'         => ['transactions', 'investments'],
            'consent_expiration_time' => null,
            'error'                   => null,
            'update_type'             => 'background',
            'webhook'                 => '',
        ];
    }

    private static function ok(array $body): array
    {
        return ['status' => 200, 'body' => $body];
    }
}
