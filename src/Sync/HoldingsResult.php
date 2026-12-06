<?php

namespace ClarionApp\PlaidIntegration\Sync;

/**
 * What InvestmentWriter::recordHoldings() tells the command: whether the
 * check goes on to read investment transactions. A stale record, a stopped
 * link and every answer that ends the check say no.
 */
final class HoldingsResult
{
    public function __construct(public readonly bool $proceed)
    {
    }
}
