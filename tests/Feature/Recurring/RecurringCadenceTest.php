<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * When the real `plaid:check-recurring` asks Plaid again (spec 143 G3, G4,
 * FR-009, FR-012, FR-013, SC-002, SC-003, US2 scenario 5, QS §5): a change
 * inside the hour is asked for right after the hour, a download that changes
 * nothing asks nothing, the daily check asks once, a temporary failure is
 * not retried inside the hour. Links are made through POST /items and later
 * downloads through the production enqueue path and a real worker; Plaid
 * is scripted at the HTTP transport and requests are counted there. The
 * not-ready cadence (rule c, and rule d with no download) is pinned by the
 * last three tests, where Plaid's answer comes from the real client against
 * the local stand-in (spec 143 T071).
 */
class RecurringCadenceTest extends TestCase
{
    use ChecksRecurring;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private string $itemId = '';
    private Carbon $t0;
    private ?PlaidStandInServer $server = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->t0 = Carbon::parse(self::T0);
        $this->travelTo($this->t0);
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** @return list<array> */
    private function held(): array
    {
        return [
            PlaidResponses::transaction('txn-held-1', 'acc-1', amount: 12, date: '2026-10-01', name: 'HELD ONE'),
            PlaidResponses::transaction('txn-held-2', 'acc-1', amount: 12, date: '2026-11-01', name: 'HELD TWO'),
        ];
    }

    private function streamOf(string $plaidId, string $description = 'HELD ONE'): array
    {
        return PlaidResponses::stream([
            'stream_id' => $plaidId, 'account_id' => 'acc-1', 'description' => $description, 'merchant_name' => null,
            'average_amount' => ['amount' => 12], 'last_amount' => ['amount' => 12], 'transaction_ids' => ['txn-held-1', 'txn-held-2'],
        ]);
    }

    /** Link, answer streams with one stream (or the given ones) and ask once at T0. */
    private function linkAndAsk(?array $outflow = null): void
    {
        $this->itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->held());
        $this->answerStreams($this->plaid, [], $outflow ?? [$this->streamOf('PLAID-STREAM-ONE')]);
        $this->runRecurringCheck();
        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: the first request at the first run');
    }

    private function changedRow(int $n): array
    {
        return PlaidResponses::transaction('txn-new-'.$n, 'acc-1', amount: 3, date: '2026-12-0'.min(9, $n), name: 'NEW '.$n);
    }

    private function asked(): int
    {
        return count($this->streamRequests($this->plaid));
    }

    /** Script the stand-in's answer to the next streams requests. */
    private function standInAnswers(array $behaviour): void
    {
        $this->server ??= $this->startPlaidStandIn();
        $this->server->scriptFor(self::STREAMS_PATH, $behaviour);
    }

    private function standInSuccess(): void
    {
        $this->standInAnswers(['mode' => 'recurring_streams', 'transaction_ids' => ['txn-held-1', 'txn-held-2']]);
    }

    private function notReadyAnswer(): array
    {
        return ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCT_NOT_READY'];
    }

    /** Run the command with the real client bound to the stand-in, then give the scripted transport back for downloads. */
    private function askViaStandIn(): void
    {
        $this->server->bind($this->app);
        $this->runRecurringCheck();
        $this->plaid->bind($this->app);
    }

    private function askedAtStandIn(): int
    {
        return count(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::STREAMS_PATH));
    }

    /** A link whose first streams request, at T0, was answered "not ready". */
    private function linkAndAskNotReady(): void
    {
        $this->itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->held());
        $this->standInAnswers($this->notReadyAnswer());
        $this->askViaStandIn();
        $this->assertSame(1, $this->askedAtStandIn(), 'premise: the first request reached the stand-in');
        $this->assertSame('not_ready', DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->value('outcome'), 'premise: Plaid said not ready');
    }

    private function checkRow(): object
    {
        return DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->first();
    }

    #[Test]
    public function a_change_inside_the_hour_is_asked_for_at_the_first_run_after_the_hour_never_at_exactly_the_hour(): void
    {
        $this->linkAndAsk();
        $this->downloadAgain($this->itemId, $this->plaid, [$this->changedRow(1)], cursor: 'cursor-cad-1');
        $this->assertGreaterThan(0, (int) PlaidItemSyncState::where('plaid_item_id', $this->itemId)->value('transactions_change_seq'), 'premise: the download counted a change');

        // The scheduler: every five minutes from the download on.
        $askedAt = null;
        for ($second = 300; $second <= 4200; $second += 300) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->runRecurringCheck();
            if ($this->asked() === 2) {
                $askedAt = $second;
                break;
            }
        }

        $this->assertNotNull($askedAt, 'the change was asked for');
        $this->assertSame(3900, $askedAt, 'at +3600 s the interval has not passed, so the next 5-minute run (+3900 s, 65 minutes) asks: SC-002');
        $this->assertSame(2, $this->asked(), 'exactly one more request');

        // Once asked, the change is no longer owed.
        $this->travelTo($this->t0->copy()->addSeconds(3900 + 3601));
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'nothing is owed after the answer');
    }

    #[Test]
    public function the_request_lands_at_one_second_past_the_hour_when_a_run_happens_then(): void
    {
        $this->linkAndAsk();
        $this->downloadAgain($this->itemId, $this->plaid, [$this->changedRow(1)], cursor: 'cursor-cad-1');

        $this->travelTo($this->t0->copy()->addSeconds(3600));
        $this->runRecurringCheck();
        $this->assertSame(1, $this->asked(), 'exactly one hour after the last request: not yet');

        $this->travelTo($this->t0->copy()->addSeconds(3601));
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'one second past the hour: asked');
    }

    #[Test]
    public function a_download_that_changes_nothing_a_replayed_page_and_a_not_ready_poll_ask_nothing_until_the_daily_check(): void
    {
        $this->linkAndAsk();
        $seq = fn () => (int) PlaidItemSyncState::where('plaid_item_id', $this->itemId)->value('transactions_change_seq');
        $seqAfterFirst = $seq();
        $this->assertGreaterThan(0, $seqAfterFirst, 'premise: the first download counted its rows');

        // A download that changes nothing.
        $this->downloadAgain($this->itemId, $this->plaid, [], cursor: 'cursor-cad-quiet');
        $this->assertSame($seqAfterFirst, $seq(), 'a download with no rows does not move the counter');

        // The same page again: the same rows, nothing changed.
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::syncPage(added: $this->held(), nextCursor: 'cursor-cad-replay')], $this->twoAccounts());
        $this->assertSame($seqAfterFirst, $seq(), 'a replayed page does not move the counter');

        // NOT_READY polls.
        $this->syncAgain($this->itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: '', updateStatus: 'NOT_READY')], $this->twoAccounts());
        $this->assertSame($seqAfterFirst, $seq(), 'a not-ready poll does not move the counter');

        for ($second = 3601; $second < 86400; $second += 300) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->runRecurringCheck();
        }
        $this->assertSame(1, $this->asked(), 'nothing changed in the whole day before the daily check');
    }

    #[Test]
    public function with_no_change_the_daily_check_asks_exactly_once_at_twenty_four_hours_and_marks_a_stream_that_ended_without_a_transaction(): void
    {
        $this->linkAndAsk([$this->streamOf('PLAID-STREAM-ONE'), $this->streamOf('PLAID-STREAM-TWO', 'HELD TWO')]);
        $uid = (string) $this->owner->id;
        // Plaid no longer reports the second stream; no download changes anything.
        $this->answerStreams($this->plaid, [], [$this->streamOf('PLAID-STREAM-ONE')]);

        $this->travelTo($this->t0->copy()->addSeconds(86400 - 300));
        $this->runRecurringCheck();
        $this->assertSame(1, $this->asked(), 'five minutes before the day is over: nothing');

        $this->travelTo($this->t0->copy()->addSeconds(86400));
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'at requested_at + 24 h: asked');

        $rows = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'));
        $two = $rows[$this->streamUuid($uid, 'PLAID-STREAM-TWO')] ?? $this->fail('the second stream is still listed');
        $this->assertSame('ended', $two['state'], 'a stream that ended without a transaction is marked at the daily check');
        $this->assertSame('vanished', $two['end_reason']);
        $this->assertSame(Carbon::now()->toIso8601ZuluString(), $two['ended_at']);

        // And exactly once: the next day's runs inside the next hour ask nothing; the day after asks again.
        $this->travelTo($this->t0->copy()->addSeconds(86400 + 3000));
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'once per day');
        $this->travelTo($this->t0->copy()->addSeconds(2 * 86400));
        $this->runRecurringCheck();
        $this->assertSame(3, $this->asked(), 'asked again a day later');
    }

    #[Test]
    public function a_run_five_minutes_after_the_day_is_the_latest_the_daily_check_can_land(): void
    {
        $this->linkAndAsk();

        // The scheduler runs every five minutes on the same grid as T0: the first run at or after +24 h asks.
        $landed = null;
        for ($second = 300; $second <= 86400 + 300; $second += 300) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->runRecurringCheck();
            if ($this->asked() === 2) {
                $landed = $second;
                break;
            }
        }

        $this->assertNotNull($landed, 'the daily check asked');
        $this->assertLessThanOrEqual(86400 + 300, $landed, 'within 24 h and 5 minutes: SC-003');
        $this->assertGreaterThanOrEqual(86400, $landed, 'never before the day is over');
    }

    #[Test]
    public function a_temporary_failure_is_not_retried_inside_the_hour_and_its_change_still_owed_is_asked_once_after_it(): void
    {
        $this->linkAndAsk();
        $this->downloadAgain($this->itemId, $this->plaid, [$this->changedRow(1)], cursor: 'cursor-cad-1');

        $this->plaid->route(self::STREAMS_PATH, PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $failedAt = $this->t0->copy()->addSeconds(3601);
        $this->travelTo($failedAt);
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'premise: the owed change was asked for and failed');
        $this->assertSame('failed', DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->value('outcome'), 'premise: a failure');

        // Every run inside the hour: nothing.
        for ($second = 300; $second <= 3600; $second += 300) {
            $this->travelTo($failedAt->copy()->addSeconds($second));
            $this->runRecurringCheck();
        }
        $this->assertSame(2, $this->asked(), 'a failure is not retried inside the hour');

        // The change is still owed: asked once after the hour.
        $this->answerStreams($this->plaid, [], [$this->streamOf('PLAID-STREAM-ONE')]);
        $this->travelTo($failedAt->copy()->addSeconds(3601));
        $this->runRecurringCheck();
        $this->assertSame(3, $this->asked(), 'asked once after the hour');
        $this->assertSame('ok', DB::table('plaid_recurring_checks')->where('plaid_item_id', $this->itemId)->value('outcome'));

        $this->travelTo($failedAt->copy()->addSeconds(3601 + 3601));
        $this->runRecurringCheck();
        $this->assertSame(3, $this->asked(), 'and then nothing is owed any more');
    }

    #[Test]
    public function a_change_committed_after_a_claim_by_a_download_that_started_before_it_is_asked_for_within_the_hour_after(): void
    {
        // History complete, never asked: the first run is owed by rule a.
        $this->itemId = $this->linkTwoAccounts($this->owner, $this->plaid, $this->held());
        $this->answerStreams($this->plaid, [], [$this->streamOf('PLAID-STREAM-ONE')]);

        // A download starts; while it waits for Plaid the command claims the link (the claim lands mid-download),
        // then the page that changes a row arrives and commits after the claim.
        $this->requestSync($this->itemId);
        $startedAt = Carbon::now();
        $claimedDuring = 0;
        $this->plaid->route('/transactions/sync', function () use (&$claimedDuring) {
            $before = $this->asked();
            $this->runRecurringCheck();
            $claimedDuring = $this->asked() - $before;

            return PlaidResponses::syncPage(added: [$this->changedRow(1)], nextCursor: 'cursor-cad-mid');
        });
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGet($this->twoAccounts()));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(1, $claimedDuring, 'premise: the claim and its request happened inside the download');
        $this->assertSame(1, $this->asked());
        $this->assertSame($startedAt->toIso8601ZuluString(), Carbon::now()->toIso8601ZuluString(), 'premise: no time passed');

        // The change committed after the claim is owed: asked once after the hour, well inside the day.
        $claimedAt = Carbon::now();
        $this->travelTo($claimedAt->copy()->addSeconds(3600));
        $this->runRecurringCheck();
        $this->assertSame(1, $this->asked(), 'not inside the hour');
        $this->travelTo($claimedAt->copy()->addSeconds(3601));
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'asked right after the hour, not left to the daily check');

        $this->travelTo($claimedAt->copy()->addSeconds(3601 + 3601));
        $this->runRecurringCheck();
        $this->assertSame(2, $this->asked(), 'asked once');
    }

    #[Test]
    public function after_not_ready_a_run_inside_the_hour_and_a_run_after_the_hour_with_no_later_download_ask_nothing_and_the_changes_before_it_are_not_owed_again(): void
    {
        $this->linkAndAskNotReady();
        $check = $this->checkRow();
        $this->assertGreaterThan(0, (int) $check->claimed_change_seq, 'premise: rows had been downloaded before the request');
        $this->assertSame((int) $check->claimed_change_seq, (int) $check->seen_change_seq, 'a not-ready answer covers the changes before it');
        $this->assertNull($check->received_at, 'nothing was ever received');
        $this->standInSuccess();

        // Every run from five minutes to a minute short of the day: nothing, the hour included.
        foreach ([300, 1800, 3600, 3601, 3900, 7200, 43200, 86400 - 301, 86400 - 1] as $second) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->askViaStandIn();
        }
        $this->assertSame(1, $this->askedAtStandIn(), 'with no later download nothing is asked before the daily check');
        $this->assertSame(0, $this->asked(), 'and nothing reached the scripted transport');
    }

    #[Test]
    public function after_not_ready_a_later_successful_download_and_the_hour_give_exactly_one_request(): void
    {
        $this->linkAndAskNotReady();
        $this->standInSuccess();

        // A successful download a minute later (it changes nothing), in a later second than the request.
        $this->downloadAgain($this->itemId, $this->plaid, [], cursor: 'cursor-after-not-ready');
        $this->assertSame((int) $this->checkRow()->claimed_change_seq, (int) DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->value('transactions_change_seq'), 'premise: the download changed nothing');

        foreach ([300, 1800, 3600] as $second) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->askViaStandIn();
        }
        $this->assertSame(1, $this->askedAtStandIn(), 'not inside the hour, +3600 s included');

        $this->travelTo($this->t0->copy()->addSeconds(3601));
        $this->askViaStandIn();
        $this->assertSame(2, $this->askedAtStandIn(), 'asked once right after the hour: the later download owes it');
        $this->assertSame('ok', $this->checkRow()->outcome);

        foreach ([3601 + 3601, 86400 - 1] as $second) {
            $this->travelTo($this->t0->copy()->addSeconds($second));
            $this->askViaStandIn();
        }
        $this->assertSame(2, $this->askedAtStandIn(), 'and once is enough: nothing is owed after the answer');
    }

    #[Test]
    public function not_ready_with_no_download_is_asked_once_at_the_daily_check(): void
    {
        $this->linkAndAskNotReady();
        $this->standInSuccess();

        $this->travelTo($this->t0->copy()->addSeconds(86400 - 1));
        $this->askViaStandIn();
        $this->assertSame(1, $this->askedAtStandIn(), 'a second short of 24 h: nothing');

        $this->travelTo($this->t0->copy()->addSeconds(86400));
        $this->askViaStandIn();
        $this->assertSame(2, $this->askedAtStandIn(), 'at requested_at + 24 h: asked (rule d)');
        $this->assertSame('ok', $this->checkRow()->outcome);

        $this->travelTo($this->t0->copy()->addSeconds(86400 + 3601));
        $this->askViaStandIn();
        $this->assertSame(2, $this->askedAtStandIn(), 'exactly once');
    }

    /**
     * Phase 9 mutation 10: the claim re-checks the "not available" memo under
     * its own locks, because an overlapping run can write one after this
     * run's candidate list was read. While link A is being asked (the
     * scripted answer is the overlapping run recording its answer for link B),
     * link B, already on the list, is refused at its claim.
     */
    #[Test]
    public function a_memo_written_while_the_run_is_under_way_holds_a_listed_link_off(): void
    {
        $a = $this->linkForRecurring($this->owner, $this->plaid, 'a');
        $b = $this->linkForRecurring($this->owner, $this->plaid, 'b');
        $this->travelTo($this->t0->copy()->addMinute());

        // Whichever link the run takes first is the one asked; the other is refused.
        $other = fn (string $token) => $token === $this->accessTokenFor('a') ? $b : $a;
        $this->answerStreamsWith($this->plaid, function (array $body) use ($other) {
            ActionMemos::remember($other((string) $body['access_token']), (string) $this->owner->id, OnDemandCatalog::ACTION_RECURRING_STREAMS, [
                'reason' => OnDemandCatalog::REASON_INSTITUTION,
                'message' => 'Recurring payments are not available for this institution.',
            ], 'PRODUCTS_NOT_SUPPORTED', Carbon::now());

            return PlaidResponses::recurringGet([], []);
        });

        $this->runRecurringCheck();

        $this->assertCount(1, $this->streamRequestTokens($this->plaid), 'only the first link was asked; the second was on the list but its memo was live at the claim');
        $this->assertSame(1, DB::table('plaid_recurring_checks')->whereNotNull('requested_at')->count(), 'the second link was never claimed');
        $this->assertSame(1, DB::table('plaid_recurring_checks')->whereNotNull('received_at')->count(), 'premise: the first was recorded');
    }
}
