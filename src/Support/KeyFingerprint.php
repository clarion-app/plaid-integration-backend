<?php

namespace ClarionApp\PlaidIntegration\Support;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;

/**
 * Identifies the Plaid client an access token belongs to (research R1):
 * sha256(environment . ':' . client_id). The secret is not part of it, so
 * rotating only the secret keeps every link working.
 */
final class KeyFingerprint
{
    public static function of(string $environment, string $clientId): string
    {
        return hash('sha256', $environment.':'.$clientId);
    }

    public static function forCredential(PlaidCredential $credential): string
    {
        return self::of((string) $credential->environment, (string) $credential->client_id);
    }
}
