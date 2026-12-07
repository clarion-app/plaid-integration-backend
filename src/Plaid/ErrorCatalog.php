<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * What a failed download means for the link, keyed by PlaidError::$errorCode
 * (research R5, R6; plan D6, D13). The user sees text from this fixed table
 * only, never Plaid's error_message or the transport's text.
 *
 * - OUTCOME_RETRY: transient. The link becomes `failed` and the next attempt
 *   follows retry_ladder_minutes (T054).
 * - OUTCOME_ATTENTION: an item error. The link becomes `needs_attention` with
 *   the code as attention_reason; nothing is retried until it is repaired.
 * - OUTCOME_UNAVAILABLE: the institution offers no transactions. The link
 *   becomes `needs_attention`/`transactions_unavailable`; only removal helps.
 * - OUTCOME_DISCONNECT: the access token no longer works. The link becomes
 *   `disconnected`.
 */
final class ErrorCatalog
{
    public const OUTCOME_RETRY = 'retry';
    public const OUTCOME_ATTENTION = 'attention';
    public const OUTCOME_UNAVAILABLE = 'unavailable';
    public const OUTCOME_DISCONNECT = 'disconnect';

    /** attention_reason for OUTCOME_UNAVAILABLE (data-model.md). */
    public const REASON_TRANSACTIONS_UNAVAILABLE = 'transactions_unavailable';

    /** The computed overlay for an expired consent (shown, never stored). */
    public const REASON_CONSENT_EXPIRED = 'consent_expired';

    public const CONSENT_EXPIRED_MESSAGE = 'Your permission to share this institution\'s data has expired. Use Repair to renew it.';

    public const COUNTRY_UNSUPPORTED_MESSAGE = 'This installation\'s Plaid country setting includes a country Plaid does not support. The administrator needs to correct it before new institutions can be linked.';

    public const COUNTRY_NOT_ENABLED_MESSAGE = 'Your Plaid account is not enabled for one of the countries this installation offers. Enable the country in the Plaid dashboard, or ask the administrator to remove it from the country setting.';

    public const COUNTRY_OR_PRODUCT_MESSAGE = 'One of this installation\'s countries or products could not be used with your Plaid account. Check what is enabled in the Plaid dashboard, or ask the administrator to review the country setting.';

    public const TRANSACTIONS_UNAVAILABLE_MESSAGE = 'This institution does not provide transaction history through Plaid.';

    /** Item errors that need the user (R5): code => plain sentence. */
    private const ATTENTION = [
        'ITEM_LOGIN_REQUIRED'     => 'Your institution needs you to sign in again. Use Repair to reconnect this link.',
        'PENDING_DISCONNECT'      => 'Your institution is about to stop sharing data with Clarion. Use Repair to keep this link working.',
        'PENDING_EXPIRATION'      => 'Your permission to share this institution\'s data is about to expire. Use Repair to renew it.',
        'INVALID_CREDENTIALS'     => 'Your institution did not accept the saved sign-in details. Use Repair to sign in again.',
        'ITEM_LOCKED'             => 'Your institution has locked this account after too many sign-in attempts. Unlock it with your institution, then use Repair.',
        'USER_SETUP_REQUIRED'     => 'Your institution needs you to finish setting up your account on its website before Clarion can download. Then use Repair.',
        'PASSWORD_RESET_REQUIRED' => 'Your institution needs you to reset your password. Reset it with your institution, then use Repair.',
        'NO_ACCOUNTS'             => 'This link no longer shares any accounts with Clarion. Use Repair to choose the accounts to share.',
        'ACCESS_NOT_GRANTED'      => 'You did not grant Clarion access to the data it needs from this institution. Use Repair to grant it.',
    ];

    private const UNAVAILABLE = ['PRODUCTS_NOT_SUPPORTED', 'PRODUCT_NOT_ENABLED'];

    private const DISCONNECT = ['INVALID_ACCESS_TOKEN', 'ITEM_NOT_FOUND'];

    public const DISCONNECTED_MESSAGE = 'Plaid no longer accepts this link. Remove it and link the institution again.';

    /** Transient failures: code => plain sentence. */
    private const RETRY_MESSAGES = [
        PlaidError::CODE_NETWORK      => 'Clarion could not reach Plaid. It will try again shortly.',
        PlaidError::CODE_SERVER       => 'Plaid had a temporary problem. Clarion will try again shortly.',
        PlaidError::CODE_RATE_LIMITED => 'Plaid asked Clarion to slow down. Clarion will try again shortly.',
        'TRANSACTIONS_SYNC_LIMIT'     => 'Plaid asked Clarion to slow down. Clarion will try again shortly.',
        'RATE_LIMIT_EXCEEDED'         => 'Plaid asked Clarion to slow down. Clarion will try again shortly.',
        'INSTITUTION_DOWN'            => 'Your institution is not responding right now. Clarion will try again shortly.',
        'INSTITUTION_NOT_RESPONDING'  => 'Your institution is not responding right now. Clarion will try again shortly.',
        'INSTITUTION_NOT_AVAILABLE'   => 'Your institution is not available right now. Clarion will try again shortly.',
        'INTERNAL_SERVER_ERROR'       => 'Plaid had a temporary problem. Clarion will try again shortly.',
    ];

    private const FALLBACK_MESSAGE = 'Clarion could not download from Plaid. It will try again later.';

    /**
     * The sentence shown ahead of a failed download's message while Plaid
     * reports the institution as having problems. Built on read, never stored.
     */
    public static function outageMessage(string $institutionName, ?string $message): string
    {
        return 'Plaid reports that '.$institutionName.' is having problems right now. '.($message ?? '');
    }

    /**
     * A link-token refusal that names the country_codes field. Never true for
     * the default countries, so an unchanged installation classifies exactly
     * as before.
     *
     * @param list<string> $tokenCountries
     */
    public static function isCountryRefusal(PlaidError $error, array $tokenCountries): bool
    {
        return $tokenCountries !== PlaidCountries::DEFAULT
            && in_array('country_codes', $error->namedFields, true);
    }

    public static function isLanguageRefusal(PlaidError $error): bool
    {
        return in_array('language', $error->namedFields, true);
    }

    /**
     * A refusal of a token with non-default countries that names no field but
     * is of the kind a country or product refusal has.
     *
     * @param list<string> $tokenCountries
     */
    public static function isUnnamedCountryOrProductRefusal(PlaidError $error, array $tokenCountries): bool
    {
        return $tokenCountries !== PlaidCountries::DEFAULT
            && $error->namedFields === []
            && (in_array($error->errorCode, ['INVALID_FIELD', 'INVALID_PRODUCT'], true)
                || $error->errorType === 'INVALID_REQUEST');
    }

    /** @return string one of the OUTCOME_* constants */
    public static function outcome(PlaidError $error): string
    {
        $code = $error->errorCode;

        return match (true) {
            array_key_exists($code, self::ATTENTION) => self::OUTCOME_ATTENTION,
            in_array($code, self::UNAVAILABLE, true) => self::OUTCOME_UNAVAILABLE,
            in_array($code, self::DISCONNECT, true)  => self::OUTCOME_DISCONNECT,
            default                                  => self::OUTCOME_RETRY,
        };
    }

    /**
     * The attention_reason stored for a needs_attention outcome: the Plaid
     * code, or transactions_unavailable. Null for the other outcomes.
     */
    public static function attentionReason(PlaidError $error): ?string
    {
        return match (self::outcome($error)) {
            self::OUTCOME_ATTENTION   => $error->errorCode,
            self::OUTCOME_UNAVAILABLE => self::REASON_TRANSACTIONS_UNAVAILABLE,
            default                   => null,
        };
    }

    /** A plain sentence for the user, at most 255 characters, from this table only. */
    public static function message(PlaidError $error): string
    {
        $code = $error->errorCode;

        return match (self::outcome($error)) {
            self::OUTCOME_ATTENTION   => self::ATTENTION[$code],
            self::OUTCOME_UNAVAILABLE => self::TRANSACTIONS_UNAVAILABLE_MESSAGE,
            self::OUTCOME_DISCONNECT  => self::DISCONNECTED_MESSAGE,
            default                   => self::RETRY_MESSAGES[$code] ?? self::FALLBACK_MESSAGE,
        };
    }

    /**
     * Minutes until retry number $failures (1-based), or null once
     * retry_ladder_minutes is used up (then the interval-based run applies).
     */
    public static function retryDelayMinutes(int $failures): ?int
    {
        $ladder = array_values((array) config('plaid-integration.retry_ladder_minutes', []));
        $index = $failures - 1;

        return $index >= 0 && array_key_exists($index, $ladder) ? (int) $ladder[$index] : null;
    }
}
