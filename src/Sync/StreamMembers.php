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
 * A stored id matches a row by plaid_transaction_id or pending_transaction_id,
 * so a pending id follows its posted replacement; the superseded pending row
 * is dropped.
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

        $rows = PlaidTransaction::query()
            ->where('user_id', (string) $stream->user_id)
            ->where(function ($q) use ($ids) {
                $q->whereIn('plaid_transaction_id', $ids)
                    ->orWhereIn('pending_transaction_id', $ids);
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $superseded = [];
        foreach ($rows as $row) {
            if ($row->pending_transaction_id !== null && $row->pending_transaction_id !== '') {
                $superseded[(string) $row->pending_transaction_id] = true;
            }
        }

        return $rows
            ->filter(fn ($row) => ! isset($superseded[(string) $row->plaid_transaction_id]))
            ->unique(fn ($row) => (string) $row->id)
            ->values();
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
            ->where(function ($q) use ($all) {
                $q->whereIn('plaid_transaction_id', array_keys($all))
                    ->orWhereIn('pending_transaction_id', array_keys($all));
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $byKey = [];
        foreach ($rows as $row) {
            foreach ([$row->plaid_transaction_id, $row->pending_transaction_id] as $key) {
                if ($key === null || $key === '') {
                    continue;
                }
                $byKey[$row->user_id.'|'.$key][] = $row;
            }
        }

        $out = [];
        foreach ($wanted as $streamId => [$userId, $last]) {
            $newest = null;
            foreach ($last as $id) {
                foreach ($byKey[$userId.'|'.$id] ?? [] as $row) {
                    if ($newest === null
                        || strcmp((string) $row->date, (string) $newest->date) > 0
                        || ((string) $row->date === (string) $newest->date && strcmp((string) $row->id, (string) $newest->id) > 0)) {
                        $newest = $row;
                    }
                }
            }
            if ($newest !== null) {
                $out[$streamId] = $newest;
            }
        }

        return $out;
    }
}
