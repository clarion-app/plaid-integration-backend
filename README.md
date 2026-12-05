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
  - The merchant logo and category icon addresses (and each counterparty's logo address) are stored and replicated for later use, but never served by the API and never shown.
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

## Requirements on the host

- **A queue worker** for the configured queue (`plaid-integration.queue`, default `default`). All Plaid calls run in `SyncPlaidItemJob` and `RemovePlaidItemJob`.
- **The Laravel scheduler** (`schedule:run` every minute). It runs `plaid:sync-items`, which queues downloads that are due, readiness polls after linking, retries, and pending revokes.
- **`ext-bcmath`.** Money is handled as decimal strings and never as floats.

Settings are in `config/plaid-integration.php`, published with the `clarion-config` tag. Notable keys:
- `sync_interval_hours` (default 1);
- `retry_ladder_minutes`;
- `readiness_poll_minutes`;
- `revoke_give_up_hours`;
- `job_timeout` and `lock_seconds` (`lock_seconds` must exceed `job_timeout`);
- `detail_backfill_spacing_minutes` (default 10);
- health: `health_check_hours` (12), `institution_check_hours` (24), `repair_recheck_delay_minutes` (2), `health_calls_per_run` (10), `health_run_seconds` (45), `health_mutex_minutes` (10), `health_http_timeout_seconds` / `health_http_connect_timeout_seconds` (10 / 5), `consent_warning_days` (7), `bank_stale_hours` (48), `institution_health_fresh_hours` (26), `consent_awaiting_check_hours` (13). The provider refuses to boot when `health_check_hours < 12`, `institution_check_hours < 24`, `health_run_seconds >= 300` or `consent_awaiting_check_hours <= health_check_hours`: the first two would break the daily call budget, the last would let "awaiting check" lapse before a scheduled check.

`plaid:check-health` is the first Clarion event that runs in the background: its mutex is released by `schedule:finish` when the run ends, so the scheduler's cache store must be shared between processes (the node's `database` store is).

## Bridge boundary

Only `plaid_items` (including its health columns), `plaid_institutions`, `plaid_accounts` and `plaid_transactions` replicate over the multichain bridge. `plaid_institutions` ids are deterministic per owner and institution, so two nodes never create two rows for one institution. The following are local to the node and never replicated: `plaid_credentials` (Plaid keys), `plaid_item_secrets` (access tokens), `plaid_item_sync_states` (cursor, sync bookkeeping and the re-download marker) and the health poll bookkeeping (`plaid_item_health_polls`, `plaid_institution_polls`). Only the node that holds a link's access token checks its health; other nodes show the copied values, with the expiry and Stale marks worked out against their own clock. A transaction's detail and an account's credit limit replicate with their rows; a peer never re-downloads a link it did not make.

## What the assistant may do

The built-in assistant may read and refresh, nothing else. Every operation has a fixed `plaidIntegration.*` id, so it cannot be confused with a same-named operation from another package.

Offered to the assistant (each has a one-line summary written for a model):

| Operation | Id |
|---|---|
| `GET /api/clarion-app/plaid-integration/transactions` (filters `account_id`, `from`, `to`, `min_amount`, `max_amount`, `payment_channel`, `q`; each row carries its detail) | `plaidIntegration.transactions.list` |
| `GET /api/clarion-app/plaid-integration/items` | `plaidIntegration.links.list` |
| `GET /api/clarion-app/plaid-integration/items/{id}` | `plaidIntegration.links.show` |
| `POST /api/clarion-app/plaid-integration/items/{id}/refresh` (downloads what Plaid already holds; starts no sign-in) | `plaidIntegration.links.refresh` |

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

How it is enforced:
- **Default-deny.** `ClarionApp\PlaidIntegration\Assistant\AssistantOffering` is a Scramble document transformer registered in the provider's `boot()`. Every Plaid operation whose (id, method, path) is not one of the four above has its summary moved into its description and cleared. The assistant is offered only operations with a summary, so any operation added later stays hidden until it is added to the allow-list.
- **Execution denylist.** `boot()` appends the key, sign-in and post-sign-in confirmation paths, with and without the `/api` prefix, to `llm-client.api_denylist`. A call to one of those five operations by a guessed id is refused.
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

## Tests

```sh
composer install --no-interaction --no-progress
COMPOSER_PROCESS_TIMEOUT=0 composer test                                   # fast suite, SQLite :memory:
PLAID_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-db    # real MariaDB, needs Docker
```

`test:real-db` starts its own throwaway `mariadb:11.8` container, verifies it is empty and isolated, runs the package migrations there, and destroys it. Never point it at an existing database. The `PLAID_REAL_DB_HOST` family of variables exists for CI only.

The fast suite talks to a local `php -S` stand-in for Plaid. No test needs network access or real Plaid keys.
