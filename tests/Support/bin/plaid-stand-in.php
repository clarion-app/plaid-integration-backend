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
 *   plaid_error_padded  the plaid_error body with `padding_bytes` (1048576) of filler in a
 *                       `padding` key: an error answer of over a mebibyte.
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
 *   investment_holdings 200 with a Plaid-shaped /investments/holdings/get
 *                       body: three investment accounts (acc-brokerage,
 *                       acc-401k, acc-crypto). The brokerage holds a duplicate
 *                       lot of one security, a cash position, a security with
 *                       no name and no ticker and a holding whose security is
 *                       absent from `securities`; the crypto account holds a
 *                       holding in an unofficial currency. Every licensed and
 *                       sensitive field is present. Options: `count`
 *                       (holdings per account, generated), `long_text`,
 *                       `odd_numbers` (exact tokens `0`, `-12.5`, `1e-7`, the
 *                       money carry `999999999999999999.9999995`, an
 *                       11-decimal price, a 23-digit quantity, a boolean and
 *                       an array), `bad_dates`, `only_accounts` (the accounts
 *                       covered), `empty_for` (covered accounts with no
 *                       holdings), `other_type_holdings` (holdings for
 *                       acc-checking and for the closed brokerage account
 *                       acc-closed), `long_currency` (a 40-character
 *                       multibyte currency code), `tiny_numbers` (the fourth
 *                       brokerage holding carries the exact tokens
 *                       `0.0000000092` for quantity and price and `0.000412`
 *                       for value and cost basis) and `wide_count` (N: only
 *                       acc-brokerage is covered and holds N holdings of one
 *                       security with every number at its widest and a
 *                       16-character unofficial currency).
 *   investment_transactions
 *                       200 with a Plaid-shaped /investments/transactions/get
 *                       body that honours `start_date`, `end_date`,
 *                       `options.count` and `options.offset` and reports
 *                       `total_investment_transactions`. Entry n is dated
 *                       `anchor` (default: the request's end_date) minus
 *                       floor((n - 1) / ceil(total / 700)) days, newest first.
 *                       Options: `total` (entries in the full history, 250),
 *                       `anchor`, `seed` (shifts which security an entry
 *                       names), `shift_after_page` (N: from the Nth
 *                       transactions call on, one entry sits in front of the
 *                       rest, moving every later offset and the total),
 *                       `duplicate_across_pages` (true: the first entry of a
 *                       page repeats the last of the page before, the first
 *                       time that page is served; "always": every time),
 *                       `not_ready_until` (N: the first N calls answer an
 *                       ITEM_ERROR PRODUCT_NOT_READY body), `fail_on_page`
 *                       ({page, error_type, error_code, status, times?}: a
 *                       Plaid error body on that page), `sleep_per_page`
 *                       (milliseconds), `long_text`, `odd_numbers`,
 *                       `bad_dates`, `skipped_entries` (four entries counted
 *                       in the total: an unknown account, acc-checking, an
 *                       unreadable id, an unreadable date), `grow_between_calls`
 *                       (N: from the second call on, N newer entries exist),
 *                       `shrink_between_calls` (from the second call on, the
 *                       newest entry is gone), `total_raw` (the literal JSON
 *                       value of the total), `recent_only_until` (N: the first
 *                       N calls see only the last 30 days and their total),
 *                       `long_currency`, `tiny_numbers` (the fourth entry carries
 *                       the exact tokens `0.0000000092` for price and `0.000412`
 *                       for amount).
 *   statements_list     200 with a Plaid-shaped /statements/list body: accounts
 *                       acc-checking, acc-savings, acc-card, acc-closed, an
 *                       account Clarion does not hold (acc-unknown) and
 *                       acc-brokerage, with several statements each (two for
 *                       one period of acc-checking). Options: `long_text`
 *                       (600-character multibyte names), `bad_dates` (`month:
 *                       13`, `year: "2026"`, `year: 2009`, `date_posted:
 *                       "2026-02-30"` and `null`, one statement each),
 *                       `bad_ids` (a 129-character id, a non-ASCII id and an
 *                       empty id), `empty` (no accounts), `no_statements`
 *                       (accounts without statements), and the changes of
 *                       the sidecar file PLAID_STANDIN_CONTROL . '.statements'
 *                       ({"add": [{account_id, statement}], "drop": [ids],
 *                       "change": {id: overrides}}), which a test writes
 *                       between calls through PlaidStandInServer.
 *   statements_refresh  200 `{request_id}`; the request body (start_date,
 *                       end_date) is in the log.
 *   statement_pdf       a /statements/download answer: the bytes of
 *                       PlaidResponses::statementPdf() for `size` (4096) and
 *                       `marker` (the requested statement id), with a
 *                       `Plaid-Content-Hash` header (hex SHA-256). Options:
 *                       `no_content_length` (chunked), `lie_content_length`
 *                       (a header smaller than the body), `not_pdf` (`html`,
 *                       `json200`, `empty`), `wrong_hash`, `base64_hash` (the
 *                       header as base64 of the digest), `truncate_after`
 *                       (N: the connection closes after N bytes),
 *                       `pause_mid_body` (N: after N bytes the server waits
 *                       for PLAID_STANDIN_CONTROL . '.release'),
 *                       `sleep_past_timeout` (seconds before the answer),
 *                       `pdf_offset` (N: N spaces before the `%PDF-` frame,
 *                       so the marker starts at offset N).
 *                       Every /statements/download request is counted per
 *                       `statement_id` in PLAID_STANDIN_CONTROL . '.downloads'
 *                       and the exact bytes served are kept in
 *                       PLAID_STANDIN_CONTROL . '.bytes.{sha1 of the id}'.
 *   Call counts for these modes live in PLAID_STANDIN_CONTROL . '.calls'.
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

    case 'plaid_error_padded':
        // A Plaid error body followed by `padding_bytes` (1 MiB) of filler in one more key: an error answer far
        // larger than anything Clarion may keep.
        $status = (int) ($behaviour['status'] ?? 400);
        $padded = plaidError(
            (string) ($behaviour['error_type'] ?? 'ITEM_ERROR'),
            (string) ($behaviour['error_code'] ?? 'ITEM_LOGIN_REQUIRED'),
            array_key_exists('display_message', $behaviour) ? $behaviour['display_message'] : null,
            (string) ($behaviour['error_message'] ?? $echo),
            $status,
        );
        $padded['padding'] = str_repeat('P', (int) ($behaviour['padding_bytes'] ?? 1048576));
        $response = json_encode($padded);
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

    case 'investment_holdings':
        $status = 200;
        $response = investmentHoldingsBody($behaviour);
        break;

    case 'investment_transactions':
        $served = investmentTransactionsAnswer($behaviour, $path, $body, $echo);
        $status = $served['status'];
        $response = $served['response'];
        break;

    case 'item_get':
        $status = 200;
        $response = json_encode(itemGetBody($behaviour));
        break;

    case 'statements_list':
        $status = 200;
        $response = statementsListBody($behaviour);
        break;

    case 'statements_refresh':
        $status = 200;
        $response = json_encode(['request_id' => 'req-standin-statements-refresh']);
        break;

    case 'statement_pdf':
        logRequest($path, $body, $mode, 200, '[statement document]');
        serveStatementPdf($behaviour, (string) ($body['statement_id'] ?? ''));
        exit;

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


/** The `account` objects of the investment modes. */
function investmentStandInAccounts(): array
{
    $account = static fn (string $id, string $name, string $type, ?string $subtype, ?string $iso, ?string $unofficial, float $current): array => [
        'account_id' => $id,
        'balances'   => ['available' => null, 'current' => $current, 'limit' => null, 'iso_currency_code' => $iso, 'unofficial_currency_code' => $unofficial],
        'mask'       => '0000',
        'name'       => $name,
        'official_name' => null,
        'type'       => $type,
        'subtype'    => $subtype,
    ];

    return [
        'acc-brokerage' => $account('acc-brokerage', 'Fixture Brokerage', 'investment', 'brokerage', 'USD', null, 25000.5),
        'acc-401k'      => $account('acc-401k', 'Fixture 401k', 'investment', '401k', 'USD', null, 98000.0),
        'acc-crypto'    => $account('acc-crypto', 'Fixture Crypto', 'investment', 'crypto exchange', null, 'BTC', 0.5),
        'acc-checking'  => $account('acc-checking', 'Fixture Checking', 'depository', 'checking', 'USD', null, 110.0),
        'acc-closed'    => $account('acc-closed', 'Fixture Closed Brokerage', 'investment', 'brokerage', 'USD', null, 0.0),
    ];
}

/** One security object with every licensed and sensitive field present. */
function investmentStandInSecurity(string $id, ?string $name, ?string $ticker, string $type, array $options, ?string $unofficial = null): array
{
    $long = ($options['long_text'] ?? false) === true;
    $text = static fn (?string $seed): ?string => $seed !== null && $long ? mb_substr(str_repeat($seed.' é€漢 ', 200), 0, 600) : $seed;
    $currency = ($options['long_currency'] ?? false) === true ? str_repeat('€漢', 20) : 'USD';

    return [
        'security_id'              => $id,
        'name'                     => $text($name),
        'ticker_symbol'            => $text($ticker),
        'type'                     => $text($type),
        'subtype'                  => 'SENTINEL-SECURITY-SUBTYPE',
        'is_cash_equivalent'       => false,
        'close_price'              => 777.123,
        'close_price_as_of'        => '2026-12-04',
        'update_datetime'          => '2026-12-04T21:00:00Z',
        'iso_currency_code'        => $unofficial === null ? $currency : null,
        'unofficial_currency_code' => $unofficial,
        'isin'                     => 'SENTINEL-ISIN',
        'cusip'                    => 'SENTINEL-CUSIP',
        'sedol'                    => 'SENTINEL-SEDOL',
        'institution_security_id'  => 'SENTINEL-INSTITUTION-SECURITY',
        'institution_id'           => 'SENTINEL-INSTITUTION-ID',
        'proxy_security_id'        => 'SENTINEL-PROXY-SECURITY',
        'figi'                     => 'SENTINEL-FIGI',
        'cfi_code'                 => 'SENTINEL-CFI',
        'market_identifier_code'   => 'SENTINEL-MIC',
        'sector'                   => 'SENTINEL-SECTOR',
        'industry'                 => 'SENTINEL-INDUSTRY',
        'option_contract'          => ['contract_type' => 'call', 'strike_price' => 100],
        'fixed_income'             => ['face_value' => 1000],
    ];
}

/** One holding with every licensed and sensitive field present. */
function investmentStandInHolding(string $account, ?string $security, float $quantity, float $price, array $options, ?string $unofficial = null): array
{
    $currency = ($options['long_currency'] ?? false) === true ? str_repeat('€漢', 20) : 'USD';

    return [
        'account_id'                 => $account,
        'security_id'                => $security,
        'quantity'                   => $quantity,
        'institution_price'          => $price,
        'institution_price_as_of'    => '2026-12-04',
        'institution_price_datetime' => '2026-12-04T21:00:00Z',
        'institution_value'          => round($quantity * $price, 4),
        'cost_basis'                 => round($quantity * $price * 0.8, 4),
        'iso_currency_code'          => $unofficial === null ? $currency : null,
        'unofficial_currency_code'   => $unofficial,
        'vested_quantity'            => 99.5,
        'vested_value'               => 99999.5,
        'tax_lots'                   => [['quantity' => 1, 'sentinel' => 'SENTINEL-TAX-LOT']],
    ];
}

/** Swap each {"__raw": token} wrapper for its exact JSON token and encode. */
function investmentStandInEncode(array $body): string
{
    $tokens = [];
    $walk = static function (mixed $value) use (&$walk, &$tokens): mixed {
        if (!is_array($value)) {
            return $value;
        }
        if (count($value) === 1 && array_key_exists('__raw', $value)) {
            $placeholder = '__RAW_'.count($tokens).'__';
            $tokens['"'.$placeholder.'"'] = (string) $value['__raw'];

            return $placeholder;
        }

        return array_map($walk, $value);
    };

    return strtr((string) json_encode($walk($body), JSON_UNESCAPED_UNICODE), $tokens);
}

/** The /investments/holdings/get body for the investment_holdings mode, as JSON text. */
function investmentHoldingsBody(array $options): string
{
    $accounts = investmentStandInAccounts();
    $odd = ($options['odd_numbers'] ?? false) === true;
    $badDates = ($options['bad_dates'] ?? false) === true;
    $count = isset($options['count']) ? (int) $options['count'] : null;
    $covered = (array) ($options['only_accounts'] ?? ['acc-brokerage', 'acc-401k', 'acc-crypto']);
    $empty = (array) ($options['empty_for'] ?? []);

    $securities = [
        'sec-fund'   => investmentStandInSecurity('sec-fund', 'Fixture Index Fund', 'FIXF', 'etf', $options),
        'sec-cash'   => investmentStandInSecurity('sec-cash', 'U S Dollar', 'CUR:USD', 'cash', $options),
        'sec-btc'    => investmentStandInSecurity('sec-btc', 'Bitcoin', 'BTC', 'cryptocurrency', $options, 'BTC'),
        'sec-noname' => investmentStandInSecurity('sec-noname', null, null, 'other', $options),
    ];

    $holdings = [];
    if ($count === null) {
        $holdings[] = investmentStandInHolding('acc-brokerage', 'sec-fund', 10.0, 100.0, $options);
        $holdings[] = investmentStandInHolding('acc-brokerage', 'sec-fund', 2.5, 101.0, $options);
        $holdings[] = investmentStandInHolding('acc-brokerage', 'sec-cash', 500.0, 1.0, $options);
        $holdings[] = investmentStandInHolding('acc-brokerage', 'sec-noname', 1.0, 5.0, $options);
        $holdings[] = investmentStandInHolding('acc-brokerage', 'sec-absent', 3.0, 7.0, $options);
        $holdings[] = investmentStandInHolding('acc-401k', 'sec-fund', 40.0, 100.0, $options);
        $holdings[] = investmentStandInHolding('acc-crypto', 'sec-btc', 0.5, 90000.0, $options, 'BTC');
    } else {
        foreach (['acc-brokerage', 'acc-401k', 'acc-crypto'] as $account) {
            for ($i = 0; $i < $count; $i++) {
                $id = 'sec-gen-'.($i % 50);
                $securities[$id] ??= investmentStandInSecurity($id, 'Generated '.($i % 50), 'GEN'.($i % 50), 'equity', $options);
                $holdings[] = investmentStandInHolding($account, $id, 1.0 + $i, 10.0, $options);
            }
        }
    }

    if (isset($options['wide_count'])) {
        $covered = ['acc-brokerage'];
        $holdings = [];
        $securities = ['sec-wide' => investmentStandInSecurity('sec-wide', 'Wide', 'WIDE', 'equity', $options)];
        for ($i = 0; $i < (int) $options['wide_count']; $i++) {
            $holdings[] = array_replace(investmentStandInHolding('acc-brokerage', 'sec-wide', 1.0, 1.0, $options, 'USD_ABCDEFGHIJKL'), [
                'quantity'          => ['__raw' => '-1234567890123456789012.1234567890'],
                'institution_price' => ['__raw' => '-123456789012345678.1234567890'],
                'institution_value' => ['__raw' => '-123456789012345678.123456'],
                'cost_basis'        => ['__raw' => '-123456789012345678.123456'],
            ]);
        }
    }
    if (($options['tiny_numbers'] ?? false) === true) {
        $first = array_keys(array_filter($holdings, static fn (array $h): bool => $h['account_id'] === 'acc-brokerage'));
        if (isset($first[3])) {
            $holdings[$first[3]] = array_replace($holdings[$first[3]], [
                'quantity'          => ['__raw' => '0.0000000092'],
                'institution_price' => ['__raw' => '0.0000000092'],
                'institution_value' => ['__raw' => '0.000412'],
                'cost_basis'        => ['__raw' => '0.000412'],
            ]);
        }
    }

    if (($options['other_type_holdings'] ?? false) === true) {
        $holdings[] = investmentStandInHolding('acc-checking', 'sec-fund', 1.0, 100.0, $options);
        $holdings[] = investmentStandInHolding('acc-closed', 'sec-fund', 1.0, 100.0, $options);
        $covered[] = 'acc-checking';
        $covered[] = 'acc-closed';
    }

    $holdings = array_values(array_filter($holdings, static fn (array $h): bool => in_array($h['account_id'], $covered, true) && !in_array($h['account_id'], $empty, true)));

    if ($odd) {
        $first = array_keys(array_filter($holdings, static fn (array $h): bool => $h['account_id'] === 'acc-brokerage'));
        $odds = [
            ['quantity' => ['__raw' => '0'], 'institution_price' => ['__raw' => '0.12345678901'], 'institution_value' => ['__raw' => '-12.5']],
            ['quantity' => ['__raw' => '12345678901234567890123'], 'institution_price' => ['__raw' => '1e-7'], 'institution_value' => ['__raw' => '999999999999999999.9999995']],
            ['quantity' => [1, 2], 'institution_price' => true, 'cost_basis' => true],
        ];
        foreach ($odds as $n => $replacement) {
            if (isset($first[$n])) {
                $holdings[$first[$n]] = array_replace($holdings[$first[$n]], $replacement);
            }
        }
    }
    if ($badDates) {
        $first = array_keys(array_filter($holdings, static fn (array $h): bool => $h['account_id'] === 'acc-brokerage'));
        foreach (['2026-02-30', '1899-12-31', '2200-01-01', 'soon'] as $n => $date) {
            if (isset($first[$n])) {
                $holdings[$first[$n]]['institution_price_as_of'] = $date;
            }
        }
    }

    $answer = [
        'accounts'                     => array_values(array_intersect_key($accounts, array_flip($covered))),
        'holdings'                     => $holdings,
        'securities'                   => array_values($securities),
        'item'                         => ['item_id' => 'item-standin-0001', 'institution_id' => 'ins_fixture_1', 'available_products' => [], 'billed_products' => ['transactions', 'investments'], 'consent_expiration_time' => null, 'error' => null, 'update_type' => 'background', 'webhook' => ''],
        'is_investments_fallback_item' => false,
        'request_id'                   => 'req-standin-holdings-get',
    ];

    return investmentStandInEncode($answer);
}

/** Count one call and return its number (1-based), under a lock. */
function investmentStandInCount(string $key): int
{
    $file = (string) getenv('PLAID_STANDIN_CONTROL').'.calls';
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        return 1;
    }
    flock($handle, LOCK_EX);
    $counts = json_decode((string) stream_get_contents($handle), true);
    $counts = is_array($counts) ? $counts : [];
    $counts[$key] = ((int) ($counts[$key] ?? 0)) + 1;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($counts));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $counts[$key];
}

/** @return array{status: int, response: string} */
function investmentTransactionsAnswer(array $options, string $path, array $body, string $echo): array
{
    $call = investmentStandInCount('calls:'.$path);
    $count = max(1, (int) ($body['options']['count'] ?? 100));
    $offset = max(0, (int) ($body['options']['offset'] ?? 0));
    $page = intdiv($offset, $count) + 1;
    $endDate = (string) ($body['end_date'] ?? date('Y-m-d'));
    $startDate = (string) ($body['start_date'] ?? '1900-01-01');
    $error = static function (string $type, string $code, int $status) use ($echo): array {
        return ['status' => $status, 'response' => (string) json_encode(plaidError($type, $code, null, $echo, $status))];
    };

    if ($call <= (int) ($options['not_ready_until'] ?? 0)) {
        return $error('ITEM_ERROR', 'PRODUCT_NOT_READY', 400);
    }
    $fail = $options['fail_on_page'] ?? null;
    if (is_array($fail) && (int) ($fail['page'] ?? 0) === $page
        && (!isset($fail['times']) || investmentStandInCount('fail:'.$path.':'.$page) <= (int) $fail['times'])) {
        return $error((string) ($fail['error_type'] ?? 'ITEM_ERROR'), (string) ($fail['error_code'] ?? 'ITEM_LOGIN_REQUIRED'), (int) ($fail['status'] ?? 400));
    }
    if (isset($options['sleep_per_page'])) {
        usleep(((int) $options['sleep_per_page']) * 1000);
    }

    $long = ($options['long_text'] ?? false) === true;
    $odd = ($options['odd_numbers'] ?? false) === true;
    $badDates = ($options['bad_dates'] ?? false) === true;
    $currency = ($options['long_currency'] ?? false) === true ? str_repeat('€漢', 20) : 'USD';
    $total = max(0, (int) ($options['total'] ?? 250));
    $seed = (int) ($options['seed'] ?? 1);
    $anchor = (string) ($options['anchor'] ?? $endDate);
    $perDay = max(1, (int) ceil($total / 700));

    $entry = static function (string $id, string $account, ?string $security, string $date) use ($long, $currency): array {
        $name = $long ? mb_substr(str_repeat('BUY Fixture '.' é€漢 ', 200), 0, 600) : 'BUY Fixture Index Fund';

        return [
            'investment_transaction_id' => $id,
            'account_id'                => $account,
            'security_id'               => $security,
            'date'                      => $date,
            'transaction_datetime'      => $date.'T15:30:00Z',
            'name'                      => $name,
            'quantity'                  => 2.5,
            'amount'                    => 252.5,
            'price'                     => 101.0,
            'fees'                      => 0.0,
            'type'                      => $long ? mb_substr(str_repeat('buy é€漢', 20), 0, 40) : 'buy',
            'subtype'                   => $long ? mb_substr(str_repeat('buy é€漢', 20), 0, 100) : 'buy',
            'iso_currency_code'         => $currency,
            'unofficial_currency_code'  => null,
            'cancel_transaction_id'     => 'SENTINEL-CANCEL-TRANSACTION',
        ];
    };
    $dateOf = static fn (int $n): string => date('Y-m-d', strtotime($anchor.' -'.intdiv($n - 1, $perDay).' days'));

    $entries = [];
    for ($n = 1; $n <= $total; $n++) {
        $entries[] = $entry('itx-'.$n, $n % 2 === 0 ? 'acc-brokerage' : 'acc-401k', 'sec-gen-'.(($n + $seed) % 5), $dateOf($n));
    }
    if ($odd && isset($entries[0], $entries[1], $entries[2])) {
        $entries[0] = array_replace($entries[0], ['quantity' => ['__raw' => '0'], 'price' => ['__raw' => '0.12345678901'], 'amount' => ['__raw' => '-12.5'], 'fees' => ['__raw' => '1e-7']]);
        $entries[1] = array_replace($entries[1], ['quantity' => ['__raw' => '12345678901234567890123'], 'price' => ['__raw' => '1e-7'], 'amount' => ['__raw' => '999999999999999999.9999995']]);
        $entries[2] = array_replace($entries[2], ['quantity' => [1, 2], 'price' => true, 'fees' => true]);
    }
    if (($options['tiny_numbers'] ?? false) === true && isset($entries[3])) {
        $entries[3] = array_replace($entries[3], ['price' => ['__raw' => '0.0000000092'], 'amount' => ['__raw' => '0.000412']]);
    }
    if ($badDates) {
        foreach (['2026-02-30', '1899-12-31', '2200-01-01', 'soon'] as $n => $date) {
            if (isset($entries[$n])) {
                $entries[$n]['date'] = $date;
            }
        }
    }
    if (($options['skipped_entries'] ?? false) === true) {
        array_unshift(
            $entries,
            $entry('itx-unknown-account', 'acc-unknown', 'sec-gen-1', $endDate),
            $entry('itx-checking', 'acc-checking', 'sec-gen-1', $endDate),
            $entry('itx bad id!', 'acc-brokerage', 'sec-gen-1', $endDate),
            $entry('itx-bad-date', 'acc-brokerage', 'sec-gen-1', 'soon'),
        );
    }
    if ($call >= 2 && isset($options['grow_between_calls'])) {
        $grown = [];
        for ($i = (int) $options['grow_between_calls']; $i >= 1; $i--) {
            $grown[] = $entry('itx-grown-'.$i, 'acc-brokerage', 'sec-gen-1', $endDate);
        }
        array_unshift($entries, ...$grown);
    }
    if ($call >= 2 && ($options['shrink_between_calls'] ?? false) === true) {
        array_shift($entries);
    }
    if (isset($options['shift_after_page']) && $call >= (int) $options['shift_after_page']) {
        array_unshift($entries, $entry('itx-shifted-in', 'acc-brokerage', 'sec-gen-1', $endDate));
    }

    // The window: an unreadable date is always inside it (the answer must still count it).
    $recentOnly = $call <= (int) ($options['recent_only_until'] ?? 0);
    $from = $recentOnly ? max($startDate, date('Y-m-d', strtotime($endDate.' -30 days'))) : $startDate;
    $entries = array_values(array_filter($entries, static fn (array $e): bool => !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $e['date'])
        || ((string) $e['date'] >= $from && (string) $e['date'] <= $endDate)));

    $matching = count($entries);
    $pageRows = array_slice($entries, $offset, $count);
    if (isset($options['duplicate_across_pages']) && $offset > 0 && $pageRows !== [] && isset($entries[$offset - 1])) {
        $always = $options['duplicate_across_pages'] === 'always';
        if ($always || investmentStandInCount('dup:'.$path.':'.$offset) === 1) {
            $pageRows[0] = $entries[$offset - 1];
        }
    }

    $accounts = investmentStandInAccounts();
    $securities = [];
    for ($i = 0; $i < 5; $i++) {
        $securities[] = investmentStandInSecurity('sec-gen-'.$i, 'Generated '.$i, 'GEN'.$i, 'equity', $options);
    }
    $answer = [
        'investment_transactions'       => $pageRows,
        'total_investment_transactions' => array_key_exists('total_raw', $options) ? ['__raw' => json_encode($options['total_raw'])] : $matching,
        'accounts'                      => [$accounts['acc-brokerage'], $accounts['acc-401k']],
        'securities'                    => $securities,
        'item'                          => ['item_id' => 'item-standin-0001', 'institution_id' => 'ins_fixture_1', 'available_products' => [], 'billed_products' => ['transactions', 'investments'], 'consent_expiration_time' => null, 'error' => null, 'update_type' => 'background', 'webhook' => ''],
        'request_id'                    => 'req-standin-transactions-get',
    ];

    return ['status' => 200, 'response' => investmentStandInEncode($answer)];
}

/** The bytes of PlaidResponses::statementPdf(), the same frame and filler. */
function statementStandInPdf(int $bytes, string $marker): string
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

/** Add one to the per-statement download count and return the new count. */
function statementStandInDownloadCount(string $statementId): int
{
    $file = (string) getenv('PLAID_STANDIN_CONTROL').'.downloads';
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        return 1;
    }
    flock($handle, LOCK_EX);
    $counts = json_decode((string) stream_get_contents($handle), true);
    $counts = is_array($counts) ? $counts : [];
    $counts[$statementId] = ((int) ($counts[$statementId] ?? 0)) + 1;
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($counts));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $counts[$statementId];
}

/** Answer one /statements/download as the behaviour says; counts it and keeps what it served. */
function serveStatementPdf(array $options, string $statementId): void
{
    statementStandInDownloadCount($statementId);

    if (isset($options['sleep_past_timeout'])) {
        sleep((int) $options['sleep_past_timeout']);
    }

    $size = (int) ($options['size'] ?? 4096);
    $contentType = 'application/pdf';
    $notPdf = $options['not_pdf'] ?? null;
    if ($notPdf === 'html') {
        $bytes = '<html><body>Not a statement. '.str_repeat('x', 64).'</body></html>';
        $contentType = 'text/html';
    } elseif ($notPdf === 'json200') {
        $bytes = json_encode(['statement' => 'not a document', 'padding' => str_repeat('y', 64)]);
        $contentType = 'application/json';
    } elseif ($notPdf === 'empty') {
        $bytes = '';
    } else {
        $bytes = str_repeat(' ', max(0, (int) ($options['pdf_offset'] ?? 0))).statementStandInPdf($size, (string) ($options['marker'] ?? $statementId));
    }

    $digest = hash('sha256', $bytes, true);
    if (($options['wrong_hash'] ?? false) === true) {
        $digest = hash('sha256', 'not the document', true);
    }
    $hash = ($options['base64_hash'] ?? false) === true ? base64_encode($digest) : bin2hex($digest);
    if (isset($options['hash_header'])) {
        $hash = (string) $options['hash_header'];
    }

    $keep = (string) getenv('PLAID_STANDIN_CONTROL').'.bytes.'.sha1($statementId);
    file_put_contents($keep, $bytes, LOCK_EX);

    http_response_code(200);
    header('Content-Type: '.$contentType);
    if (($options['omit_hash'] ?? false) !== true) {
        header('Plaid-Content-Hash: '.$hash);
    }
    if (($options['lie_content_length'] ?? false) === true) {
        header('Content-Length: '.max(0, intdiv(strlen($bytes), 2)));
    } elseif (($options['no_content_length'] ?? false) !== true) {
        header('Content-Length: '.strlen($bytes));
    }

    $truncate = isset($options['truncate_after']) ? (int) $options['truncate_after'] : null;
    $pause = isset($options['pause_mid_body']) ? (int) $options['pause_mid_body'] : null;
    $sent = 0;
    $length = strlen($bytes);
    while ($sent < $length) {
        $until = $length;
        if ($truncate !== null && $truncate > $sent) {
            $until = min($until, $truncate);
        }
        if ($pause !== null && $pause > $sent) {
            $until = min($until, $pause);
        }
        $until = min($until, $sent + 8192);

        echo substr($bytes, $sent, $until - $sent);
        $sent = $until;
        flush();

        if ($truncate !== null && $sent >= $truncate) {
            // Close the connection with the body unfinished.
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            exit;
        }
        if ($pause !== null && $sent === $pause) {
            $release = (string) getenv('PLAID_STANDIN_CONTROL').'.release';
            for ($waited = 0; $waited < 600 && !is_file($release); $waited++) {
                usleep(50_000);
            }
            $pause = null;
        }
    }
}

/** The /statements/list body for the statements_list mode. */
function statementsListBody(array $options): string
{
    $long = ($options['long_text'] ?? false) === true;
    $text = static fn (string $seed): string => $long ? mb_substr(str_repeat($seed.' é€漢 ', 200), 0, 600) : $seed;
    $statement = static fn (string $id, ?int $month, mixed $year, ?string $posted): array => [
        'statement_id' => $id, 'month' => $month, 'year' => $year, 'date_posted' => $posted,
    ];
    $account = static fn (string $id, string $name, string $type, string $subtype, string $mask, array $statements) => [
        'account_id'            => $id,
        'account_mask'          => $mask,
        'account_name'          => $text($name),
        'account_official_name' => $text($name).' SENTINEL-FULL-NUMBER-123456789012',
        'account_subtype'       => $subtype,
        'account_type'          => $type,
        'statements'            => $statements,
    ];

    $accounts = [
        $account('acc-checking', 'Fixture Checking', 'depository', 'checking', '0000', [
            $statement('stmt-checking-2026-01', 1, 2026, '2026-02-01'),
            $statement('stmt-checking-2026-02', 2, 2026, '2026-03-01'),
            $statement('stmt-checking-2026-03', 3, 2026, '2026-04-01'),
            $statement('stmt-checking-2026-03-b', 3, 2026, '2026-04-02'),
        ]),
        $account('acc-savings', 'Fixture Savings', 'depository', 'savings', '1111', [
            $statement('stmt-savings-2026-03', 3, 2026, '2026-04-01'),
        ]),
        $account('acc-card', 'Fixture Card', 'credit', 'credit card', '4444', [
            $statement('stmt-card-2026-03', 3, 2026, '2026-04-01'),
        ]),
        $account('acc-closed', 'Fixture Old Checking', 'depository', 'checking', '2222', [
            $statement('stmt-closed-2026-02', 2, 2026, '2026-03-01'),
        ]),
        $account('acc-unknown', 'Fixture Unknown', 'depository', 'checking', '3333', [
            $statement('stmt-unknown-2026-03', 3, 2026, '2026-04-01'),
        ]),
        $account('acc-brokerage', 'Fixture Brokerage', 'investment', 'brokerage', '8801', [
            $statement('stmt-brokerage-2026-03', 3, 2026, '2026-04-01'),
        ]),
    ];

    if (($options['no_statements'] ?? false) === true) {
        foreach ($accounts as $index => $entry) {
            $accounts[$index]['statements'] = [];
        }
    }
    if (($options['bad_dates'] ?? false) === true) {
        $accounts[0]['statements'] = [
            $statement('stmt-bad-month', 13, 2026, '2026-04-01'),
            $statement('stmt-bad-year-string', 3, '2026', '2026-04-01'),
            $statement('stmt-bad-year-low', 3, 2009, '2026-04-01'),
            $statement('stmt-bad-posted-date', 3, 2026, '2026-02-30'),
            $statement('stmt-bad-posted-null', 3, 2026, null),
        ];
    }
    if (($options['bad_ids'] ?? false) === true) {
        $accounts[0]['statements'] = [
            $statement(str_repeat('a', 129), 3, 2026, '2026-04-01'),
            $statement('statement-é-id', 3, 2026, '2026-04-01'),
            $statement('', 3, 2026, '2026-04-01'),
            $statement(str_repeat('b', 128), 3, 2026, '2026-04-01'),
        ];
    }

    $sidecar = json_decode((string) @file_get_contents((string) getenv('PLAID_STANDIN_CONTROL').'.statements'), true);
    $sidecar = is_array($sidecar) ? $sidecar : [];
    foreach ((array) ($sidecar['add'] ?? []) as $addition) {
        foreach ($accounts as $index => $entry) {
            if ($entry['account_id'] === ($addition['account_id'] ?? null)) {
                $accounts[$index]['statements'][] = $addition['statement'];
            }
        }
    }
    $dropped = (array) ($sidecar['drop'] ?? []);
    $changes = (array) ($sidecar['change'] ?? []);
    foreach ($accounts as $index => $entry) {
        $kept = [];
        foreach ($entry['statements'] as $item) {
            if (in_array($item['statement_id'], $dropped, true)) {
                continue;
            }
            if (isset($changes[$item['statement_id']])) {
                $item = array_replace($item, $changes[$item['statement_id']]);
            }
            $kept[] = $item;
        }
        $accounts[$index]['statements'] = $kept;
    }

    if (($options['empty'] ?? false) === true) {
        $accounts = [];
    }

    return (string) json_encode([
        'item_id'          => 'item-fixture-0001',
        'institution_id'   => 'ins_fixture_1',
        'institution_name' => $text('SENTINEL-STATEMENT-INSTITUTION-NAME'),
        'accounts'         => $accounts,
        'request_id'       => 'req-standin-statements-list',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}
