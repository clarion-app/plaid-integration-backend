<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * What a failed download means for the link, keyed by PlaidError::$errorCode
 * (research R5, R6; plan D6). The user sees text from this fixed table only,
 * never Plaid's error_message or the transport's text.
 *
 * US2 scope (T054): every code is transient: the link becomes `failed` and
 * the next attempt follows retry_ladder_minutes. The item-error rows
 * (needs_attention, disconnected, transactions_unavailable) arrive in T070.
 */
final class ErrorCatalog
{
    public const OUTCOME_RETRY = 'retry';

    private const MESSAGES = [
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

    /** @return string one of the OUTCOME_* constants */
    public static function outcome(PlaidError $error): string
    {
        return self::OUTCOME_RETRY;
    }

    /** A plain sentence for the user, at most 255 characters, from this table only. */
    public static function message(PlaidError $error): string
    {
        return self::MESSAGES[$error->errorCode] ?? self::FALLBACK_MESSAGE;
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
