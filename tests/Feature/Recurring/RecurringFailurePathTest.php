<?php

namespace Tests\Feature\Recurring;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidRecurringStreamsChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsRecurring;
use Tests\Support\RecurringCases;
use Tests\TestCase;

/**
 * Spec 143 T068 (research R7 "Proven through the real client", G7 to G11,
 * G23, FR-015 to FR-019, FR-026, FR-027, SC-005, SC-006, quickstart section
 * 6): each Plaid answer to /transactions/recurring/get, produced by the
 * package's real Guzzle client against the local Plaid stand-in, never by a
 * hand-written error string; the command under test is the real
 * `plaid:check-recurring`, downloads are real jobs run by a real worker.
 */
class RecurringFailurePathTest extends TestCase
{
    use FailsRecurring;

    private const HOURS_24 = 86400;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringLink();
    }

    public static function nonLinkCases(): array
    {
        return RecurringCases::names(['unavailable', 'not_ready', 'keys', 'temporary']);
    }

    public static function unavailableCases(): array
    {
        return RecurringCases::names(['unavailable']);
    }

    public static function failedCases(): array
    {
        return RecurringCases::names(['not_ready', 'keys', 'temporary']);
    }

    public static function linkCases(): array
    {
        return RecurringCases::names(['link']);
    }

    /** One successful request at T0 through the real client, so streams are stored. */
    private function storeFirstStreams(): void
    {
        $this->standInSuccess();
        $this->runRecurringCheck();
        $this->assertCount(1, $this->standInStreamRequests(), 'premise: one request reached the stand-in');
        $this->assertSame('ok', $this->checkRow()->outcome, 'premise: the first answer was stored');
        $this->assertCount(3, $this->recurringList($this->owner)->json('data'), 'premise: three streams are stored');
    }

    #[Test]
    public function the_stand_ins_plaid_shaped_answer_produces_streams_through_the_real_client(): void
    {
        $this->observe();
        $this->standInSuccess();

        $this->runRecurringCheck();

        $requests = $this->standInStreamRequests();
        $this->assertCount(1, $requests, 'one request reached the stand-in');
        $this->assertSame('/transactions/recurring/get', $requests[0]['path']);
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $requests[0]['body']['access_token'] ?? null, 'the real client sent the link\'s access token');
        $this->assertSame(200, $requests[0]['status']);

        $body = $this->recurringList($this->owner)->assertOk()->json();
        $byDescription = [];
        foreach ($body['data'] as $stream) {
            $this->assertSame(self::STREAM_KEYS, array_keys($stream), 'exactly the keys of API\'s RecurringStream');
            $byDescription[$stream['description']] = $stream;
        }
        $names = array_keys($byDescription);
        sort($names);
        $this->assertSame(['ACME PAYROLL', 'RENT PAYMENT', 'STREAMING SERVICE'], $names, 'the three default streams');
        $this->assertSame('in', $byDescription['ACME PAYROLL']['direction']);
        $this->assertSame('2500.5000', $byDescription['ACME PAYROLL']['average_amount'], 'a magnitude: Plaid\'s sign is stripped');
        $this->assertSame('out', $byDescription['RENT PAYMENT']['direction']);
        $this->assertSame('1200.0000', $byDescription['RENT PAYMENT']['average_amount']);
        $this->assertSame('monthly', $byDescription['STREAMING SERVICE']['frequency']);
        $this->assertSame('15.9900', $byDescription['STREAMING SERVICE']['last_amount']);
        $this->assertSame('USD', $byDescription['STREAMING SERVICE']['last_currency']);
        $this->assertSame('active', $byDescription['RENT PAYMENT']['state']);

        $detail = $this->recurringDetail($this->owner, $byDescription['RENT PAYMENT']['id'])->assertOk()->json('data');
        $this->assertSame(['HELD TWO', 'HELD ONE'], array_column($detail['transactions'], 'name'), 'the stream groups its held transactions, newest first');

        $view = $this->linkViews()[$this->itemId];
        $this->assertSame(['current', null, null, self::zulu($this->t0), null], [$view['state'], $view['message'], $view['reason'], $view['received_at'], $view['next_check_at']]);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'ok', null, null], [$check->state, $check->outcome, $check->message, $check->last_error_code]);
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), 'a success keeps no memo');
        $this->assertNothingForbidden($this->recurringSurfaces());
        $this->assertRecurringColumnsWithinBounds();
    }

    /** G7 to G9, G11: each answer, as the owner sees it, and what it leaves untouched. */
    #[DataProvider('nonLinkCases')]
    #[Test]
    public function each_answer_gives_its_sentence_and_changes_only_the_check_row_and_the_memo(string $name): void
    {
        $case = RecurringCases::table()[$name];
        $this->observe();
        $this->storeFirstStreams();
        $t1 = $this->t0->copy()->addSeconds(self::HOURS_24);
        $this->travelTo($t1);
        $baselineCheck = (array) $this->checkRow();
        $streamsBefore = $this->rows('plaid_recurring_streams');
        $listBefore = $this->recurringList($this->owner)->json('data');
        $itemsBefore = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->getContent();
        $transactionsBefore = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->getContent();
        $linkBefore = $this->linkSnapshot();
        $requestsBefore = count($this->standInStreamRequests());
        $this->recorder->reset();

        $this->bindFailure($case);
        $this->runRecurringCheck();

        // One request, or none at all for a refused port.
        $this->assertCount($requestsBefore + ($case['behaviour'] === null ? 0 : 1), $this->standInStreamRequests(), 'the real client sent one request to the stand-in');
        $this->assertStandInAnswerCarriedTheText($case);

        // The sentence the owner sees.
        $view = $this->linkViews()[$this->itemId];
        $this->assertSame($case['state'], $view['state'], "state for {$name}");
        $this->assertSame($case['reason'], $view['reason']);
        $this->assertSame($case['message'], $view['message'], "the sentence for {$name}");
        $this->assertLessThanOrEqual(255, mb_strlen((string) $view['message']));
        $this->assertSame(self::zulu($this->t0), $view['received_at'], 'received_at stays the last success time');
        $nextCheck = $case['kind'] === 'unavailable' ? self::zulu($t1->copy()->addSeconds(self::HOURS_24 + 1)) : null;
        $this->assertSame($nextCheck, $view['next_check_at'], 'next_check_at is requested_at + 24 h + 1 s for unavailable, absent otherwise');

        // The stored outcome.
        $check = $this->checkRow();
        $this->assertSame(['idle', $case['outcome'], $case['message'], $case['code']], [$check->state, $check->outcome, $check->message, $check->last_error_code]);
        $this->assertSame($t1->getTimestamp(), Carbon::parse((string) $check->requested_at)->getTimestamp(), 'requested_at is the claim');
        $this->assertSame($baselineCheck['received_at'], $check->received_at, 'the check row keeps the last success time');
        $this->assertSame($baselineCheck['claimed_change_seq'], $check->claimed_change_seq, 'premise: nothing changed between the two claims');

        // The memo: only "not available" makes one, for 24 hours from the claim plus one second.
        $memo = $this->memoRow();
        if ($case['memo'] === null) {
            $this->assertNull($memo, 'no other answer is remembered');
            $this->assertSame(0, DB::table('plaid_action_memos')->count());
        } else {
            $this->assertNotNull($memo, 'a not-available answer is remembered');
            $this->assertSame($case['memo'], $memo->kind);
            $this->assertSame($case['message'], $memo->message);
            $this->assertSame($case['code'], $memo->last_error_code);
            $this->assertSame($t1->getTimestamp() + self::HOURS_24 + 1, Carbon::parse((string) $memo->retry_at)->getTimestamp(), 'retry_at is requested_at + 24 h + 1 s');
        }

        // Streams, the link, the other screens: unchanged.
        $this->assertSame($streamsBefore, $this->rows('plaid_recurring_streams'), 'stored streams are byte-identical');
        $this->assertSame($listBefore, $this->recurringList($this->owner)->json('data'), 'and none is marked ended or vanished');
        $this->assertSame($linkBefore, $this->linkSnapshot(), 'the link\'s sync state, secret and row are byte-identical');
        $this->assertSame($itemsBefore, (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->getContent(), 'GET /items is byte-identical');
        $this->assertSame($transactionsBefore, (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->getContent(), 'GET /transactions is byte-identical');
        $sync = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $sync->status, 'the link is never stopped by a streams answer');
        $this->assertNotSame('transactions_unavailable', $sync->attention_reason, 'ErrorCatalog\'s unavailable outcome is never reached');

        // Announced to open screens, never as a link change.
        $this->assertSame([['item_id' => $this->itemId]], $this->broadcastsOf(PlaidRecurringStreamsChanged::class), 'one recurring announcement');
        $this->assertSame([], $this->broadcastsOf(PlaidItemStatusChanged::class), 'the link did not change');

        // Nothing of Plaid's text, a token or a key anywhere; every column within its bound.
        $this->assertNotSame([], $this->recorder->broadcasts, 'premise: the answer was broadcast');
        $this->assertNothingForbidden($this->recurringSurfaces());
        $this->assertRecurringColumnsWithinBounds();
        $this->assertNoFailedJobs();
    }

    /** SC-005, FR-017: the answer never breaks the link's ordinary download, and Refresh still works. */
    #[DataProvider('nonLinkCases')]
    #[Test]
    public function refresh_still_works_right_after_and_the_download_succeeds(string $name): void
    {
        $case = RecurringCases::table()[$name];
        $this->storeFirstStreams();
        $this->travelTo($this->t0->copy()->addSeconds(self::HOURS_24));
        $this->bindFailure($case);
        $this->runRecurringCheck();
        $this->assertNotSame($this->t0->getTimestamp(), Carbon::parse((string) $this->checkRow()->requested_at)->getTimestamp(), 'premise: the failing request was made');

        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => \Tests\Support\Fixtures\PlaidResponses::syncPage(nextCursor: 'cursor-after-refresh')['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => \Tests\Support\Fixtures\PlaidResponses::accountsGet($this->twoAccounts())['body']]);
        $this->bindStandIn();
        $this->travel(1)->minutes();
        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $state->status);
        $this->assertSame('cursor-after-refresh', $state->cursor, 'the download the Refresh queued ran and succeeded');
    }

    /** G7, FR-015, SC-005: the first request is the only one in 24 hours, however many downloads change rows. */
    #[DataProvider('unavailableCases')]
    #[Test]
    public function an_unavailable_answer_holds_the_link_off_for_24_hours_and_a_later_success_clears_it(string $name): void
    {
        $case = RecurringCases::table()[$name];
        $this->bindFailure($case);
        $this->runRecurringCheck();
        $this->assertCount(1, $this->standInStreamRequests(), 'premise: the first request reached the stand-in');
        $this->assertSame('unavailable', $this->linkViews()[$this->itemId]['state'], 'premise: it was not available');
        $memo = $this->memoRow();
        $this->assertNotNull($memo, 'premise: remembered');
        $retryAt = Carbon::parse((string) $memo->retry_at);
        $this->assertSame($this->t0->getTimestamp() + self::HOURS_24 + 1, $retryAt->getTimestamp(), 'premise: 24 h + 1 s after the claim');
        $this->assertSame([], $this->rows('plaid_recurring_streams'), 'premise: nothing was ever stored');
        $linkBefore = $this->linkSnapshot();
        $seqBefore = (int) PlaidItemSyncState::where('plaid_item_id', $this->itemId)->value('transactions_change_seq');

        // Refresh and its download are untouched by the answer.
        $this->downloadViaStandIn($this->itemId, [$this->changedRow(0)], 'cursor-h0');
        $this->assertSame('active', PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole()->status);

        // 24 hours of downloads that each change rows, and the command every quarter hour.
        for ($hour = 1; $hour < 24; $hour++) {
            $this->travelTo($this->t0->copy()->addHours($hour)->addMinutes(10));
            $this->downloadViaStandIn($this->itemId, [$this->changedRow($hour)], 'cursor-h'.$hour);
            for ($step = 0; $step < 4; $step++) {
                $this->travelTo($this->t0->copy()->addHours($hour)->addMinutes(15 * ($step + 1)));
                $this->runRecurringCheck();
            }
        }
        $this->assertGreaterThan($seqBefore + 20, (int) PlaidItemSyncState::where('plaid_item_id', $this->itemId)->value('transactions_change_seq'), 'premise: every hour\'s download changed rows');
        $this->assertCount(1, $this->standInStreamRequests(), 'no request reached the stand-in in 23 hours of changes');

        $this->travelTo($this->t0->copy()->addSeconds(self::HOURS_24));
        $this->runRecurringCheck();
        $this->assertCount(1, $this->standInStreamRequests(), 'still none at exactly 24 hours: the memo lasts one second more');
        $this->assertSame($this->memoRow()->retry_at, $memo->retry_at, 'a refused claim does not move the memo');

        // The 25th hour asks again; a success deletes the memo.
        $this->standInSuccess();
        $this->travelTo($this->t0->copy()->addHours(25));
        $this->runRecurringCheck();
        $this->assertCount(2, $this->standInStreamRequests(), 'asked again at the 25th hour');
        $this->assertNull($this->memoRow(), 'a success deletes the memo');
        $view = $this->linkViews()[$this->itemId];
        $this->assertSame(['current', null, null, null], [$view['state'], $view['message'], $view['reason'], $view['next_check_at']]);
        $this->assertCount(3, $this->recurringList($this->owner)->json('data'));
        $this->assertNoFailedJobs();
        $this->assertSame($linkBefore['secret'], $this->linkSnapshot()['secret'], 'the secret was never touched');
    }

    /** G8, G9, FR-013: a failure moves the interval gate, so it is not asked again before the hour. */
    #[DataProvider('failedCases')]
    #[Test]
    public function a_failed_answer_is_not_retried_before_the_hour_and_its_owed_change_is_asked_once_after_it(string $name): void
    {
        $case = RecurringCases::table()[$name];
        $this->storeFirstStreams();
        $t1 = $this->t0->copy()->addSeconds(self::HOURS_24);
        $this->travelTo($t1);
        $this->bindFailure($case);
        $this->runRecurringCheck();
        $this->assertSame($case['outcome'], $this->checkRow()->outcome, 'premise: the answer failed as the case says');
        $standIn = count($this->standInStreamRequests());

        // A download that changes rows, then every run inside the hour.
        $this->downloadViaStandIn($this->itemId, [$this->changedRow(1)], 'cursor-owed');
        $this->assertGreaterThan((int) $this->checkRow()->seen_change_seq, (int) PlaidItemSyncState::where('plaid_item_id', $this->itemId)->value('transactions_change_seq'), 'premise: a change is owed');
        $this->standInSuccess();
        $before = count($this->standInStreamRequests());
        for ($second = 300; $second <= 3600; $second += 300) {
            $this->travelTo($t1->copy()->addSeconds($second));
            $this->runRecurringCheck();
        }
        $this->assertCount($before, $this->standInStreamRequests(), 'nothing is asked inside the hour, at +3600 s included');

        $this->travelTo($t1->copy()->addSeconds(3601));
        $this->runRecurringCheck();
        $this->assertCount($before + 1, $this->standInStreamRequests(), 'asked once right after the hour');
        $this->assertSame('ok', $this->checkRow()->outcome);
        $this->assertSame('current', $this->linkViews()[$this->itemId]['state']);
        $this->assertSame(self::zulu($t1->copy()->addSeconds(3601)), $this->linkViews()[$this->itemId]['received_at']);
        $this->assertGreaterThanOrEqual($standIn, $before, 'premise: the failing request is counted before');
    }

    /** G10, FR-018: an answer that describes the link changes it exactly as a download receiving it. */
    #[DataProvider('linkCases')]
    #[Test]
    public function an_answer_that_describes_the_link_gives_the_state_a_download_gives_and_announces_it(string $name): void
    {
        $case = RecurringCases::table()[$name];
        // A second link whose download receives the same answer, made before the stand-in is bound.
        $second = $this->linkForRecurring($this->owner, $this->plaid, 'second');
        $this->server->scriptFor('/transactions/sync', $case['behaviour']);
        $this->server->scriptFor('/accounts/get', $case['behaviour']);
        $this->bindStandIn();
        $this->requestSync($second);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertNotSame('active', PlaidItemSyncState::where('plaid_item_id', $second)->sole()->status, 'premise: the download of the second link met the answer');

        $this->observe();
        $this->standInSuccess();
        $this->runRecurringCheck();
        $this->assertCount(1, $this->standInStreamRequests(), 'premise: only this link was asked (the second one cannot download)');
        $t1 = Carbon::now()->addSeconds(self::HOURS_24);
        $this->travelTo($t1);
        $this->recorder->reset();
        $streamsBefore = $this->rows('plaid_recurring_streams');

        $this->bindFailure($case);
        $this->runRecurringCheck();
        $this->assertCount(2, $this->standInStreamRequests());
        $this->assertStandInAnswerCarriedTheText($case);

        // The same state, sentence and retry schedule a download receives.
        $problem = fn (string $id) => (function () use ($id) {
            $state = PlaidItemSyncState::where('plaid_item_id', $id)->sole();

            return [
                'status' => $state->status, 'attention_reason' => $state->attention_reason, 'last_error_code' => $state->last_error_code,
                'last_error_message' => $state->last_error_message, 'retry_count' => $state->retry_count, 'next_retry_at' => $state->next_retry_at,
                'secrets' => $this->secretCount($id),
            ];
        })();
        $this->assertNotSame('active', $problem($this->itemId)['status'], 'the link changed state');
        $this->assertSame($problem($second), $problem($this->itemId), 'status, attention reason, message, retry schedule and secret equal what a download writes');
        $view = fn (string $id) => array_intersect_key(
            collect($this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data'))->firstWhere('id', $id),
            array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed'])
        );
        $this->assertSame($view($second), $view($this->itemId), 'the owner sees the same status, reason and message');

        // The screen: paused with the link sentence; the check row carries the link's own sentence.
        $link = $this->linkViews()[$this->itemId];
        $this->assertSame([$case['state'], $case['message']], [$link['state'], $link['message']]);
        $check = $this->checkRow();
        $this->assertSame(['idle', 'link_error', $case['code']], [$check->state, $check->outcome, $check->last_error_code]);
        $this->assertSame($problem($second)['last_error_message'], $check->message, 'the check row holds the link\'s own sentence');
        $this->assertNotSame('', (string) $check->message);
        $this->assertNull($this->memoRow(), 'no memo');
        $this->assertSame($streamsBefore, $this->rows('plaid_recurring_streams'), 'stored streams are untouched');

        // One announcement of the link, and the streams announcement.
        $this->assertCount(1, $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'one PlaidItemStatusChanged for the link');
        $this->assertCount(1, $this->broadcastsOf(PlaidRecurringStreamsChanged::class, $this->itemId));
        $this->assertNothingForbidden($this->recurringSurfaces());
        $this->assertRecurringColumnsWithinBounds();

        // The link is no longer asked, however long it waits (paused).
        $before = count($this->standInStreamRequests());
        $this->travelTo($t1->copy()->addDays(3));
        $this->runRecurringCheck();
        $this->assertCount($before, $this->standInStreamRequests(), 'a link that cannot download is not asked');
    }
}
