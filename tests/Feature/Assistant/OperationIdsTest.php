<?php

namespace Tests\Feature\Assistant;

use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\MultiChain\MultiChainProvider;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * The twenty Plaid operations carry fixed, explicit ids on their unchanged
 * routes, whatever else the node loads and in whichever order.
 */
class OperationIdsTest extends TestCase
{
    use GeneratesApiDescription;

    /** @var array<string, string> literal "METHOD path" => operationId */
    private const IDS = [
        'GET /clarion-app/plaid-integration/transactions'               => 'plaidIntegration.transactions.list',
        'GET /clarion-app/plaid-integration/items'                      => 'plaidIntegration.links.list',
        'GET /clarion-app/plaid-integration/items/{id}'                 => 'plaidIntegration.links.show',
        'POST /clarion-app/plaid-integration/items/{id}/refresh'        => 'plaidIntegration.links.refresh',
        'POST /clarion-app/plaid-integration/items/{id}/bank-fetch'     => 'plaidIntegration.links.fetchFromBank',
        'POST /clarion-app/plaid-integration/accounts/{id}/realtime-balance' => 'plaidIntegration.accounts.readRealtimeBalance',
        'POST /clarion-app/plaid-integration/items'                     => 'plaidIntegration.links.create',
        'POST /clarion-app/plaid-integration/items/{id}/repaired'       => 'plaidIntegration.links.confirmUpdate',
        'DELETE /clarion-app/plaid-integration/items/{id}'              => 'plaidIntegration.links.remove',
        'GET /clarion-app/plaid-integration/credentials'                => 'plaidIntegration.keys.show',
        'PUT /clarion-app/plaid-integration/credentials'                => 'plaidIntegration.keys.save',
        'DELETE /clarion-app/plaid-integration/credentials'             => 'plaidIntegration.keys.delete',
        'POST /clarion-app/plaid-integration/link-token'                => 'plaidIntegration.signIn.start',
        'GET /clarion-app/plaid-integration/logos/{id}'                 => 'plaidIntegration.logos.show',
        'GET /clarion-app/plaid-integration/recurring'                  => 'plaidIntegration.recurring.list',
        'GET /clarion-app/plaid-integration/recurring/{id}'             => 'plaidIntegration.recurring.show',
        'GET /clarion-app/plaid-integration/investments'                => 'plaidIntegration.investments.list',
        'GET /clarion-app/plaid-integration/investments/transactions'   => 'plaidIntegration.investments.transactions',
        'GET /clarion-app/plaid-integration/statements'                 => 'plaidIntegration.statements.list',
        'GET /clarion-app/plaid-integration/statements/{statement}/document' => 'plaidIntegration.statements.document',
    ];

    /** @var list<string> literal "METHOD uri" of the route table */
    private const ROUTES = [
        'GET api/clarion-app/plaid-integration/credentials',
        'PUT api/clarion-app/plaid-integration/credentials',
        'DELETE api/clarion-app/plaid-integration/credentials',
        'POST api/clarion-app/plaid-integration/link-token',
        'POST api/clarion-app/plaid-integration/items',
        'GET api/clarion-app/plaid-integration/items',
        'GET api/clarion-app/plaid-integration/items/{id}',
        'POST api/clarion-app/plaid-integration/items/{id}/refresh',
        'POST api/clarion-app/plaid-integration/items/{id}/bank-fetch',
        'POST api/clarion-app/plaid-integration/accounts/{id}/realtime-balance',
        'POST api/clarion-app/plaid-integration/items/{id}/repaired',
        'DELETE api/clarion-app/plaid-integration/items/{id}',
        'GET api/clarion-app/plaid-integration/transactions',
        'GET api/clarion-app/plaid-integration/logos/{id}',
        'GET api/clarion-app/plaid-integration/recurring',
        'GET api/clarion-app/plaid-integration/recurring/{id}',
        'GET api/clarion-app/plaid-integration/investments',
        'GET api/clarion-app/plaid-integration/investments/transactions',
        'GET api/clarion-app/plaid-integration/statements',
        'GET api/clarion-app/plaid-integration/statements/{statement}/document',
    ];

    /** Every operation id in the whole description, with how often each appears. */
    private function idCounts(array $description): array
    {
        $counts = [];
        foreach ($description['paths'] ?? [] as $methods) {
            foreach ($methods as $details) {
                if (isset($details['operationId'])) {
                    $id = $details['operationId'];
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    private function assertTwentyIds(string $label): void
    {
        $description = $this->description();
        $operations = $this->plaidOperations($description);
        $counts = $this->idCounts($description);

        $actual = [];
        foreach ($operations as $op) {
            $actual[$op['method'].' '.$op['path']] = $op['operationId'];
        }

        $problems = [];
        foreach (self::IDS as $triple => $id) {
            if (($actual[$triple] ?? null) !== $id) {
                $problems[] = "$triple should carry $id, has ".var_export($actual[$triple] ?? null, true);
            }
            if (($counts[$id] ?? 0) !== 1) {
                $problems[] = "$id appears ".($counts[$id] ?? 0).' times in the whole description, expected once';
            }
            $this->assertStringStartsWith('plaidIntegration.', $id);
        }

        $this->assertSame([], $problems, "[$label] operation id problems:\n".implode("\n", $problems));

        $this->assertCount(20, array_unique(array_values($actual)), "[$label] the twenty Plaid ids must be distinct");
    }

    #[DataProvider('bootOrders')]
    public function test_each_operation_carries_its_fixed_id_on_its_method_and_path(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertTwentyIds($order);
    }

    #[DataProvider('bootOrders')]
    public function test_the_route_table_is_the_twenty_and_authenticated(string $order): void
    {
        $this->useBootOrder($order);

        $found = [];
        foreach (Route::getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'api/clarion-app/plaid-integration')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $found[] = $method.' '.$route->uri();
            }
            $this->assertContains('auth:api', $route->gatherMiddleware(), "[$order] {$route->uri()} must keep auth:api");
        }

        $expected = self::ROUTES;
        sort($expected);
        sort($found);

        $this->assertSame($expected, $found, "[$order] the Plaid route table changed");
    }

    #[DataProvider('bootOrders')]
    public function test_the_ids_survive_other_packages_with_clashing_route_names(string $order): void
    {
        $extra = [MultiChainProvider::class];
        if (class_exists(LlmClientServiceProvider::class)) {
            $extra[] = LlmClientServiceProvider::class;
        }

        $this->useBootOrder($order, $extra);

        $paths = array_keys($this->description()['paths'] ?? []);
        $this->assertNotEmpty(
            array_filter($paths, fn (string $path) => str_starts_with($path, '/clarion-app/multichain/')),
            "[$order] multichain's routes must be in the description for this case to mean anything",
        );

        $this->assertTwentyIds($order.' with multichain');
    }
}
