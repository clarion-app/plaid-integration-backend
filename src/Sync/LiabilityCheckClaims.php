<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * The claim step of a liability request. Only the bound the screen and the
 * claim share lives here for now: a request counts as in progress for the
 * client's two timeouts plus a margin, so the busy gate and the "checking"
 * state cannot disagree.
 */
class LiabilityCheckClaims
{
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.liabilities_http_timeout_seconds', 30)
            + (int) config('plaid-integration.liabilities_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }
}
