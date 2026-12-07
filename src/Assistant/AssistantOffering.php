<?php

namespace ClarionApp\PlaidIntegration\Assistant;

use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;

/**
 * Document transformer deciding which Plaid operations the assistant is
 * offered. Only the operations in ALLOWED are left alone. Every other Plaid
 * operation, including any added later, keeps its text for people but loses
 * its summary, which is what the assistant's operation list is built from.
 */
class AssistantOffering
{
    public const PREFIX = '/clarion-app/plaid-integration';

    public const CLOSING = 'Not offered to the assistant.';

    /** @var list<array{0: string, 1: string, 2: string}> operationId, method, path */
    public const ALLOWED = [
        ['plaidIntegration.transactions.list', 'GET', '/clarion-app/plaid-integration/transactions'],
        ['plaidIntegration.links.list', 'GET', '/clarion-app/plaid-integration/items'],
        ['plaidIntegration.links.show', 'GET', '/clarion-app/plaid-integration/items/{id}'],
        ['plaidIntegration.links.refresh', 'POST', '/clarion-app/plaid-integration/items/{id}/refresh'],
        ['plaidIntegration.recurring.list', 'GET', '/clarion-app/plaid-integration/recurring'],
    ];

    /**
     * Paths the assistant may never execute, in both the documented and the
     * served form. The confirmation patterns end in '*' so a link id that
     * cuts the refresh path short ("<id>/repaired?" or "<id>/repaired#") is
     * refused too wherever the validator sees the filled-in path.
     */
    public const DENYLIST_PATTERNS = [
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
        '/clarion-app/plaid-integration/investments*',
        '/api/clarion-app/plaid-integration/investments*',
        '/clarion-app/plaid-integration/statements*',
        '/api/clarion-app/plaid-integration/statements*',
    ];

    public function __invoke(OpenApi $openApi): void
    {
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                $documented = $this->normalise((string) ($operation->path !== '' ? $operation->path : $path->path));

                if (! $this->isPlaid($documented) && ! $this->isPlaid($this->normalise((string) $path->path))) {
                    continue;
                }

                if ($this->isAllowed($operation, $documented)) {
                    continue;
                }

                $this->hide($operation);
            }
        }
    }

    private function normalise(string $path): string
    {
        $path = '/'.ltrim($path, '/');

        return str_starts_with($path, '/api/') ? substr($path, 4) : $path;
    }

    private function isPlaid(string $path): bool
    {
        return $path === self::PREFIX || str_starts_with($path, self::PREFIX.'/');
    }

    private function isAllowed(Operation $operation, string $path): bool
    {
        foreach (self::ALLOWED as [$id, $method, $allowedPath]) {
            if ($operation->operationId === $id
                && strcasecmp($operation->method, $method) === 0
                && $path === $allowedPath) {
                return true;
            }
        }

        return false;
    }

    private function hide(Operation $operation): void
    {
        $description = trim($operation->description);

        if (! str_ends_with($description, self::CLOSING)) {
            $parts = [];
            $summary = trim($operation->summary);

            if ($summary !== '') {
                $parts[] = rtrim($summary, '.').'.';
            }
            if ($description !== '') {
                $parts[] = $description;
            }
            $parts[] = self::CLOSING;

            $operation->description(implode("\n\n", $parts));
        }

        $operation->summary('');
    }
}
