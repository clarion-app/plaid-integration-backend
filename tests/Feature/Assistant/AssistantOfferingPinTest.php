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
    public function the_description_still_holds_all_sixteen_plaid_operations(string $order): void
    {
        $this->useBootOrder($order);

        $this->assertCount(16, $this->plaidOperations(), "[$order] the description must keep all sixteen Plaid operations");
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
