# plaid-integration-backend

Downloads your bank and credit card transactions through [Plaid](https://plaid.com) and keeps them on your Clarion node. This is the backend half of `@clarion-app/plaid-integration`; the frontend lives in `plaid-integration-frontend`.

## What it does

- **Plaid keys per user.** Each user enters their own Plaid `client_id` and `secret` (sandbox or production) under *Finances → Plaid settings*. Keys are stored encrypted and never returned to the browser, written to logs, or replicated.
- **Linking.** Institutions are linked through Plaid Link. Each link's access token is stored encrypted in `plaid_item_secrets`.
- **Downloads.** Transactions come from `/transactions/sync`, with 2 years of history on the first link.
  - Each page of results is applied in its own database transaction, keyed by Plaid id with deterministic UUIDs.
  - The cursor advances only when a full update has been applied, so replays and interruptions never duplicate or lose a transaction.
  - Balances and the account list come from one `/accounts/get` call after each download.
- **Browsing** (filters, search, paging) reads local data only and never calls Plaid.
- **Attention and repair.**
  - Errors that need the user, such as a required login, put a link in `needs_attention` with a plain explanation, and update-mode Link repairs it.
  - Changing your Plaid keys flags links made under the old keys (`keys_changed`) without rewriting them; restoring the keys clears the flag.
- **Removal** revokes access at Plaid and lets you keep or delete the downloaded transactions.
  - If Plaid cannot be reached, the scheduler retries the revoke.
  - After 24 hours the token is deleted anyway, and the link is flagged `revoke_unconfirmed`.

## Requirements on the host

- **A queue worker** for the configured queue (`plaid-integration.queue`, default `default`). All Plaid calls run in `SyncPlaidItemJob` and `RemovePlaidItemJob`.
- **The Laravel scheduler** (`schedule:run` every minute). It runs `plaid:sync-items`, which queues downloads that are due, readiness polls after linking, retries, and pending revokes.
- **`ext-bcmath`.** Money is handled as decimal strings and never as floats.

Settings are in `config/plaid-integration.php`, published with the `clarion-config` tag. Notable keys:
- `sync_interval_hours` (default 1);
- `retry_ladder_minutes`;
- `readiness_poll_minutes`;
- `revoke_give_up_hours`;
- `job_timeout` and `lock_seconds` (`lock_seconds` must exceed `job_timeout`).

## Bridge boundary

Only `plaid_items`, `plaid_accounts` and `plaid_transactions` replicate over the multichain bridge. The following are local to the node and never replicated: `plaid_credentials` (Plaid keys), `plaid_item_secrets` (access tokens) and `plaid_item_sync_states` (cursor and sync bookkeeping).

## Tests

```sh
composer install --no-interaction --no-progress
COMPOSER_PROCESS_TIMEOUT=0 composer test                                   # fast suite, SQLite :memory:
PLAID_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-db    # real MariaDB, needs Docker
```

`test:real-db` starts its own throwaway `mariadb:11.8` container, verifies it is empty and isolated, runs the package migrations there, and destroys it. Never point it at an existing database. The `PLAID_REAL_DB_HOST` family of variables exists for CI only.

The fast suite talks to a local `php -S` stand-in for Plaid. No test needs network access or real Plaid keys.
