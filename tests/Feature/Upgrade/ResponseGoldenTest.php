<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Statements\StatementStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\ResponseFixtureRows;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * Every GET route answers what the Laravel 11 line answered over the same
 * rows: the same status and the same JSON text, byte for byte; the logo and
 * statement document routes the same status, headers and bytes. The rows are
 * either written now through the models, as the fixture's were, or put back
 * exactly as Laravel 11 stored them.
 */
class ResponseGoldenTest extends TestCase
{
    use ResponseFixtureRows;

    /** The headers the package sets on the binary answers. */
    private const BINARY_HEADERS = ['Content-Type', 'Content-Disposition', 'Cache-Control'];

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public static function rowSources(): array
    {
        return [
            'rows written now through the models' => ['models'],
            'rows as Laravel 11 stored them'      => ['stored'],
        ];
    }

    #[Test]
    #[DataProvider('rowSources')]
    public function every_get_route_answers_what_laravel_11_answered(string $source): void
    {
        $fixture = UpgradeFixtures::load('responses.json');
        $this->assertSame(self::RESPONSE_OWNER_ID, $fixture['owner']['id'], 'premise: the same owner');

        $owner = $source === 'models' ? $this->writeRowsThroughTheModels() : $this->putStoredRowsBack($fixture);

        $this->assertCount(17, $fixture['responses'], 'premise: 13 JSON answers and 4 binary ones');
        $expected = [];
        $actual = [];
        foreach ($fixture['responses'] as $recorded) {
            $name = $recorded['name'];
            if (array_key_exists('body', $recorded)) {
                $response = $this->actingAs($owner, 'api')->getJson($this->api($recorded['path']));
                $expected[$name] = ['status' => $recorded['status'], 'body' => $recorded['body'], 'json' => $recorded['json']];
                $actual[$name] = ['status' => $response->status(), 'body' => $response->getContent(), 'json' => self::sortKeys($response->json())];

                continue;
            }

            $response = $this->actingAs($owner, 'api')->get($this->api($recorded['path']));
            $base = $response->baseResponse;
            $bytes = $base instanceof StreamedResponse ? $response->streamedContent() : (string) $response->getContent();
            $headers = [];
            foreach (self::BINARY_HEADERS as $header) {
                $headers[$header] = $response->headers->get($header);
            }
            ksort($headers, SORT_STRING);
            $expected[$name] = ['status' => $recorded['status'], 'headers' => $recorded['headers'], 'body_base64' => $recorded['body_base64']];
            $actual[$name] = ['status' => $base->getStatusCode(), 'headers' => $headers, 'body_base64' => base64_encode($bytes)];
        }

        // Compared whole, so a difference shows every route it reaches.
        $this->assertSame($expected, $actual, 'every answer is the one Laravel 11 gave: status, JSON text and decoded JSON, or status, headers and bytes');
    }

    #[Test]
    public function both_listings_that_page_are_asked_across_a_boundary_between_two_rows_of_one_date(): void
    {
        $fixture = UpgradeFixtures::load('responses.json');
        $answers = array_column($fixture['responses'], null, 'name');

        foreach (['transactions', 'investments/transactions'] as $listing) {
            $first = $answers[$listing.' page 1 of 2']['json']['data'];
            $second = $answers[$listing.' page 2 of 2']['json']['data'];
            $this->assertCount(2, $first, "{$listing}: page 1 is full");
            $this->assertNotEmpty($second, "{$listing}: page 2 has the rest");
            $this->assertSame(end($first)['date'], $second[0]['date'], "{$listing}: the boundary falls between two rows of the same date");
        }
    }

    private function writeRowsThroughTheModels(): User
    {
        $owner = User::forceCreate([
            'id'       => self::RESPONSE_OWNER_ID,
            'name'     => 'Upgrade Fixture Owner',
            'email'    => 'upgrade-fixture-owner@example.test',
            'password' => 'not-a-real-hash',
        ]);
        $this->writeResponseRows();

        return $owner;
    }

    /** Every recorded row inserted raw, parents first, and the statement file written back. */
    private function putStoredRowsBack(array $fixture): User
    {
        foreach ($fixture['rows']['insert_order'] as $table) {
            foreach ($fixture['rows']['tables'][$table] as $row) {
                foreach ($fixture['base64_columns'][$table] ?? [] as $column) {
                    $row[$column] = $row[$column] === null ? null : base64_decode((string) $row[$column], true);
                }
                DB::table($table)->insert($row);
            }
        }

        $store = $this->app->make(StatementStore::class);
        foreach ($fixture['statement_files'] as $file) {
            file_put_contents($store->path($file['name']), base64_decode($file['base64'], true));
        }

        return User::findOrFail(self::RESPONSE_OWNER_ID);
    }

    /** The fixture keeps object keys sorted; lists keep their order. */
    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
