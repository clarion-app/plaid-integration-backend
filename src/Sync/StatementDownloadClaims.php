<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * The time bound of a statement download. The single definition the claim and
 * the screen both read.
 */
final class StatementDownloadClaims
{
    /** Seconds added to the download and connect timeouts. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    /** How long a download that has not finished still counts as running. */
    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.statements_download_timeout_seconds', 90)
            + (int) config('plaid-integration.statements_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }
}
