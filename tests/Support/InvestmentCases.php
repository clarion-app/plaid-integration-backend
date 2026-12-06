<?php

namespace Tests\Support;

/**
 * What each Plaid failure answer must show for an investments check, per part
 * (the holdings request and a page of investment transactions). The cases the
 * failure-path, secrets and length tests drive through the real Guzzle client
 * against the stand-in. The sentences are written out here, not read from
 * OnDemandCatalog or InvestmentStatus, so a changed sentence turns a test red.
 *
 * Every error answer carries a 300-character display_message and the
 * stand-in's default error_message, which echoes the request's own access
 * token and secret: anything that kept Plaid's text would leak them.
 */
final class InvestmentCases
{
    public const DISPLAY = 'DISPLAY-MESSAGE-OF-PLAID-145 ';

    public const PLAN = 'Your Plaid account does not include investment details. Ask Plaid to enable it.';
    public const INSTITUTION = 'This institution does not offer investment details.';
    public const CONSENT = 'This link has not granted investment details. Use Add investment details to grant them.';
    public const NOT_READY = "Plaid is still preparing this link's investment history. Clarion will check again later.";
    public const PAUSED_LINK = 'Investment details are not updated while this link cannot download. They will be checked again after it is repaired.';

    public const KEYS = [
        'holdings'     => 'Plaid did not accept your Plaid keys, so holdings could not be updated. Check your keys in Plaid settings.',
        'transactions' => 'Plaid did not accept your Plaid keys, so investment transactions could not be updated. Check your keys in Plaid settings.',
    ];
    public const RATE = [
        'holdings'     => 'Plaid asked Clarion to slow down, so holdings could not be updated. Clarion will try again later.',
        'transactions' => 'Plaid asked Clarion to slow down, so investment transactions could not be updated. Clarion will try again later.',
    ];
    public const INSTITUTION_DOWN = [
        'holdings'     => 'Your institution did not respond, so holdings could not be updated. Clarion will try again later.',
        'transactions' => 'Your institution did not respond, so investment transactions could not be updated. Clarion will try again later.',
    ];
    public const UNREACHABLE = [
        'holdings'     => 'Clarion could not reach Plaid, so holdings could not be updated. Clarion will try again later.',
        'transactions' => 'Clarion could not reach Plaid, so investment transactions could not be updated. Clarion will try again later.',
    ];
    public const PLAIN = [
        'holdings'     => 'Holdings could not be updated. Clarion will try again later.',
        'transactions' => 'Investment transactions could not be updated. Clarion will try again later.',
    ];

    /** Keys and values of Plaid's own success body that are never stored, served, broadcast or bridged (FR-032). */
    public const NEVER_KEPT_VALUES = [
        'SENTINEL-ISIN', 'SENTINEL-CUSIP', 'SENTINEL-SEDOL', 'SENTINEL-INSTITUTION-SECURITY', 'SENTINEL-INSTITUTION-ID',
        'SENTINEL-PROXY-SECURITY', 'SENTINEL-FIGI', 'SENTINEL-CFI', 'SENTINEL-MIC', 'SENTINEL-SECTOR', 'SENTINEL-INDUSTRY',
        'SENTINEL-SECURITY-SUBTYPE', 'SENTINEL-TAX-LOT', 'SENTINEL-CANCEL-TRANSACTION',
    ];

    /** The display_message every error answer carries: exactly 300 characters of Plaid's own text. */
    public static function display(): string
    {
        return mb_substr(str_repeat(self::DISPLAY, 12), 0, 300);
    }

    /**
     * kind: unavailable | no_accounts | link | keys | temporary | not_ready
     * state / reason: what the link's `investments` object shows after the holdings request failed
     * sentence: [the sentence of the holdings part, the sentence of the transactions part] (null: none)
     * outcome / code: the check row afterwards for a failure that ends the check (a link error's message is the link's own sentence)
     * memo: the memo row's kind, or null for none
     * hours: how long the memo holds, from the claim plus one second
     * offered: whether the consent action is offered afterwards
     * proceeds: whether a failed holdings request still reads the transactions
     * timeout: the stand-in client's timeout in seconds (a stalled connection)
     *
     * @return array<string, array>
     */
    public static function table(): array
    {
        $plaid = fn (string $type, string $code, int $status = 400) => [
            'mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => self::display(),
        ];
        $row = fn (array $behaviour, string $kind, string $state, ?string $reason, array $sentence, ?string $outcome, ?string $code, ?string $memo, int $hours = 0, bool $offered = false, bool $proceeds = false, ?float $timeout = null) => [
            'behaviour' => $behaviour, 'kind' => $kind, 'state' => $state, 'reason' => $reason, 'sentence' => $sentence,
            'outcome' => $outcome, 'code' => $code, 'memo' => $memo, 'hours' => $hours, 'offered' => $offered, 'proceeds' => $proceeds,
        ] + ($timeout === null ? [] : ['timeout' => $timeout]);
        $same = fn (?string $sentence) => [$sentence, $sentence];

        return [
            'plan INVALID_PRODUCT'                => $row($plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'unavailable', 'unavailable', 'plan', $same(self::PLAN), 'unavailable', 'INVALID_PRODUCT', 'plan', 24),
            'plan PRODUCT_NOT_ENABLED'            => $row($plaid('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'), 'unavailable', 'unavailable', 'plan', $same(self::PLAN), 'unavailable', 'PRODUCT_NOT_ENABLED', 'plan', 24),
            'consent ADDITIONAL_CONSENT_REQUIRED' => $row($plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), 'unavailable', 'not_consented', null, $same(self::CONSENT), 'unavailable', 'ADDITIONAL_CONSENT_REQUIRED', 'consent', 24, true),
            'institution PRODUCTS_NOT_SUPPORTED'  => $row($plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'unavailable', 'unavailable', 'institution', $same(self::INSTITUTION), 'unavailable', 'PRODUCTS_NOT_SUPPORTED', 'institution', 168),
            'no accounts NO_INVESTMENT_ACCOUNTS'  => $row($plaid('ITEM_ERROR', 'NO_INVESTMENT_ACCOUNTS'), 'no_accounts', 'current', null, $same(null), 'no_accounts', null, null),
            'link ITEM_LOGIN_REQUIRED'            => $row($plaid('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'ITEM_LOGIN_REQUIRED', null),
            'link INVALID_ACCESS_TOKEN'           => $row($plaid('INVALID_INPUT', 'INVALID_ACCESS_TOKEN'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'INVALID_ACCESS_TOKEN', null),
            'link ITEM_NOT_FOUND'                 => $row($plaid('INVALID_INPUT', 'ITEM_NOT_FOUND'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'ITEM_NOT_FOUND', null),
            'keys INVALID_API_KEYS'               => $row($plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'keys', 'failed', null, array_values(self::KEYS), 'failed', 'INVALID_API_KEYS', null),
            'keys UNAUTHORIZED_ENVIRONMENT'       => $row($plaid('INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400), 'keys', 'failed', null, array_values(self::KEYS), 'failed', 'UNAUTHORIZED_ENVIRONMENT', null),
            'not ready PRODUCT_NOT_READY'         => $row($plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), 'not_ready', 'not_ready', null, $same(self::NOT_READY), 'not_ready', 'PRODUCT_NOT_READY', null, 0, false, true),
            'INSTITUTION_NOT_RESPONDING'          => $row($plaid('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'), 'temporary', 'failed', null, array_values(self::INSTITUTION_DOWN), 'failed', 'INSTITUTION_NOT_RESPONDING', null, 0, false, true),
            'API 500 INTERNAL_SERVER_ERROR'       => $row($plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500), 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'INTERNAL_SERVER_ERROR', null, 0, false, true),
            'API PLANNED_MAINTENANCE'             => $row($plaid('API_ERROR', 'PLANNED_MAINTENANCE', 503), 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'PLANNED_MAINTENANCE', null, 0, false, true),
            'INVALID_ACCOUNT_ID'                  => $row($plaid('INVALID_INPUT', 'INVALID_ACCOUNT_ID'), 'temporary', 'failed', null, array_values(self::PLAIN), 'failed', 'INVALID_ACCOUNT_ID', null, 0, false, true),
            'rate limited INVESTMENTS_LIMIT'      => $row(['mode' => 'rate_limited', 'error_code' => 'INVESTMENTS_LIMIT'], 'temporary', 'failed', null, array_values(self::RATE), 'failed', 'INVESTMENTS_LIMIT', null, 0, false, true),
            'rate limited HOLDINGS_GET_LIMIT'     => $row(['mode' => 'rate_limited', 'error_code' => 'INVESTMENTS_HOLDINGS_GET_LIMIT'], 'temporary', 'failed', null, array_values(self::RATE), 'failed', 'INVESTMENTS_HOLDINGS_GET_LIMIT', null, 0, false, true),
            'HTML 502'                            => $row(['mode' => 'html_502'], 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'server', null, 0, false, true),
            'a stalled connection'                => $row(['mode' => 'sleep_past_timeout', 'seconds' => 3], 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'network', null, 0, false, true, 0.5),
            'a refused port'                      => ['behaviour' => null] + $row([], 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'network', null, 0, false, true),
            'a 200 answer of {}'                  => $row(['mode' => 'ok_json'], 'temporary', 'failed', null, array_values(self::PLAIN), 'failed', 'server', null, 0, false, true),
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

    /**
     * Totals the transactions answer must refuse as malformed (C2): the
     * literal JSON value the stand-in puts in `total_investment_transactions`.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function malformedTotals(): array
    {
        return [
            'a negative total'        => [-1],
            'a total above the bound' => [1000001],
            'a string total'          => ['12'],
            'a fractional total'      => [1.5],
        ];
    }
}
