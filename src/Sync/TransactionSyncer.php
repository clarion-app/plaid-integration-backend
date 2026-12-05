<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The /transactions/sync loop for one link (research R5).
 *
 * - Each page's entries are applied in their own database transaction, as
 *   upserts keyed by (user_id, plaid_transaction_id) with DeterministicId ids
 *   (R3). Models are saved only when something changed.
 * - The cursor is stored only once has_more is false, so an interrupted loop
 *   replays from the last complete update.
 * - The pages' own `accounts` arrays are ignored: accounts and balances come
 *   from /accounts/get after the loop (AccountUpdater).
 * - NOT_READY (right after linking) stores nothing and reports not ready;
 *   the job schedules the next readiness poll (R2).
 *
 * US1 scope (T041). Removed entries, the mutation restart and the per-page
 * removal re-check land in T053.
 */
class TransactionSyncer
{
    public const NOT_READY = 'NOT_READY';

    /** @return bool false when Plaid reports NOT_READY; true once the update is applied */
    public function sync(PlaidItem $item, PlaidItemSyncState $state, PlaidClient $client, string $accessToken): bool
    {
        $cursor = $state->cursor;

        do {
            $page = $client->syncTransactions($accessToken, $cursor);
            $updateStatus = is_string($page['transactions_update_status'] ?? null) ? $page['transactions_update_status'] : null;

            if ($updateStatus === self::NOT_READY) {
                return false;
            }

            DB::transaction(function () use ($item, $page) {
                foreach (['added', 'modified'] as $list) {
                    foreach ((array) ($page[$list] ?? []) as $entry) {
                        if (is_array($entry)) {
                            $this->upsert($item, $entry);
                        }
                    }
                }
            });

            $next = $page['next_cursor'] ?? null;
            $cursor = is_string($next) && $next !== '' ? $next : $cursor;
            $hasMore = (bool) ($page['has_more'] ?? false);

            $state->sync_heartbeat_at = Carbon::now();
            $state->save();
        } while ($hasMore);

        $state->cursor = $cursor;
        $state->update_status = $updateStatus;
        $state->save();

        return true;
    }

    private function upsert(PlaidItem $item, array $entry): void
    {
        $plaidId = (string) ($entry['transaction_id'] ?? '');
        if ($plaidId === '') {
            return;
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

        $iso = self::stringOrNull($entry['iso_currency_code'] ?? null);
        $category = is_array($entry['personal_finance_category'] ?? null) ? $entry['personal_finance_category'] : [];

        ChangeWriter::assign($tx, [
            'plaid_account_id'       => DeterministicId::account($userId, (string) ($entry['account_id'] ?? '')),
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
        ], ['amount']);

        if ($tx->trashed()) {
            $tx->deleted_at = null;
        }

        ChangeWriter::saveIfChanged($tx);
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
}
