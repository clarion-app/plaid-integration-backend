<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The /transactions/sync loop for one link (research R5, plan D4).
 *
 * - Each page's `added`, `modified` and `removed` entries are applied in their
 *   own database transaction: upserts keyed by (user_id, plaid_transaction_id)
 *   with DeterministicId ids (R3), soft deletes for `removed`, and a re-added
 *   transaction restores its soft-deleted row. Models are saved only when
 *   something changed, so a replay publishes nothing (SC-004).
 * - Every page transaction starts by re-reading the link's sync-state row
 *   with lockForUpdate and writes nothing if the link is `removing` or
 *   `disconnected`. Removal changes that row under the same lock, so no page
 *   commits after a removal does. The same row lock serialises two runs of
 *   one link on the real engine (FR-011).
 * - The cursor is stored only with the page whose has_more is false (inside
 *   that page's transaction), so an interrupted loop replays from the last
 *   complete update.
 * - TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION restarts the loop, within
 *   the same run, from the cursor that began the update (kept in memory).
 * - The pages' own `accounts` arrays are ignored: accounts and balances come
 *   from /accounts/get after the loop (AccountUpdater).
 * - NOT_READY (right after linking) stores nothing; the job schedules the
 *   next readiness poll (R2).
 */
class TransactionSyncer
{
    public const NOT_READY = 'NOT_READY';

    /** sync() outcomes */
    public const APPLIED = 'applied';
    public const NOT_READY_YET = 'not_ready';
    public const STOPPED = 'stopped';

    public const MUTATION_DURING_PAGINATION = 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION';

    /** Restarts allowed in one run before the mutation error counts as a failure. */
    public const MAX_RESTARTS = 3;

    /**
     * @return string APPLIED once the whole update is stored, NOT_READY_YET
     *                when Plaid reports NOT_READY, STOPPED when the link is
     *                being removed or is disconnected (nothing more written)
     */
    public function sync(PlaidItem $item, PlaidItemSyncState $state, PlaidClient $client, string $accessToken): string
    {
        $firstCursor = $state->cursor;
        $restarts = 0;
        // The run's own start (the job stamped it on entry): what a changed
        // row is dated with, never re-read from the locked row (spec 142 R6).
        $runStart = $state->sync_started_at ?? Carbon::now();

        while (true) {
            try {
                return $this->applyUpdate($item, $state, $client, $accessToken, $firstCursor, $runStart);
            } catch (PlaidError $e) {
                if ($e->errorCode !== self::MUTATION_DURING_PAGINATION || $restarts >= self::MAX_RESTARTS) {
                    throw $e;
                }
                $restarts++; // restart from the update's first cursor (R5)
            }
        }
    }

    private function applyUpdate(PlaidItem $item, PlaidItemSyncState $state, PlaidClient $client, string $accessToken, ?string $cursor, Carbon $runStart): string
    {
        $startedFromScratch = $cursor === null;

        do {
            $page = $client->syncTransactions($accessToken, $cursor);

            $updateStatus = is_string($page['transactions_update_status'] ?? null) ? $page['transactions_update_status'] : null;
            if ($updateStatus === self::NOT_READY) {
                return self::NOT_READY_YET;
            }

            $next = $page['next_cursor'] ?? null;
            $cursor = is_string($next) && $next !== '' ? $next : $cursor;
            $hasMore = (bool) ($page['has_more'] ?? false);

            $written = DB::transaction(function () use ($item, $state, $page, $hasMore, $cursor, $updateStatus, $startedFromScratch, $runStart) {
                $locked = PlaidItemSyncState::whereKey($state->getKey())->lockForUpdate()->first();
                if ($locked === null || self::isStopped($locked)) {
                    return $locked;
                }

                $changed = false;
                foreach (['added', 'modified'] as $list) {
                    foreach ((array) ($page[$list] ?? []) as $entry) {
                        if (is_array($entry)) {
                            $changed = $this->upsert($item, $entry) || $changed;
                        }
                    }
                }
                foreach ((array) ($page['removed'] ?? []) as $entry) {
                    $changed = $this->remove($item, $entry) || $changed;
                }

                // Only a page that inserted, changed, deleted or restored a
                // row dates the link's last change, with the run's start,
                // never moved backward (spec 142 R4 rule 2, R6).
                // Each changing page also counts one change for the recurring
                // check's owed rule b (spec 143 R3), under the same lock.
                if ($changed) {
                    $locked->transactions_change_seq = (int) $locked->transactions_change_seq + 1;
                }
                if ($changed && ($locked->transactions_changed_at === null || $locked->transactions_changed_at->lessThan($runStart))) {
                    $locked->transactions_changed_at = $runStart;
                }

                $locked->sync_heartbeat_at = Carbon::now();
                if (!$hasMore) {
                    // A cursor reset that landed while this update ran (it
                    // began from a stored cursor, the row's is now null)
                    // starts the detail re-download: keep it null, so the
                    // next download begins at the start.
                    $resetDuringRun = !$startedFromScratch && $locked->cursor === null;
                    if (!$resetDuringRun) {
                        $locked->cursor = $cursor;
                    }
                    $locked->update_status = $updateStatus;
                    if ($startedFromScratch && $locked->detail_backfill !== 'done') {
                        $locked->detail_backfill = 'done';
                    }
                }
                $locked->save();

                return $locked;
            });

            if ($written !== null) {
                // Keep the job's copy in step with the row it locked.
                $state->setRawAttributes($written->getAttributes(), true);
            }
            if ($written === null || self::isStopped($written)) {
                return self::STOPPED;
            }
        } while ($hasMore);

        return self::APPLIED;
    }

    /** The link is being removed or is gone: nothing may be written for it (R5). */
    public static function isStopped(PlaidItemSyncState $state): bool
    {
        return in_array($state->status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true);
    }

    /**
     * Soft-delete a removed transaction. An id never stored, or a row already
     * deleted, is left alone, so a replay is a no-op.
     */
    private function remove(PlaidItem $item, mixed $entry): bool
    {
        $plaidId = is_array($entry) ? ($entry['transaction_id'] ?? null) : $entry;
        if (!is_string($plaidId) || $plaidId === '') {
            return false;
        }

        $tx = PlaidTransaction::where('user_id', (string) $item->user_id)
            ->where('plaid_transaction_id', $plaidId)
            ->first();

        return $tx !== null && (bool) $tx->delete();
    }

    /** @return bool whether a row was inserted, changed or restored */
    private function upsert(PlaidItem $item, array $entry): bool
    {
        $plaidId = (string) ($entry['transaction_id'] ?? '');
        if ($plaidId === '') {
            return false;
        }

        $userId = (string) $item->user_id;
        $id = DeterministicId::transaction($userId, $plaidId);

        $tx = PlaidTransaction::withTrashed()
            ->where('user_id', $userId)
            ->where('plaid_transaction_id', $plaidId)
            ->first();
        if ($tx === null) {
            $tx = new PlaidTransaction();
            $tx->id = $id;
            $tx->user_id = $userId;
            $tx->plaid_transaction_id = $plaidId;
        }

        $accountId = DeterministicId::account($userId, (string) ($entry['account_id'] ?? ''));
        $this->ensureAccount($item, $userId, $accountId, (string) ($entry['account_id'] ?? ''));

        $iso = self::stringOrNull($entry['iso_currency_code'] ?? null);
        $category = is_array($entry['personal_finance_category'] ?? null) ? $entry['personal_finance_category'] : [];

        ChangeWriter::assign($tx, [
            'plaid_account_id'       => $accountId,
            'pending_transaction_id' => self::stringOrNull($entry['pending_transaction_id'] ?? null),
            'date'                   => (string) ($entry['date'] ?? ''),
            'authorized_date'        => self::stringOrNull($entry['authorized_date'] ?? null),
            'name'                   => (string) ($entry['name'] ?? ''),
            'merchant_name'          => self::stringOrNull($entry['merchant_name'] ?? null),
            'amount'                 => self::moneyString($entry['amount'] ?? null) ?? '0',
            'currency_code'          => $iso ?? self::stringOrNull($entry['unofficial_currency_code'] ?? null),
            'currency_is_official'   => $iso !== null,
            'category_primary'       => self::stringOrNull($category['primary'] ?? null),
            'category_detailed'      => self::stringOrNull($category['detailed'] ?? null),
            'pending'                => (bool) ($entry['pending'] ?? false),
        ] + TransactionDetail::fromEntry($entry), ['amount' => 4, 'location_lat' => 6, 'location_lon' => 6]);

        if ($tx->trashed()) {
            $tx->deleted_at = null;
        }

        return ChangeWriter::saveIfChanged($tx);
    }

    /**
     * Every stored transaction belongs to an account row of its link, even
     * before /accounts/get has described the account (it runs only after the
     * whole loop, R5). Without this, a first download whose pages committed
     * but whose /accounts/get never succeeded (Plaid failed it, or a removal
     * committed between pages) left transactions no account, and therefore
     * no link, owned: removal could not delete or mark them (reconciliation
     * defect D1, FR-024 to FR-026). The placeholder holds only the ids;
     * AccountUpdater fills it in, or marks it closed if /accounts/get does
     * not list it.
     */
    private function ensureAccount(PlaidItem $item, string $userId, string $accountId, string $plaidAccountId): void
    {
        if ($plaidAccountId === '' || PlaidAccount::withTrashed()->whereKey($accountId)->exists()) {
            return;
        }

        $account = new PlaidAccount();
        $account->id = $accountId;
        $account->user_id = $userId;
        $account->plaid_item_id = $item->id;
        $account->plaid_account_id = $plaidAccountId;
        $account->name = '';
        $account->type = '';
        $account->currency_is_official = false;
        $account->save();
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * PlaidClient decodes money as the exact string Plaid sent. An int is
     * safe to stringify; a float would mean that guarantee broke, so it is
     * refused rather than rounded.
     */
    public static function moneyString(mixed $value): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        throw new \UnexpectedValueException('A Plaid money value must arrive as a decimal string.');
    }

    /**
     * A tolerant money parse for values Plaid may omit or send oddly (the
     * credit limit). Only a plain non-negative decimal string that has at
     * most 15 integer digits at scale 4 is kept, returned at scale 4;
     * anything else is null. Never throws.
     */
    public static function moneyOrNull(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d+(\.\d+)?$/', $value) !== 1) {
            return null;
        }

        // Judged at the stored scale: rounding to four decimals can carry
        // into a sixteenth integer digit, which DECIMAL(19,4) cannot hold.
        $stored = PlainDecimalCast::normalize($value, 4);
        if ($stored === null || strlen(strstr($stored, '.', true)) > 15) {
            return null;
        }

        return $stored;
    }
}
