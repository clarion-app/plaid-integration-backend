<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Collection;

/**
 * The transactions a stream groups, resolved at read time (spec 143 research
 * R6). A stream stores only Plaid's transaction ids; nothing is stored about
 * the result, so a download that replaces or removes a transaction needs no
 * stream write.
 *
 * This step matches plaid_transaction_id only. Pending-to-posted matching and
 * de-duplication come with the membership phase.
 */
final class StreamMembers
{
    /**
     * Non-trashed transactions of the stream's owner whose Plaid id is one of
     * the stream's ids, newest first (date desc, id desc).
     *
     * @return Collection<int, PlaidTransaction>
     */
    public function resolve(PlaidRecurringStream $stream): Collection
    {
        $ids = $stream->memberIds();
        if ($ids === []) {
            return new Collection();
        }

        return PlaidTransaction::query()
            ->where('user_id', (string) $stream->user_id)
            ->whereIn('plaid_transaction_id', $ids)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * For each stream, its newest held member among its last $lastIds stored
     * ids: one transactions query for all of them.
     *
     * @param iterable<PlaidRecurringStream> $streams
     *
     * @return array<string, PlaidTransaction> stream id => transaction
     */
    public function newestFor(iterable $streams, int $lastIds = 5): array
    {
        $wanted = [];
        $users = [];
        $all = [];
        foreach ($streams as $stream) {
            $last = array_slice($stream->memberIds(), -max(1, $lastIds));
            if ($last === []) {
                continue;
            }
            $wanted[(string) $stream->id] = [(string) $stream->user_id, $last];
            $users[(string) $stream->user_id] = true;
            foreach ($last as $id) {
                $all[$id] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $rows = PlaidTransaction::query()
            ->whereIn('user_id', array_keys($users))
            ->whereIn('plaid_transaction_id', array_keys($all))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row->user_id.'|'.$row->plaid_transaction_id] = $row;
        }

        $out = [];
        foreach ($wanted as $streamId => [$userId, $last]) {
            $newest = null;
            foreach ($last as $id) {
                $row = $byKey[$userId.'|'.$id] ?? null;
                if ($row === null) {
                    continue;
                }
                if ($newest === null
                    || strcmp((string) $row->date, (string) $newest->date) > 0
                    || ((string) $row->date === (string) $newest->date && strcmp((string) $row->id, (string) $newest->id) > 0)) {
                    $newest = $row;
                }
            }
            if ($newest !== null) {
                $out[$streamId] = $newest;
            }
        }

        return $out;
    }
}
