<?php

namespace Tests\Feature\Assistant;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * The generated API description reaches the real generator in both provider
 * boot orders and holds the package's eighteen operations on their eighteen
 * method and path pairs. This is the baseline the operation-id and offering
 * tests rely on.
 */
class DescriptionHarnessTest extends TestCase
{
    use GeneratesApiDescription;

    /** @var list<string> literal copy of the eighteen method + path pairs */
    private const EIGHTEEN = [
        'GET /clarion-app/plaid-integration/transactions',
        'GET /clarion-app/plaid-integration/items',
        'GET /clarion-app/plaid-integration/items/{id}',
        'POST /clarion-app/plaid-integration/items/{id}/refresh',
        'POST /clarion-app/plaid-integration/items/{id}/bank-fetch',
        'POST /clarion-app/plaid-integration/accounts/{id}/realtime-balance',
        'POST /clarion-app/plaid-integration/items',
        'POST /clarion-app/plaid-integration/items/{id}/repaired',
        'DELETE /clarion-app/plaid-integration/items/{id}',
        'GET /clarion-app/plaid-integration/credentials',
        'PUT /clarion-app/plaid-integration/credentials',
        'DELETE /clarion-app/plaid-integration/credentials',
        'POST /clarion-app/plaid-integration/link-token',
        'GET /clarion-app/plaid-integration/logos/{id}',
        'GET /clarion-app/plaid-integration/recurring',
        'GET /clarion-app/plaid-integration/recurring/{id}',
        'GET /clarion-app/plaid-integration/investments',
        'GET /clarion-app/plaid-integration/investments/transactions',
    ];

    #[DataProvider('bootOrders')]
    public function test_the_description_holds_exactly_the_eighteen_plaid_operations(string $order): void
    {
        $this->useBootOrder($order);

        $pairs = array_map(
            fn (array $op) => $op['method'].' '.$op['path'],
            $this->plaidOperations(),
        );

        $expected = self::EIGHTEEN;
        sort($expected);
        sort($pairs);

        $this->assertCount(18, $pairs, "[$order] operations found: ".implode(', ', $pairs));
        $this->assertSame($expected, $pairs, "[$order] method and path pairs differ");
    }
}
