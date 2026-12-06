<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Serialises every writer of one owner's securities and investment rows. It
 * is taken by one INSERT ... ON DUPLICATE KEY UPDATE on the primary key,
 * which creates the row if it is missing and locks it in the same statement,
 * so no gap lock is ever taken and nothing has to be read first. It must be
 * called inside the record transaction, after the locking reads of the sync
 * state and the check row and before the first plain read: the read view of
 * a repeatable-read transaction is created by that first plain read, so it
 * then starts after the lock is held.
 */
final class InvestmentOwnerLock
{
    public function acquire(string $userId, Carbon $now): void
    {
        DB::table('plaid_investment_owner_locks')->upsert(
            [['user_id' => $userId, 'locked_at' => $now->copy()->startOfSecond()]],
            ['user_id'],
            ['locked_at'],
        );
    }
}
