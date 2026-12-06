<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidRecurringStreamsChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The live update after a recurring check (spec 143 G18, R12, FR-008):
 * Laravel's real broadcast pipeline runs from the real `plaid:check-recurring`;
 * only the transport at its end is a recorder (or one that throws). A broadcast
 * that fails never changes what the command stored or returned.
 */
class RecurringBroadcastTest extends TestCase
{
    use ChecksRecurring;

    private const EVENT = PlaidRecurringStreamsChanged::class;
    private const DOWN = 'The broadcaster is down (test).';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-05 09:00:00'));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkTwoAccounts($this->owner, $this->plaid, [
            PlaidResponses::transaction('txn-b-1', 'acc-1', amount: 9, date: '2026-11-01', name: 'BROADCAST BILL'),
        ]);
    }

    private function answerOk(): void
    {
        $this->answerStreams($this->plaid, [], [PlaidResponses::stream([
            'stream_id' => 'PLAID-STREAM-BROADCAST', 'description' => 'BROADCAST BILL', 'transaction_ids' => ['txn-b-1'],
        ])]);
    }

    /** @return list<array{channels: list<string>, event: string, payload: array}> the recurring events only */
    private function recurringEvents(\Tests\Support\RecordingBroadcaster $recorder): array
    {
        return array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === self::EVENT));
    }

    private function assertOneAnnouncement(\Tests\Support\RecordingBroadcaster $recorder, string $why): void
    {
        $events = $this->recurringEvents($recorder);
        $this->assertCount(1, $events, $why);
        $this->assertSame(['private-User.'.$this->owner->id], $events[0]['channels'], 'on the owner\'s private channel only');
        $this->assertSame(['item_id' => $this->itemId], $events[0]['payload'], 'the payload is exactly {item_id}');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($recorder->broadcasts));
        $this->assertStringNotContainsString('PLAID-STREAM-BROADCAST', json_encode($recorder->broadcasts), 'no stream value rides in the push');
    }

    #[Test]
    public function a_stored_answer_is_announced_once_on_the_owners_channel_with_only_the_link_id(): void
    {
        $this->answerOk();
        $recorder = $this->recordBroadcasts();

        $this->runRecurringCheck();

        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: the command asked');
        $this->assertSame(1, DB::table('plaid_recurring_streams')->count(), 'premise: the streams were stored');
        $this->assertOneAnnouncement($recorder, 'one announcement after the record commits');
        $other = $this->makeUser();
        $this->assertStringNotContainsString('private-User.'.$other->id, json_encode($recorder->broadcasts));
    }

    #[Test]
    public function a_failed_check_is_announced_too_so_an_open_screen_shows_the_sentence(): void
    {
        $this->plaid->route(self::STREAMS_PATH, PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $recorder = $this->recordBroadcasts();

        $this->runRecurringCheck();

        $this->assertSame('failed', DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->value('outcome'), 'premise: the check failed');
        $this->assertOneAnnouncement($recorder, 'a failure is a record commit too');
    }

    #[Test]
    public function a_check_that_finds_the_link_removed_meanwhile_is_stopped_and_still_announced(): void
    {
        $this->plaid->route(self::STREAMS_PATH, function () {
            // The removal commits while Plaid is answering.
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['status' => 'removing']);

            return PlaidResponses::recurringGet([], []);
        });
        $recorder = $this->recordBroadcasts();

        $this->runRecurringCheck();

        $this->assertSame('stopped', DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->value('outcome'), 'premise: the record was stopped');
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count(), 'premise: nothing was stored');
        $this->assertOneAnnouncement($recorder, 'a stopped record is a record commit too');
    }

    #[Test]
    public function a_stale_record_sends_nothing(): void
    {
        $this->plaid->route(self::STREAMS_PATH, function () {
            // Another claim took over while this request was in flight: this attempt is stale.
            DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->update(['attempt_id' => (string) Str::uuid()]);

            return PlaidResponses::recurringGet([], [PlaidResponses::stream(['stream_id' => 'PLAID-STREAM-STALE'])]);
        });
        $recorder = $this->recordBroadcasts();

        $this->runRecurringCheck();

        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: the request was made');
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count(), 'premise: the stale answer wrote nothing');
        $this->assertSame([], $this->recurringEvents($recorder), 'a stale record announces nothing');
    }

    #[Test]
    public function a_broadcast_that_throws_changes_nothing_the_command_stored_or_returned_and_only_the_exception_class_is_logged(): void
    {
        $this->answerOk();
        $recorder = $this->recordBroadcasts(throws: true);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = ['level' => $message->level, 'message' => $message->message, 'context' => $message->context];
        });

        $this->runRecurringCheck(); // asserts the exit code is 0

        $this->assertGreaterThanOrEqual(1, $recorder->attempts, 'premise: the event reached the throwing transport');
        $this->assertSame(1, DB::table('plaid_recurring_streams')->count(), 'the streams are stored');
        $this->assertNotNull(PlaidItem::findOrFail($this->itemId)->recurring_received_at, 'the link\'s received time is set');
        $check = DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->first();
        $this->assertSame('ok', $check->outcome, 'the check row is written');
        $this->assertSame('idle', $check->state);
        $this->assertNotNull($check->received_at);

        $warnings = array_values(array_filter($logged, fn (array $line) => str_contains($line['message'], 'PlaidRecurringStreamsChanged')));
        $this->assertNotSame([], $warnings, 'the failure is logged');
        foreach ($warnings as $line) {
            $this->assertSame('warning', $line['level']);
            $this->assertArrayHasKey('exception', $line['context']);
            $this->assertSame(\RuntimeException::class, $line['context']['exception'], 'only the exception class is logged');
        }
        $this->assertStringNotContainsString(self::DOWN, json_encode($logged), 'not the exception message');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($logged));

        // And nothing is owed again: a later run inside the hour asks nothing.
        $this->travel(10)->minutes();
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($this->plaid));
    }
}
