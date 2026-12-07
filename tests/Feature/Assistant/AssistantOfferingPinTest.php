<?php

namespace Tests\Feature\Assistant;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * Exactly five Plaid operations are offered to the assistant, in both of the
 * lists it is offered from, whichever order the providers boot in.
 */
class AssistantOfferingPinTest extends TestCase
{
    use GeneratesApiDescription;

    /** @var list<string> */
    private const ALLOWED = [
        'plaidIntegration.transactions.list',
        'plaidIntegration.links.list',
        'plaidIntegration.links.show',
        'plaidIntegration.links.refresh',
        'plaidIntegration.recurring.list',
    ];

    /** @var list<string> */
    private const FORBIDDEN = [
        'plaidIntegration.links.fetchFromBank',
        'plaidIntegration.accounts.readRealtimeBalance',
        'plaidIntegration.links.create',
        'plaidIntegration.links.confirmUpdate',
        'plaidIntegration.links.remove',
        'plaidIntegration.keys.show',
        'plaidIntegration.keys.save',
        'plaidIntegration.keys.delete',
        'plaidIntegration.signIn.start',
        'plaidIntegration.logos.show',
        'plaidIntegration.recurring.show',
    ];

    /** @return list<string> sorted Plaid ids in an offered list */
    private function plaidIds(array $offered): array
    {
        $ids = [];
        foreach ($offered as $operation) {
            $id = (string) ($operation['operationId'] ?? '');
            if (str_starts_with($id, 'plaidIntegration.')) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    private function assertExactlyTheFive(array $ids, string $label): void
    {
        $expected = self::ALLOWED;
        sort($expected);

        $extras = array_values(array_diff($ids, $expected));
        $missing = array_values(array_diff($expected, $ids));

        $this->assertSame(
            [[], []],
            [$extras, $missing],
            "[$label] offered Plaid ids: extras (offered but should not be) = [".implode(', ', $extras).'], missing = ['.implode(', ', $missing).']'
        );
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_offered_list_holds_exactly_the_five_plaid_operations(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertExactlyTheFive($this->plaidIds($this->offered()), "$order, offered()");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_package_list_holds_exactly_the_five_plaid_operations(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertExactlyTheFive($this->plaidIds($this->offeredForPackage()), "$order, offeredForPackage()");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function none_of_the_eleven_other_operations_is_offered_in_either_list(string $order): void
    {
        $this->useBootOrder($order);

        $general = $this->plaidIds($this->offered());
        $package = $this->plaidIds($this->offeredForPackage());

        foreach (self::FORBIDDEN as $id) {
            $this->assertNotContains($id, $general, "[$order] $id must not be in offered()");
            $this->assertNotContains($id, $package, "[$order] $id must not be in offeredForPackage()");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_description_still_holds_all_twenty_plaid_operations(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertCount(20, $this->plaidOperations(), "[$order] the description must keep all twenty Plaid operations");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function both_investments_operations_are_hidden_with_the_closing_text(string $order): void
    {
        $this->useBootOrder($order);

        $byId = [];
        foreach ($this->plaidOperations($this->description()) as $operation) {
            $byId[$operation['operationId']] = $operation;
        }
        foreach (['plaidIntegration.investments.list', 'plaidIntegration.investments.transactions'] as $id) {
            $this->assertArrayHasKey($id, $byId, "[$order] $id: missing from the description");
            $this->assertSame('', (string) $byId[$id]['summary'], "[$order] $id: still has an assistant summary");
            $description = rtrim((string) $byId[$id]['description']);
            $this->assertNotSame('', $description, "[$order] $id: has no description");
            $this->assertStringEndsWith('Not offered to the assistant.', $description, "[$order] $id: does not end with the closing text");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function neither_investments_operation_is_in_either_offered_list(string $order): void
    {
        $this->useBootOrder($order);

        $inDescription = array_column($this->plaidOperations($this->description()), 'operationId');
        foreach (['plaidIntegration.investments.list', 'plaidIntegration.investments.transactions'] as $id) {
            $this->assertContains($id, $inDescription, "[$order] premise: $id is an operation of the description, so its absence from the offered lists means something");
        }
        $general = $this->plaidIds($this->offered());
        $package = $this->plaidIds($this->offeredForPackage());
        $this->assertNotEmpty($general, "[$order] premise: the offered list names Plaid operations");
        $this->assertNotEmpty($package, "[$order] premise: the package list names Plaid operations");
        foreach (['plaidIntegration.investments.list', 'plaidIntegration.investments.transactions'] as $id) {
            $this->assertNotContains($id, $general, "[$order] $id must not be in offered()");
            $this->assertNotContains($id, $package, "[$order] $id must not be in offeredForPackage()");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function a_sibling_path_that_only_shares_the_prefix_text_is_left_alone(string $order): void
    {
        $this->useBootOrder($order);

        Route::get('api/clarion-app/plaid-integration-x/ping', [SiblingPathProbeController::class, 'ping']);

        $sibling = null;
        foreach ($this->description()['paths'] ?? [] as $path => $methods) {
            if ($path === '/clarion-app/plaid-integration-x/ping') {
                $sibling = $methods['get'] ?? null;
            }
        }

        $this->assertNotNull($sibling, "[$order] the test-only sibling route is missing from the description");
        $this->assertSame(
            'Answer the sibling probe',
            $sibling['summary'] ?? null,
            "[$order] /clarion-app/plaid-integration-x/ping is not a Plaid path and must keep its summary"
        );
        $this->assertStringNotContainsString(
            'Not offered to the assistant.',
            (string) ($sibling['description'] ?? ''),
            "[$order] /clarion-app/plaid-integration-x/ping must not be marked as not offered"
        );
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function both_statements_operations_are_hidden_with_the_closing_text(string $order): void
    {
        $this->useBootOrder($order);

        $byId = [];
        foreach ($this->plaidOperations($this->description()) as $operation) {
            $byId[$operation['operationId']] = $operation;
        }
        foreach (['plaidIntegration.statements.list', 'plaidIntegration.statements.document'] as $id) {
            $this->assertArrayHasKey($id, $byId, "[$order] $id: missing from the description");
            $this->assertSame('', (string) ($byId[$id]['summary'] ?? ''), "[$order] $id: still has an assistant summary");
            $description = rtrim((string) ($byId[$id]['description'] ?? ''));
            $this->assertNotSame('', $description, "[$order] $id: has no description");
            $this->assertStringEndsWith('Not offered to the assistant.', $description, "[$order] $id: does not end with the closing text");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function neither_statements_operation_is_in_either_offered_list_and_the_five_are_still_the_five(string $order): void
    {
        $this->useBootOrder($order);

        $inDescription = array_column($this->plaidOperations($this->description()), 'operationId');
        foreach (['plaidIntegration.statements.list', 'plaidIntegration.statements.document'] as $id) {
            $this->assertContains($id, $inDescription, "[$order] premise: $id is an operation of the description, so its absence from the offered lists means something");
        }
        $general = $this->plaidIds($this->offered());
        $package = $this->plaidIds($this->offeredForPackage());
        $this->assertNotEmpty($general, "[$order] premise: the offered list names Plaid operations");
        $this->assertNotEmpty($package, "[$order] premise: the package list names Plaid operations");
        foreach (['plaidIntegration.statements.list', 'plaidIntegration.statements.document'] as $id) {
            $this->assertNotContains($id, $general, "[$order] $id must not be in offered()");
            $this->assertNotContains($id, $package, "[$order] $id must not be in offeredForPackage()");
        }
        $this->assertExactlyTheFive($general, "$order, offered()");
        $this->assertExactlyTheFive($package, "$order, offeredForPackage()");
    }
}

class SiblingPathProbeController
{
    /**
     * Answer the sibling probe
     */
    public function ping(): array
    {
        return [];
    }
}
