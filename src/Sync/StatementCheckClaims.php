<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * The time bounds of a statements check. The single definition the claim and
 * the screen both read, so a check the screen calls dead is one the claim may
 * take over.
 */
final class StatementCheckClaims
{
    /** Seconds past a check's last progress that are added to its two calls' timeouts. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    /**
     * How long a check that has not moved still counts as running: the list
     * and refresh timeouts, the connect timeout and a margin.
     */
    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.statements_list_timeout_seconds', 30)
            + (int) config('plaid-integration.statements_refresh_timeout_seconds', 30)
            + (int) config('plaid-integration.statements_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }
}
