<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use Illuminate\Support\Collection;

/**
 * The transactions a stream groups, resolved at read time (spec 143 research
 * R6). SHAPE-ONLY STUB until Phase 3's implementation.
 */
final class StreamMembers
{
    /** @return Collection<int, \ClarionApp\PlaidIntegration\Models\PlaidTransaction> */
    public function resolve(PlaidRecurringStream $stream): Collection
    {
        return new Collection();
    }

    /**
     * @param iterable<PlaidRecurringStream> $streams
     *
     * @return array<string, \ClarionApp\PlaidIntegration\Models\PlaidTransaction>
     */
    public function newestFor(iterable $streams, int $lastIds = 5): array
    {
        return [];
    }
}
