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

## What the assistant may do

The built-in assistant may read and refresh, nothing else. Every operation has a fixed `plaidIntegration.*` id, so it cannot be confused with a same-named operation from another package.

Offered to the assistant (each has a one-line summary written for a model):

| Operation | Id |
|---|---|
| `GET /api/clarion-app/plaid-integration/transactions` (filters `account_id`, `from`, `to`, `min_amount`, `max_amount`, `q`) | `plaidIntegration.transactions.list` |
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

After deploying a new version to a node (run by the owner):

```sh
composer update clarion-app/plaid-integration-backend
php artisan queue:restart          # workers keep the old description in memory
php artisan llm-client:reindex     # rebuilds the assistant's search index
```

If `/docs/api` still shows the old ids, its cache may be warm from `scramble:cache`; `php artisan scramble:clear` resets it. The assistant does not read that cache.

## Tests

```sh
composer install --no-interaction --no-progress
COMPOSER_PROCESS_TIMEOUT=0 composer test                                   # fast suite, SQLite :memory:
PLAID_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-db    # real MariaDB, needs Docker
```

`test:real-db` starts its own throwaway `mariadb:11.8` container, verifies it is empty and isolated, runs the package migrations there, and destroys it. Never point it at an existing database. The `PLAID_REAL_DB_HOST` family of variables exists for CI only.

The fast suite talks to a local `php -S` stand-in for Plaid. No test needs network access or real Plaid keys.
