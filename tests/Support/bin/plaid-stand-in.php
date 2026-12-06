<?php

/*
 * Router for the PHP built-in web server that stands in for Plaid in tests
 * that need the real Guzzle client's real failure path (adapted from
 * telegram-integration-backend's agent_endpoint_router.php).
 *
 * Environment of the server process:
 *   PLAID_STANDIN_CONTROL  JSON file holding a list of behaviours. Each request
 *                          takes the first one; it is removed from the list
 *                          unless it is the last, which then answers every
 *                          later request. The file may instead be an object
 *                          {"/transactions/recurring/get": [...], "*": [...]}:
 *                          each key holds its own list with the same rule, a
 *                          request takes the list of its own path, else the
 *                          "*" list, else answers ok_json `{}`. The list form
 *                          means "every path" (the same as only a "*" key).
 *   PLAID_STANDIN_LOG      every request and the response sent, one JSON line
 *                          each: {path, host, body, status, response, at}.
 *
 * A behaviour is {"mode": …, …options}:
 *   plaid_error         HTTP `status` (400) with a Plaid error body:
 *                       `error_type` (ITEM_ERROR), `error_code`
 *                       (ITEM_LOGIN_REQUIRED), `display_message` (300
 *                       characters by default, to prove the 255 cut) and
 *                       `error_message`. The default error_message echoes the
 *                       request's own `secret` and `access_token`, so a test
 *                       can prove that nothing of Plaid's error_message is
 *                       stored or logged.
 *   rate_limited        429 RATE_LIMIT_EXCEEDED / TRANSACTIONS_SYNC_LIMIT, same echo.
 *   html_502            502 with an HTML body (also echoing the secret).
 *   sleep_past_timeout  sleep `seconds` (3), then 200 `{}`.
 *   ok_json             HTTP `status` (200) with `body` as JSON.
 *   recurring_streams   200 with a Plaid-shaped /transactions/recurring/get
 *                       body (spec 143 R15). Defaults: one inflow salary stream
 *                       and two outflow streams, each with `transaction_ids`
 *                       and both amounts with ISO currencies. Options:
 *                       `inflow_streams` / `outflow_streams` (lists of stream
 *                       objects replacing the defaults), `transaction_ids`
 *                       (the ids of every default stream), `long_text` (true:
 *                       600-character multibyte description, merchant and
 *                       categories on every default stream).
 *   liabilities         200 with a Plaid-shaped /liabilities/get body: one
 *                       card with three APRs (two `special`), one student
 *                       loan and one mortgage, every sensitive field present.
 *                       Options: `long_text` (true: 600-character multibyte
 *                       loan name, repayment description, loan type
 *                       description, loan term, APR type, loan status type,
 *                       repayment plan type and mortgage interest rate type),
 *                       `odd_numbers` (true: numbers sent as the exact JSON
 *                       tokens `0`, `-12.5`, `123456789012345.6789`,
 *                       `15.2412345678`, `1e-5`, `-1.5E+2`, a 20-digit
 *                       amount, the money carry `999999999999999.99995` and
 *                       the rate carry `9999.9999995`), `bad_dates` (true:
 *                       `2026-02-30`, `1899-12-31`, `2200-01-01`, "soon"),
 *                       `only` (list of `credit`, `student`, `mortgage`: the
 *                       arrays present; the others are sent as null),
 *                       `aprs` (number of APR entries on the card),
 *                       `account_ids` ({credit, student, mortgage} account id
 *                       overrides).
 *   item_get            200 with a Plaid-shaped /item/get body. Options:
 *                       `consented_products`, `products`, `billed_products`,
 *                       `available_products` (lists), `long_list` (true: a
 *                       `consented_products` list of valid tokens whose
 *                       joined form passes 255 characters) and `omit` (list of
 *                       dotted paths left out of the body, for example
 *                       `item.billed_products`).
 */

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];

$behaviour = takeBehaviour((string) getenv('PLAID_STANDIN_CONTROL'), (string) $path);
$mode = (string) ($behaviour['mode'] ?? 'ok_json');

$secret = (string) ($body['secret'] ?? '');
$accessToken = (string) ($body['access_token'] ?? '');
$echo = "Plaid stand-in rejected the request made with secret {$secret} and access_token {$accessToken}.";

$logged = false;
$status = 200;
$contentType = 'application/json';
$response = '{}';

switch ($mode) {
    case 'plaid_error':
        $status = (int) ($behaviour['status'] ?? 400);
        $response = json_encode(plaidError(
            (string) ($behaviour['error_type'] ?? 'ITEM_ERROR'),
            (string) ($behaviour['error_code'] ?? 'ITEM_LOGIN_REQUIRED'),
            array_key_exists('display_message', $behaviour)
                ? $behaviour['display_message']
                : str_repeat('The login details of this item have changed. ', 7),
            (string) ($behaviour['error_message'] ?? $echo),
            $status,
        ));
        break;

    case 'rate_limited':
        $status = 429;
        $response = json_encode(plaidError(
            'RATE_LIMIT_EXCEEDED',
            (string) ($behaviour['error_code'] ?? 'TRANSACTIONS_SYNC_LIMIT'),
            null,
            (string) ($behaviour['error_message'] ?? $echo),
            429,
        ));
        break;

    case 'html_502':
        $status = 502;
        $contentType = 'text/html';
        $response = '<html><head><title>502 Bad Gateway</title></head><body><h1>Bad Gateway</h1><p>'
            .htmlspecialchars($echo).'</p></body></html>';
        break;

    case 'sleep_past_timeout':
        // Log before sleeping: the client gives up first, and the test reads
        // the log as soon as the client returns.
        $response = '{}';
        logRequest($path, $body, $mode, $status, $response);
        $logged = true;
        sleep((int) ($behaviour['seconds'] ?? 3));
        break;

    case 'recurring_streams':
        $status = 200;
        $response = json_encode(recurringBody($behaviour));
        break;

    case 'liabilities':
        $status = 200;
        $response = liabilitiesBody($behaviour);
        break;

    case 'item_get':
        $status = 200;
        $response = json_encode(itemGetBody($behaviour));
        break;

    case 'ok_json':
    default:
        $status = (int) ($behaviour['status'] ?? 200);
        $response = json_encode($behaviour['body'] ?? new stdClass());
        break;
}

if (!$logged) {
    logRequest($path, $body, $mode, $status, $response);
}

http_response_code($status);
header('Content-Type: '.$contentType);
echo $response;

/** Append one request and the response sent to PLAID_STANDIN_LOG. */
function logRequest(?string $path, array $body, string $mode, int $status, string $response): void
{
    $log = (string) getenv('PLAID_STANDIN_LOG');
    if ($log === '') {
        return;
    }

    file_put_contents($log, json_encode([
        'path'     => $path,
        'host'     => (string) ($_SERVER['HTTP_X_PLAID_ORIGINAL_HOST'] ?? ''),
        'body'     => $body,
        'mode'     => $mode,
        'status'   => $status,
        'response' => $response,
        'at'       => microtime(true),
    ])."\n", FILE_APPEND | LOCK_EX);
}

function plaidError(string $type, string $code, ?string $displayMessage, string $errorMessage, int $status): array
{
    return [
        'error_type'        => $type,
        'error_code'        => $code,
        'error_message'     => $errorMessage,
        'display_message'   => $displayMessage,
        'request_id'        => 'req-standin-'.strtolower($code),
        'causes'            => [],
        'status'            => $status,
        'documentation_url' => 'https://plaid.com/docs/errors/',
        'suggested_action'  => null,
    ];
}

/**
 * Pop the next behaviour for $path off the control file (keeping the last of
 * each list). A list file answers every path; an object file is keyed by path,
 * with "*" for any path that has no key of its own.
 */
function takeBehaviour(string $controlPath, string $path = ''): array
{
    if ($controlPath === '' || !is_file($controlPath)) {
        return ['mode' => 'ok_json'];
    }

    $handle = fopen($controlPath, 'c+');
    if ($handle === false) {
        return ['mode' => 'ok_json'];
    }

    flock($handle, LOCK_EX);
    $decoded = json_decode((string) stream_get_contents($handle), true);

    $keyed = is_array($decoded) && $decoded !== [] && !array_is_list($decoded);
    if ($keyed) {
        $key = array_key_exists($path, $decoded) ? $path : (array_key_exists('*', $decoded) ? '*' : null);
        $list = $key !== null && is_array($decoded[$key]) ? $decoded[$key] : [];
    } else {
        $key = null;
        $list = $decoded;
    }
    $list = is_array($list) && array_is_list($list) && $list !== [] ? $list : [['mode' => 'ok_json']];

    $current = $list[0];
    if (count($list) > 1) {
        array_shift($list);
        $rewrite = $keyed && $key !== null ? array_replace($decoded, [$key => $list]) : $list;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($rewrite));
        fflush($handle);
    }
    flock($handle, LOCK_UN);
    fclose($handle);

    return is_array($current) ? $current : ['mode' => 'ok_json'];
}

/** The /transactions/recurring/get body for the recurring_streams mode. */
function recurringBody(array $options): array
{
    $text = ($options['long_text'] ?? false) === true;
    $long = static fn (string $seed): string => mb_substr(str_repeat($seed.' é€漢 ', 200), 0, 600);

    $stream = static function (string $id, string $account, string $description, string $merchant, string $primary, string $detailed, float $average, float $last, string $frequency) use ($options, $text, $long): array {
        $ids = $options['transaction_ids'] ?? ['txn-'.$id.'-a', 'txn-'.$id.'-b'];

        return [
            'stream_id'                 => $id,
            'account_id'                => $account,
            'description'               => $text ? $long($description) : $description,
            'merchant_name'             => $text ? $long($merchant) : $merchant,
            'frequency'                 => $frequency,
            'personal_finance_category' => [
                'primary'          => $text ? $long($primary) : $primary,
                'detailed'         => $text ? $long($detailed) : $detailed,
                'confidence_level' => 'HIGH',
            ],
            'average_amount'            => ['amount' => $average, 'iso_currency_code' => 'USD', 'unofficial_currency_code' => null],
            'last_amount'               => ['amount' => $last, 'iso_currency_code' => 'USD', 'unofficial_currency_code' => null],
            'first_date'                => '2026-01-01',
            'last_date'                 => '2026-11-01',
            'predicted_next_date'       => '2026-12-01',
            'is_active'                 => true,
            'status'                    => 'MATURE',
            'transaction_ids'           => $ids,
            'category'                  => ['Service'],
            'is_user_modified'          => false,
            'updated_datetime'          => '2026-12-02T10:00:00Z',
        ];
    };

    return [
        'inflow_streams'   => $options['inflow_streams'] ?? [
            $stream('stream-salary', 'acc-1', 'ACME PAYROLL', 'Acme Payroll', 'INCOME', 'INCOME_WAGES', -2500.5, -2500.5, 'MONTHLY'),
        ],
        'outflow_streams'  => $options['outflow_streams'] ?? [
            $stream('stream-rent', 'acc-1', 'RENT PAYMENT', 'Fixture Landlord', 'RENT_AND_UTILITIES', 'RENT_AND_UTILITIES_RENT', 1200.0, 1200.0, 'MONTHLY'),
            $stream('stream-streaming', 'acc-1', 'STREAMING SERVICE', 'Fixture Streaming', 'ENTERTAINMENT', 'ENTERTAINMENT_TV_AND_MOVIES', 15.99, 15.99, 'MONTHLY'),
        ],
        'updated_datetime' => '2026-12-02T10:00:00Z',
        'request_id'       => 'req-standin-recurring-get',
    ];
}

/**
 * The /item/get body for the item_get mode: the keys of Plaid's answer, the
 * product lists as scripted, and any dotted path of `omit` left out.
 */
function itemGetBody(array $options): array
{
    $consented = $options['consented_products'] ?? null;
    if (($options['long_list'] ?? false) === true) {
        $consented = [];
        for ($i = 0; $i < 40; $i++) {
            // Letters only: a token with a digit is not a product name and would be dropped.
            $consented[] = 'product_'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26).'_name_long';
        }
    }

    $body = [
        'item'       => [
            'item_id'                 => 'item-standin-0001',
            'institution_id'          => 'ins_fixture_1',
            'institution_name'        => 'Plaid Side Name',
            'available_products'      => $options['available_products'] ?? [],
            'billed_products'         => $options['billed_products'] ?? ['transactions'],
            'consent_expiration_time' => null,
            'error'                   => null,
            'update_type'             => 'background',
            'webhook'                 => '',
        ],
        'status'     => [
            'transactions' => ['last_successful_update' => '2026-12-06T08:00:00Z', 'last_failed_update' => null],
        ],
        'request_id' => 'req-standin-item-get',
    ];
    if (array_key_exists('products', $options)) {
        $body['item']['products'] = $options['products'];
    }
    if ($consented !== null) {
        $body['item']['consented_products'] = $consented;
    }

    foreach ((array) ($options['omit'] ?? []) as $path) {
        forgetPath($body, explode('.', (string) $path));
    }

    return $body;
}

function forgetPath(array &$array, array $path): void
{
    $key = array_shift($path);
    if ($path === []) {
        unset($array[$key]);

        return;
    }
    if (isset($array[$key]) && is_array($array[$key])) {
        forgetPath($array[$key], $path);
    }
}

/**
 * The /liabilities/get body for the liabilities mode, as JSON text. A value
 * written as ['raw' => '1e-5'] is sent as that exact JSON token, so numbers
 * reach the client the way the wire carries them.
 */
function liabilitiesBody(array $options): string
{
    $long = ($options['long_text'] ?? false) === true;
    $odd = ($options['odd_numbers'] ?? false) === true;
    $badDates = ($options['bad_dates'] ?? false) === true;
    $only = $options['only'] ?? ['credit', 'student', 'mortgage'];
    $ids = (array) ($options['account_ids'] ?? []);

    $text = static fn (string $seed, int $max): string => $long ? mb_substr(str_repeat($seed.' é€漢 ', 200), 0, 600) : $seed;
    $num = static fn (bool $oddCase, string $token, float $plain): float|array => $oddCase ? ['__raw' => $token] : $plain;

    $aprCount = (int) ($options['aprs'] ?? 3);
    $aprs = [];
    for ($i = 0; $i < $aprCount; $i++) {
        $aprs[] = [
            'apr_percentage'         => $i === 0 ? $num($odd, '15.2412345678', 15.24) : 5.0 + $i,
            'apr_type'               => $i === 0 ? $text('purchase_apr', 32) : 'special',
            'balance_subject_to_apr' => $i === 0 ? 1200.0 : 100.0 * $i,
            'interest_charge_amount' => $i === 0 ? 15.21 : 1.5 * $i,
        ];
    }

    $credit = [[
        'account_id'                => $ids['credit'] ?? 'acc-card',
        'aprs'                      => $aprs,
        'is_overdue'                => false,
        'last_payment_amount'       => $num($odd, '0', 120.0),
        'last_payment_date'         => $badDates ? '2026-02-30' : '2026-11-20',
        'last_statement_issue_date' => $badDates ? '1899-12-31' : '2026-11-28',
        'last_statement_balance'    => $num($odd, '-12.5', 1542.33),
        'minimum_payment_amount'    => $num($odd, '123456789012345.6789', 35.0),
        'next_payment_due_date'     => $badDates ? '2200-01-01' : '2026-12-23',
    ]];

    $student = [[
        'account_id'                   => $ids['student'] ?? 'acc-student',
        'account_number'               => 'SENTINEL-STUDENT-ACCOUNT-NUMBER',
        'disbursement_dates'           => ['2024-09-01', '2025-01-15'],
        'expected_payoff_date'         => $badDates ? 'soon' : '2034-06-30',
        'guarantor'                    => 'SENTINEL-GUARANTOR',
        'interest_rate_percentage'     => $num($odd, '1e-5', 5.25),
        'is_overdue'                   => false,
        'last_payment_amount'          => $num($odd, '-1.5E+2', 250.0),
        'last_payment_date'            => '2026-11-15',
        'last_statement_balance'       => 18250.4,
        'last_statement_issue_date'    => '2026-11-01',
        'loan_name'                    => $text('Fixture Direct Loan', 255),
        'loan_status'                  => ['end_date' => '2034-06-30', 'type' => $text('repayment', 32)],
        'minimum_payment_amount'       => 250.0,
        'next_payment_due_date'        => '2026-12-15',
        'origination_date'             => '2024-09-01',
        'origination_principal_amount' => $num($odd, '12345678901234567890', 20000.0),
        'outstanding_interest_amount'  => $num($odd, '999999999999999.99995', 310.75),
        'payment_reference_number'     => 'SENTINEL-PAYMENT-REFERENCE',
        'repayment_plan'               => ['description' => $text('Standard repayment', 255), 'type' => $text('standard', 48)],
        'sequence_number'              => 'SENTINEL-SEQUENCE',
        'servicer_address'             => ['city' => 'SENTINEL-SERVICER-CITY', 'country' => 'US', 'postal_code' => '99999', 'region' => 'ZZ', 'street' => 'SENTINEL-SERVICER-STREET'],
        'ytd_interest_paid'            => 812.5,
        'ytd_principal_paid'           => 1900.25,
    ]];

    $mortgage = [[
        'account_id'                   => $ids['mortgage'] ?? 'acc-mortgage',
        'account_number'               => 'SENTINEL-MORTGAGE-ACCOUNT-NUMBER',
        'current_late_fee'             => 0.0,
        'escrow_balance'               => 2450.1,
        'has_pmi'                      => true,
        'has_prepayment_penalty'       => false,
        'interest_rate'                => ['percentage' => $num($odd, '9999.9999995', 3.875), 'type' => $text('fixed', 16)],
        'last_payment_amount'          => 1850.0,
        'last_payment_date'            => '2026-12-01',
        'loan_term'                    => $text('30 year', 64),
        'loan_type_description'        => $text('conventional', 255),
        'maturity_date'                => '2051-01-01',
        'next_monthly_payment'         => 1850.0,
        'next_payment_due_date'        => '2027-01-01',
        'origination_date'             => '2021-01-01',
        'origination_principal_amount' => 350000.0,
        'past_due_amount'              => 0.0,
        'property_address'             => ['city' => 'SENTINEL-PROPERTY-CITY', 'country' => 'CA', 'postal_code' => 'Z9Z9Z9', 'region' => 'ZZ', 'street' => 'SENTINEL-PROPERTY-STREET'],
        'ytd_interest_paid'            => 11800.0,
        'ytd_principal_paid'           => 9400.0,
    ]];

    $body = [
        'accounts'    => [],
        'item'        => ['item_id' => 'item-standin-0001', 'institution_id' => 'ins_fixture_1', 'available_products' => [], 'billed_products' => ['transactions'], 'consent_expiration_time' => null, 'error' => null, 'update_type' => 'background', 'webhook' => ''],
        'liabilities' => [
            'credit'   => in_array('credit', $only, true) ? $credit : null,
            'student'  => in_array('student', $only, true) ? $student : null,
            'mortgage' => in_array('mortgage', $only, true) ? $mortgage : null,
        ],
        'request_id'  => 'req-standin-liabilities-get',
    ];

    // Swap each raw marker for its exact JSON token.
    $tokens = [];
    array_walk_recursive($body, static function (&$value, $key) use (&$tokens): void {
        if ($key === '__raw') {
            $placeholder = '__RAW_'.count($tokens).'__';
            $tokens['"'.$placeholder.'"'] = (string) $value;
            $value = $placeholder;
        }
    });
    $json = (string) json_encode(unwrapRaw($body), JSON_UNESCAPED_UNICODE);

    return strtr($json, $tokens);
}

/** Collapse each {"__raw": placeholder} wrapper to its placeholder string. */
function unwrapRaw(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (count($value) === 1 && array_key_exists('__raw', $value)) {
        return $value['__raw'];
    }

    return array_map('unwrapRaw', $value);
}
