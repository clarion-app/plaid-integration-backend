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
