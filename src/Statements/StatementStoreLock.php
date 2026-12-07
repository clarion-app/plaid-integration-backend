<?php

namespace ClarionApp\PlaidIntegration\Statements;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The node-wide locks of the document store: one row per name in the
 * per-node table plaid_statement_store_locks. Each acquire is one upsert, so
 * it takes the row lock whether or not the row exists yet and never reads
 * first. Call it inside the transaction that needs the lock, before the
 * transaction's first plain read.
 */
class StatementStoreLock
{
    public const STORE = 'store';

    public const QUEUE = 'queue';

    /** Serialises the recording of a downloaded document against the bound. */
    public function acquire(Carbon $now): void
    {
        $this->take(self::STORE, $now);
    }

    /** Serialises the claim's queueing decision. */
    public function acquireQueue(Carbon $now): void
    {
        $this->take(self::QUEUE, $now);
    }

    private function take(string $name, Carbon $now): void
    {
        DB::table('plaid_statement_store_locks')->upsert(
            [['name' => $name, 'locked_at' => $now]],
            ['name'],
            ['locked_at'],
        );
    }
}
