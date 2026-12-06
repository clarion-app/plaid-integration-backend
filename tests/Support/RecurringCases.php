<?php

namespace Tests\Support;

/**
 * What each Plaid failure answer must show for a recurring-streams request
 * (spec 143 research R7, R9; contracts/api.md §RecurringLink). The cases the
 * failure-path, status and secrets tests drive through the real Guzzle client
 * against the stand-in. The sentences are written out here, not read from
 * OnDemandCatalog or RecurringStatus, so a changed sentence turns a test red.
 */
final class RecurringCases
{
    public const NOT_YET = "Recurring payments are not available yet. They will appear after this link's transactions have downloaded.";
    public const PLAN = 'Your Plaid account does not include recurring transactions. Ask Plaid to enable it.';
    public const INSTITUTION = 'This institution does not support recurring transactions.';
    public const KEYS = 'Plaid did not accept your Plaid keys, so recurring payments could not be updated. Check your keys in Plaid settings.';
    public const RATE = 'Plaid asked Clarion to slow down, so recurring payments could not be updated. Clarion will try again later.';
    public const INSTITUTION_DOWN = 'Your institution did not respond, so recurring payments could not be updated. Clarion will try again later.';
    public const UNREACHABLE = 'Clarion could not reach Plaid, so recurring payments could not be updated. Clarion will try again later.';
    public const PLAIN = 'Recurring payments could not be updated. Clarion will try again later.';
    public const PAUSED_LINK = 'Recurring payments are not updated while this link cannot download. They will be checked again after it is repaired.';

    /**
     * kind: unavailable | not_ready | link | keys | temporary
     * state: what GET /recurring shows for the link afterwards
     * outcome / code: the check row afterwards (null message for a link error: the link's own sentence)
     * memo: the memo row's kind, or null for none
     * timeout: the stand-in client's timeout in seconds (a stalled connection)
     *
     * @return array<string, array>
     */
    public static function table(): array
    {
        $plaid = fn (string $type, string $code, int $status = 400) => ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code];

        return [
            'plan INVALID_PRODUCT'               => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'kind' => 'unavailable', 'state' => 'unavailable', 'reason' => 'plan', 'message' => self::PLAN, 'outcome' => 'unavailable', 'code' => 'INVALID_PRODUCT', 'memo' => 'plan'],
            'plan PRODUCT_NOT_ENABLED'           => ['behaviour' => $plaid('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'), 'kind' => 'unavailable', 'state' => 'unavailable', 'reason' => 'plan', 'message' => self::PLAN, 'outcome' => 'unavailable', 'code' => 'PRODUCT_NOT_ENABLED', 'memo' => 'plan'],
            'institution PRODUCTS_NOT_SUPPORTED' => ['behaviour' => $plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'kind' => 'unavailable', 'state' => 'unavailable', 'reason' => 'institution', 'message' => self::INSTITUTION, 'outcome' => 'unavailable', 'code' => 'PRODUCTS_NOT_SUPPORTED', 'memo' => 'institution'],
            'not ready PRODUCT_NOT_READY'        => ['behaviour' => $plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), 'kind' => 'not_ready', 'state' => 'not_ready', 'reason' => null, 'message' => self::NOT_YET, 'outcome' => 'not_ready', 'code' => 'PRODUCT_NOT_READY', 'memo' => null],
            'link ITEM_LOGIN_REQUIRED'           => ['behaviour' => $plaid('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'), 'kind' => 'link', 'state' => 'paused', 'reason' => null, 'message' => self::PAUSED_LINK, 'outcome' => 'link_error', 'code' => 'ITEM_LOGIN_REQUIRED', 'memo' => null],
            'link INVALID_ACCESS_TOKEN'          => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_ACCESS_TOKEN'), 'kind' => 'link', 'state' => 'paused', 'reason' => null, 'message' => self::PAUSED_LINK, 'outcome' => 'link_error', 'code' => 'INVALID_ACCESS_TOKEN', 'memo' => null],
            'keys INVALID_API_KEYS'              => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'kind' => 'keys', 'state' => 'failed', 'reason' => null, 'message' => self::KEYS, 'outcome' => 'failed', 'code' => 'INVALID_API_KEYS', 'memo' => null],
            'INSTITUTION_NOT_RESPONDING'         => ['behaviour' => $plaid('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'), 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::INSTITUTION_DOWN, 'outcome' => 'failed', 'code' => 'INSTITUTION_NOT_RESPONDING', 'memo' => null],
            'rate limited'                       => ['behaviour' => ['mode' => 'rate_limited'], 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::RATE, 'outcome' => 'failed', 'code' => 'TRANSACTIONS_SYNC_LIMIT', 'memo' => null],
            'HTML 502'                           => ['behaviour' => ['mode' => 'html_502'], 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::UNREACHABLE, 'outcome' => 'failed', 'code' => 'server', 'memo' => null],
            'a stalled connection'               => ['behaviour' => ['mode' => 'sleep_past_timeout', 'seconds' => 3], 'timeout' => 0.5, 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::UNREACHABLE, 'outcome' => 'failed', 'code' => 'network', 'memo' => null],
            'a refused port'                     => ['behaviour' => null, 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::UNREACHABLE, 'outcome' => 'failed', 'code' => 'network', 'memo' => null],
            'a 200 answer of {}'                 => ['behaviour' => ['mode' => 'ok_json'], 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::PLAIN, 'outcome' => 'failed', 'code' => 'server', 'memo' => null],
            'a 200 answer with only inflow'      => ['behaviour' => ['mode' => 'ok_json', 'body' => ['inflow_streams' => []]], 'kind' => 'temporary', 'state' => 'failed', 'reason' => null, 'message' => self::PLAIN, 'outcome' => 'failed', 'code' => 'server', 'memo' => null],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function names(array $kinds = []): array
    {
        $out = [];
        foreach (self::table() as $name => $case) {
            if ($kinds === [] || in_array($case['kind'], $kinds, true)) {
                $out[$name] = [$name];
            }
        }

        return $out;
    }
}
