<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * What the assistant's call validator says about each of the eleven Plaid
 * operations, using the real validator and the real operation details.
 *
 * Config loading: the real LlmClientServiceProvider is loaded as an extra
 * provider. Its register() merges the shipped llm-client config before any
 * provider's boot() runs, so the package's boot() appends to the shipped
 * defaults exactly as on a node.
 */
class ExecutionDenylistTest extends TestCase
{
    use GeneratesApiDescription;

    /** @var array<string, string> id => expected status */
    private const VERDICTS = [
        'plaidIntegration.transactions.list'   => 'allow',
        'plaidIntegration.links.list'          => 'allow',
        'plaidIntegration.links.show'          => 'allow',
        'plaidIntegration.links.refresh'       => 'allow',
        'plaidIntegration.links.create'        => 'allow',
        'plaidIntegration.links.confirmUpdate' => 'reject',
        'plaidIntegration.links.remove'        => 'confirm',
        'plaidIntegration.keys.show'           => 'reject',
        'plaidIntegration.keys.save'           => 'reject',
        'plaidIntegration.keys.delete'         => 'reject',
        'plaidIntegration.signIn.start'        => 'reject',
    ];

    /** @var list<string> */
    private const PACKAGE_PATTERNS = [
        '/clarion-app/plaid-integration/credentials',
        '/api/clarion-app/plaid-integration/credentials',
        '/clarion-app/plaid-integration/link-token',
        '/api/clarion-app/plaid-integration/link-token',
        '/clarion-app/plaid-integration/items/*/repaired',
        '/api/clarion-app/plaid-integration/items/*/repaired',
    ];

    /** @var list<string> */
    private const SHIPPED_DEFAULTS = [
        '/api/clarion-app/llm-client/*',
        '/api/clarion/system/*',
        '/api/clarion-app/multichain/*',
    ];

    private function boot_in(string $order): void
    {
        $this->useBootOrder($order, [LlmClientServiceProvider::class]);
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_of_the_eleven_gets_its_pinned_verdict(string $order): void
    {
        $this->boot_in($order);

        $wrong = [];
        foreach (self::VERDICTS as $id => $expected) {
            $details = (array) ApiManager::getOperationDetails($id);
            $this->assertNotEmpty($details, "[$order] $id: ApiManager has no details for it");

            $result = ApiCallValidator::validate($id, (string) $details['method'], (string) $details['path']);

            if ($result['status'] !== $expected) {
                $wrong[] = "$id ({$details['method']} {$details['path']}) should be '$expected', got '{$result['status']}'";
            }
        }

        $this->assertSame([], $wrong, "[$order] wrong verdicts:\n".implode("\n", $wrong));
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_packages_six_patterns_are_present_once_and_the_shipped_defaults_remain(string $order): void
    {
        $this->boot_in($order);

        $denylist = config('llm-client.api_denylist');
        $this->assertIsArray($denylist);

        foreach (self::PACKAGE_PATTERNS as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] '$pattern' should be in api_denylist exactly once");
        }
        foreach (self::SHIPPED_DEFAULTS as $pattern) {
            $this->assertContains($pattern, $denylist, "[$order] shipped default '$pattern' was lost");
        }
        $this->assertContains('DELETE', config('llm-client.confirm_methods'), "[$order] DELETE must still need confirmation");
    }
}
