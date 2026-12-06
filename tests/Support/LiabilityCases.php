<?php

namespace Tests\Support;

/**
 * What each Plaid failure answer must show for a liability request (research
 * R7; contracts/api.md section LiabilityStatus). The cases the failure-path
 * and secrets tests drive through the real Guzzle client against the stand-in.
 * The sentences are written out here, not read from OnDemandCatalog or
 * LiabilityStatus, so a changed sentence turns a test red.
 *
 * Every error answer carries a 300-character display_message and the
 * stand-in's default error_message, which echoes the request's own access
 * token and secret: anything that kept Plaid's text would leak them.
 */
final class LiabilityCases
{
    public const DISPLAY = 'DISPLAY-MESSAGE-OF-PLAID-144 ';

    public const PLAN = 'Your Plaid account does not include liability details. Ask Plaid to enable it.';
    public const INSTITUTION = 'This institution does not offer liability details.';
    public const CONSENT = 'This link has not granted liability details. Use Add liability details to grant them.';
    public const KEYS = 'Plaid did not accept your Plaid keys, so liability details could not be updated. Check your keys in Plaid settings.';
    public const RATE = 'Plaid asked Clarion to slow down, so liability details could not be updated. Clarion will try again later.';
    public const INSTITUTION_DOWN = 'Your institution did not respond, so liability details could not be updated. Clarion will try again later.';
    public const UNREACHABLE = 'Clarion could not reach Plaid, so liability details could not be updated. Clarion will try again later.';
    public const PLAIN = 'Liability details could not be updated. Clarion will try again later.';
    public const PAUSED_LINK = 'Liability details are not updated while this link cannot download. They will be checked again after it is repaired.';

    /** The display_message every error answer carries: exactly 300 characters of Plaid's own text. */
    public static function display(): string
    {
        return mb_substr(str_repeat(self::DISPLAY, 12), 0, 300);
    }

    /**
     * kind: unavailable | no_accounts | link | keys | temporary
     * state / reason / message: what the link's `liabilities` object shows afterwards
     * outcome / code: the check row afterwards (a link error's message is the link's own sentence)
     * memo: the memo row's kind, or null for none
     * hours: how long the memo holds, from the claim plus one second
     * offered: whether the consent action is offered afterwards
     * timeout: the stand-in client's timeout in seconds (a stalled connection)
     *
     * @return array<string, array>
     */
    public static function table(): array
    {
        $plaid = fn (string $type, string $code, int $status = 400) => [
            'mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code, 'display_message' => self::display(),
        ];
        $row = fn (array $behaviour, string $kind, string $state, ?string $reason, ?string $message, string $outcome, ?string $code, ?string $memo, int $hours = 0, bool $offered = false, ?float $timeout = null) => [
            'behaviour' => $behaviour, 'kind' => $kind, 'state' => $state, 'reason' => $reason, 'message' => $message,
            'outcome' => $outcome, 'code' => $code, 'memo' => $memo, 'hours' => $hours, 'offered' => $offered,
        ] + ($timeout === null ? [] : ['timeout' => $timeout]);

        return [
            'plan INVALID_PRODUCT'               => $row($plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'unavailable', 'unavailable', 'plan', self::PLAN, 'unavailable', 'INVALID_PRODUCT', 'plan', 24),
            'plan PRODUCT_NOT_ENABLED'           => $row($plaid('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'), 'unavailable', 'unavailable', 'plan', self::PLAN, 'unavailable', 'PRODUCT_NOT_ENABLED', 'plan', 24),
            'consent ADDITIONAL_CONSENT_REQUIRED' => $row($plaid('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED'), 'unavailable', 'not_consented', null, self::CONSENT, 'unavailable', 'ADDITIONAL_CONSENT_REQUIRED', 'consent', 24, true),
            'institution PRODUCTS_NOT_SUPPORTED' => $row($plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'unavailable', 'unavailable', 'institution', self::INSTITUTION, 'unavailable', 'PRODUCTS_NOT_SUPPORTED', 'institution', 168),
            'no accounts NO_LIABILITY_ACCOUNTS'  => $row($plaid('ITEM_ERROR', 'NO_LIABILITY_ACCOUNTS'), 'no_accounts', 'current', null, null, 'no_accounts', null, null),
            'link ITEM_LOGIN_REQUIRED'           => $row($plaid('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'), 'link', 'paused', null, self::PAUSED_LINK, 'link_error', 'ITEM_LOGIN_REQUIRED', null),
            'link INVALID_ACCESS_TOKEN'          => $row($plaid('INVALID_INPUT', 'INVALID_ACCESS_TOKEN'), 'link', 'paused', null, self::PAUSED_LINK, 'link_error', 'INVALID_ACCESS_TOKEN', null),
            'keys INVALID_API_KEYS'              => $row($plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'keys', 'failed', null, self::KEYS, 'failed', 'INVALID_API_KEYS', null),
            'not ready PRODUCT_NOT_READY'        => $row($plaid('ITEM_ERROR', 'PRODUCT_NOT_READY'), 'temporary', 'failed', null, self::PLAIN, 'failed', 'PRODUCT_NOT_READY', null),
            'INSTITUTION_NOT_RESPONDING'         => $row($plaid('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'), 'temporary', 'failed', null, self::INSTITUTION_DOWN, 'failed', 'INSTITUTION_NOT_RESPONDING', null),
            'rate limited'                       => $row(['mode' => 'rate_limited'], 'temporary', 'failed', null, self::RATE, 'failed', 'TRANSACTIONS_SYNC_LIMIT', null),
            'HTML 502'                           => $row(['mode' => 'html_502'], 'temporary', 'failed', null, self::UNREACHABLE, 'failed', 'server', null),
            'a stalled connection'               => $row(['mode' => 'sleep_past_timeout', 'seconds' => 3], 'temporary', 'failed', null, self::UNREACHABLE, 'failed', 'network', null, 0, false, 0.5),
            'a refused port'                     => ['behaviour' => null] + $row([], 'temporary', 'failed', null, self::UNREACHABLE, 'failed', 'network', null),
            'a 200 answer of {}'                 => $row(['mode' => 'ok_json'], 'temporary', 'failed', null, self::PLAIN, 'failed', 'server', null),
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
