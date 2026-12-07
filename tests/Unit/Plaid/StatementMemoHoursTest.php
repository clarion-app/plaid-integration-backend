<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The memo times of the statements product are read from configuration, so
 * this runs with the application booted (OnDemandCatalogTest is a plain
 * PHPUnit test case with no config repository).
 */
class StatementMemoHoursTest extends TestCase
{
    #[Test]
    public function the_product_memo_hours_for_statements_are_read_from_config(): void
    {
        $this->assertSame(24, OnDemandCatalog::productMemoHours('statements', 'plan'));
        $this->assertSame(24, OnDemandCatalog::productMemoHours('statements', 'consent'));
        $this->assertSame(168, OnDemandCatalog::productMemoHours('statements', 'institution'));

        config(['plaid-integration.statements_plan_unavailable_hours' => 30, 'plaid-integration.statements_institution_unavailable_days' => 9]);
        $this->assertSame(30, OnDemandCatalog::productMemoHours('statements', 'plan'));
        $this->assertSame(30, OnDemandCatalog::productMemoHours('statements', 'consent'));
        $this->assertSame(216, OnDemandCatalog::productMemoHours('statements', 'institution'));
    }
}
