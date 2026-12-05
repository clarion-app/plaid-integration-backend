<?php

namespace Tests\Concerns;

use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\ClarionPackageServiceProvider;
use ClarionApp\Backend\Services\DocumentationService;
use ClarionApp\PlaidIntegration\PlaidIntegrationServiceProvider;
use Dedoc\Scramble\ScrambleServiceProvider;
use ReflectionClass;

/**
 * Generates the node's real API description inside the test application, in
 * the node's provider boot order and in the reverse order.
 *
 * Mechanism: testbench resolves providers in getPackageProviders(), which this
 * trait overrides to read $bootOrder. A test (or a data-provider-fed test)
 * calls useBootOrder(), which stores the order and rebuilds the application
 * with refreshApplication(); the next getPackageProviders() call applies it.
 *
 * Every application build first empties the process-wide statics the backend
 * keeps (ApiManager's description cache and the package registries of
 * ClarionPackageServiceProvider), so only the providers loaded for the case
 * are registered and nothing leaks in from another test class. That is process
 * hygiene; no production behaviour is replaced.
 *
 * Scramble's route filter and the package's controllers need
 * App\Http\Controllers\Controller to exist; defineEnvironment() in the base
 * test case declares that stub, the same approach the real-database base uses.
 *
 * Use it from a class extending Tests\TestCase.
 */
trait GeneratesApiDescription
{
    public const NODE_ORDER = 'node order (Plaid, Scramble)';
    public const REVERSE_ORDER = 'reverse (Scramble, Plaid)';

    /** The package's path prefix in the generated description (no "api" prefix). */
    public const PLAID_PATH = '/clarion-app/plaid-integration';

    protected string $bootOrder = self::NODE_ORDER;

    /** @var list<class-string> providers loaded after the two ordered ones */
    protected array $extraProviders = [];

    /** @return array<string, array{0: string}> */
    public static function bootOrders(): array
    {
        return [
            self::NODE_ORDER    => [self::NODE_ORDER],
            self::REVERSE_ORDER => [self::REVERSE_ORDER],
        ];
    }

    /**
     * Rebuild the application with the given order and extra providers.
     *
     * @param list<class-string> $extraProviders
     */
    protected function useBootOrder(string $order, array $extraProviders = []): void
    {
        $this->bootOrder = $order;
        $this->extraProviders = $extraProviders;
        $this->refreshApplication();
    }

    protected function getPackageProviders($app): array
    {
        $this->resetBackendStatics();

        $providers = $this->bootOrder === self::REVERSE_ORDER
            ? [ScrambleServiceProvider::class, PlaidIntegrationServiceProvider::class]
            : [PlaidIntegrationServiceProvider::class, ScrambleServiceProvider::class];

        return array_merge($providers, $this->extraProviders);
    }

    private function resetBackendStatics(): void
    {
        $targets = [
            [ApiManager::class, 'apiDocsCache', null],
            [ClarionPackageServiceProvider::class, 'packageOperations', []],
            [ClarionPackageServiceProvider::class, 'packageDescriptions', []],
            [ClarionPackageServiceProvider::class, 'customPrompts', []],
        ];

        foreach ($targets as [$class, $property, $empty]) {
            $reflection = new ReflectionClass($class);
            $reflection->getProperty($property)->setValue(null, $empty);
        }
    }

    /** The whole generated description, through the production entry point. */
    protected function description(): array
    {
        return (new DocumentationService())->getApiDocs();
    }

    /**
     * Every operation of the Plaid package in the description.
     *
     * @return list<array{method: string, path: string, operationId: ?string, summary: ?string, description: ?string, parameters: array, requestBody: ?array, responses: array}>
     */
    protected function plaidOperations(?array $description = null): array
    {
        $description ??= $this->description();
        $operations = [];

        foreach ($description['paths'] ?? [] as $path => $methods) {
            if ($path !== self::PLAID_PATH && !str_starts_with($path, self::PLAID_PATH.'/')) {
                continue;
            }
            foreach ($methods as $method => $details) {
                $operations[] = [
                    'method'      => strtoupper($method),
                    'path'        => $path,
                    'operationId' => $details['operationId'] ?? null,
                    'summary'     => $details['summary'] ?? null,
                    'description' => $details['description'] ?? null,
                    'parameters'  => $details['parameters'] ?? [],
                    'requestBody' => $details['requestBody'] ?? null,
                    'responses'   => $details['responses'] ?? [],
                ];
            }
        }

        return $operations;
    }

    /** ApiManager::getOperations(): what the assistant is offered. */
    protected function offered(): array
    {
        return ApiManager::getOperations();
    }

    /** The offered operations for the Plaid package, as the reindex job asks for them. */
    protected function offeredForPackage(): array
    {
        return ClarionPackageServiceProvider::getPackageOperations('@clarion-app/plaid-integration');
    }
}
