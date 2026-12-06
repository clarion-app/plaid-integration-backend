# plaid-integration-backend

Downloads your bank and credit card transactions through [Plaid](https://plaid.com) and keeps them on your Clarion node. This is the backend half of `@clarion-app/plaid-integration`; the frontend lives in `plaid-integration-frontend`.

## What it does

- **Plaid keys per user.** Each user enters their own Plaid `client_id` and `secret` (sandbox or production) under *Finances → Plaid settings*. Keys are stored encrypted and never returned to the browser, written to logs, or replicated.
- **Linking.** Institutions are linked through Plaid Link. Each link's access token is stored encrypted in `plaid_item_secrets`.
- **Downloads.** Transactions come from `/transactions/sync`, with 2 years of history on the first link.
  - Each page of results is applied in its own database transaction, keyed by Plaid id with deterministic UUIDs.
  - The cursor advances only when a full update has been applied, so replays and interruptions never duplicate or lose a transaction.
  - Balances and the account list come from one `/accounts/get` call after each download.
- **Transaction detail.** Each download also keeps the detail Plaid already sends with every transaction (`Sync\TransactionDetail`), at no extra Plaid cost: payment channel (`online`, `in_store`, `other`), merchant website and stable merchant id, category confidence, time of day of the transaction and of its authorization (UTC), check number, account owner, the bank's original description (requested with `options.include_original_description`), location (address parts and coordinates), the eight payment references and up to 10 counterparties.
  - Every value is optional. A missing, malformed or over-long value is stored as null or cut to its column; it never causes a transaction to be rejected. A value Plaid stops sending becomes null.
  - The merchant logo and category icon addresses (and each counterparty's logo address) are stored and replicated, but never served by the API. Only the transaction's own merchant logo address is used, by the node itself, to fetch the logo (see **Local logos**).
- **Credit limit.** `/accounts/get`'s `balances.limit` is kept in `plaid_accounts.credit_limit` (null when absent, zero, negative, not a plain decimal, or too large for `DECIMAL(19,4)`). The API shows `credit_limit` and `credit_utilization` only for credit accounts (`credit`, or a `loan` that is a `line of credit`) with a limit above zero. Utilisation is the whole percent of the current balance on the limit, rounded half up, not capped (a negative balance counts as 0), and null without a balance. Overdraft limits of deposit accounts are stored but not shown.
- **One-time detail re-download.** Links made before the detail was kept get one full re-download of their history, which fills in the detail without duplicating or losing a transaction.
  - The marker is `plaid_item_sync_states.detail_backfill` (`pending`, `running`, `done`; local to the node, never replicated). The migration marks every existing link `pending`; new links start `done`.
  - The every-minute sweep starts at most one link per `detail_backfill_spacing_minutes` (default 10, env `PLAID_DETAIL_BACKFILL_SPACING_MINUTES`), oldest first, and only links that are healthy and have downloaded before. A link that needs sign-in, is failing, or is removed waits; an interrupted re-download is finished by the link's next download.
  - It has finished when no row is left unfinished: `SELECT detail_backfill, COUNT(*) FROM plaid_item_sync_states GROUP BY detail_backfill` shows only `done` (links removed with their data kept stay `pending`, which is harmless).
- **Browsing** (filters, search, paging, and the payment channel filter `payment_channel`) reads local data only and never calls Plaid.
- **Attention and repair.**
  - Errors that need the user, such as a required login, put a link in `needs_attention` with a plain explanation, and update-mode Link repairs it.
  - Changing your Plaid keys flags links made under the old keys (`keys_changed`) without rewriting them; restoring the keys clears the flag.
- **Removal** revokes access at Plaid and lets you keep or delete the downloaded transactions.
  - If Plaid cannot be reached, the scheduler retries the revoke.
  - After 24 hours the token is deleted anyway, and the link is flagged `revoke_unconfirmed`.
- **Connection health.** Plaid cannot call a Clarion node, so the node asks Plaid on its own schedule with `plaid:check-health` (every five minutes, in the background, after the sweep):
  - `/item/get` per link every 12 h, plus one check 2 minutes after a repair (at most one such recheck per link per 24 h), and `/institutions/get_by_id` once per 24 h per owner and institution, shared by that owner's links. That is at most 4 Plaid calls per link per day; opening screens, refreshes and downloads add none.
  - Each call is claimed first in a short locked transaction that moves the link's next check forward, so overlapping runs never call twice and a failing link is retried at the normal cadence. A run makes at most 10 calls (the last is kept for institutions) and stops after 45 s. It queues nothing and never changes a link's status, so a failed or slow check never delays or blocks a download, repair or removal.
  - What is shown: the consent expiry, an **expiry warning** from 7 days before it with **Repair** (which renews access without changing the link's status), an expired consent shown as needing repair (display only: downloads continue), "awaiting check" after a repair until a check asked for after the repair confirms the new date (at most 13 h), when Plaid last updated from the bank and whether its latest attempt failed, a **Stale** mark (no bank update for 48 h, or a failure after the last success), when Clarion last checked, and the institution's website, whether it signs in on its own site and Plaid's reported health. A failed download at an institution Plaid reported degraded or down within the last 26 h has its message prefixed with "Plaid reports that … is having problems right now."
  - A failed check keeps every stored value and shows only Clarion's own sentence; rejected keys show nothing new. Plaid's text is validated and bounded (name 255, website 512 http(s) or dropped).

- **Local logos** (spec 141). The node fetches each merchant logo itself, keeps it in its own database and serves it from `GET logos/{id}`; the browser never contacts Plaid or any other outside address, and logos show offline once stored.
  - **Merchant logos.** `plaid:tend-logos` (every minute, after the health check, in the foreground) finds new addresses in `plaid_transactions.logo_url` (what the download already stores; the download itself is unchanged), cleans up, and queues at most one `FetchMerchantLogoJob` on `logo_queue`. Each job fetches one address, so about one fetch per minute (1,000 addresses within a day). Each distinct address is fetched at most once per node: the job claims its row with one conditional `UPDATE` that also moves the next attempt 6 h ahead before any network call, and writes its result only under that claim. A queued job that waited longer than it can stay unique does nothing, so a download never waits behind more than one logo fetch (at most `logo_job_timeout`, 30 s).
  - **Retries.** Temporary failures (unreachable, timeout, TLS, 408/429/5xx, storage full, interrupted) are retried at most 4 more times, at least 6 h apart, then remembered as `unavailable`. Permanent failures (refused address or redirect, 404/410, other statuses, too large, not an image, unsupported format, corrupt) are attempted once and remembered as `refused`. A failure is stored as a short code from `Logos\LogoFailure`, never as remote text. When the node's last 3 outcomes were all `unreachable`, the node counts as offline: that attempt is not counted and nothing is fetched for 15 minutes.
  - **Address rules.** Only `https` on port 443, no user info, at most 512 characters. Every address a host resolves to must be public (explicit IPv4 and IPv6 tables, including IPv6 forms that embed an IPv4 address); the connection is pinned to the checked address (`CURLOPT_RESOLVE`), with no proxy. Redirects are followed by hand, at most 3, each hop checked again. One 10 s deadline covers connection and transfer; the job's 30 s timeout is the hard stop (a name lookup cannot be interrupted).
  - **Pictures.** Only PNG, JPEG, GIF and WebP, judged from the content, at most 256 KiB and 1024 × 1024. Each is re-encoded with GD before it is stored (GIF becomes PNG), and served with a fixed type, `nosniff`, `Content-Security-Policy: default-src 'none'; sandbox` and a private immutable cache.
  - **Institution logos** come inside the `/institutions/get_by_id` answer the health check already gets (no extra Plaid call). A new or changed picture is kept once per owner and institution in `plaid_institution_logos`; a missing or bad answer never removes a kept one.
  - **Storage.** At most 200 MiB per node (`logo_storage_bytes`), 16 MiB of it reserved for institution logos. A merchant fetch is queued and stored only while `merchant bytes + institution bytes + the picture ≤ logo_storage_bytes − logo_institution_reserve_bytes`. Every tend run deletes merchant logos no live transaction uses and pictures nothing uses; failed addresses are remembered for 90 days. An institution logo whose owner has no live link to the institution is emptied and soft-deleted only by the node that holds the owner's keys or a link's access token.
  - **Access.** `GET logos/{id}` is behind `auth:api` (an unauthenticated image request gets a plain `401`, whatever the id). Any signed-in user may load a logo by its id; ids are random and reveal no address. `logo_id` is added to each transaction and to a link's `institution` object.

- **Fetch from bank and real-time balance** (spec 142). Two actions the owner asks for on the Links screen. Plaid bills each per call, so neither ever runs by itself: no schedule, sweep, retry, readiness poll, health check, logo run, queue retry or assistant reaches them.
  - **Fetch from bank** (`POST items/{id}/bank-fetch`) asks Plaid's `/transactions/refresh` to fetch the link's newest transactions from the bank now. The call is made in the request, between two short locked transactions: a claim (refusals, then `requesting` with a new attempt id and `requested_at`) and a record fenced by that attempt id. Once Plaid accepts, the every-minute sweep's last step (`Sync\BankFetchFollowUp`) asks for ordinary downloads through `SyncDispatcher` at +1, +3, +6, +10 and +15 minutes from acceptance (`bank_fetch_check_minutes`). The fetch ends `found` at the first download that started in a later second than the acceptance and changed a transaction row (`plaid_item_sync_states.transactions_changed_at`, the start of the latest download that changed a row), `nothing_new` after the fifth check, `no_result` at acceptance + 20 minutes (the ladder plus `bank_fetch_margin_minutes`), or `stopped` when the link stops being downloadable. A request whose process died stops showing as in progress after `bank_fetch_http_timeout_seconds` + 60 s. One fetch per link per 30 minutes (`bank_fetch_min_interval_minutes`, counted from every request that reached Plaid, whatever it answered).
  - **Real-time balance** (`POST accounts/{id}/realtime-balance`) claims a reading of one account and queues `ReadRealtimeBalanceJob` (`$tries = 1`, no backoff, payload `(accountId, attemptId)` only). The job starts only if its attempt id still owns the row, the row is still `queued`, the link is still usable and no more than 45 s have passed since the request (progress limit − HTTP timeout − connect timeout − 10 s); otherwise it ends `expired` or `stopped` with no call. It asks Plaid's `/accounts/balance/get` for that one account (`options.account_ids`) and writes `current_balance`, `available_balance`, `balance_updated_at` and `balance_realtime_at` (bridged). A reading shows in progress for at most 2 minutes (`balance_progress_limit_seconds`); a result that arrives later is discarded. One reading per account per 5 minutes (`balance_min_interval_minutes`).
  - **The real-time mark (FR-012).** While an account carries `balance_realtime_at`, the unbridged `plaid_balance_reads.baseline_*` hold the cached pair Plaid last reported. A later download replaces the reading only when Plaid's cached pair has moved since (it differs from the baseline and from the reading); a pair equal to the baseline writes nothing, a pair equal to the reading only moves the baseline, and a pair read before the reading (`/accounts/get` sent in the same second as the reading or earlier) only moves the baseline. Accounts without a mark are written exactly as before.
  - **Not available.** `INVALID_PRODUCT` and `PRODUCT_NOT_ENABLED` (your Plaid plan lacks the add-on) and `PRODUCTS_NOT_SUPPORTED` (the institution does not support it) show a plain sentence, leave the link untouched (Refresh and downloads keep working) and are remembered per link and action in `plaid_action_memos` for 24 h (`on_demand_unavailable_hours`, never less), during which a request is answered locally with the time Clarion will next ask. A success deletes the memo.
  - **Other failures** (`Plaid\OnDemandCatalog`, consulted before `ErrorCatalog`): an answer that needs the owner (`ITEM_LOGIN_REQUIRED`, `INVALID_ACCESS_TOKEN`, …) puts the link in the same state, with the same sentence and repair, as a download meeting it (`Sync\LinkErrorRecorder`) and is broadcast on the link; rejected keys (`INVALID_API_KEYS`, `UNAUTHORIZED_ENVIRONMENT`) show "Plaid did not accept your Plaid keys …"; `INVALID_ACCOUNT_ID` (reading) shows that the account is no longer shared; rate limits, institution and network failures show "… did not complete. You can try again later." None of these is retried, and only Clarion's fixed sentences and Plaid's error code (a token, at most 64 characters) are stored.
  - **Live updates.** Fetch progress travels in `PlaidItemStatusChanged` (the Item's new `bank_fetch` object); readings in the new `PlaidAccountChanged` (the Account resource plus `item_id`), on queue, start and end. Each `event()` is in its own try/catch.
  - **Per node.** `plaid_bank_fetches`, `plaid_balance_reads` and `plaid_action_memos` are never replicated. Only the node that holds the link's access token offers either action; a peer shows the replicated reading and its mark, answers both routes `409 other_node` and offers neither.

- **Recurring payments and income** (spec 143). Plaid's `/transactions/recurring/get` finds repeating payments and income (inflow and outflow "streams") in a link's downloaded history. `GET recurring` lists them and `GET recurring/{id}` shows one with its transactions. Both read local data only and never call Plaid.
  - **Asking Plaid.** `plaid:check-recurring` runs every five minutes, in the background, last in the schedule (mutex 10 minutes). Each request is claimed first, in a short locked transaction that stamps `requested_at` and a new attempt id, and the answer is recorded only under that attempt id. A run makes at most 10 calls and stops after 45 s. A link is asked only when all of these hold:
    - it is usable on this node;
    - no request is in progress;
    - no "not available" memo is live;
    - more than 3600 s have passed since its last request (strict, in whole seconds).
  - **When a link is owed a request.** Any one of these makes it owed:
    - it has never received streams;
    - a download changed a transaction since the last answer, counted by the per-node counter `plaid_item_sync_states.transactions_change_seq`, which a download page moves only when it changes a row;
    - an earlier "not ready yet" answer has since been followed by a successful download;
    - its daily check (24 h) is due.
    That is at most 24 requests per link per day, and typically one or two. Downloads, Refresh, repair, removal and health checks are never delayed or blocked by a check, and the command queues nothing.
  - **Stored streams.** Streams are kept in `plaid_recurring_streams`, with deterministic ids per owner and Plaid stream id. Every Plaid-derived string is cut to its column, and Plaid's transaction ids are kept as a JSON string (at most 500).
    - A stream Plaid reports inactive or `TOMBSTONED` is marked ended with `end_reason = inactive`. One the answer no longer carries is marked `vanished`. Ended streams keep their values, are listed after the live ones (`include_ended=false` leaves them out), and never show a next date.
    - A stream Plaid reports active again is reactivated. An unchanged answer writes and publishes nothing.
  - **Membership is resolved when read** (`Sync\StreamMembers`). Each stored transaction id is matched to the live transaction with that Plaid id, or to the posted row that replaced a pending one. A pending row is dropped once its posted row exists, and a removed transaction simply drops out. The list's logo and the detail's logo come from the same newest member.
  - **Not available** (`Plaid\OnDemandCatalog`, third action `recurring_streams`). `INVALID_PRODUCT` and `PRODUCT_NOT_ENABLED` show "Your Plaid account does not include recurring transactions. Ask Plaid to enable it.". `PRODUCTS_NOT_SUPPORTED` shows "This institution does not support recurring transactions.". Either one is remembered per link in `plaid_action_memos` for 24 h from the request (`recurring_unavailable_hours`), and nothing else about the link changes.
  - **Not ready yet.** `PRODUCT_NOT_READY` shows "Recurring payments are not available yet. They will appear after this link's transactions have downloaded." It is never memoised; the link is asked again after its next successful download.
  - **Other failures.**
    - An answer that needs the owner puts the link in the same state as a download meeting it (`Sync\LinkErrorRecorder`) and broadcasts `PlaidItemStatusChanged`.
    - Rejected keys, rate limits, institution and network failures, and malformed answers show Clarion's fixed "… so recurring payments could not be updated" sentences. Stored streams are kept.
    - Only those sentences and Plaid's error code are stored.
  - **Link states on the screen.** Each link shows one of: `removed`, `other_node`, `paused`, `unavailable` (with when Clarion will ask again), `checking`, `waiting`, `not_ready`, `failed` or `current`, plus "Last updated" from the bridged `plaid_items.recurring_received_at`.
  - **Live updates and removal.** `PlaidRecurringStreamsChanged` is sent after each recorded answer, outside the transaction and in its own try/catch. A link removed with its data soft-deletes its streams; a link removed with its data kept keeps them, shown as no longer updated.
  - **Per node.** Streams and `recurring_received_at` replicate. The check bookkeeping (`plaid_recurring_checks`), the memo and the change counter stay on the node. Only the node that holds the link's access token asks Plaid; a peer shows the copied streams and says they are checked on the other node.

## Requirements on the host

- **A queue worker** for the configured queue (`plaid-integration.queue`, default `default`). Plaid calls run in `SyncPlaidItemJob`, `RemovePlaidItemJob` and `ReadRealtimeBalanceJob`, except the owner's "Fetch from bank" call, which is made in its request (10 s timeout).
- **The Laravel scheduler** (`schedule:run` every minute). It runs `plaid:sync-items`, which queues downloads that are due, readiness polls after linking, retries, and pending revokes. It also runs `plaid:check-health`, `plaid:tend-logos` and `plaid:check-recurring`.
- **`ext-bcmath`.** Money is handled as decimal strings and never as floats.
- **`ext-gd`** with PNG, JPEG, GIF and WebP support, to check and re-encode logos.
- **Real-time readings** run on `balance_queue` (env `PLAID_BALANCE_QUEUE`, default the package queue). A reading that cannot start within 45 s of the request ends "did not complete" with no Plaid call, so on a node whose one worker is busy with a long download a reading can expire unbilled. To give readings their own worker, set `PLAID_BALANCE_QUEUE=plaid-balance` and run `php artisan queue:work --queue=plaid-balance --timeout=90` under supervisor; without a worker for that queue every reading expires.
- **Logo fetches** run on `logo_queue` (env `PLAID_LOGO_QUEUE`, default the package queue). On the shared `default` worker a download can wait behind one logo fetch (at most 30 s). To keep them apart, set `PLAID_LOGO_QUEUE=plaid-logos` and run `php artisan queue:work --queue=plaid-logos --timeout=60` under supervisor; without a worker for that queue no logos are fetched.

Settings are in `config/plaid-integration.php`, published with the `clarion-config` tag. Notable keys:
- `sync_interval_hours` (default 1);
- `retry_ladder_minutes`;
- `readiness_poll_minutes`;
- `revoke_give_up_hours`;
- `job_timeout` and `lock_seconds` (`lock_seconds` must exceed `job_timeout`);
- `detail_backfill_spacing_minutes` (default 10);
- health: `health_check_hours` (12), `institution_check_hours` (24), `repair_recheck_delay_minutes` (2), `health_calls_per_run` (10), `health_run_seconds` (45), `health_mutex_minutes` (10), `health_http_timeout_seconds` / `health_http_connect_timeout_seconds` (10 / 5), `consent_warning_days` (7), `bank_stale_hours` (48), `institution_health_fresh_hours` (26), `consent_awaiting_check_hours` (13). The provider refuses to boot when `health_check_hours < 12`, `institution_check_hours < 24`, `health_run_seconds >= 300` or `consent_awaiting_check_hours <= health_check_hours`: the first two would break the daily call budget, the last would let "awaiting check" lapse before a scheduled check.

- logos: `logo_queue`, `logo_fetch_seconds` (10, 1–10), `logo_connect_seconds` (5, at most `logo_fetch_seconds`), `logo_job_timeout` (30, above `logo_fetch_seconds` + 5 and under 60), `logo_max_bytes` (262144, at most that), `logo_max_dimension` (1024, at most that), `logo_max_redirects` (3, 0–5), `logo_max_attempts` (5, 1–5), `logo_retry_hours` (6, at least 6), `logo_storage_bytes` (209715200, at most that), `logo_institution_reserve_bytes` (16777216, under `logo_storage_bytes − logo_max_bytes`), `logo_discovery_batch` (500), `logo_tombstone_days` (90), `logo_tend_mutex_minutes` (5). The provider refuses to boot when one of them is outside the range given.

- on demand: `bank_fetch_check_minutes` ([1, 2, 3, 4, 5]: 1 to 5 entries, each at least 1, adding up to at most 30), `bank_fetch_margin_minutes` (5, at least 1), `bank_fetch_min_interval_minutes` (30, at least the ladder plus the margin), `bank_fetch_http_timeout_seconds` / `bank_fetch_http_connect_timeout_seconds` (10 / 5, timeout 1–30), `balance_min_interval_minutes` (5, at least 1), `balance_progress_limit_seconds` (120, at least the balance timeout + connect timeout + 25), `balance_http_timeout_seconds` / `balance_http_connect_timeout_seconds` (60 / 5, timeout at least 10), `balance_queue`, `on_demand_unavailable_hours` (24, at least 24). The provider refuses to boot when one of them is outside the range given. The schedule is unchanged: the follow-up checks are the sweep's last step.

- recurring: `recurring_min_interval_minutes` (60, at least 60), `recurring_daily_check_hours` (24, 1–24 and not less than the interval), `recurring_unavailable_hours` (24, at least 24), `recurring_calls_per_run` (10, at least 1), `recurring_run_seconds` (45, under 300), `recurring_mutex_minutes` (10, at least 1), `recurring_http_timeout_seconds` (30, 1–60), `recurring_http_connect_timeout_seconds` (10, at most the timeout). The provider refuses to boot when one of them is outside the range given, because the interval and the daily check hold the request budget.

`plaid:check-health` is the first Clarion event that runs in the background: its mutex is released by `schedule:finish` when the run ends, so the scheduler's cache store must be shared between processes (the node's `database` store is).

## Bridge boundary

Only `plaid_items` (including its health columns), `plaid_institutions`, `plaid_institution_logos`, `plaid_accounts` and `plaid_transactions` replicate over the multichain bridge. `plaid_institutions` ids are deterministic per owner and institution, so two nodes never create two rows for one institution. The following are local to the node and never replicated: `plaid_credentials` (Plaid keys), `plaid_item_secrets` (access tokens), `plaid_item_sync_states` (cursor, sync bookkeeping and the re-download marker) and the health poll bookkeeping (`plaid_item_health_polls`, `plaid_institution_polls`). Only the node that holds a link's access token checks its health; other nodes show the copied values, with the expiry and Stale marks worked out against their own clock. A transaction's detail and an account's credit limit replicate with their rows; a peer never re-downloads a link it did not make. Institution logos replicate (a peer cannot get them any other way), published only when the picture changes, with a deterministic id per owner and institution. Merchant logos do not: `plaid_merchant_logos` (fetch state) and `plaid_logo_images` (pictures) are per node, and each node fetches the addresses it holds itself. An account's real-time mark (`balance_realtime_at`) replicates with its balances, and transactions brought in by a fetch replicate as any download's; the on-demand bookkeeping (`plaid_bank_fetches`, `plaid_balance_reads` with its baselines, `plaid_action_memos`, `plaid_item_sync_states.transactions_changed_at`) is per node. Recurring streams (`plaid_recurring_streams`, deterministic ids) and `plaid_items.recurring_received_at` replicate. A stream's transaction ids are a JSON string, so a peer resolves its members against the transactions it holds. `plaid_recurring_checks`, the recurring memo and `plaid_item_sync_states.transactions_change_seq` are per node, and a peer never asks Plaid for a link it did not make.

## What the assistant may do

The built-in assistant may read and refresh, nothing else. Every operation has a fixed `plaidIntegration.*` id, so it cannot be confused with a same-named operation from another package.

Offered to the assistant (each has a one-line summary written for a model):

| Operation | Id |
|---|---|
| `GET /api/clarion-app/plaid-integration/transactions` (filters `account_id`, `from`, `to`, `min_amount`, `max_amount`, `payment_channel`, `q`; each row carries its detail) | `plaidIntegration.transactions.list` |
| `GET /api/clarion-app/plaid-integration/items` | `plaidIntegration.links.list` |
| `GET /api/clarion-app/plaid-integration/items/{id}` | `plaidIntegration.links.show` |
| `POST /api/clarion-app/plaid-integration/items/{id}/refresh` (downloads what Plaid already holds; starts no sign-in) | `plaidIntegration.links.refresh` |
| `GET /api/clarion-app/plaid-integration/recurring` (recurring payments and income per link, with each link's status; local data only) | `plaidIntegration.recurring.list` |

Not offered (still fully documented in `/docs/api`, each description ending "Not offered to the assistant."):

| Operation | Id |
|---|---|
| `POST .../items` (save a new link) | `plaidIntegration.links.create` |
| `POST .../items/{id}/repaired` (post-sign-in confirmation) | `plaidIntegration.links.confirmUpdate` |
| `DELETE .../items/{id}` | `plaidIntegration.links.remove` |
| `GET .../credentials` | `plaidIntegration.keys.show` |
| `PUT .../credentials` | `plaidIntegration.keys.save` |
| `DELETE .../credentials` | `plaidIntegration.keys.delete` |
| `POST .../link-token` (start Plaid's sign-in) | `plaidIntegration.signIn.start` |
| `GET .../logos/{id}` (a stored logo picture) | `plaidIntegration.logos.show` |
| `POST .../items/{id}/bank-fetch` (fetch from bank, billed by Plaid per call) | `plaidIntegration.links.fetchFromBank` |
| `POST .../accounts/{id}/realtime-balance` (real-time balance, billed by Plaid per call) | `plaidIntegration.accounts.readRealtimeBalance` |
| `GET .../recurring/{id}` (one stream with its transactions) | `plaidIntegration.recurring.show` |

How it is enforced:
- **Default-deny.** `ClarionApp\PlaidIntegration\Assistant\AssistantOffering` is a Scramble document transformer registered in the provider's `boot()`. Every Plaid operation whose (id, method, path) is not one of the five above has its summary moved into its description and cleared. The assistant is offered only operations with a summary, so any operation added later stays hidden until it is added to the allow-list.
- **Execution denylist.** `boot()` appends the key, sign-in, post-sign-in confirmation, logo, fetch-from-bank, real-time-balance and recurring-detail (`recurring/*`) paths, with and without the `/api` prefix, to `llm-client.api_denylist`. A call to one of those nine operations by a guessed id is refused, including a refresh whose link id is made to end in `/bank-fetch?`.
- **Accepted residual.** Link creation and removal share their paths with offered reads, so a guessed id can still reach them: removal stops at the owner's confirmation (`DELETE`), and creation needs a `public_token` that only Plaid Link in the owner's browser produces.
- The tests in `tests/Feature/Assistant` and `tests/RealDatabase/AssistantOperationSearchTest.php` hold their own copy of this decision. Changing it means changing the allow-list, those tests and this section together.

Follow-ups outside this package (`llm-client`):
- Its own default `api_denylist` entries carry `/api/`, but the validator is given the path without it, so they never match.
- `execute_operation` resolves any documented id, offered or not. Checking the offered set, or a method-aware denylist, would close the residual above.
- Path parameters are put into the path unencoded, and `execute_operation` validates the path template rather than the filled-in path. A link id such as `<id>/repaired?` turns an allowed refresh into a call to the post-sign-in confirmation. The tool-server path (`McpToolExecutor`) validates the filled-in path, where this package's patterns refuse it; `execute_operation` does not.

### Updating a node to the version with transaction detail

This version adds one migration (`2026_12_05_000001_add_transaction_detail`). Apply it in one maintenance window, by the owner, so no link is created between the migration and the new code:

1. stop the web server, the queue workers and the scheduler (or `php artisan down` and stop the workers and the scheduler);
2. deploy the new code;
3. `php artisan migrate`;
4. start everything again.

On nodes that share the bridge, update every node in the same window: a node that has not migrated cannot store replicated rows that carry the new columns.

After deploying a new version to a node (run by the owner):

```sh
composer update clarion-app/plaid-integration-backend
php artisan queue:restart          # workers keep the old description in memory
php artisan llm-client:reindex     # rebuilds the assistant's search index
```

If `/docs/api` still shows the old ids, its cache may be warm from `scramble:cache`; `php artisan scramble:clear` resets it. The assistant does not read that cache.

### Updating a node to the version with connection health

This version adds one migration (`2026_12_06_000001_add_connection_health`). Apply it the same way, in one maintenance window, by the owner: stop the web server, the queue workers and the scheduler; deploy; `php artisan migrate`; start everything. Update every node that shares the bridge in the same window. Existing links keep working and gain their health information from their first check, with no re-linking. Afterwards `php artisan schedule:list` shows `plaid:check-health` after `plaid:sync-items`.

### Updating a node to the version with local logos

This version adds one migration (`2026_12_07_000001_add_local_logos`: three tables and an index on `plaid_transactions.logo_url`) and needs `ext-gd`. Apply it the same way, in one maintenance window, by the owner: stop the web server, the queue workers and the scheduler; deploy; `php artisan migrate`; start everything; check that `plaid_transactions` has as many rows as before. Update every node that shares the bridge in the same window. Existing transactions gain merchant logos within a day without re-downloading, and existing links gain institution logos at their next institution check. Afterwards `php artisan schedule:list` shows `plaid:tend-logos` after `plaid:check-health`.

### Updating a node to the version with on-demand refresh

This version adds one migration (`2026_12_08_000001_add_on_demand_refresh`: `plaid_accounts.balance_realtime_at`, `plaid_item_sync_states.transactions_changed_at` and three per-node tables). Apply it the same way, in one maintenance window, by the owner: stop the web server, the queue workers and the scheduler; deploy; `php artisan migrate`; start everything. Update every node that shares the bridge in the same window: a node that has not migrated cannot store replicated accounts that carry `balance_realtime_at`. Nothing changes until the owner first uses an action: existing balances show as cached, `php artisan schedule:list` is unchanged, and no extra Plaid call is made. Optionally give readings their own worker (`PLAID_BALANCE_QUEUE`, above).

### Updating a node to the version with recurring payments

This version adds one migration (`2026_12_09_000001_add_recurring_streams`: `plaid_recurring_streams`, `plaid_recurring_checks`, `plaid_items.recurring_received_at` and `plaid_item_sync_states.transactions_change_seq`). Apply it the same way, on every node, by the owner, in a maintenance window before the scheduler runs: stop the web server, the queue workers and the scheduler; deploy both packages; `php artisan migrate`; start everything. Update every node that shares the bridge in the same window, because a node that has not migrated cannot store replicated streams or items that carry `recurring_received_at`. Afterwards `php artisan schedule:list` shows the three earlier events unchanged and `plaid:check-recurring` every five minutes after them. Existing links get their streams at the first run after their history has downloaded, with no re-linking. Then run `php artisan queue:restart` and `php artisan llm-client:reindex`, so the assistant sees `plaidIntegration.recurring.list`.

## Tests

```sh
composer install --no-interaction --no-progress
COMPOSER_PROCESS_TIMEOUT=0 composer test                                   # fast suite, SQLite :memory:
PLAID_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-db    # real MariaDB, needs Docker
```

`test:real-db` starts its own throwaway `mariadb:11.8` container, verifies it is empty and isolated, runs the package migrations there, and destroys it. Never point it at an existing database. The `PLAID_REAL_DB_HOST` family of variables exists for CI only.

The fast suite talks to a local `php -S` stand-in for Plaid and a local TLS stand-in for logo addresses (its certificate authority is made at run time with `ext-openssl`). No test needs network access or real Plaid keys, and no test relaxes the address rules.
