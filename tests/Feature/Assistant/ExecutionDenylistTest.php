<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\LlmClientServiceProvider;
use ClarionApp\LlmClient\Services\ApiCallValidator;
use ClarionApp\LlmClient\Services\McpToolExecutor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * What the assistant's call validator says about each of the fourteen Plaid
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
        'plaidIntegration.links.fetchFromBank' => 'reject',
        'plaidIntegration.accounts.readRealtimeBalance' => 'reject',
        'plaidIntegration.links.create'        => 'allow',
        'plaidIntegration.links.confirmUpdate' => 'reject',
        'plaidIntegration.links.remove'        => 'confirm',
        'plaidIntegration.keys.show'           => 'reject',
        'plaidIntegration.keys.save'           => 'reject',
        'plaidIntegration.keys.delete'         => 'reject',
        'plaidIntegration.signIn.start'        => 'reject',
        'plaidIntegration.logos.show'          => 'reject',
    ];

    /** @var list<string> */
    private const PACKAGE_PATTERNS = [
        '/clarion-app/plaid-integration/credentials',
        '/api/clarion-app/plaid-integration/credentials',
        '/clarion-app/plaid-integration/link-token',
        '/api/clarion-app/plaid-integration/link-token',
        '/clarion-app/plaid-integration/items/*/repaired*',
        '/api/clarion-app/plaid-integration/items/*/repaired*',
        '/clarion-app/plaid-integration/items/*/bank-fetch*',
        '/api/clarion-app/plaid-integration/items/*/bank-fetch*',
        '/clarion-app/plaid-integration/accounts/*/realtime-balance*',
        '/api/clarion-app/plaid-integration/accounts/*/realtime-balance*',
        '/clarion-app/plaid-integration/logos/*',
        '/api/clarion-app/plaid-integration/logos/*',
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
    public function each_of_the_fourteen_gets_its_pinned_verdict(string $order): void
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
    public function the_packages_twelve_patterns_are_present_once_and_the_shipped_defaults_remain(string $order): void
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

    /**
     * Link ids that end the offered refresh path early: the HTTP client drops
     * everything from '?' or '#', so the request lands on the post-sign-in
     * confirmation route instead.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function smuggledConfirmationIds(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, query"] = [$value, 'link-1/repaired?'];
            $cases["$order, fragment"] = [$value, 'link-1/repaired#'];
        }

        return $cases;
    }

    /**
     * The tool-server path validates the path after the arguments are put in.
     * A link id that turns the refresh path into the post-sign-in confirmation
     * must be refused there, as a direct call to it is.
     */
    #[DataProvider('smuggledConfirmationIds')]
    #[Test]
    public function a_refresh_whose_link_id_reaches_the_post_sign_in_confirmation_is_refused(string $order, string $id): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails('plaidIntegration.links.refresh');
        $this->assertNotEmpty($details, "[$order] plaidIntegration.links.refresh: ApiManager has no details for it");

        $resolved = app(McpToolExecutor::class)->extractArguments(['path' => ['id' => $id]], (string) $details['path']);
        $path = $resolved['path'];

        $reached = Route::getRoutes()->match(Request::create('/api'.$path, 'POST'))->getActionName();
        $this->assertStringEndsWith(
            'ItemController@repaired',
            $reached,
            "[$order] premise: POST /api$path should reach the post-sign-in confirmation"
        );

        $verdict = ApiCallValidator::validate('plaidIntegration.links.refresh', strtoupper((string) $details['method']), $path)['status'];
        $this->assertSame(
            'reject',
            $verdict,
            "[$order] plaidIntegration.links.refresh with link id '$id' ($path) reaches plaidIntegration.links.confirmUpdate and should be 'reject', got '$verdict'"
        );
    }

    /**
     * Link ids that end the offered refresh path early and land on the BILLED
     * fetch-from-the-bank route (spec 142 research R10): '/bank-fetch' plus a
     * '?' or '#' that the HTTP client drops.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function smuggledBankFetchIds(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, query"] = [$value, 'link-1/bank-fetch?'];
            $cases["$order, fragment"] = [$value, 'link-1/bank-fetch#'];
        }

        return $cases;
    }

    /**
     * The offered refresh path, steered by a link id, would otherwise reach a
     * call Plaid bills per request. The denylist pattern must catch it.
     */
    #[DataProvider('smuggledBankFetchIds')]
    #[Test]
    public function a_refresh_whose_link_id_reaches_the_bank_fetch_is_refused(string $order, string $id): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails('plaidIntegration.links.refresh');
        $this->assertNotEmpty($details, "[$order] plaidIntegration.links.refresh: ApiManager has no details for it");

        $resolved = app(McpToolExecutor::class)->extractArguments(['path' => ['id' => $id]], (string) $details['path']);
        $path = $resolved['path'];

        $reached = Route::getRoutes()->match(Request::create('/api'.$path, 'POST'))->getActionName();
        $this->assertStringEndsWith(
            'ItemController@fetchFromBank',
            $reached,
            "[$order] premise: POST /api$path should reach the billed fetch from the bank"
        );

        $verdict = ApiCallValidator::validate('plaidIntegration.links.refresh', strtoupper((string) $details['method']), $path)['status'];
        $this->assertSame(
            'reject',
            $verdict,
            "[$order] plaidIntegration.links.refresh with link id '$id' ($path) reaches plaidIntegration.links.fetchFromBank and should be 'reject', got '$verdict'"
        );
    }

    /**
     * Link ids that try to climb out of `items/` onto the BILLED real-time
     * balance route (spec 142 T053): a dot segment, then `accounts/{id}/realtime-balance`,
     * ended early by a '?' or '#' that the HTTP client drops.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function smuggledRealtimeBalanceIds(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, dot-dot query"] = [$value, '../accounts/acc-1/realtime-balance?'];
            $cases["$order, dot-dot fragment"] = [$value, '../accounts/acc-1/realtime-balance#'];
            $cases["$order, encoded dot-dot query"] = [$value, '%2e%2e/accounts/acc-1/realtime-balance?'];
        }

        return $cases;
    }

    /**
     * The premise of the case ("the router reaches AccountController@realtimeBalance")
     * is probed, not assumed. Recorded outcome (Phase 4 tests): it does NOT hold.
     * The path stays `.../items/../accounts/...` (no dot-segment is resolved by
     * Laravel's router), no route matches it, and the validator refuses it anyway.
     * So this is a premise-only check: it fails the day the router starts
     * resolving such a path, and in that case it also demands the verdict 'reject'
     * that the two realtime-balance denylist patterns give.
     */
    #[DataProvider('smuggledRealtimeBalanceIds')]
    #[Test]
    public function a_refresh_whose_link_id_climbs_onto_the_realtime_balance_route_is_refused(string $order, string $id): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails('plaidIntegration.links.refresh');
        $this->assertNotEmpty($details, "[$order] plaidIntegration.links.refresh: ApiManager has no details for it");

        $resolved = app(McpToolExecutor::class)->extractArguments(['path' => ['id' => $id]], (string) $details['path']);
        $path = $resolved['path'];

        $reached = null;
        try {
            $reached = Route::getRoutes()->match(Request::create('/api'.$path, 'POST'))->getActionName();
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            // premise does not hold: nothing is reached
        }
        $this->assertTrue(
            $reached === null || str_ends_with($reached, 'AccountController@realtimeBalance'),
            "[$order] POST /api$path reaches '$reached', which is neither nothing nor the real-time balance route"
        );

        $verdict = ApiCallValidator::validate('plaidIntegration.links.refresh', strtoupper((string) $details['method']), $path)['status'];
        $this->assertSame(
            'reject',
            $verdict,
            "[$order] plaidIntegration.links.refresh with link id '$id' ($path) should be 'reject', got '$verdict'"
        );
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function a_refresh_with_an_ordinary_link_id_is_still_allowed(string $order): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails('plaidIntegration.links.refresh');
        $resolved = app(McpToolExecutor::class)->extractArguments(['path' => ['id' => 'link-1']], (string) $details['path']);

        $this->assertSame(
            'allow',
            ApiCallValidator::validate('plaidIntegration.links.refresh', strtoupper((string) $details['method']), $resolved['path'])['status'],
            "[$order] plaidIntegration.links.refresh with an ordinary link id should be 'allow'"
        );
    }
}
