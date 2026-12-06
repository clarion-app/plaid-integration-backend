<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsOnDemand;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T065 (research R8 "Proven through the real client", G8 to G11,
 * FR-019 to FR-024, SC-005, SC-006, quickstart section 6): each Plaid failure
 * answer for each of the two actions, produced by the package's real Guzzle
 * client against the local Plaid stand-in (its existing modes), never by a
 * hand-written error string.
 *
 * One link serves both actions (a checking account and a credit card). Billed
 * calls are counted at the stand-in, and at the scripted transport once the
 * test has bound that back for the later calls.
 */
class OnDemandFailurePathTest extends TestCase
{
    use FailsOnDemand, FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private const HOURS_24 = 24;

    private function case(string $name): array
    {
        return self::caseTable()[$name];
    }

    /** A second link of the same owner, made the way an owner makes it, for the "same as a download" comparison. */
    private function makeSecondLink(): string
    {
        $itemId = $this->linkAndSync(
            $this->user,
            $this->plaid,
            [PlaidResponses::transaction('tx-9', 'acc-9')],
            [PlaidResponses::account('acc-9', mask: '0009')],
            $this->linkRequestBody('ins_fixture_2', 'Second Platypus Bank', [['id' => 'acc-9', 'mask' => '0009', 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-fixture-0002'),
            'item-fixture-0002',
        );
        $this->scriptQuiet();

        return $itemId;
    }

    /** What a state row says about the link's problem, for equality between two links. */
    private function problemOf(string $itemId): array
    {
        $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->sole();

        return [
            'status'             => $state->status,
            'attention_reason'   => $state->attention_reason,
            'last_error_code'    => $state->last_error_code,
            'last_error_message' => $state->last_error_message,
            'retry_count'        => $state->retry_count,
            'next_retry_at'      => $state->next_retry_at,
            'secrets'            => $this->secretCount($itemId),
        ];
    }

    /** The Item as the list shows it, reduced to what a link's problem looks like to the owner. */
    private function itemProblemView(string $itemId): array
    {
        $item = collect($this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data'))->firstWhere('id', $itemId);

        return array_intersect_key($item, array_flip(['status', 'attention_reason', 'message', 'revoke_unconfirmed']));
    }

    /** Whether the owner may sign in again for the link (the repair path): the status and answer of POST /link-token. */
    private function repairAnswer(string $itemId): array
    {
        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate('link-sandbox-repair'));
        $response = $this->actingAs($this->user, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId]);

        return ['status' => $response->getStatusCode(), 'error' => $response->json('error')];
    }

    /** The answer to every case, as the owner sees it, checked against the case table. */
    #[DataProvider('everyCase')]
    #[Test]
    public function each_answer_gives_its_sentence_and_the_effect_on_the_link_the_requirement_names(string $action, string $name): void
    {
        $case = $this->case($name);
        $expected = $this->expectedFor($action, $case);
        $this->setUpFailureLink();
        $this->travel(1)->minutes();
        $linkBefore = $this->linkSnapshot();
        $dataBefore = $this->dataSnapshot();
        $this->observeEverything();

        $this->bindFailure($case);
        $shown = $this->act($action);

        if ($this->server !== null) {
            $paths = array_map(fn (array $r) => $r['path'], $this->server->requests());
            $this->assertSame([$action === 'fetch' ? '/transactions/refresh' : '/accounts/balance/get'], $paths, 'the real client sent one billed request to the stand-in, and nothing else');
            $this->assertStandInAnswerCarriedTheText($case);
        }

        // The outcome and its sentence.
        $this->assertSame('ended', $shown['state']);
        $this->assertSame($expected['outcome'], $shown['outcome'], "outcome of {$name} for the {$action}");
        if ($expected['message'] !== null) {
            $this->assertSame($expected['message'], $shown['message'], "the sentence of {$name} for the {$action}");
        } else {
            $this->assertNotEmpty($shown['message'], 'a link error shows the link\'s own sentence');
        }
        $this->assertLessThanOrEqual(255, mb_strlen((string) $shown['message']));
        $row = $this->ownRow($action);
        $this->assertSame('ended', $row->state);
        $this->assertSame($expected['outcome'], $row->outcome);
        $this->assertSame($shown['message'], $row->message, 'the stored sentence is the one shown');
        if ($case['kind'] !== 'link') {
            $this->assertSame($case['code'], $row->last_error_code, 'only the error code the real client reduced the answer to is stored');
        }

        // Balances and transactions are never touched by a failure.
        $this->assertSame($dataBefore, $this->dataSnapshot(), 'accounts and transactions are byte-identical');

        if ($case['kind'] !== 'link') {
            $this->assertSame($linkBefore, $this->linkSnapshot(), 'the link\'s stored status, attention reason, message, retry schedule and secret are byte-identical');
        }

        // Nothing of Plaid's text, a token or a key anywhere; every column within its bound.
        $this->assertNothingForbidden($this->surfaces());
        $this->assertNotSame([], $this->recorder->broadcasts, 'premise: the answer was broadcast');
        $this->assertColumnsWithinBounds();
        $this->assertNoFailedJobs();

        if ($case['kind'] === 'link') {
            $this->assertNotSame($linkBefore['sync_state']['status'], $this->problemOf($this->itemId)['status'], 'the link changed state');

            // G10, FR-023: the same state a download receives for the same answer, which a second link's download meets.
            $this->backToScripted();
            $second = $this->makeSecondLink();
            $this->server->bind($this->app);
            $this->requestSync($second);
            $this->workQueueOnce();
            $this->assertNoFailedJobs();
            $this->assertSame($this->problemOf($second), $this->problemOf($this->itemId), 'status, attention reason, message, retry schedule and secret equal what a download writes');
            $this->assertSame($this->itemProblemView($second), $this->itemProblemView($this->itemId), 'the owner sees the same status, reason and message');
            $this->assertSame($this->problemOf($second)['last_error_message'], $shown['message'], 'the fetch or reading shows the link\'s own sentence');
            $this->assertNothingForbidden($this->surfaces());

            $this->backToScripted();
            $this->assertSame($this->repairAnswer($second), $this->repairAnswer($this->itemId), 'the same repair availability');
            $this->assertSame($case['code'] === 'INVALID_ACCESS_TOKEN' ? 0 : 1, $this->secretCount(), 'a disconnect force-deletes the token as a download does');
        }

        // The memo: only an unavailable answer makes one, for 24 hours.
        $memo = $this->memoRow($action);
        if ($case['kind'] === 'unavailable') {
            $this->assertNotNull($memo, 'a not-available answer is remembered');
            $this->assertSame($case['memo'], $memo->kind);
            $this->assertSame($expected['message'], $memo->message);
            $this->assertSame($case['code'], $memo->last_error_code);
            $this->assertTrue(Carbon::parse($memo->answered_at)->equalTo($this->answeredAt), 'answered_at is the moment of the answer');
            $this->assertTrue(Carbon::parse($memo->retry_at)->equalTo($this->answeredAt->copy()->addHours(self::HOURS_24)), 'retry_at is answered_at + 24 hours');
        } else {
            $this->assertNull($memo, 'no other answer is remembered');
            $this->assertSame(0, $this->memoCount());
        }

        // One billed call, and no second.
        $this->backToScripted();
        $this->assertSame(0, $this->billedAtTransport(), 'nothing else was billed');
        $this->assertSame($this->server === null ? 0 : 1, $this->billedAtStandIn());
    }

    /** SC-005: the answer never breaks the link's ordinary download, and nothing is retried over a day. */
    #[DataProvider('notLinkCases')]
    #[Test]
    public function refresh_still_works_right_after_and_no_billed_request_follows_in_24_hours(string $action, string $name): void
    {
        $case = $this->case($name);
        $this->setUpFailureLink();
        $this->travel(1)->minutes();
        $this->observeEverything();
        $this->bindFailure($case);
        $this->act($action);
        $at = $this->answeredAt->copy();
        $standIn = $this->billedAtStandIn();
        $this->backToScripted();

        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $state->status, 'the link is untouched');
        $this->actingAs($this->user, 'api')->postJson($this->api('/items/'.$this->itemId.'/refresh'))
            ->assertStatus(202)->assertExactJson(['queued' => true]);
        $this->drainDownloads();
        $after = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('active', $after->status);
        $this->assertSame('cursor-quiet', $after->cursor, 'the download the Refresh queued ran and succeeded');
        $this->assertTrue($after->last_success_at->greaterThanOrEqualTo($at), 'and stored its success');

        // Twenty-four simulated hours of the every-minute sweep (sampled every 15 minutes).
        for ($minutes = 15; $minutes <= 24 * 60; $minutes += 15) {
            $this->travelTo($at->copy()->addMinutes($minutes));
            $this->sweepNow();
            $this->drainDownloads();
        }

        $this->assertNothingForbidden($this->surfaces());
        $this->assertSame(0, $this->billedAtTransport(), 'no billed request in 24 hours of sweeps (FR-018)');
        $this->assertSame($standIn, $this->billedAtStandIn(), 'nor at the stand-in');
        $this->assertSame('active', PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole()->status);
        $this->assertNoFailedJobs();
    }

    /** FR-019, G8: a not-available answer is remembered per link and action for 24 hours and a success clears it. */
    #[DataProvider('unavailableCases')]
    #[Test]
    public function a_not_available_answer_is_answered_locally_for_24_hours_and_a_later_success_clears_it(string $action, string $name): void
    {
        $case = $this->case($name);
        $expected = $this->expectedFor($action, $case);
        $this->setUpFailureLink();
        $this->travel(1)->minutes();
        $this->bindFailure($case);
        $this->act($action);
        $at = $this->answeredAt->copy();
        $memo = $this->memoRow($action);
        $this->assertNotNull($memo, 'premise: the answer was remembered');
        $retryAt = Carbon::parse($memo->retry_at);
        $standIn = $this->billedAtStandIn();
        $this->assertSame(1, $standIn, 'premise: one call reached the stand-in');
        $this->backToScripted();
        $linkBefore = $this->linkSnapshot();
        $rowBefore = (array) $this->ownRow($action);

        // The list says so before the owner asks again.
        if ($action === 'fetch') {
            $offered = $this->bankFetchJson();
        } else {
            $offered = $this->accountJson('acc-2')['realtime_balance'];
        }
        $this->assertFalse($offered['offered'], 'the control is not offered');
        $this->assertSame('unavailable', $offered['reason']);
        $this->assertSame($expected['message'], $offered['message']);
        $this->assertTrue(Carbon::parse($offered['retry_at'])->equalTo($retryAt));

        // An hour later, asking again is answered locally.
        $this->travelTo($at->copy()->addHour());
        $body = $this->ask($action)->assertStatus(409)->json();
        $this->assertSame('unavailable', $body['error']);
        $this->assertSame($expected['message'], $body['message'], 'the memo\'s own sentence');
        $this->assertTrue(Carbon::parse($body['retry_at'])->equalTo($retryAt), 'with the time Clarion will next ask Plaid');
        $this->assertSame(0, $this->billedAtTransport(), 'no request reaches Plaid');
        $this->assertSame($standIn, $this->billedAtStandIn());
        $this->assertSame($linkBefore, $this->linkSnapshot(), 'the link is untouched');
        $this->assertSame($rowBefore, (array) $this->ownRow($action), 'requested_at and the stored outcome are not moved by a refused request');
        $this->assertSame(0, DB::table('jobs')->count(), 'and nothing was queued');

        // The memo is per link and action: the other action is still allowed, and it does not clear this one.
        if ($action === 'reading') {
            $this->ask('reading', 'acc-1')->assertStatus(409)->assertJsonPath('error', 'unavailable');
            $this->assertSame(0, $this->billedAtTransport());
            $this->actAccepted('fetch');
            $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'the fetch of the same link is not refused by the reading\'s memo');
        } else {
            $this->actAccepted('reading');
            $this->assertSame(1, $this->balanceCalls(), 'the reading of the same link is not refused by the fetch\'s memo');
        }
        $this->assertNotNull($this->memoRow($action), 'the other action does not clear the memo');

        // One second short of 24 hours it is still answered locally.
        $billedNow = $this->billedAtTransport();
        $this->travelTo($retryAt->copy()->subSecond());
        $this->ask($action)->assertStatus(409)->assertJsonPath('error', 'unavailable');
        $this->assertSame($billedNow, $this->billedAtTransport());

        // At the 25th hour the request reaches Plaid again, and a success deletes the memo.
        $fetchesBefore = $this->callsTo('/transactions/refresh');
        $readingsBefore = $this->balanceCalls();
        $this->travelTo($at->copy()->addHours(25));
        $this->actAccepted($action);
        $this->assertSame($action === 'fetch' ? $fetchesBefore + 1 : $fetchesBefore, $this->callsTo('/transactions/refresh'));
        $this->assertSame($action === 'reading' ? $readingsBefore + 1 : $readingsBefore, $this->balanceCalls(), 'the request reached Plaid once more');
        $this->assertNull($this->memoRow($action), 'a success deletes the memo');
        $this->assertNoFailedJobs();
    }

    /** FR-018, FR-020: a failed answer (keys or temporary) is not remembered, and the next request is not refused as unavailable. */
    #[DataProvider('failedCases')]
    #[Test]
    public function a_failed_answer_keeps_no_memo_and_the_next_request_reaches_plaid_once_the_minimum_interval_has_passed(string $action, string $name): void
    {
        $case = $this->case($name);
        $this->setUpFailureLink();
        $this->travel(1)->minutes();
        $this->bindFailure($case);
        $this->act($action);
        $requestedAt = $this->postedAt->copy();
        $this->backToScripted();

        $this->assertSame(0, $this->memoCount(), 'no memo');
        $interval = $action === 'fetch' ? 30 : 5;

        $this->travelTo($requestedAt->copy()->addMinutes($interval)->subSecond());
        $body = $this->ask($action)->assertStatus(409)->json();
        $this->assertSame('too_soon', $body['error'], 'inside the minimum interval: too soon, never unavailable');
        $this->assertSame(0, $this->billedAtTransport());

        $this->travelTo($requestedAt->copy()->addMinutes($interval));
        $this->actAccepted($action);
        $this->assertSame(1, $this->billedAtTransport(), 'once the interval has passed the request reaches Plaid');
        $this->assertSame(0, $this->memoCount());
        $this->assertNoFailedJobs();
    }
}
