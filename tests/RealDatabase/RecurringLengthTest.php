<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecurringCases;

/**
 * Spec 143 T070 (G12, FR-020, FR-027, quickstart section 12; the pattern of
 * spec 142's OnDemandLengthTest): the text, id and money bounds of recurring
 * streams on strict MariaDB. SQLite never enforces a length; the production
 * engine refuses an over-long string, so only a real write through the real
 * command proves the writer stays inside every column.
 *
 * Plaid's answers come from the package's real Guzzle client against the
 * local stand-in: Plaid-shaped bodies carrying 600-character multibyte text,
 * over-long ids and amounts, and errors with a 300-character multibyte
 * display_message and an error_code longer than 64 characters.
 */
#[Group('real-db')]
class RecurringLengthTest extends RealDatabaseTestCase
{
    use MakesHealthLinks;

    private const STREAMS_PATH = '/transactions/recurring/get';

    protected array $seedTables = [
        'plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos',
    ];

    private ?PlaidStandInServer $server = null;
    private string $itemId = '';
    private Carbon $now;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    /** An owner with keys and a live link whose first history is complete and which has never been asked. */
    private function setUpLink(): void
    {
        $this->assertReady();
        $this->now = Carbon::parse('2026-12-05 10:00:00');
        $this->travelTo($this->now);
        $this->ownerWithKeys();
        $this->itemId = $this->makeLink('len', 'ins_len');
        PlaidItemSyncState::where('plaid_item_id', $this->itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);
        $this->server = PlaidStandInServer::start();
    }

    private function standIn(array $behaviour): void
    {
        $this->server->scriptFor(self::STREAMS_PATH, $behaviour);
        $this->server->bind($this->app);
    }

    /** Plaid's body: the given outflow streams, no inflow. */
    private function answerWith(array $outflow, array $inflow = []): void
    {
        $this->standIn(['mode' => 'ok_json', 'body' => PlaidResponses::recurringGet($inflow, $outflow)['body']]);
    }

    /** Forget the previous request's rows, so the next one is a first request (no interval, no memo, no streams). */
    private function forgetRows(): void
    {
        foreach (['plaid_recurring_streams', 'plaid_recurring_checks', 'plaid_action_memos'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function ask(): void
    {
        $this->assertSame(0, Artisan::call('plaid:check-recurring'), 'the command exits 0');
    }

    private function check(): object
    {
        return DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->sole();
    }

    private function streamOf(string $plaidStreamId): object
    {
        return DB::table('plaid_recurring_streams')->where('id', DeterministicId::recurringStream($this->userId, $plaidStreamId))->sole();
    }

    private function assertWithin(string $table, array $columns): void
    {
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
        $this->assertWithin('plaid_recurring_streams', [
            'plaid_stream_id' => 64, 'direction' => 8, 'description' => 512, 'merchant_name' => 255, 'frequency' => 16,
            'category_primary' => 128, 'category_detailed' => 128, 'average_currency_code' => 16, 'last_currency_code' => 16,
            'plaid_status' => 24, 'end_reason' => 16,
        ]);
        $this->assertWithin('plaid_recurring_checks', ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64]);
        $this->assertWithin('plaid_action_memos', ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64]);
        $this->assertWithin('plaid_item_sync_states', ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255]);
    }

    #[Test]
    public function six_hundred_multibyte_characters_are_cut_at_each_bound_inside_four_byte_runs_and_stored(): void
    {
        $this->setUpLink();
        // Two-, three- and four-byte characters, so every cut point falls inside a run of four-byte ones.
        $text = 'é€'.str_repeat('😀', 598);
        $this->assertSame(600, mb_strlen($text));
        $this->answerWith([PlaidResponses::stream([
            'stream_id' => 'LONG-TEXT', 'description' => $text, 'merchant_name' => $text,
            'personal_finance_category' => ['primary' => $text, 'detailed' => $text],
        ])]);

        $this->ask();

        $this->assertCount(1, $this->server->requests(), 'premise: the real client met the long answer');
        $this->assertSame('ok', $this->check()->outcome, 'the write succeeded on strict MariaDB');
        $stream = $this->streamOf('LONG-TEXT');
        $this->assertSame(mb_substr($text, 0, 512), $stream->description, 'the description is cut at 512 characters');
        $this->assertSame(mb_substr($text, 0, 255), $stream->merchant_name, 'the merchant at 255');
        $this->assertSame(mb_substr($text, 0, 128), $stream->category_primary, 'the primary category at 128');
        $this->assertSame(mb_substr($text, 0, 128), $stream->category_detailed, 'the detailed category at 128');
        $this->assertSame(512, mb_strlen($stream->description));
        $this->assertEveryBound();
    }

    #[Test]
    public function a_65_character_stream_id_skips_that_stream_and_the_run_stores_the_others(): void
    {
        $this->setUpLink();
        $this->answerWith([
            PlaidResponses::stream(['stream_id' => 'GOOD-ONE', 'description' => 'GOOD ONE']),
            PlaidResponses::stream(['stream_id' => str_repeat('s', 65), 'description' => 'TOO LONG ID']),
            PlaidResponses::stream(['stream_id' => str_repeat('t', 64), 'description' => 'LONGEST ID']),
            PlaidResponses::stream(['stream_id' => 'GOOD-TWO', 'description' => 'GOOD TWO']),
        ]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'the run continued');
        $this->assertEqualsCanonicalizing(['GOOD ONE', 'GOOD TWO', 'LONGEST ID'], DB::table('plaid_recurring_streams')->pluck('description')->all(), 'the 65-character id is skipped, the 64-character one kept');
        $this->assertSame(0, DB::table('plaid_recurring_streams')->where('description', 'TOO LONG ID')->count());
        $this->assertEveryBound();
    }

    #[Test]
    public function transaction_ids_drop_the_invalid_ones_and_keep_the_newest_500_within_the_column(): void
    {
        $this->setUpLink();
        $ids = array_map(fn (int $n) => sprintf('txn-%04d-', $n).str_repeat('x', 40), range(1, 600));
        $this->answerWith([
            PlaidResponses::stream(['stream_id' => 'MANY-IDS', 'transaction_ids' => [str_repeat('i', 70), ...$ids, str_repeat('j', 65)]]),
            PlaidResponses::stream(['stream_id' => 'ONLY-BAD', 'transaction_ids' => [str_repeat('k', 70), 'has space', '']]),
        ]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome);
        $stored = $this->streamOf('MANY-IDS')->transaction_ids;
        $this->assertSame(json_encode(array_slice($ids, -500), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $stored, 'the 70- and 65-character ids are dropped, then the newest 500 kept, in order');
        $this->assertCount(500, json_decode($stored, true));
        $this->assertLessThan(16 * 1024 * 1024, strlen($stored), 'the JSON string fits mediumtext');
        $this->assertSame('[]', $this->streamOf('ONLY-BAD')->transaction_ids, 'a stream whose ids are all invalid keeps none');
        $this->assertEveryBound();
    }

    #[Test]
    public function money_and_dates_are_exact_or_null_never_an_error(): void
    {
        $this->setUpLink();
        $money = fn (string $amount, ?string $iso = 'USD', ?string $unofficial = null) => ['amount' => $amount, 'iso_currency_code' => $iso, 'unofficial_currency_code' => $unofficial];
        $this->answerWith([
            PlaidResponses::stream(['stream_id' => 'EXACT', 'average_amount' => $money('123456789012345.1234'), 'last_amount' => $money('-123456789012345.1234')]),
            PlaidResponses::stream(['stream_id' => 'TOO-BIG', 'average_amount' => $money('12345678901234567890'), 'last_amount' => $money('1234567890123456.0001')]),
            PlaidResponses::stream(['stream_id' => 'BAD-DATES', 'first_date' => '2026-02-30', 'last_date' => '2026-13-01', 'predicted_next_date' => 'next tuesday']),
            PlaidResponses::stream(['stream_id' => 'UNOFFICIAL', 'average_amount' => $money('5.5', null, 'ABCDEFGHIJKLMNOP'), 'last_amount' => $money('6', null, 'ABCDEFGHIJKLMNOPQRSTUV')]),
        ]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'every write was accepted by strict MariaDB');
        $exact = $this->streamOf('EXACT');
        $this->assertSame('123456789012345.1234', (string) $exact->average_amount, '15 digits before the point and 4 after, stored exactly');
        $this->assertSame('-123456789012345.1234', (string) $exact->last_amount);
        $big = $this->streamOf('TOO-BIG');
        $this->assertNull($big->average_amount, 'a 20-digit amount does not fit decimal(19,4): null');
        $this->assertNull($big->last_amount, 'nor does a 16-digit integer part');
        $dates = $this->streamOf('BAD-DATES');
        $this->assertNull($dates->first_date);
        $this->assertNull($dates->last_date);
        $this->assertNull($dates->predicted_next_date);
        $unofficial = $this->streamOf('UNOFFICIAL');
        $this->assertSame('ABCDEFGHIJKLMNOP', $unofficial->average_currency_code, 'a 16-character unofficial code fits');
        $this->assertSame(0, (int) $unofficial->average_currency_is_official);
        $this->assertSame('ABCDEFGHIJKLMNOP', $unofficial->last_currency_code, 'a longer one is cut at 16');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_300_character_multibyte_display_message_and_an_over_long_error_code_never_reach_a_column(): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'API_ERROR', 'error_code' => str_repeat('E', 70),
            'display_message' => str_repeat('é', 300), 'error_message' => str_repeat('😀', 300)]);

        $this->ask();

        $this->assertCount(1, $this->server->requests(), 'premise: the real client met the long answer');
        $check = $this->check();
        $this->assertSame(['idle', 'failed'], [$check->state, $check->outcome], 'the write succeeded on strict MariaDB');
        $this->assertSame(RecurringCases::PLAIN, $check->message, 'the sentence, never Plaid\'s text');
        $this->assertLessThanOrEqual(64, mb_strlen((string) $check->last_error_code), 'the over-long code is dropped or cut, never stored whole');
        $this->assertStringNotContainsString(str_repeat('E', 65), (string) $check->last_error_code);
        $text = (string) json_encode([DB::table('plaid_recurring_checks')->get(), DB::table('plaid_action_memos')->get(), DB::table('plaid_item_sync_states')->get()], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('é', $text, 'none of Plaid\'s display_message is stored');
        $this->assertStringNotContainsString('😀', $text, 'nor its error_message');
        $this->assertEveryBound();
    }

    #[Test]
    public function every_catalogue_sentence_is_stored_whole_in_the_check_row_and_the_memo_and_a_link_error_in_the_sync_state(): void
    {
        $this->setUpLink();
        $written = 0;
        $sentences = [];

        foreach (RecurringCases::table() as $name => $case) {
            if ($case['kind'] === 'link' || $case['behaviour'] === null || isset($case['timeout'])) {
                continue;
            }
            $this->forgetRows();
            $this->standIn($case['behaviour'] + (($case['behaviour']['mode'] ?? '') === 'plaid_error' ? ['display_message' => str_repeat('é', 300)] : []));
            $this->ask();

            $check = $this->check();
            $this->assertSame($case['outcome'], $check->outcome, "outcome for {$name}");
            $this->assertSame($case['message'], $check->message, "the sentence for {$name} is stored whole");
            $this->assertLessThanOrEqual(255, mb_strlen((string) $check->message));
            $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'recurring_streams')->first();
            if ($case['memo'] !== null) {
                $this->assertNotNull($memo, "the memo for {$name}");
                $this->assertSame($case['message'], $memo->message, 'the memo holds the same sentence whole');
                $this->assertSame($case['memo'], $memo->kind);
            } else {
                $this->assertNull($memo, "no memo for {$name}");
            }
            $sentences[$case['message']] = true;
            $written++;
            $this->travel(25)->hours();
        }

        $this->assertGreaterThanOrEqual(10, $written, 'premise: every non-link answer ran');
        $this->assertGreaterThanOrEqual(7, count($sentences), 'premise: every distinct sentence was written at least once');
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count(), 'no answer stored a stream');

        // A link error writes the link's own sentence into the sync state and the check row, and ends the link's use.
        $this->forgetRows();
        $this->standIn(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => str_repeat('é', 300)]);
        $this->ask();
        $check = $this->check();
        $this->assertSame('link_error', $check->outcome);
        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('needs_attention', $state->status);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $state->last_error_message));
        $this->assertSame($state->last_error_message, $check->message, 'the link\'s own sentence');
        $this->assertEveryBound();
    }
}
