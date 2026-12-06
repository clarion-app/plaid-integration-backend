<?php

namespace Tests\Feature\Assistant;

use ClarionApp\Backend\ApiManager;
use ClarionApp\LlmClient\Jobs\ReindexOperationsJob;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\DeclaresOperationIndexTable;
use Tests\Concerns\GeneratesApiDescription;
use Tests\TestCase;

/**
 * What the assistant's search index holds for the Plaid package after the real
 * reindex job has run over the generated description.
 */
class OperationIndexTest extends TestCase
{
    use DeclaresOperationIndexTable;
    use GeneratesApiDescription;

    private const PACKAGE = '@clarion-app/plaid-integration';

    private const ALLOWED = [
        'plaidIntegration.transactions.list',
        'plaidIntegration.links.list',
        'plaidIntegration.links.show',
        'plaidIntegration.links.refresh',
        'plaidIntegration.recurring.list',
    ];

    private const TRANSACTION_PARAMETERS = ['account_id', 'from', 'to', 'min_amount', 'max_amount', 'q'];

    private const RECURRING_PARAMETERS = ['item_id', 'account_id', 'include_ended'];

    /** Boot in the given order, build the index with the real job, and return the Plaid rows. */
    private function reindexed(string $order): array
    {
        $this->useBootOrder($order);
        $this->declareOperationIndexTable();

        (new ReindexOperationsJob())->handle();

        $byPackage = DB::table('operation_search_index')->where('package_name', self::PACKAGE)->orderBy('operation_id')->get();
        $byPath = DB::table('operation_search_index')
            ->where(function ($query) {
                $query->where('path', self::PLAID_PATH)->orWhere('path', 'like', self::PLAID_PATH.'/%');
            })
            ->orderBy('operation_id')
            ->get();

        $this->assertSame(
            $byPackage->pluck('operation_id')->all(),
            $byPath->pluck('operation_id')->all(),
            'the rows selected by package name and by path under '.self::PLAID_PATH.' differ'
        );

        return $byPackage->keyBy('operation_id')->all();
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_five_allowed_operations_are_indexed_with_their_summaries(string $order): void
    {
        $rows = $this->reindexed($order);
        $summaries = [];
        foreach ($this->plaidOperations() as $operation) {
            $summaries[$operation['operationId']] = $operation['summary'];
        }

        foreach (self::ALLOWED as $id) {
            $this->assertArrayHasKey($id, $rows, "$id: has no row in operation_search_index");
            $this->assertNotSame('', (string) $summaries[$id], "$id: the description has no summary to index");
            $this->assertSame($summaries[$id], $rows[$id]->summary, "$id: the indexed summary differs from the generated one");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function searchable_text_holds_the_words_a_person_would_search_for(string $order): void
    {
        $rows = $this->reindexed($order);

        $expected = [
            'plaidIntegration.transactions.list' => 'transactions',
            'plaidIntegration.links.list'        => 'links',
            'plaidIntegration.links.show'        => 'links',
            'plaidIntegration.links.refresh'     => 'links',
            'plaidIntegration.recurring.list'    => 'recurring',
        ];
        foreach ($expected as $id => $word) {
            $this->assertArrayHasKey($id, $rows, "$id: has no row in operation_search_index");
            $this->assertStringContainsStringIgnoringCase($word, $rows[$id]->searchable_text, "$id: searchable_text lacks '$word'");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_transactions_filters_are_in_the_indexed_parameters_and_the_operation_details(string $order): void
    {
        $rows = $this->reindexed($order);
        $id = 'plaidIntegration.transactions.list';

        $this->assertArrayHasKey($id, $rows, "$id: has no row in operation_search_index");
        $schema = json_decode((string) $rows[$id]->param_schema, true) ?: [];
        $indexed = array_keys($schema['query'] ?? []);

        $details = ApiManager::getOperationDetails($id);
        $this->assertNotEmpty((array) $details, "$id: ApiManager has no details");
        $fromDetails = array_column($details['details']['parameters'] ?? [], 'name');

        foreach (self::TRANSACTION_PARAMETERS as $name) {
            $this->assertContains($name, $indexed, "$id: indexed param_schema lacks '$name'");
            $this->assertContains($name, $fromDetails, "$id: getOperationDetails lacks '$name'");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function the_recurring_filters_are_in_the_indexed_parameters_and_the_operation_details(string $order): void
    {
        $rows = $this->reindexed($order);
        $id = 'plaidIntegration.recurring.list';

        $this->assertArrayHasKey($id, $rows, "$id: has no row in operation_search_index");
        $schema = json_decode((string) $rows[$id]->param_schema, true) ?: [];
        $indexed = array_keys($schema['query'] ?? []);

        $details = ApiManager::getOperationDetails($id);
        $this->assertNotEmpty((array) $details, "$id: ApiManager has no details");
        $fromDetails = array_column($details['details']['parameters'] ?? [], 'name');

        foreach (self::RECURRING_PARAMETERS as $name) {
            $this->assertContains($name, $indexed, "$id: indexed param_schema lacks '$name'");
            $this->assertContains($name, $fromDetails, "$id: getOperationDetails lacks '$name'");
        }
    }

    #[DataProvider('bootOrders')]
    #[Test]
    public function only_the_five_allowed_operations_are_indexed_and_none_mentions_removal_or_keys(string $order): void
    {
        $rows = $this->reindexed($order);

        $indexed = array_keys($rows);
        sort($indexed);
        $expected = self::ALLOWED;
        sort($expected);

        $this->assertSame(
            [[], []],
            [array_values(array_diff($indexed, $expected)), array_values(array_diff($expected, $indexed))],
            "[$order] indexed Plaid ids: extras (first list) and missing (second list) must both be empty; indexed = ".implode(', ', $indexed)
        );

        foreach ($rows as $id => $row) {
            foreach (['remove', 'delete', 'keys', 'credentials'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, (string) $row->searchable_text, "[$order] $id: searchable_text contains '$word'");
            }
        }
    }
}
