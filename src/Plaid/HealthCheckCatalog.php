<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * The sentences an owner sees when a health call fails. Each is fixed text:
 * nothing of Plaid's error (code, message, display message) is ever copied
 * into it, so no secret or echoed request can reach a row.
 */
final class HealthCheckCatalog
{
    public const NETWORK = 'Clarion could not reach Plaid to check this connection. It will check again later.';
    public const SERVER = 'Plaid had a temporary problem when Clarion checked this connection. It will check again later.';
    public const RATE_LIMITED = 'Plaid asked Clarion to slow down while checking this connection. It will check again later.';
    public const OTHER = 'Clarion could not check this connection with Plaid. It will check again later.';

    /** Codes that mean Plaid refused the owner's keys, not the link. */
    private const KEY_REJECTIONS = ['INVALID_API_KEYS', 'UNAUTHORIZED_ENVIRONMENT'];

    public static function message(PlaidError $error): string
    {
        $code = $error->errorCode;

        if ($code === PlaidError::CODE_NETWORK) {
            return self::NETWORK;
        }
        if ($code === PlaidError::CODE_SERVER || $code === 'INTERNAL_SERVER_ERROR') {
            return self::SERVER;
        }
        if ($code === PlaidError::CODE_RATE_LIMITED
            || str_contains($code, 'RATE_LIMIT')
            || str_starts_with((string) $error->errorType, 'RATE_LIMIT')) {
            return self::RATE_LIMITED;
        }

        return self::OTHER;
    }

    public static function isKeyRejection(PlaidError $error): bool
    {
        return in_array($error->errorCode, self::KEY_REJECTIONS, true);
    }
}
