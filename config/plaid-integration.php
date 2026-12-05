<?php

/*
 * Plaid transactions (spec 137). Plaid keys are NOT configured here: each user
 * enters their own in the settings screen (research R1).
 */
return [
    // A link is due for a scheduled download when its last success is older
    // than this (research R2).
    'sync_interval_hours' => (int) env('PLAID_SYNC_INTERVAL_HOURS', 1),

    // /transactions/sync `count` per page (Plaid's maximum is 500).
    'page_size' => (int) env('PLAID_PAGE_SIZE', 500),

    // Link token country codes.
    'country_codes' => ['US'],

    // SyncPlaidItemJob timeout, seconds. lock_seconds must exceed it (R5);
    // the service provider refuses to boot otherwise.
    'job_timeout' => (int) env('PLAID_JOB_TIMEOUT', 900),
    'lock_seconds' => (int) env('PLAID_LOCK_SECONDS', 1200),

    // Minutes to wait before each retry after a transient failure (R5).
    'retry_ladder_minutes' => [1, 5, 15, 60],

    // Minutes between readiness polls after linking, about 10 in total (R2).
    'readiness_poll_minutes' => [1, 1, 2, 2, 2, 2],

    // Expiry of the every-minute sweep's withoutOverlapping mutex
    // (MISTAKES L-3: never the 24-hour default).
    'sweep_mutex_minutes' => 5,

    // After this long, a removal whose revoke Plaid never confirmed finishes
    // anyway with revoke_unconfirmed = true (FR-025).
    'revoke_give_up_hours' => 24,

    // Plaid HTTP timeouts, seconds, for the client PlaidClientFactory builds
    // (a GuzzleHttp\Client bound in the container keeps its own).
    'http_timeout_seconds' => 30,
    'http_connect_timeout_seconds' => 10,

    // Minutes between starts of the one-time transaction detail re-download
    // of earlier links: at most one link is started per window.
    'detail_backfill_spacing_minutes' => (int) env('PLAID_DETAIL_BACKFILL_SPACING_MINUTES', 10),

    // Queue the package's jobs run on.
    'queue' => env('PLAID_QUEUE', 'default'),
];
