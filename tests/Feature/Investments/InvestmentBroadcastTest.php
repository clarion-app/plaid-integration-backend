<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidInvestmentsChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The live update after an investment check: Laravel's real broadcast
 * pipeline runs from the real `plaid:check-investments`; only the transport
 * at its end is a recorder (or one that throws). One announcement follows the
 * record of the holdings and one the finish of the read, none a page, none a
 * stale record; a broadcast that fails never changes what the command stored
 * or returned.
 */
class InvestmentBroadcastTest extends TestCase
{
    use ChecksInvestments;

    private const EVENT = PlaidInvestmentsChanged::class;
    private const DOWN = 'The broadcaster is down (test).';
    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    /** @var list<array> the entries the transactions answer serves */
    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->linkWithInvestmentAccounts($this->owner, $this->plaid);
        $this->grantInvestmentsByHealthCheck($this->plaid);
        $this->answerHoldings($this->plaid, $this->fullHoldingsAnswer());
        $this->answerInvestmentEntries($this->plaid, fn () => $this->entries);
    }

    /** @return list<array> three pages of entries: 1,234 of the brokerage, dated inside the window */
    private function threePages(): array
    {
        $entries = [];
        for ($i = 1; $i <= 1234; $i++) {
            $entries[] = PlaidResponses::investmentTransaction('itx-'.$i, 'acc-brokerage', 'sec-fund', '2026-12-01', ['amount' => 100 + $i]);
        }

        return $entries;
    }

    /** @return list<array{channels: list<string>, event: string, payload: array}> */
    private function events(RecordingBroadcaster $recorder): array
    {
        return array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === self::EVENT));
    }

    private function assertAnnouncement(array $event): void
    {
        $this->assertSame(['private-User.'.$this->owner->id], $event['channels'], 'on the owner\'s private channel only');
        $this->assertSame(['item_id' => $this->itemId], $event['payload'], 'the payload is exactly {item_id}');
    }

    private function checkRow(): array
    {
        return (array) DB::table('plaid_investment_checks')->where('plaid_item_id', $this->itemId)->first();
    }

    private function pagesAsked(): int
    {
        return count($this->investmentRequests($this->plaid, self::INVESTMENT_TRANSACTIONS_PATH));
    }

    #[Test]
    public function a_check_of_three_pages_is_announced_once_after_the_holdings_record_and_once_after_the_finish_and_not_per_page(): void
    {
        $this->entries = $this->threePages();
        $recorder = $this->recordBroadcasts();
        $seen = [];
        Event::listen(self::EVENT, function () use (&$seen): void {
            $row = $this->checkRow();
            $seen[] = [
                'level'    => DB::transactionLevel(),
                'holdings' => (int) DB::table('plaid_investment_accounts')->where('plaid_item_id', $this->itemId)->count(),
                'state'    => $row['state'],
                'outcome'  => $row['outcome'],
                'offset'   => (int) $row['next_offset'],
            ];
        });

        $this->runInvestmentCheck();

        $this->assertSame(3, $this->pagesAsked(), 'premise: three pages were read');
        $this->assertCount(1234, $this->investmentSnapshot($this->itemId)['transactions'], 'premise: the window was stored');
        $events = $this->events($recorder);
        $this->assertCount(2, $events, 'one after the holdings record, one after the finish, none for the three pages between');
        foreach ($events as $event) {
            $this->assertAnnouncement($event);
        }
        $this->assertSame(['plain', 'plain'], array_map(fn (array $s) => $s['level'] === 0 ? 'plain' : 'inside', $seen), 'each is sent after its commit, outside any transaction');
        $this->assertSame(3, $seen[0]['holdings'], 'the first follows the holdings record: the three accounts are stored');
        $this->assertSame(['requesting', 0], [$seen[0]['state'], $seen[0]['offset']], 'while the read is still going');
        $this->assertSame(['idle', 'ok'], [$seen[1]['state'], $seen[1]['outcome']], 'the second follows the finish');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($recorder->broadcasts));
        $this->assertStringNotContainsString('Fixture Index Fund', json_encode($recorder->broadcasts), 'no holding value rides in the push');
        $other = $this->makeUser();
        $this->assertStringNotContainsString('private-User.'.$other->id, json_encode($recorder->broadcasts));
    }

    #[Test]
    public function a_failed_holdings_answer_is_announced_too_so_an_open_screen_shows_the_sentence(): void
    {
        $this->plaid->routeAlways(self::HOLDINGS_PATH, fn () => PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $recorder = $this->recordBroadcasts();

        $this->runInvestmentCheck();

        $this->assertNotNull($this->checkRow()['last_error_code'], 'premise: the check failed');
        $events = $this->events($recorder);
        $this->assertGreaterThanOrEqual(1, count($events), 'a failure is a record commit too');
        foreach ($events as $event) {
            $this->assertAnnouncement($event);
        }
    }

    #[Test]
    public function a_check_that_finds_the_link_removed_while_holdings_were_in_flight_is_stopped_and_announced_once(): void
    {
        $this->plaid->routeAlways(self::HOLDINGS_PATH, function () {
            // The removal commits while Plaid is answering.
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['status' => 'removing']);

            return $this->fullHoldingsAnswer();
        });
        $recorder = $this->recordBroadcasts();

        $this->runInvestmentCheck();

        $this->assertSame('stopped', $this->checkRow()['outcome'], 'premise: the record was stopped');
        $this->assertSame(0, DB::table('plaid_investment_accounts')->count(), 'premise: nothing was stored');
        $this->assertSame(0, $this->pagesAsked(), 'premise: no page was asked');
        $events = $this->events($recorder);
        $this->assertCount(1, $events, 'a stopped record is announced once');
        $this->assertAnnouncement($events[0]);
    }

    #[Test]
    public function a_check_that_finds_the_link_removed_while_a_page_was_in_flight_is_stopped_and_announced_once_more_and_not_finished(): void
    {
        $this->entries = $this->threePages();
        $this->answerInvestmentEntries($this->plaid, fn () => $this->entries, onRequest: function () {
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->update(['status' => 'removing']);
        });
        $recorder = $this->recordBroadcasts();

        $this->runInvestmentCheck();

        $this->assertSame('stopped', $this->checkRow()['outcome'], 'premise: the read was stopped');
        $this->assertSame(1, $this->pagesAsked(), 'premise: the first page was asked and no other');
        $events = $this->events($recorder);
        $this->assertCount(2, $events, 'the holdings record and the stop; no finish');
        foreach ($events as $event) {
            $this->assertAnnouncement($event);
        }
    }

    #[Test]
    public function a_stale_record_announces_nothing(): void
    {
        // Another claim takes over while the holdings request is in flight: this attempt is stale.
        $this->plaid->routeAlways(self::HOLDINGS_PATH, function () {
            DB::table('plaid_investment_checks')->where('plaid_item_id', $this->itemId)->update(['attempt_id' => (string) Str::uuid()]);

            return $this->fullHoldingsAnswer();
        });
        $recorder = $this->recordBroadcasts();

        $this->runInvestmentCheck();

        $this->assertCount(1, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: the request was made');
        $this->assertSame(0, DB::table('plaid_investment_accounts')->count(), 'premise: the stale answer wrote nothing');
        $this->assertSame([], $this->events($recorder), 'a stale record announces nothing');
    }

    #[Test]
    public function a_page_whose_attempt_went_stale_announces_nothing_after_the_holdings_record(): void
    {
        $this->entries = $this->threePages();
        $this->answerInvestmentEntries($this->plaid, fn () => $this->entries, onRequest: function () {
            DB::table('plaid_investment_checks')->where('plaid_item_id', $this->itemId)->update(['attempt_id' => (string) Str::uuid()]);
        });
        $recorder = $this->recordBroadcasts();

        $this->runInvestmentCheck();

        $this->assertSame(1, $this->pagesAsked(), 'premise: one page was asked');
        $this->assertSame(0, DB::table('plaid_investment_transactions')->count(), 'premise: the stale page wrote nothing');
        $events = $this->events($recorder);
        $this->assertCount(1, $events, 'only the holdings record, which was current, was announced');
        $this->assertAnnouncement($events[0]);
    }

    #[Test]
    public function a_broadcast_that_throws_changes_nothing_the_command_stored_or_returned_and_the_next_check_behaves_as_without_it(): void
    {
        $this->entries = $this->threePages();
        $recorder = $this->recordBroadcasts(throws: true);
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = ['level' => $message->level, 'message' => $message->message, 'context' => $message->context];
        });

        $this->runInvestmentCheck(); // asserts the exit code is 0

        $this->assertGreaterThanOrEqual(2, $recorder->attempts, 'premise: the events reached the throwing transport');
        $snapshot = $this->investmentSnapshot($this->itemId);
        $this->assertCount(3, $snapshot['accounts'], 'the holdings of the three accounts are stored');
        $this->assertCount(1234, $snapshot['transactions'], 'and the whole window');
        $this->assertCount(3, $snapshot['receipts']);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'ok'], [$check['state'], $check['outcome']], 'the check is recorded as finished');
        $this->assertNotNull($check['completed_at']);
        $this->assertNull($check['last_error_code']);
        $this->assertSame('current', $this->investmentLinkOf($this->owner, $this->itemId)['investments']['state'], 'and it reads as current');
        $this->assertSame(3, $this->pagesAsked());

        $warnings = array_values(array_filter($logged, fn (array $line) => $line['level'] === 'warning' && array_key_exists('exception', $line['context'])));
        $this->assertNotSame([], $warnings, 'the failure is logged');
        foreach ($warnings as $line) {
            $this->assertSame(\RuntimeException::class, $line['context']['exception'], 'only the exception class is logged');
        }
        $this->assertStringNotContainsString(self::DOWN, json_encode($logged), 'not the exception message');
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, json_encode($logged));

        // Nothing is owed again inside the day, and the daily check is made when it falls due.
        $stored = $this->investmentSnapshot($this->itemId);
        $this->travel(10)->minutes();
        $this->runInvestmentCheck();
        $this->assertCount(1, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'ten minutes later nothing is asked');
        $this->assertSame($stored, $this->investmentSnapshot($this->itemId), 'and nothing moved');

        $this->travelTo(Carbon::parse(self::T0)->addDay());
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'the routine check is made a day after the first');
    }
}
