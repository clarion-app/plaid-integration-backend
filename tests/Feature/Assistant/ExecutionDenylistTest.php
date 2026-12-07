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
 * What the assistant's call validator says about each of the sixteen Plaid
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
        'plaidIntegration.recurring.list'      => 'allow',
        'plaidIntegration.recurring.show'      => 'reject',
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
        '/clarion-app/plaid-integration/recurring/*',
        '/api/clarion-app/plaid-integration/recurring/*',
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
    public function each_of_the_sixteen_gets_its_pinned_verdict(string $order): void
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
    public function the_packages_fourteen_patterns_are_present_once_and_the_shipped_defaults_remain(string $order): void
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

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_recurring_list_with_a_query_string_is_still_allowed(string $order): void
    {
        $this->boot_in($order);

        $uuid = '0b0e3c52-6f0a-4d0e-9b44-5d2f6f6b1a11';
        $verdict = ApiCallValidator::validate(
            'plaidIntegration.recurring.list',
            'GET',
            '/clarion-app/plaid-integration/recurring?include_ended=false&item_id='.$uuid
        )['status'];

        $this->assertSame('allow', $verdict, "[$order] the list path with a query string must stay allowed");
    }

    /**
     * Link ids that try to climb out of `items/` onto the recurring detail
     * (spec 143 T032): a dot segment, then `recurring/{uuid}`, ended early by
     * a '?' or '#' that the HTTP client drops.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function smuggledRecurringDetailIds(): array
    {
        $uuid = '0b0e3c52-6f0a-4d0e-9b44-5d2f6f6b1a11';
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, dot-dot query"] = [$value, '../recurring/'.$uuid.'?'];
            $cases["$order, dot-dot fragment"] = [$value, '../recurring/'.$uuid.'#'];
        }

        return $cases;
    }

    /**
     * Premise-only, as spec 142 found for `../accounts/...`: the check says
     * what the router does with the path. If it reaches RecurringController@show
     * the verdict must be 'reject'; if it reaches nothing (expected: Laravel
     * resolves no dot segment) the case only records that.
     */
    #[DataProvider('smuggledRecurringDetailIds')]
    #[Test]
    public function a_link_show_whose_id_climbs_onto_the_recurring_detail_is_refused(string $order, string $id): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails('plaidIntegration.links.show');
        $this->assertNotEmpty($details, "[$order] plaidIntegration.links.show: ApiManager has no details for it");

        $resolved = app(McpToolExecutor::class)->extractArguments(['path' => ['id' => $id]], (string) $details['path']);
        $path = $resolved['path'];

        $reached = null;
        try {
            $reached = Route::getRoutes()->match(Request::create('/api'.$path, 'GET'))->getActionName();
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            // premise does not hold: nothing is reached
        }

        if ($reached !== null && str_ends_with($reached, 'RecurringController@show')) {
            $verdict = ApiCallValidator::validate('plaidIntegration.links.show', strtoupper((string) $details['method']), $path)['status'];
            $this->assertSame('reject', $verdict, "[$order] plaidIntegration.links.show with link id '$id' ($path) reaches the recurring detail and should be 'reject', got '$verdict'");

            return;
        }

        $this->assertTrue(
            $reached === null || ! str_ends_with($reached, 'RecurringController@show'),
            "[$order] premise recorded: GET /api$path reaches ".var_export($reached, true).', not the recurring detail'
        );
    }

    /**
     * The consent step's two calls (spec 144 G25, FR-026). The validator sees
     * the operation, the method and the resolved path, never the body, so the
     * refusal cannot depend on `mode: consent`: it is the path.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function consentCalls(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, start"] = [$value, 'plaidIntegration.signIn.start', 'start'];
            $cases["$order, completion"] = [$value, 'plaidIntegration.links.confirmUpdate', 'completion'];
        }

        return $cases;
    }

    #[DataProvider('consentCalls')]
    #[Test]
    public function the_consent_start_and_completion_are_rejected_with_a_consent_body_whichever_way_the_assistant_builds_the_call(string $order, string $operationId, string $which): void
    {
        $this->boot_in($order);
        $uuid = '0b0e3c52-6f0a-4d0e-9b44-5d2f6f6b1a11';

        $details = (array) ApiManager::getOperationDetails($operationId);
        $this->assertNotEmpty($details, "[$order] $operationId: ApiManager has no details for it");
        $arguments = ['path' => ['id' => $uuid], 'body' => ['item_id' => $uuid, 'mode' => 'consent', 'product' => 'liabilities']];
        $resolved = app(McpToolExecutor::class)->extractArguments($arguments, (string) $details['path']);

        $this->assertSame('consent', $resolved['body']['mode'], "[$order] premise: the body reaches the call");
        $this->assertSame('POST', strtoupper((string) $details['method']));
        $reached = Route::getRoutes()->match(Request::create('/api'.$resolved['path'], 'POST'))->getActionName();
        $this->assertStringEndsWith($which === 'start' ? 'LinkTokenController@store' : 'ItemController@repaired', $reached, "[$order] premise: the path is the {$which}");

        $verdict = ApiCallValidator::validate($operationId, 'POST', $resolved['path']);
        $this->assertSame('reject', $verdict['status'], "[$order] the consent {$which} is refused whatever the body: ".json_encode($verdict));

        // The same path presented under an offered operation is refused too.
        $under = ApiCallValidator::validate('plaidIntegration.links.refresh', 'POST', $resolved['path']);
        $this->assertSame('reject', $under['status'], "[$order] and under the offered refresh's name");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function no_offered_operation_has_a_path_that_is_the_consent_step_or_a_liability_request(string $order): void
    {
        $this->boot_in($order);

        $offered = array_keys(array_filter(self::VERDICTS, fn (string $v) => $v === 'allow'));
        $this->assertContains('plaidIntegration.links.refresh', $offered);
        foreach ($offered as $id) {
            $details = (array) ApiManager::getOperationDetails($id);
            $path = (string) $details['path'];
            $this->assertStringNotContainsString('link-token', $path, "[$order] $id");
            $this->assertStringNotContainsString('repaired', $path, "[$order] $id");
            $this->assertStringNotContainsString('liabilit', strtolower($path), "[$order] $id");
            $this->assertStringNotContainsString('consent', strtolower($path), "[$order] $id");
        }
        // The validator allows exactly the operations the pinned table says it does.
        $allowed = [];
        foreach (self::VERDICTS as $id => $expected) {
            $details = (array) ApiManager::getOperationDetails($id);
            if (ApiCallValidator::validate($id, (string) $details['method'], (string) $details['path'])['status'] === 'allow') {
                $allowed[] = $id;
            }
        }
        sort($allowed);
        sort($offered);
        $this->assertSame($offered, $allowed, "[$order] the allowed set did not move");
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function investmentOperations(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, list"] = [$value, 'plaidIntegration.investments.list'];
            $cases["$order, transactions"] = [$value, 'plaidIntegration.investments.transactions'];
        }

        return $cases;
    }

    /**
     * The holdings and investment transactions are the owner's alone: the
     * assistant is refused both at execution, in the documented form and in
     * the `/api` form a request really takes, with or without a query.
     */
    #[DataProvider('investmentOperations')]
    #[Test]
    public function each_investments_operation_is_refused_at_execution_in_both_path_forms(string $order, string $id): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails($id);
        $this->assertNotEmpty($details, "[$order] $id: ApiManager has no details for it (the route must exist for the refusal to mean anything)");
        $path = (string) $details['path'];
        $this->assertStringStartsWith('/clarion-app/plaid-integration/investments', $path, "[$order] premise: the documented path");

        foreach ([$path, '/api'.$path, $path.'?item_id=link-1', '/api'.$path.'?account_id=acc-1'] as $form) {
            $verdict = ApiCallValidator::validate($id, (string) $details['method'], $form);
            $this->assertSame('reject', $verdict['status'], "[$order] $id as $form is refused: ".json_encode($verdict));
        }

        // The same path presented under an offered operation is refused too.
        $under = ApiCallValidator::validate('plaidIntegration.links.list', 'GET', '/api'.$path);
        $this->assertSame('reject', $under['status'], "[$order] and under the offered list's name");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_two_investments_patterns_are_in_the_denylist_once_and_the_other_fourteen_are_unchanged(string $order): void
    {
        $this->boot_in($order);

        $denylist = config('llm-client.api_denylist');
        $this->assertIsArray($denylist);

        foreach (['/clarion-app/plaid-integration/investments*', '/api/clarion-app/plaid-integration/investments*'] as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] '$pattern' should be in api_denylist exactly once");
        }
        foreach (self::PACKAGE_PATTERNS as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] the earlier pattern '$pattern' is still there exactly once");
        }
        $ours = array_values(array_filter($denylist, fn ($pattern) => is_string($pattern) && str_contains($pattern, 'plaid-integration')));
        $this->assertCount(18, $ours, "[$order] the package contributes exactly eighteen patterns: ".json_encode($ours));
        foreach (self::SHIPPED_DEFAULTS as $pattern) {
            $this->assertContains($pattern, $denylist, "[$order] shipped default '$pattern' was lost");
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function statementsOperations(): array
    {
        $cases = [];
        foreach (self::bootOrders() as $order => [$value]) {
            $cases["$order, list"] = [$value, 'plaidIntegration.statements.list'];
            $cases["$order, document"] = [$value, 'plaidIntegration.statements.document'];
        }

        return $cases;
    }

    /**
     * The statements and their documents are the owner's alone: the assistant
     * is refused both at execution, in the documented form and in the `/api`
     * form a request really takes, with or without a query.
     */
    #[DataProvider('statementsOperations')]
    #[Test]
    public function each_statements_operation_is_refused_at_execution_in_both_path_forms(string $order, string $id): void
    {
        $this->boot_in($order);

        $details = (array) ApiManager::getOperationDetails($id);
        $this->assertNotEmpty($details, "[$order] $id: ApiManager has no details for it (the route must exist for the refusal to mean anything)");
        $path = (string) $details['path'];
        $this->assertStringStartsWith('/clarion-app/plaid-integration/statements', $path, "[$order] premise: the documented path");
        $concrete = (string) preg_replace('/\{[^}]+\}/', '3f2504e0-4f89-41d3-9a0c-0305e82c3301', $path);

        foreach ([$concrete, '/api'.$concrete, $concrete.'?download=1', '/api'.$concrete.'?item_id=link-1'] as $form) {
            $verdict = ApiCallValidator::validate($id, (string) $details['method'], $form);
            $this->assertSame('reject', $verdict['status'], "[$order] $id as $form is refused: ".json_encode($verdict));
        }

        // The same path presented under an offered operation is refused too.
        $under = ApiCallValidator::validate('plaidIntegration.links.list', 'GET', '/api'.$concrete);
        $this->assertSame('reject', $under['status'], "[$order] and under the offered list's name");
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_two_statements_patterns_are_in_the_denylist_once_and_the_earlier_sixteen_are_unchanged(string $order): void
    {
        $this->boot_in($order);

        $denylist = config('llm-client.api_denylist');
        $this->assertIsArray($denylist);

        foreach (['/clarion-app/plaid-integration/statements*', '/api/clarion-app/plaid-integration/statements*'] as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] '$pattern' should be in api_denylist exactly once");
        }
        foreach ([...self::PACKAGE_PATTERNS, '/clarion-app/plaid-integration/investments*', '/api/clarion-app/plaid-integration/investments*'] as $pattern) {
            $this->assertSame(1, count(array_keys($denylist, $pattern, true)), "[$order] the earlier pattern '$pattern' is still there exactly once");
        }
        $ours = array_values(array_filter($denylist, fn ($pattern) => is_string($pattern) && str_contains($pattern, 'plaid-integration')));
        $this->assertCount(18, $ours, "[$order] the package contributes exactly eighteen patterns: ".json_encode($ours));
        foreach (self::SHIPPED_DEFAULTS as $pattern) {
            $this->assertContains($pattern, $denylist, "[$order] shipped default '$pattern' was lost");
        }
    }
}
