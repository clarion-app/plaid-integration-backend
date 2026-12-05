<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * STUB (spec 141 Phase 3 tests): shape only. T044 implements the hop loop.
 */
class LogoFetcher
{
    public function fetch(string $url): Fetched|LogoFailure
    {
        return LogoFailure::unreachable();
    }
}
