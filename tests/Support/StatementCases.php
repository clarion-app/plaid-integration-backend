<?php

namespace Tests\Support;

/**
 * What each Plaid failure answer must show for a statements check, per part
 * (the list request, the refresh request and a document download). The cases
 * the failure-path, secrets and length tests drive through the real Guzzle
 * client against the stand-in. The sentences are written out here, not read
 * from OnDemandCatalog or StatementStatus, so a changed sentence turns a test
 * red.
 *
 * Every error answer carries a 300-character display_message and the
 * stand-in's default error_message, which echoes the request's own access
 * token and secret: anything that kept Plaid's text would leak them.
 */
final class StatementCases
{
    public const DISPLAY = 'DISPLAY-MESSAGE-OF-PLAID-146 ';

    public const PLAN = 'Your Plaid account does not include statements. Ask Plaid to enable it.';
    public const INSTITUTION = 'This institution does not offer statements through Plaid.';
    public const CONSENT = 'This link has not granted statements. Use Add statements to grant them.';
    public const NOT_READY = "Plaid is still collecting this link's statements. Clarion will check again later.";
    public const PAUSED_LINK = 'Statements are not updated while this link cannot download. They will be checked again after it is repaired.';

    public const KEYS = [
        'list'     => 'Plaid did not accept your Plaid keys, so statements could not be updated. Check your keys in Plaid settings.',
        'download' => 'Plaid did not accept your Plaid keys, so a statement could not be downloaded. Check your keys in Plaid settings.',
    ];
    public const RATE = [
        'list'     => 'Plaid asked Clarion to slow down, so statements could not be updated. Clarion will try again later.',
        'download' => 'Plaid asked Clarion to slow down, so a statement could not be downloaded yet. Clarion will try again later.',
    ];
    public const INSTITUTION_DOWN = [
        'list'     => 'Your institution did not respond, so statements could not be updated. Clarion will try again later.',
        'download' => 'Your institution did not respond, so a statement could not be downloaded yet. Clarion will try again later.',
    ];
    public const UNREACHABLE = [
        'list'     => 'Clarion could not reach Plaid, so statements could not be updated. Clarion will try again later.',
        'download' => 'Clarion could not reach Plaid, so a statement could not be downloaded yet. Clarion will try again later.',
    ];
    public const PLAIN = [
        'list'     => 'Statements could not be updated. Clarion will try again later.',
        'download' => 'This statement will be downloaded again later.',
    ];

    public const TOO_LARGE = 'This statement could not be stored because it is too large.';
    public const NOT_PDF = 'This statement could not be stored because it is not a statement document.';
    public const WAITING = 'This statement is waiting to be downloaded.';
    public const ELSEWHERE_STORED = 'This statement is kept on the node where this link was made.';
    public const ELSEWHERE_WAITING = 'This statement has not been downloaded yet on the node where this link was made.';
    public const REMOVED_NOT_STORED = 'This statement was not downloaded and is no longer updated because the link was removed.';

    /** Values of Plaid's own success body that are never stored, served, broadcast or bridged (FR-032). */
    public const NEVER_KEPT_VALUES = [
        'SENTINEL-FULL-NUMBER-123456789012', 'SENTINEL-STATEMENT-INSTITUTION-NAME',
    ];

    /** The display_message every error answer carries: exactly 300 characters of Plaid's own text. */
    public static function display(): string
    {
        return mb_substr(str_repeat(self::DISPLAY, 12), 0, 300);
    }

    /**
     * kind: unavailable | link | keys | temporary | not_ready (research R8)
     * state / reason: what the link's `statements` object shows after a failed list
     * sentence: [the list part's, the download part's] (null: none; the refresh part has none on the link)
     * outcome / code: the check row afterwards for a list failure that ends the check
     * memo: the memo row's kind after a list failure, or null for none
     * hours: how long the memo holds, from the claim plus one second
     * download: what the download row shows after a download failure (outcome, memo kind)
     * timeout: the stand-in client's timeout in seconds (a stalled connection)
     *
     * @return array<string, array>
     */
    public static function table(): array
    {
        $plaid = fn (string $type, string $code, int $status = 400) => [
            'mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => self::display(),
        ];
        $row = fn (array $behaviour, string $kind, string $state, ?string $reason, array $sentence, ?string $outcome, ?string $code, ?string $memo, int $hours = 0, bool $offered = false, ?float $timeout = null) => [
            'behaviour' => $behaviour, 'kind' => $kind, 'state' => $state, 'reason' => $reason, 'sentence' => $sentence,
            'outcome' => $outcome, 'code' => $code, 'memo' => $memo, 'hours' => $hours, 'offered' => $offered,
        ] + ($timeout === null ? [] : ['timeout' => $timeout]);
        $same = fn (?string $sentence) => [$sentence, $sentence];

        return [
            'plan INVALID_PRODUCT'                => $row($plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'unavailable', 'unavailable', 'plan', $same(self::PLAN), 'unavailable', 'INVALID_PRODUCT', 'plan', 24),
            'plan PRODUCT_NOT_ENABLED'            => $row($plaid('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'), 'unavailable', 'unavailable', 'plan', $same(self::PLAN), 'unavailable', 'PRODUCT_NOT_ENABLED', 'plan', 24),
            'consent ADDITIONAL_CONSENT_REQUIRED' => $row($plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), 'unavailable', 'not_consented', null, $same(self::CONSENT), 'unavailable', 'ADDITIONAL_CONSENT_REQUIRED', 'consent', 24, true),
            'institution PRODUCTS_NOT_SUPPORTED'  => $row($plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'unavailable', 'unavailable', 'institution', $same(self::INSTITUTION), 'unavailable', 'PRODUCTS_NOT_SUPPORTED', 'institution', 168),
            'link ITEM_LOGIN_REQUIRED'            => $row($plaid('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'ITEM_LOGIN_REQUIRED', null),
            'link INVALID_ACCESS_TOKEN'           => $row($plaid('INVALID_INPUT', 'INVALID_ACCESS_TOKEN'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'INVALID_ACCESS_TOKEN', null),
            'link ITEM_NOT_FOUND'                 => $row($plaid('INVALID_INPUT', 'ITEM_NOT_FOUND'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'ITEM_NOT_FOUND', null),
            'link PENDING_DISCONNECT'             => $row($plaid('ITEM_ERROR', 'PENDING_DISCONNECT'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'PENDING_DISCONNECT', null),
            'link PENDING_EXPIRATION'             => $row($plaid('ITEM_ERROR', 'PENDING_EXPIRATION'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'PENDING_EXPIRATION', null),
            'link INVALID_CREDENTIALS'            => $row($plaid('ITEM_ERROR', 'INVALID_CREDENTIALS'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'INVALID_CREDENTIALS', null),
            'link ITEM_LOCKED'                    => $row($plaid('ITEM_ERROR', 'ITEM_LOCKED'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'ITEM_LOCKED', null),
            'link USER_SETUP_REQUIRED'            => $row($plaid('ITEM_ERROR', 'USER_SETUP_REQUIRED'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'USER_SETUP_REQUIRED', null),
            'link PASSWORD_RESET_REQUIRED'        => $row($plaid('ITEM_ERROR', 'PASSWORD_RESET_REQUIRED'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'PASSWORD_RESET_REQUIRED', null),
            'link NO_ACCOUNTS'                    => $row($plaid('ITEM_ERROR', 'NO_ACCOUNTS'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'NO_ACCOUNTS', null),
            'link ACCESS_NOT_GRANTED'             => $row($plaid('ITEM_ERROR', 'ACCESS_NOT_GRANTED'), 'link', 'paused', null, $same(self::PAUSED_LINK), 'link_error', 'ACCESS_NOT_GRANTED', null),
            'keys INVALID_API_KEYS'               => $row($plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'keys', 'failed', null, array_values(self::KEYS), 'failed', 'INVALID_API_KEYS', null),
            'keys UNAUTHORIZED_ENVIRONMENT'       => $row($plaid('INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400), 'keys', 'failed', null, array_values(self::KEYS), 'failed', 'UNAUTHORIZED_ENVIRONMENT', null),
            'not ready PRODUCT_NOT_READY'         => $row($plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), 'not_ready', 'not_ready', null, $same(self::NOT_READY), 'not_ready', 'PRODUCT_NOT_READY', null),
            'INSTITUTION_NOT_RESPONDING'          => $row($plaid('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'), 'temporary', 'failed', null, array_values(self::INSTITUTION_DOWN), 'failed', 'INSTITUTION_NOT_RESPONDING', null),
            'API 500 INTERNAL_SERVER_ERROR'       => $row($plaid('API_ERROR', 'INTERNAL_SERVER_ERROR', 500), 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'INTERNAL_SERVER_ERROR', null),
            'API PLANNED_MAINTENANCE'             => $row($plaid('API_ERROR', 'PLANNED_MAINTENANCE', 503), 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'PLANNED_MAINTENANCE', null),
            'INVALID_STATEMENT_ID'                => $row($plaid('INVALID_INPUT', 'INVALID_FIELD'), 'temporary', 'failed', null, array_values(self::PLAIN), 'failed', 'INVALID_FIELD', null),
            'an unknown code SOMETHING_NEW'       => $row($plaid('ITEM_ERROR', 'SOMETHING_NEW'), 'temporary', 'failed', null, array_values(self::PLAIN), 'failed', 'SOMETHING_NEW', null),
            'rate limited'                        => $row(['mode' => 'rate_limited', 'error_code' => 'STATEMENTS_LIMIT'], 'temporary', 'failed', null, array_values(self::RATE), 'failed', 'STATEMENTS_LIMIT', null),
            'HTML 502'                            => $row(['mode' => 'html_502'], 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'server', null),
            'a stalled connection'                => $row(['mode' => 'sleep_past_timeout', 'seconds' => 3], 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'network', null, 0, false, 0.5),
            'a refused port'                      => ['behaviour' => null] + $row([], 'temporary', 'failed', null, array_values(self::UNREACHABLE), 'failed', 'network', null),
            'a 200 answer of {}'                  => $row(['mode' => 'ok_json'], 'temporary', 'failed', null, array_values(self::PLAIN), 'failed', 'server', null),
        ];
    }

    /**
     * What a refresh request's failure leaves in `refresh_outcome`. The
     * refresh part has no consent rule: an ADDITIONAL_CONSENT_REQUIRED answer
     * is an ordinary failed refresh. A refusal of the plan or the institution
     * holds the refresh off; a link answer ends the check as a link error. A
     * 200 answer of any body is a successful refresh: only its status counts.
     */
    public static function refreshOutcome(array $case): string
    {
        return match (true) {
            ($case['behaviour']['mode'] ?? '') === 'ok_json'                 => 'ok',
            $case['memo'] === 'consent'                                      => 'failed',
            $case['kind'] === 'unavailable'                                  => 'unavailable',
            $case['kind'] === 'link'                                         => 'link_error',
            default                                                          => 'failed',
        };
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
