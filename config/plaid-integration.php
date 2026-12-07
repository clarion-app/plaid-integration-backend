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

    // Countries offered on new links (read only by Plaid\PlaidCountries). A
    // comma list such as 'US,GB' or an array of two-letter codes; case and
    // spaces are ignored. Unset or empty means 'US'.
    'country_codes' => env('PLAID_COUNTRY_CODES', 'US'),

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

    // Connection health: hours between scheduled /item/get checks per link.
    'health_check_hours' => 12,

    // Hours between /institutions/get_by_id checks per user and institution.
    'institution_check_hours' => 24,

    // Minutes after a repair before the one follow-up check of that link.
    'repair_recheck_delay_minutes' => 2,

    // Most Plaid calls one plaid:check-health run makes.
    'health_calls_per_run' => 10,

    // Wall-time budget of one plaid:check-health run, checked before each call.
    'health_run_seconds' => 45,

    // Expiry of the health command's withoutOverlapping mutex, minutes.
    'health_mutex_minutes' => 10,

    // HTTP timeouts of the client the health checks build, seconds.
    'health_http_timeout_seconds' => 10,
    'health_http_connect_timeout_seconds' => 5,

    // Consent counts as expiring soon within this many days (inclusive).
    'consent_warning_days' => 7,

    // A link is stale when its last bank success is older than this many hours.
    'bank_stale_hours' => 48,

    // Oldest institution health, in hours, that still counts as current.
    'institution_health_fresh_hours' => 26,

    // Longest a just-repaired link shows "awaiting check", in hours.
    'consent_awaiting_check_hours' => 13,

    // Queue the package's jobs run on.
    'queue' => env('PLAID_QUEUE', 'default'),

    // Local logos (spec 141). Queue the logo fetch jobs run on.
    'logo_queue' => env('PLAID_LOGO_QUEUE', env('PLAID_QUEUE', 'default')),

    // Whole-fetch deadline and connect timeout of one logo download, seconds.
    'logo_fetch_seconds' => 10,
    'logo_connect_seconds' => 5,

    // Hard stop of one logo fetch job, seconds.
    'logo_job_timeout' => 30,

    // Largest accepted logo (bytes) and side (pixels), before and after re-encoding.
    'logo_max_bytes' => 262144,
    'logo_max_dimension' => 1024,

    // Redirects followed by hand per fetch.
    'logo_max_redirects' => 3,

    // Counted attempts per logo address, and hours between attempts.
    'logo_max_attempts' => 5,
    'logo_retry_hours' => 6,

    // Bytes of stored logos in total, and the part of it kept for institution logos.
    'logo_storage_bytes' => 209715200,
    'logo_institution_reserve_bytes' => 16777216,

    // Addresses discovered per plaid:tend-logos run, and days a refused address is remembered.
    'logo_discovery_batch' => 500,
    'logo_tombstone_days' => 90,

    // Expiry of the tend command's withoutOverlapping mutex, minutes.
    'logo_tend_mutex_minutes' => 5,

    // Fetch from the bank on demand (spec 142): minutes after Plaid accepts the
    // request at which the sweep checks for new transactions (1-5 entries, sum
    // at most 30), the margin added to the ladder before a fetch reads as over,
    // and the least minutes between two fetches of one link (at least the
    // ladder total plus the margin).
    'bank_fetch_check_minutes' => [1, 2, 3, 4, 5],
    'bank_fetch_margin_minutes' => 5,
    'bank_fetch_min_interval_minutes' => 30,
    'bank_fetch_http_timeout_seconds' => 10,
    'bank_fetch_http_connect_timeout_seconds' => 5,

    // Real-time balance: least minutes between two readings of one account, the
    // seconds a reading may stay in progress, and its HTTP timeouts.
    'balance_min_interval_minutes' => 5,
    'balance_progress_limit_seconds' => 120,
    'balance_http_timeout_seconds' => 60,
    'balance_http_connect_timeout_seconds' => 5,
    'balance_queue' => env('PLAID_BALANCE_QUEUE', env('PLAID_QUEUE', 'default')),

    // Hours an "unavailable" answer is remembered per link and action (never under 24).
    'on_demand_unavailable_hours' => 24,

    // Recurring transactions (spec 143): least minutes between two requests
    // for one link (never under 60), hours after which a link is asked again
    // whatever happened (1-24, not under the interval), hours an "unavailable"
    // answer is remembered (never under 24), most Plaid calls and seconds of
    // wall time per plaid:check-recurring run, the command's mutex expiry in
    // minutes, and the HTTP timeouts of the client the request builds.
    'recurring_min_interval_minutes' => 60,
    'recurring_daily_check_hours' => 24,
    'recurring_unavailable_hours' => 24,
    'recurring_calls_per_run' => 10,
    'recurring_run_seconds' => 45,
    'recurring_mutex_minutes' => 10,
    'recurring_http_timeout_seconds' => 30,
    'recurring_http_connect_timeout_seconds' => 10,

    // Liabilities (spec 144): hours after a success at which a link is asked
    // again (never under 24), least minutes between two requests (never under
    // 60), most requests in 24 hours (1-4), hours a "plan unavailable" or
    // "consent needed" answer is remembered (never under 24), days an
    // "institution unavailable" answer is remembered (never under 7), most
    // Plaid calls and seconds of wall time per plaid:check-liabilities run, the
    // command's mutex expiry in minutes, and the HTTP timeouts of its client.
    'liabilities_check_hours' => 24,
    'liabilities_min_interval_minutes' => 60,
    'liabilities_max_requests_per_day' => 4,
    'liabilities_plan_unavailable_hours' => 24,
    'liabilities_institution_unavailable_days' => 7,
    'liabilities_calls_per_run' => 10,
    'liabilities_run_seconds' => 45,
    'liabilities_mutex_minutes' => 10,
    'liabilities_http_timeout_seconds' => 30,
    'liabilities_http_connect_timeout_seconds' => 10,

    // The consent step: minutes after the start during which the owner's
    // return from Plaid is confirmed (1-240, a Link token lives four hours),
    // and seconds before a stalled confirmation can be claimed again (at least
    // the health timeouts plus 5).
    'consent_step_window_minutes' => 240,
    'consent_confirm_busy_seconds' => 30,

    // Whether a new link also asks Plaid for liability details as an optional
    // product. A PHP boolean; false leaves the consent step as the only way.
    'liabilities_on_new_links' => true,

    // Investments: hours after a success at which a link is asked
    // again (never under 24), least minutes between two requests (never under
    // 60), most requests in 24 hours (1-4), hours a "plan unavailable" or
    // "consent needed" answer is remembered (never under 24), days an
    // "institution unavailable" answer is remembered (never under 7), how much
    // transaction history a first read asks for (1-24 months), the days a
    // later read starts before the last complete one (at least 7), the days
    // after the first complete read before history counts as settled, the days
    // between two full re-reads (never under 30), the transactions per page
    // (1-500), most pages per check, most Plaid calls and seconds of wall time
    // per plaid:check-investments run, the command's mutex expiry in minutes,
    // and the HTTP timeouts of its two calls.
    'investments_check_hours' => 24,
    'investments_min_interval_minutes' => 60,
    'investments_max_requests_per_day' => 4,
    'investments_plan_unavailable_hours' => 24,
    'investments_institution_unavailable_days' => 7,
    'investments_history_months' => 24,
    'investments_read_overlap_days' => 30,
    'investments_history_settle_days' => 7,
    'investments_full_read_days' => 30,
    'investments_page_size' => 500,
    'investments_pages_per_check' => 20,
    'investments_calls_per_run' => 30,
    'investments_run_seconds' => 240,
    'investments_mutex_minutes' => 10,
    'investments_holdings_timeout_seconds' => 30,
    'investments_transactions_timeout_seconds' => 150,
    'investments_http_connect_timeout_seconds' => 10,

    // Whether a new link also asks Plaid for investments as an optional
    // product. A PHP boolean; false leaves the consent step as the only way.
    'investments_on_new_links' => true,

    // Statements: whether a new link also asks Plaid for statements as an
    // optional product, and whether a downloaded document is checked against
    // the hash Plaid sends with it (both PHP booleans); the months of history a
    // request asks for (1-24); hours after a success at which a link is asked
    // again (never under 24), least minutes between two requests (never under
    // 60), most requests in 24 hours (1-4); hours a "plan unavailable" or
    // "consent needed" answer is remembered (never under 24), days an
    // "institution unavailable" answer is remembered (never under 7); days
    // after which a link with no new statement asks Plaid to collect them
    // (20-60), the days that request covers (31-730) and the days a refusal of
    // it is remembered (never under 7); most Plaid calls and seconds of wall
    // time per plaid:check-statements run, the command's mutex expiry in
    // minutes; the HTTP timeouts of the list, refresh and download calls and
    // the connect timeout they share; the seconds a download job may run, its
    // queue, the largest document kept (1-100 MiB), the most bytes the store
    // holds, and the directory it lives in (absolute, outside every public
    // path); the minutes between download attempts (never under 60), the
    // attempts made at that pace (1-3), the days between later attempts (never
    // under 7), and the minutes before an unclaimed file is treated as an
    // orphan.
    'statements_on_new_links' => true,
    'statements_verify_content_hash' => true,
    'statements_history_months' => 24,
    'statements_check_hours' => 24,
    'statements_min_interval_minutes' => 60,
    'statements_max_requests_per_day' => 4,
    'statements_plan_unavailable_hours' => 24,
    'statements_institution_unavailable_days' => 7,
    'statements_refresh_after_days' => 25,
    'statements_refresh_window_days' => 62,
    'statements_refresh_unavailable_days' => 7,
    'statements_calls_per_run' => 20,
    'statements_run_seconds' => 45,
    'statements_mutex_minutes' => 10,
    'statements_list_timeout_seconds' => 30,
    'statements_refresh_timeout_seconds' => 30,
    'statements_download_timeout_seconds' => 90,
    'statements_http_connect_timeout_seconds' => 10,
    'statements_download_job_timeout' => 120,
    'statements_queue' => env('PLAID_STATEMENTS_QUEUE', env('PLAID_QUEUE', 'default')),
    'statements_max_document_bytes' => 26214400,
    'statements_storage_bytes' => 5368709120,
    'statements_path' => storage_path('app/plaid-statements'),
    'statements_download_retry_minutes' => 60,
    'statements_download_early_attempts' => 3,
    'statements_download_late_days' => 7,
    'statements_orphan_minutes' => 30,
];
