<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Accounts and balances from /accounts/get, called once after a successful
 * sync loop (research R5, plan D8, D15).
 *
 * - Every listed account is upserted with its DeterministicId id.
 * - Balances and balance_updated_at are written only when a balance changed,
 *   so an unchanged re-download leaves every row clean (finding M2, SC-004).
 * - A stored account missing from the list gets closed_at; one that
 *   reappears has it cleared (FR-034).
 * - The writes run under lockForUpdate on the link's sync-state row and are
 *   skipped when the link is removing or disconnected (R5).
 */
class AccountUpdater
{
    private const BALANCES = ['current_balance', 'available_balance'];

    public function update(PlaidItem $item, PlaidClient $client, string $accessToken): void
    {
        // Clarion's clock immediately before Plaid's cache is read (R6): a
        // per-run value, no column.
        $readAt = Carbon::now();
        $response = $client->getAccounts($accessToken);
        $listed = array_values(array_filter((array) ($response['accounts'] ?? []), 'is_array'));
        $now = Carbon::now();
        $userId = (string) $item->user_id;

        DB::transaction(function () use ($item, $listed, $now, $userId, $readAt) {
            // Same rule as a sync page (R5): nothing is written once removal
            // has committed, and the row lock orders this after it.
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            if ($state === null || TransactionSyncer::isStopped($state)) {
                return;
            }

            $seen = [];
            foreach ($listed as $entry) {
                $plaidId = (string) ($entry['account_id'] ?? '');
                if ($plaidId === '') {
                    continue;
                }
                $seen[] = $plaidId;
                $this->upsert($item, $userId, $plaidId, $entry, $now, $readAt);
            }

            $missing = PlaidAccount::where('plaid_item_id', $item->id)
                ->whereNotIn('plaid_account_id', $seen)
                ->whereNull('closed_at')
                ->get();
            foreach ($missing as $account) {
                $account->closed_at = $now;
                $account->save();
            }
        });
    }

    private function upsert(PlaidItem $item, string $userId, string $plaidId, array $entry, Carbon $now, Carbon $readAt): void
    {
        $account = PlaidAccount::withTrashed()
            ->where('user_id', $userId)
            ->where('plaid_account_id', $plaidId)
            ->first();
        if ($account === null) {
            $account = new PlaidAccount();
            $account->id = DeterministicId::account($userId, $plaidId);
            $account->user_id = $userId;
            $account->plaid_account_id = $plaidId;
        }

        $balances = is_array($entry['balances'] ?? null) ? $entry['balances'] : [];
        $iso = self::stringOrNull($balances['iso_currency_code'] ?? null);

        ChangeWriter::assign($account, [
            'plaid_item_id'        => $item->id,
            'name'                 => (string) ($entry['name'] ?? ''),
            'official_name'        => self::stringOrNull($entry['official_name'] ?? null),
            'mask'                 => self::stringOrNull($entry['mask'] ?? null),
            'type'                 => (string) ($entry['type'] ?? ''),
            'subtype'              => self::stringOrNull($entry['subtype'] ?? null),
            'currency_code'        => $iso ?? self::stringOrNull($balances['unofficial_currency_code'] ?? null),
            'currency_is_official' => $iso !== null,
        ]);

        if ($account->closed_at !== null) {
            $account->closed_at = null;
        }

        $newBalances = [
            'current_balance'   => TransactionSyncer::moneyString($balances['current'] ?? null),
            'available_balance' => TransactionSyncer::moneyString($balances['available'] ?? null),
        ];
        if ($account->exists && $account->balance_realtime_at !== null) {
            $this->applyToMarked($account, $newBalances, $now, $readAt);
        } elseif (ChangeWriter::decimalsDiffer($account, $newBalances, self::BALANCES)) {
            ChangeWriter::assign($account, $newBalances, self::BALANCES);
            $account->balance_updated_at = $now;
        }

        // The limit is kept on every update, and a limit Plaid stops sending
        // clears it. It is not part of the balance stamp above.
        $limit = TransactionSyncer::moneyOrNull($balances['limit'] ?? null);
        if ($limit !== null && bccomp($limit, '0', 4) <= 0) {
            $limit = null; // zero means no limit
        }
        $newLimit = ['credit_limit' => $limit];
        ChangeWriter::assign($account, $newLimit, ['credit_limit']);

        if ($account->trashed()) {
            $account->deleted_at = null;
        }

        ChangeWriter::saveIfChanged($account);
    }

    /**
     * The cached pair $new against an account carrying a real-time mark (R6).
     * The reading row is locked by query (after the sync-state row, before the
     * account is saved) and is never set as a relation on $account, which the
     * bridge publishes with toArray().
     *
     * @param array{current_balance: ?string, available_balance: ?string} $new
     */
    private function applyToMarked(PlaidAccount $account, array $new, Carbon $now, Carbon $readAt): void
    {
        $row = PlaidBalanceRead::where('plaid_account_id', $account->id)->lockForUpdate()->first();
        $hasBaseline = $row !== null && ($row->baseline_current !== null || $row->baseline_available !== null);

        if (!$hasBaseline) {
            // Cannot happen in normal operation. A cache that has not changed
            // leaves the reading; anything else is today's behaviour.
            if (ChangeWriter::decimalsDiffer($account, $new, self::BALANCES)) {
                ChangeWriter::assign($account, $new, self::BALANCES);
                $account->balance_updated_at = $now;
                $account->balance_realtime_at = null;
            }

            return;
        }

        $cached = [$new['current_balance'], $new['available_balance']];
        $baseline = [$row->baseline_current, $row->baseline_available];
        if (!self::pairsDiffer($cached, $baseline)) {
            return; // Plaid's cache has not moved
        }

        $follow = fn () => $row->forceFill(['baseline_current' => $cached[0], 'baseline_available' => $cached[1]])->save();

        // Stored timestamps are whole seconds: a pair read in the same second
        // as the reading, or earlier, counts as read before it.
        if ($readAt->getTimestamp() <= $account->balance_realtime_at->getTimestamp()) {
            $follow();

            return;
        }

        if (!self::pairsDiffer($cached, [$account->current_balance, $account->available_balance])) {
            $follow(); // Plaid's cache caught up with the reading

            return;
        }

        ChangeWriter::assign($account, $new, self::BALANCES);
        $account->balance_updated_at = $now;
        $account->balance_realtime_at = null;
        $follow();
    }

    /** ChangeWriter::decimalsDiffer semantics: scale 4, null-aware. */
    private static function pairsDiffer(array $a, array $b): bool
    {
        foreach ([0, 1] as $i) {
            if (PlainDecimalCast::normalize($a[$i], 4) !== PlainDecimalCast::normalize($b[$i], 4)) {
                return true;
            }
        }

        return false;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
