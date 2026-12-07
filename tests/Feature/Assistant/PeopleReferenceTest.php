<?php

namespace Tests\Feature\Assistant;

use ClarionApp\PlaidIntegration\Assistant\AssistantOffering;
use Dedoc\Scramble\Configuration\DocumentTransformers;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * The eleven operations the assistant is not offered stay in the description
 * for people: a plain first sentence, the closing line, and nothing else
 * about them changed.
 */
class PeopleReferenceTest extends TestCase
{
    use GeneratesApiDescription;

    private const CLOSING = 'Not offered to the assistant.';

    /** @var list<string> */
    private const HIDDEN = [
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

    /** @var list<string> */
    private const ALL_TWENTY = [
        'plaidIntegration.transactions.list',
        'plaidIntegration.links.list',
        'plaidIntegration.links.show',
        'plaidIntegration.links.refresh',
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
        'plaidIntegration.recurring.list',
        'plaidIntegration.recurring.show',
        'plaidIntegration.investments.list',
        'plaidIntegration.investments.transactions',
        'plaidIntegration.statements.list',
        'plaidIntegration.statements.document',
    ];

    /** @return array<string, array> id => operation, for the eleven */
    private function hidden(array $description): array
    {
        $byId = [];
        foreach ($this->plaidOperations($description) as $operation) {
            if (in_array($operation['operationId'], self::HIDDEN, true)) {
                $byId[$operation['operationId']] = $operation;
            }
        }
        $this->assertCount(11, $byId, 'all eleven hidden operations must be in the description');

        return $byId;
    }

    /** Add a callable that keeps the OpenApi object the generator built. */
    private function captureOpenApi(): \stdClass
    {
        $holder = new \stdClass();
        $holder->openApi = null;
        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) use ($holder) {
            $holder->openApi = $openApi;
        });

        return $holder;
    }

    private function removeOfferingFromConfig(): void
    {
        $property = new ReflectionProperty(DocumentTransformers::class, 'appends');
        $transformers = Scramble::configure()->documentTransformers;
        $property->setValue(
            $transformers,
            array_values(array_filter($property->getValue($transformers), fn ($t) => !$t instanceof AssistantOffering))
        );
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_hidden_operation_has_no_summary_and_a_description(string $order): void
    {
        $this->useBootOrder($order);

        foreach ($this->hidden($this->description()) as $id => $operation) {
            $this->assertSame('', (string) $operation['summary'], "[$order] $id: still has a summary");
            $this->assertNotSame('', trim((string) $operation['description']), "[$order] $id: has no description");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_hidden_operation_starts_with_one_plain_sentence(string $order): void
    {
        $this->useBootOrder($order);

        foreach ($this->hidden($this->description()) as $id => $operation) {
            $first = trim(preg_split('/\R\s*\R/', trim((string) $operation['description']))[0]);

            $this->assertNotSame('', $first, "[$order] $id: empty first paragraph");
            $this->assertNotSame(self::CLOSING, $first, "[$order] $id: the first paragraph is only the closing line");
            $this->assertStringNotContainsString("\n", $first, "[$order] $id: first paragraph is not one line");
            foreach (['FR-', 'SC-', 'contracts/', 'research', '.md', '§'] as $forbidden) {
                $this->assertStringNotContainsStringIgnoringCase($forbidden, $first, "[$order] $id: first paragraph contains '$forbidden'");
            }
            $this->assertDoesNotMatchRegularExpression('/\b[1-5]\d{2}\b/', $first, "[$order] $id: first paragraph has a status code");
            $this->assertDoesNotMatchRegularExpression('/\b\w*(Controller|Resource|Job)\b/', $first, "[$order] $id: first paragraph names a class");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function each_hidden_operation_ends_with_the_closing_line_exactly_once(string $order): void
    {
        $this->useBootOrder($order);

        foreach ($this->hidden($this->description()) as $id => $operation) {
            $description = rtrim((string) $operation['description']);

            $this->assertStringEndsWith(self::CLOSING, $description, "[$order] $id: does not end with the closing line");
            $this->assertSame(1, substr_count($description, self::CLOSING), "[$order] $id: closing line count");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function running_the_transformer_a_second_time_changes_nothing(string $order): void
    {
        $this->useBootOrder($order);
        $holder = $this->captureOpenApi();

        $first = $this->hidden($this->description());
        $this->assertInstanceOf(OpenApi::class, $holder->openApi, 'the generated OpenApi object was not captured');

        (new AssistantOffering())($holder->openApi);
        $second = $this->hidden($holder->openApi->toArray());

        foreach ($first as $id => $operation) {
            $this->assertSame($operation['description'], $second[$id]['description'], "[$order] $id: description changed on the second run");
            $this->assertSame('', (string) $second[$id]['summary'], "[$order] $id: summary came back");
            $this->assertSame(1, substr_count((string) $second[$id]['description'], self::CLOSING), "[$order] $id: closing line count after a second run");
            $this->assertStringEndsWith(self::CLOSING, rtrim((string) $second[$id]['description']), "[$order] $id: closing line moved");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function parameters_body_and_responses_equal_those_generated_without_the_transformer(string $order): void
    {
        $this->useBootOrder($order);

        $with = $this->hidden($this->description());

        $this->removeOfferingFromConfig();
        $without = $this->hidden($this->description());

        foreach ($without as $id => $operation) {
            foreach (['parameters', 'requestBody', 'responses'] as $part) {
                $this->assertEquals($operation[$part], $with[$id][$part], "[$order] $id: $part differs from the generation without the transformer");
            }
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function all_twenty_operations_are_in_the_description_with_text_for_people(string $order): void
    {
        $this->useBootOrder($order);

        $byId = [];
        foreach ($this->plaidOperations($this->description()) as $operation) {
            $byId[$operation['operationId']] = $operation;
        }

        foreach (self::ALL_TWENTY as $id) {
            $this->assertArrayHasKey($id, $byId, "[$order] $id: missing from the description");
            $text = trim((string) ($byId[$id]['description'] ?? '')).trim((string) ($byId[$id]['summary'] ?? ''));
            $this->assertNotSame('', $text, "[$order] $id: has neither a description nor a summary");
        }
        $this->assertCount(20, $byId, "[$order] the description must hold exactly the twenty Plaid operations");

        $summaries = [
            'plaidIntegration.investments.list'         => "List the owner's investment accounts with their current holdings and securities, grouped by link",
            'plaidIntegration.investments.transactions' => "List an investment account's transactions, newest first",
        ];
        foreach ($summaries as $id => $summary) {
            $description = rtrim((string) $byId[$id]['description']);
            $this->assertSame('', (string) $byId[$id]['summary'], "[$order] $id: hidden, so no summary");
            $this->assertStringStartsWith($summary, trim($description), "[$order] $id: starts with the text for people");
            $this->assertStringEndsWith(self::CLOSING, $description, "[$order] $id: ends with the closing line");
            $this->assertSame(1, substr_count($description, self::CLOSING), "[$order] $id: closing line count");
        }
    }
}
