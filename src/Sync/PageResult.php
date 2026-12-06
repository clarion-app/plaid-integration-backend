<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * What InvestmentWriter::recordPage() tells the command: whether to stop
 * (a stale record, a stopped link or a failure, all already recorded), how
 * the read ends when this page ended it (`complete`, `accepted` or
 * `shifted`; null when there is more to read), and the Plaid ids this page
 * carried, which the command keeps to spot an entry repeated on a later page.
 */
final class PageResult
{
    /** @param list<string> $ids */
    public function __construct(
        public readonly bool $stop,
        public readonly ?string $finish = null,
        public readonly array $ids = [],
    ) {
    }
}
