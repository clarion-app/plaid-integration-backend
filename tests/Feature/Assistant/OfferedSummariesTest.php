<?php

namespace Tests\Feature\Assistant;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * The five operations the assistant may use read as plain language, on their
 * unchanged methods and paths, in the generated description and in both of the
 * lists the assistant is offered from.
 */
class OfferedSummariesTest extends TestCase
{
    use GeneratesApiDescription;

    /** @var array<string, array{0: string, 1: string}> id => [method, path] (literal) */
    private const ALLOWED = [
        'plaidIntegration.transactions.list' => ['GET', '/clarion-app/plaid-integration/transactions'],
        'plaidIntegration.links.list'        => ['GET', '/clarion-app/plaid-integration/items'],
        'plaidIntegration.links.show'        => ['GET', '/clarion-app/plaid-integration/items/{id}'],
        'plaidIntegration.links.refresh'     => ['POST', '/clarion-app/plaid-integration/items/{id}/refresh'],
        'plaidIntegration.recurring.list'    => ['GET', '/clarion-app/plaid-integration/recurring'],
    ];

    /** Words and patterns no summary may contain (case-insensitive). */
    private const FORBIDDEN_WORDS = [
        'resource', 'FR-', 'SC-', 'contracts/', 'research', 'data-model', '.md', '§',
        'remove', 'delete', 'keys', 'credentials',
    ];

    /** @return array<string, ?string> id => summary, from the offered list */
    private function summariesFrom(array $offered): array
    {
        $byId = [];
        foreach ($offered as $operation) {
            $byId[$operation['operationId']] = $operation['summary'] ?? null;
        }

        return $byId;
    }

    /** @return array<string, array{operationId: ?string, summary: ?string, method: string, path: string}> keyed by "METHOD path" */
    private function describedByTriple(): array
    {
        $byTriple = [];
        foreach ($this->plaidOperations() as $operation) {
            $byTriple[$operation['method'].' '.$operation['path']] = $operation;
        }

        return $byTriple;
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_five_allowed_operations_are_offered_on_their_literal_method_and_path(string $order): void
    {
        $this->useBootOrder($order);
        $described = $this->describedByTriple();
        $offered = $this->summariesFrom($this->offered());
        $offeredForPackage = $this->summariesFrom($this->offeredForPackage());

        foreach (self::ALLOWED as $id => [$method, $path]) {
            $this->assertSame($id, $described["$method $path"]['operationId'] ?? null, "$id: carried by $method $path");
            $this->assertArrayHasKey($id, $offered, "$id: missing from the offered list");
            $this->assertArrayHasKey($id, $offeredForPackage, "$id: missing from the package's offered list");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_summary_is_one_short_plain_line(string $order): void
    {
        $this->useBootOrder($order);
        $offered = $this->summariesFrom($this->offered());
        $described = $this->describedByTriple();

        foreach (self::ALLOWED as $id => [$method, $path]) {
            foreach ([
                'description' => $described["$method $path"]['summary'] ?? null,
                'offered list' => $offered[$id] ?? null,
            ] as $where => $summary) {
                $this->assertIsString($summary, "$id: has no summary in the $where");
                $this->assertNotSame('', trim($summary), "$id: empty summary in the $where");
                $this->assertStringNotContainsString("\n", $summary, "$id: summary spans lines in the $where");
                $this->assertLessThanOrEqual(300, mb_strlen($summary), "$id: summary longer than 300 characters in the $where");

                foreach (self::FORBIDDEN_WORDS as $word) {
                    $this->assertStringNotContainsStringIgnoringCase($word, $summary, "$id: summary contains '$word' in the $where");
                }
                $this->assertDoesNotMatchRegularExpression('/\b[1-5]\d\d\b/', $summary, "$id: summary holds a three-digit status code in the $where");
                $this->assertDoesNotMatchRegularExpression('/\w+(Controller|Resource|Job)\b/', $summary, "$id: summary names a class in the $where");
            }
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function list_transactions_names_what_can_be_filtered(string $order): void
    {
        $this->useBootOrder($order);
        $id = 'plaidIntegration.transactions.list';
        $summary = (string) ($this->summariesFrom($this->offered())[$id] ?? '');

        foreach (['account', 'date', 'amount', 'channel', 'search'] as $concept) {
            $this->assertStringContainsStringIgnoringCase($concept, $summary, "$id: summary does not mention '$concept'");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function list_recurring_names_what_it_shows_and_what_can_be_narrowed(string $order): void
    {
        $this->useBootOrder($order);
        $id = 'plaidIntegration.recurring.list';
        $summary = (string) ($this->summariesFrom($this->offered())[$id] ?? '');

        foreach (['recurring', 'repeat', 'amount', 'currency', 'item_id', 'account_id', 'include_ended'] as $concept) {
            $this->assertStringContainsStringIgnoringCase($concept, $summary, "$id: summary does not mention '$concept'");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_link_operations_contain_the_word_links(string $order): void
    {
        $this->useBootOrder($order);
        $offered = $this->summariesFrom($this->offered());

        foreach (['plaidIntegration.links.list', 'plaidIntegration.links.show', 'plaidIntegration.links.refresh'] as $id) {
            $this->assertStringContainsStringIgnoringCase('links', (string) ($offered[$id] ?? ''), "$id: summary lacks the word 'links'");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function refresh_says_it_only_downloads_what_plaid_already_holds_and_starts_no_sign_in(string $order): void
    {
        $this->useBootOrder($order);
        $id = 'plaidIntegration.links.refresh';
        $summary = (string) ($this->summariesFrom($this->offered())[$id] ?? '');

        $this->assertStringContainsStringIgnoringCase('already', $summary, "$id: summary does not say Plaid already holds the data");
        $this->assertMatchesRegularExpression('/sign[- ]in/i', $summary, "$id: summary does not say no sign-in is started");
    }
}
