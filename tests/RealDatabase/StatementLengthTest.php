<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\RealDatabase\Concerns\MakesStatementLinks;
use Tests\RealDatabase\Concerns\RunsStatementDownloadsOnMariaDb;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\StatementCases;

/**
 * The text, id, number, date and size bounds of statements, and of every
 * other column this feature writes from a value Plaid or another feature
 * supplies, on strict MariaDB (G37, FR-031; the pattern of
 * InvestmentLengthTest). SQLite never enforces a length; the production
 * engine refuses an over-long string and an out-of-range number, so only a
 * real write through the real command and the real queued job proves the
 * writers stay inside every column.
 *
 * Plaid's answers, failures included, come from the package's real Guzzle
 * client against the local stand-in: Plaid-shaped bodies carrying 600
 * character multibyte text, over-long ids, out-of-range dates and errors with
 * a 300 character display_message.
 */
#[Group('real-db')]
class StatementLengthTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb, MakesStatementLinks, RunsStatementDownloadsOnMariaDb;

    protected array $seedTables = [
        'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
        'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institution_polls',
        'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    private const LIST_PATH = '/statements/list';
    private const REFRESH_PATH = '/statements/refresh';
    private const DOWNLOAD_PATH = '/statements/download';

    private ?PlaidStandInServer $server = null;
    private string $itemId = '';
    private Carbon $now;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    /** An owner with keys and a consented link whose checking account carries the stand-in's own id, history complete, never asked. */
    private function setUpLink(array $suffixes = ['checking']): void
    {
        $this->assertReady();
        $this->now = Carbon::parse('2026-12-06 10:00:00');
        $this->travelTo($this->now);
        $this->ownerWithKeys();
        $this->itemId = $this->standInLinkOnMariaDb('len', $suffixes);
        $this->server = $this->startStandInOnMariaDb();
        $this->server->scriptFor(self::LIST_PATH, ['mode' => 'statements_list']);
    }

    private function bind(float $timeout = 10.0): void
    {
        $this->server->bind($this->app, $timeout);
    }

    private function ask(): void
    {
        $this->assertSame(0, Artisan::call('plaid:check-statements'), 'the command exits 0');
    }

    /** Every queued download, by a real worker, until none is left. */
    private function work(int $max = 12): int
    {
        $ran = 0;
        while ($ran < $max && DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->count() > 0) {
            $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.statements_queue', 'default')]), 'the worker exits 0');
            $ran++;
        }

        return $ran;
    }

    /** Forget everything the previous request stored, so the next one is a first request. */
    private function forgetRows(): void
    {
        foreach (['plaid_statements', 'plaid_statement_downloads', 'plaid_statement_checks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'jobs'] as $table) {
            DB::table($table)->delete();
        }
        foreach (glob((string) config('plaid-integration.statements_path').'/*.cps') ?: [] as $file) {
            unlink($file);
        }
        $this->clearDownloadQueue();
    }

    private function check(): object
    {
        return DB::table('plaid_statement_checks')->where('plaid_item_id', $this->itemId)->sole();
    }

    private function assertWithin(string $table, array $columns, bool $needRows = true): void
    {
        if ($needRows) {
            $this->assertNotSame(0, DB::table($table)->count(), "premise: {$table} has rows to check");
        }
        foreach (DB::table($table)->get() as $row) {
            foreach ($columns as $column => $max) {
                $value = $row->{$column};
                if ($value !== null) {
                    $this->assertLessThanOrEqual($max, mb_strlen((string) $value, 'UTF-8'), "{$table}.{$column} within {$max} characters");
                    $this->assertTrue(mb_check_encoding((string) $value, 'UTF-8'), "{$table}.{$column} is valid UTF-8");
                }
            }
        }
    }

    private function assertEveryBound(): void
    {
        $this->assertWithin('plaid_statements', ['plaid_statement_id' => 128, 'document_state' => 24], needRows: false);
        $this->assertWithin('plaid_statement_checks', ['state' => 16, 'outcome' => 16, 'message' => 255, 'recent_requests' => 255, 'refresh_outcome' => 16]);
        $this->assertWithin('plaid_items', ['consented_products' => 255]);
        if (DB::table('plaid_statement_downloads')->count() > 0) {
            $this->assertWithin('plaid_statement_downloads', ['outcome' => 16, 'message' => 255, 'file_name' => 41]);
        }
        foreach (['plaid_action_memos' => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64]] as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                foreach ($columns as $column => $max) {
                    $this->assertLessThanOrEqual($max, mb_strlen((string) $row->{$column}, 'UTF-8'), "{$table}.{$column} within {$max}");
                }
            }
        }
        foreach (DB::table('plaid_item_sync_states')->get() as $row) {
            foreach (['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255] as $column => $max) {
                $this->assertLessThanOrEqual($max, mb_strlen((string) $row->{$column}, 'UTF-8'), "plaid_item_sync_states.{$column} within {$max}");
            }
        }
    }

    private function everyStoredText(): string
    {
        $text = '';
        foreach (['plaid_statement_checks', 'plaid_statement_downloads', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_item_sync_states', 'plaid_items', 'failed_jobs'] as $table) {
            $text .= (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
        }

        return $text;
    }

    #[Test]
    public function a_128_character_id_is_kept_and_a_129_character_non_ascii_or_empty_one_is_skipped(): void
    {
        $this->setUpLink();
        $this->server->scriptFor(self::LIST_PATH, ['mode' => 'statements_list', 'bad_ids' => true]);
        $this->bind();

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'the list was recorded on the strict engine');
        $ids = DB::table('plaid_statements')->pluck('plaid_statement_id')->all();
        $this->assertSame([str_repeat('b', 128)], $ids, 'only the 128-character id is kept');
        $this->assertSame(128, mb_strlen($ids[0]));
        $this->assertEveryBound();
    }

    #[Test]
    public function period_and_posted_date_bounds_are_stored_exactly_and_what_is_out_of_range_is_stored_null(): void
    {
        $this->setUpLink();
        $this->server->scriptFor(self::LIST_PATH, ['mode' => 'statements_list', 'no_statements' => true]);
        $this->server->changeStatements(['add' => array_map(fn (array $s) => ['account_id' => 'acc-checking', 'statement' => $s], [
            ['statement_id' => 'bound-low', 'month' => 1, 'year' => 1900, 'date_posted' => '1900-01-01'],
            ['statement_id' => 'bound-high', 'month' => 12, 'year' => 2199, 'date_posted' => '2199-12-31'],
            ['statement_id' => 'below', 'month' => 12, 'year' => 1899, 'date_posted' => '1899-12-31'],
            ['statement_id' => 'above', 'month' => 1, 'year' => 2200, 'date_posted' => '2200-01-01'],
            ['statement_id' => 'month-zero', 'month' => 0, 'year' => 2026, 'date_posted' => '2026-02-30'],
            ['statement_id' => 'no-date', 'month' => 6, 'year' => 2026, 'date_posted' => null],
        ])]);
        $this->bind();

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome);
        $row = fn (string $id) => DB::table('plaid_statements')->where('plaid_statement_id', $id)->sole();
        $shape = fn (string $id) => [$row($id)->period_year === null ? null : (int) $row($id)->period_year, $row($id)->period_month === null ? null : (int) $row($id)->period_month, $row($id)->posted_on === null ? null : substr((string) $row($id)->posted_on, 0, 10)];
        $this->assertSame([1900, 1, '1900-01-01'], $shape('bound-low'));
        $this->assertSame([2199, 12, '2199-12-31'], $shape('bound-high'));
        $this->assertSame([null, null, null], $shape('below'), 'one year under the bound is unknown, not an error');
        $this->assertSame([null, null, null], $shape('above'), 'one year over the bound is unknown, not an error');
        $this->assertSame([null, null, null], $shape('month-zero'), 'a month of 0 and an impossible date are unknown');
        $this->assertSame([2026, 6, null], $shape('no-date'));
        $this->assertSame(6, DB::table('plaid_statements')->count(), 'every statement was recorded');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_stored_document_has_a_file_name_within_41_characters_and_every_write_of_a_download_record_is_accepted(): void
    {
        $this->setUpLink();
        $this->bind();
        $this->ask();
        $this->assertSame(4, DB::table('plaid_statements')->count(), 'premise: the stand-in lists four statements for the checking account');

        $this->assertGreaterThan(0, $this->work());

        $names = DB::table('plaid_statement_downloads')->where('outcome', 'stored')->pluck('file_name')->all();
        $this->assertNotEmpty($names, 'premise: a document was stored');
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(41, strlen($name));
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.cps$/', $name);
        }
        $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'no job failed on the strict engine');
        $this->assertEveryBound();
    }

    #[Test]
    public function recent_requests_with_four_entries_fits_its_column_and_the_fifth_claim_is_refused(): void
    {
        $this->setUpLink();
        $this->server->scriptFor(self::LIST_PATH, ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => StatementCases::display()]);
        $this->bind();

        foreach ([0, 61, 122, 183] as $minutes) {
            $this->travelTo($this->now->copy()->addMinutes($minutes));
            $this->ask();
        }

        $entries = json_decode((string) $this->check()->recent_requests, true);
        $this->assertIsArray($entries);
        $this->assertCount(4, $entries, 'four requests in the window');
        $this->assertLessThanOrEqual(255, strlen((string) $this->check()->recent_requests));
        $this->travelTo($this->now->copy()->addMinutes(244));
        $this->ask();
        $this->assertCount(4, $this->server->requests() ? array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::LIST_PATH) : [], 'a fifth request inside the day is never made');
        $this->assertEveryBound();
    }

    #[Test]
    public function every_catalogue_sentence_of_a_failed_list_and_a_failed_download_is_stored_whole(): void
    {
        $this->setUpLink();
        $written = 0;
        $sentences = [];

        foreach (StatementCases::table() as $name => $case) {
            if ($case['kind'] === 'link' || $case['behaviour'] === null || isset($case['timeout'])) {
                continue;
            }
            $this->forgetRows();
            $this->server->scriptFor(self::LIST_PATH, $case['behaviour']);
            $this->bind();
            $this->ask();

            $check = $this->check();
            $this->assertSame($case['sentence'][0], $check->message, "the list sentence of {$name} is stored whole");
            $this->assertSame($case['outcome'], $check->outcome);
            $this->assertLessThanOrEqual(255, mb_strlen((string) $check->message));
            $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'statements')->first();
            if ($case['memo'] !== null) {
                $this->assertNotNull($memo, "the memo for {$name}");
                $this->assertSame([$case['memo'], $case['sentence'][0]], [$memo->kind, $memo->message], 'the memo holds the same sentence whole');
            } else {
                $this->assertNull($memo, "no memo for {$name}");
            }
            $sentences[(string) $case['sentence'][0]] = true;
            $written++;
            $this->travel(8)->days();

            // The same answer on the document request, for a link whose list was fine.
            $this->forgetRows();
            $this->server->scriptFor(self::LIST_PATH, ['mode' => 'statements_list']);
            $this->server->scriptFor(self::DOWNLOAD_PATH, $case['behaviour']);
            $this->bind();
            $this->ask();
            $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->count(), 'premise: a download is queued');
            $this->work(1);
            $download = DB::table('plaid_statement_downloads')->where('plaid_item_id', $this->itemId)->orderBy('first_attempt_at')->first();
            $this->assertNotNull($download, "premise: the download of {$name} was recorded");
            $expected = ($case['behaviour']['mode'] ?? '') === 'ok_json' ? StatementResource::NOT_PDF_MESSAGE : $case['sentence'][1];
            $this->assertSame($expected, $download->message, "the download sentence of {$name} is stored whole");
            $this->assertLessThanOrEqual(255, mb_strlen((string) $download->message));
            $sentences[(string) $expected] = true;
            $written++;
            $this->travel(8)->days();
            $this->server->scriptFor(self::DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        }

        $this->assertGreaterThanOrEqual(30, $written, 'premise: every non-link answer ran on both requests');
        $this->assertGreaterThanOrEqual(14, count($sentences), 'premise: every distinct sentence was written at least once');
        $this->assertStringNotContainsString(trim(StatementCases::DISPLAY), $this->everyStoredText());
        $this->assertEveryBound();
    }

    #[Test]
    public function a_link_error_writes_the_links_own_sentence_into_the_sync_state_and_the_check_row_and_stops_the_link(): void
    {
        $this->setUpLink();
        $this->server->scriptFor(self::LIST_PATH, StatementCases::table()['link ITEM_LOGIN_REQUIRED']['behaviour']);
        $this->bind();

        $this->ask();

        $check = $this->check();
        $this->assertSame('link_error', $check->outcome, 'a link_error outcome fits its column');
        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('needs_attention', $state->status);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $state->last_error_message));
        $this->assertSame($state->last_error_message, $check->message, 'the link\'s own sentence');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_300_character_multibyte_display_message_and_an_over_long_error_code_never_reach_a_column_on_any_request(): void
    {
        $this->setUpLink();
        $hostile = ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'API_ERROR', 'error_code' => str_repeat('E', 70),
            'display_message' => str_repeat('é', 300), 'error_message' => str_repeat('😀', 300)];

        // The list.
        $this->server->scriptFor(self::LIST_PATH, $hostile);
        $this->bind();
        $this->ask();
        $check = $this->check();
        $this->assertNotSame('requesting', $check->state);
        $this->assertSame(['failed', StatementCases::PLAIN['list']], [$check->outcome, $check->message], 'the sentence, never Plaid\'s text');

        // The refresh, after a list of an old statement, and the document.
        $this->forgetRows();
        $this->server->scriptFor(self::LIST_PATH, ['mode' => 'statements_list', 'no_statements' => true]);
        $this->server->changeStatements(['add' => [['account_id' => 'acc-checking', 'statement' => ['statement_id' => 'old', 'month' => 1, 'year' => 2026, 'date_posted' => '2026-01-31']]]]);
        $this->server->scriptFor(self::REFRESH_PATH, $hostile);
        $this->server->scriptFor(self::DOWNLOAD_PATH, $hostile);
        $this->bind();
        $this->ask();
        $this->travel(25)->hours();
        $this->ask();
        $this->assertSame('failed', $this->check()->refresh_outcome, 'the stale account\'s refresh was asked and failed');
        $this->work(2);
        $download = DB::table('plaid_statement_downloads')->first();
        $this->assertNotNull($download);
        $this->assertSame(StatementCases::PLAIN['download'], $download->message);

        $stored = $this->everyStoredText();
        $this->assertStringNotContainsString('é', $stored, 'none of Plaid\'s display_message is stored');
        $this->assertStringNotContainsString('😀', $stored, 'nor its error_message');
        $this->assertStringNotContainsString(str_repeat('E', 65), $stored, 'an over-long code is dropped or cut, never stored whole');
        $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all());
        $this->assertEveryBound();
    }

    #[Test]
    public function a_list_whose_answer_carries_600_character_multibyte_text_is_recorded_and_none_of_it_is_stored(): void
    {
        $this->setUpLink();
        $this->server->scriptFor(self::LIST_PATH, ['mode' => 'statements_list', 'long_text' => true]);
        $this->bind();

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome);
        $this->assertSame(4, DB::table('plaid_statements')->count());
        $this->assertStringNotContainsString('é', (string) json_encode(DB::table('plaid_statements')->get(), JSON_UNESCAPED_UNICODE), 'no name or text of the answer is stored');
        $this->assertEveryBound();
    }

    #[Test]
    public function an_institutions_supports_statements_is_written_true_false_and_left_null_by_a_health_check(): void
    {
        $this->setUpLink();
        $cases = [
            'ins_yes'     => [PlaidResponses::institution('ins_yes', products: ['statements', 'transactions'])['body'], 1],
            'ins_no'      => [PlaidResponses::institution('ins_no', products: ['transactions'])['body'], 0],
            'ins_unknown' => [PlaidResponses::institution('ins_unknown', omit: ['institution.products'])['body'], null],
        ];

        foreach ($cases as $institutionId => [$body, $expected]) {
            DB::table('plaid_item_health_polls')->delete();
            DB::table('plaid_institution_polls')->delete();
            DB::table('plaid_items')->where('id', $this->itemId)->update(['institution_id' => $institutionId]);
            $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['transactions']]);
            $this->server->scriptFor('/institutions/get_by_id', ['mode' => 'ok_json', 'body' => $body]);
            $this->bind();

            $this->assertSame(0, Artisan::call('plaid:check-health'), "{$institutionId}: every write succeeded");

            $row = DB::table('plaid_institutions')->where('user_id', $this->userId)->where('institution_id', $institutionId)->first();
            $this->assertNotNull($row, "{$institutionId}: the institution was written");
            $this->assertSame($expected, $row->supports_statements === null ? null : (int) $row->supports_statements, "{$institutionId}: supports_statements");
            $this->travel(2)->days();
        }
    }

    #[Test]
    public function a_removal_with_statements_and_a_stored_document_is_accepted_by_the_strict_engine(): void
    {
        $this->setUpLink();
        $this->server->scriptFor('/item/remove', ['mode' => 'ok_json', 'body' => PlaidResponses::itemRemove()['body']]);
        $this->bind();
        $this->ask();
        $this->work(1);
        $this->assertSame(1, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: a document is stored');
        $this->clearDownloadQueue();

        $this->actingAs($this->ownerUser(), 'api')
            ->deleteJson('/api/clarion-app/plaid-integration/items/'.$this->itemId.'?keep_data=false')
            ->assertStatus(202);
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--queue' => (string) config('plaid-integration.queue', 'default')]));

        $this->assertSame([], DB::table('failed_jobs')->pluck('exception')->all(), 'the removal job did not fail on the strict engine');
        $this->assertSame('disconnected', DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('status'));
        $this->assertSame([null, null], [DB::table('plaid_statement_checks')->where('plaid_item_id', $this->itemId)->value('download_attempt_id'), DB::table('plaid_statement_checks')->where('plaid_item_id', $this->itemId)->value('download_queued_at')], 'the check row\'s download fields are cleared');
        $this->assertEveryBound();
    }

    #[Test]
    public function every_sentence_the_statements_feature_can_show_is_at_most_255_characters(): void
    {
        $checked = 0;
        $check = function (string $where, mixed $value) use (&$checked): void {
            foreach ((array) $value as $key => $sentence) {
                if (is_string($sentence)) {
                    $this->assertLessThanOrEqual(255, mb_strlen($sentence), "{$where}[{$key}]");
                    $checked++;
                }
            }
        };
        $actions = [OnDemandCatalog::ACTION_STATEMENTS, OnDemandCatalog::ACTION_STATEMENTS_LIST, OnDemandCatalog::ACTION_STATEMENTS_REFRESH, OnDemandCatalog::ACTION_STATEMENT_DOWNLOAD];
        foreach ((new \ReflectionClass(OnDemandCatalog::class))->getConstants() as $name => $value) {
            if (is_array($value)) {
                $check("OnDemandCatalog::{$name}", array_intersect_key($value, array_flip($actions)));
            }
        }
        foreach ((new \ReflectionClass(ConsentCatalog::class))->getConstants() as $name => $value) {
            if (is_array($value)) {
                $check("ConsentCatalog::{$name}", array_intersect_key($value, ['statements' => true]));
            }
        }
        foreach ([StatementStatus::class, StatementResource::class, StatementCases::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                if (is_string($value) && (str_ends_with($name, 'MESSAGE') || $class === StatementCases::class)) {
                    $check("{$class}::{$name}", $value);
                }
            }
        }
        $this->assertGreaterThan(40, $checked, 'premise: the sentences of all four actions and both screens were checked');
    }
}
