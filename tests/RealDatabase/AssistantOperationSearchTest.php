<?php

namespace Tests\RealDatabase;

use ClarionApp\LlmClient\Jobs\ReindexOperationsJob;
use ClarionApp\LlmClient\Services\OperationsSearchService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;

/**
 * The assistant's real search, on MariaDB, over the index the real reindex job
 * builds from the generated description. Strict mode writes the summaries, so
 * a summary that does not fit its column fails here.
 *
 * The index table comes from the operation_search_index migrations the
 * installed llm-client ships (whatever their number), copied unchanged into a
 * temporary directory so only they, and not the rest of llm-client's
 * migrations, run against the throwaway database.
 */
#[Group('real-db')]
class AssistantOperationSearchTest extends RealDatabaseTestCase
{
    use GeneratesApiDescription;

    protected array $seedTables = ['operation_search_index'];

    private static ?string $migrationDirectory = null;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(self::indexMigrationDirectory());
    }

    /** A temporary directory holding the installed llm-client's operation_search_index migrations. */
    private static function indexMigrationDirectory(): string
    {
        if (self::$migrationDirectory !== null) {
            return self::$migrationDirectory;
        }

        $source = dirname(__DIR__, 2).'/vendor/clarion-app/llm-client/src/Migrations';
        $files = array_filter(glob($source.'/*.php') ?: [], fn (string $file) => str_contains(basename($file), 'operation_search_index'));
        if ($files === []) {
            throw new \RuntimeException("no operation_search_index migration found under {$source}");
        }

        $directory = sys_get_temp_dir().'/plaid-operation-index-migrations-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        foreach ($files as $file) {
            copy($file, $directory.'/'.basename($file));
        }

        return self::$migrationDirectory = $directory;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$migrationDirectory !== null) {
            foreach (glob(self::$migrationDirectory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir(self::$migrationDirectory);
            self::$migrationDirectory = null;
        }

        parent::tearDownAfterClass();
    }

    /** The index rebuilt by the real job; returns the search service built after it. */
    private function reindexAndSearcher(): OperationsSearchService
    {
        $this->assertReady();

        (new ReindexOperationsJob())->handle();
        $this->assertGreaterThan(0, DB::table('operation_search_index')->count(), 'the reindex wrote nothing');

        return new OperationsSearchService();
    }

    /** @return list<string> */
    private function ids(array $results): array
    {
        return array_map(fn ($row) => $row->operationId, $results);
    }

    #[Test]
    public function searching_for_transactions_finds_the_transaction_list(): void
    {
        $ids = $this->ids($this->reindexAndSearcher()->search('transactions'));

        $this->assertContains('plaidIntegration.transactions.list', $ids, 'search("transactions") returned: '.implode(', ', $ids));
    }

    #[Test]
    public function searching_for_links_finds_the_link_list_and_the_link_show(): void
    {
        $ids = $this->ids($this->reindexAndSearcher()->search('links'));

        $this->assertContains('plaidIntegration.links.list', $ids, 'search("links") returned: '.implode(', ', $ids));
        $this->assertContains('plaidIntegration.links.show', $ids, 'search("links") returned: '.implode(', ', $ids));
    }

    /** @return array<string, array{0: string}> */
    public static function wordsThatMustFindNoPlaidOperation(): array
    {
        return [
            'remove'      => ['remove'],
            'delete'      => ['delete'],
            'keys'        => ['keys'],
            'credentials' => ['credentials'],
        ];
    }

    #[DataProvider('wordsThatMustFindNoPlaidOperation')]
    #[Test]
    public function searching_for_removal_or_key_words_finds_no_plaid_operation(string $word): void
    {
        $results = $this->reindexAndSearcher()->search($word);

        $found = [];
        foreach ($results as $row) {
            $isPlaid = str_starts_with((string) $row->operationId, 'plaidIntegration.')
                || (string) $row->path === '/clarion-app/plaid-integration'
                || str_starts_with((string) $row->path, '/clarion-app/plaid-integration/');
            if ($isPlaid) {
                $found[] = $row->operationId;
            }
        }

        $this->assertSame([], $found, "search(\"$word\") returned Plaid operations: ".implode(', ', $found));
    }
}
