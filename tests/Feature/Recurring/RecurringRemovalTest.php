<?php

namespace Tests\Feature\Recurring;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * A removal that commits while Plaid is answering a streams request (spec 143
 * G17 third clause, RC Record step 2, edge case "removed during a request").
 * The keep-data cases come in Phase 7 (T082). The request is the real
 * `plaid:check-recurring`; the DELETE goes through the HTTP kernel from
 * inside the scripted transport, and the removal job is run by a real worker.
 */
class RecurringRemovalTest extends TestCase
{
    use ChecksRecurring;

    private const T0 = '2026-12-05 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
    }

    #[Test]
    public function a_removal_that_finishes_while_plaid_answers_stops_the_record_and_writes_no_stream(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkTwoAccounts($owner, $plaid, [PlaidResponses::transaction('rm-1', 'acc-1')]);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());

        $during = [];
        $plaid->route(self::STREAMS_PATH, function () use ($owner, $itemId, &$during) {
            $during[] = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->getStatusCode();
            $this->workQueueOnce();

            return PlaidResponses::recurringGet(
                [PlaidResponses::stream(['stream_id' => 'RM-STREAM-IN'])],
                [PlaidResponses::stream(['stream_id' => 'RM-STREAM-OUT', 'description' => 'RM BILL'])],
            );
        });

        $this->runRecurringCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the request was in flight');
        $this->assertCount(1, $this->streamRequests($plaid), 'premise: the request was made');
        $this->assertNoFailedJobs();

        $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame('idle', $check->state);
        $this->assertSame('stopped', $check->outcome, 'the link was removed while Plaid answered');
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count(), 'no stream row is written for a removed link');
        $this->assertNull(PlaidItem::withTrashed()->findOrFail($itemId)->recurring_received_at, 'streams were never received');
        $this->assertNull($check->received_at);

        // The removal went through as it does without a streams request.
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($itemId)->trashed(), 'the removal with its data dropped went through');
    }

    #[Test]
    public function a_link_that_is_only_removing_when_plaid_answers_is_also_stopped_and_the_removal_then_proceeds(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkTwoAccounts($owner, $plaid, [PlaidResponses::transaction('rm-2', 'acc-1')]);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());

        $plaid->route(self::STREAMS_PATH, function () use ($owner, $itemId) {
            // The removal is accepted and queued; its job has not run yet.
            $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'))->assertStatus(202);

            return PlaidResponses::recurringGet([], [PlaidResponses::stream(['stream_id' => 'RM-STREAM-PENDING'])]);
        });

        $this->runRecurringCheck();

        $this->assertCount(1, $this->streamRequests($plaid), 'premise: the request was made');
        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->status, 'premise: the job has not run');
        $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome]);
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count(), 'nothing is written for a link that is being removed');
        $this->assertNull(PlaidItem::findOrFail($itemId)->recurring_received_at);

        // The removal proceeds as today.
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->status);
        $this->assertSame(0, DB::table('plaid_recurring_streams')->count());
    }

    /**
     * A link with two held transactions and two streams (one grouping both
     * transactions, one ended), and a second link of the same owner with one
     * stream that removal must never touch.
     *
     * @return array{owner: \ClarionApp\Backend\Models\User, plaid: \Tests\Support\ScriptedPlaidTransport, removed: string, kept: string}
     */
    private function linksWithStreams(): array
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $removed = $this->linkTwoAccounts($owner, $plaid, [
            PlaidResponses::transaction('rm-t1', 'acc-1', amount: 20, date: '2026-11-01', name: 'REMOVAL BILL'),
            PlaidResponses::transaction('rm-t2', 'acc-1', amount: 20, date: '2026-12-01', name: 'REMOVAL BILL'),
        ]);
        $kept = $this->linkForRecurring($owner, $plaid, 'keeper');
        $plaid->route('/item/remove', PlaidResponses::itemRemove());

        $this->answerStreamsWith($plaid, function (array $body) {
            if (($body['access_token'] ?? '') === $this->accessTokenFor('keeper')) {
                return PlaidResponses::recurringGet([], [PlaidResponses::stream(['stream_id' => 'KEEPER-OUT', 'account_id' => 'acc-keeper', 'description' => 'KEEPER BILL', 'transaction_ids' => ['tx-keeper']])]);
            }

            return PlaidResponses::recurringGet([], [
                PlaidResponses::stream(['stream_id' => 'RM-OUT', 'account_id' => 'acc-1', 'description' => 'REMOVAL BILL', 'transaction_ids' => ['rm-t1', 'rm-t2']]),
                PlaidResponses::stream(['stream_id' => 'RM-OLD', 'account_id' => 'acc-2', 'description' => 'REMOVAL OLD', 'is_active' => false, 'transaction_ids' => []]),
            ]);
        });
        $this->runRecurringCheck();
        $this->assertSame(3, DB::table('plaid_recurring_streams')->count(), 'premise: the streams are stored');
        $this->assertCount(3, $this->recurringList($owner)->assertOk()->json('data'), 'premise: all are listed');

        return compact('owner', 'plaid', 'removed', 'kept');
    }

    #[Test]
    public function removing_with_the_data_soft_deletes_each_stream_of_the_link_through_the_bridge_and_leaves_other_links_alone(): void
    {
        ['owner' => $owner, 'plaid' => $plaid, 'removed' => $removed, 'kept' => $kept] = $this->linksWithStreams();
        $streamIds = [$this->streamUuid($owner, 'RM-OUT'), $this->streamUuid($owner, 'RM-OLD')];
        $keeperStream = $this->streamUuid($owner, 'KEEPER-OUT');
        $bridge = $this->enableRecordingBridge();

        $this->travel(1)->minutes();
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$removed.'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $deletes = [];
        foreach ($bridge->payloadsFor('plaid_recurring_streams') as $entry) {
            if (($entry['tableData']['deleted_at'] ?? null) !== null) {
                $deletes[$entry['tableData']['id']] = ($deletes[$entry['tableData']['id']] ?? 0) + 1;
            }
        }
        $this->assertEqualsCanonicalizing($streamIds, array_keys($deletes), 'one delete for each stream of the removed link and for no other');
        $this->assertSame([1, 1], array_values($deletes), 'each exactly once');
        $this->assertSame(2, DB::table('plaid_recurring_streams')->whereNotNull('deleted_at')->count());
        $this->assertNull(DB::table('plaid_recurring_streams')->where('id', $keeperStream)->value('deleted_at'), 'the other link\'s stream is untouched');

        foreach ($streamIds as $id) {
            $response = $this->recurringDetail($owner, $id);
            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame(['message' => 'Not found.'], $response->json());
        }
        $list = $this->recurringList($owner)->assertOk();
        $this->assertSame([$keeperStream], array_column($list->json('data'), 'id'));
        $this->assertSame([$kept], array_column($list->json('links'), 'item_id'), 'the removed link is not listed');
        $this->assertSame([], $this->recurringList($owner, ['item_id' => $removed])->json('data'), 'empty for that link');
        $this->recurringDetail($owner, $keeperStream)->assertOk();
    }

    #[Test]
    public function removing_with_the_data_kept_still_lists_the_streams_as_no_longer_updated_and_never_asks_plaid_for_that_link_again(): void
    {
        ['owner' => $owner, 'plaid' => $plaid, 'removed' => $removed] = $this->linksWithStreams();
        $streamId = $this->streamUuid($owner, 'RM-OUT');
        $requestsBefore = count($this->streamRequests($plaid));
        $bridge = $this->enableRecordingBridge();

        $this->travel(1)->minutes();
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$removed.'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame([], array_filter(
            $bridge->payloadsFor('plaid_recurring_streams'),
            fn (array $e) => ($e['tableData']['deleted_at'] ?? null) !== null
        ), 'no stream is deleted');
        $this->assertSame(0, DB::table('plaid_recurring_streams')->whereNotNull('deleted_at')->count());

        $list = $this->recurringList($owner)->assertOk();
        $this->assertCount(3, $list->json('data'), 'all three streams are still listed');
        $byId = array_column($list->json('data'), null, 'id');
        $this->assertTrue($byId[$streamId]['link_removed']);
        $this->assertTrue($byId[$this->streamUuid($owner, 'RM-OLD')]['link_removed']);
        $this->assertFalse($byId[$this->streamUuid($owner, 'KEEPER-OUT')]['link_removed']);
        $link = array_column($list->json('links'), null, 'item_id')[$removed];
        $this->assertSame(['removed', self::REMOVED_SENTENCE], [$link['state'], $link['message']]);

        $detail = $this->recurringDetail($owner, $streamId)->assertOk();
        $this->assertSame(['2026-12-01', '2026-11-01'], array_column($detail->json('data.transactions'), 'date'), 'the kept transactions still resolve, newest first');
        $this->assertSame('removed', $detail->json('data.link.state'));

        // Nothing is asked for the link, now or later, whatever downloads or the daily check do.
        $this->travel(26)->hours();
        $this->runRecurringCheck();
        $this->travel(2)->days();
        $this->runRecurringCheck();
        $asked = array_map(fn (array $b) => (string) ($b['access_token'] ?? ''), array_slice($this->streamRequests($plaid), $requestsBefore));
        $this->assertNotSame([], $asked, 'premise: the daily check did run and asked for the link that is still live');
        $this->assertSame([], array_values(array_diff($asked, [$this->accessTokenFor('keeper')])), 'no request is ever made for the removed link');
    }

    // ---- Journeys on a link that predates the feature (Phase 8, T094) ----

    /**
     * A link made through POST /items, put in the state it had before the
     * feature, asked once at the first run after the upgrade (two streams
     * stored), then given a change that is owed an hour later. Returns the
     * moment the owed request may be made.
     *
     * @return array{owner: \ClarionApp\Backend\Models\User, plaid: \Tests\Support\ScriptedPlaidTransport, itemId: string, askAt: Carbon}
     */
    private function predatedLinkWithEarlierStreams(): array
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkTwoAccounts($owner, $plaid, [
            PlaidResponses::transaction('pr-t1', 'acc-1', amount: 20, date: '2026-11-01', name: 'EARLIER BILL'),
            PlaidResponses::transaction('pr-t2', 'acc-1', amount: 20, date: '2026-12-01', name: 'EARLIER BILL'),
        ]);
        $this->predateRecurring($itemId);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->answerStreams($plaid, [], [
            PlaidResponses::stream(['stream_id' => 'PR-OUT', 'account_id' => 'acc-1', 'description' => 'EARLIER BILL', 'average_amount' => ['amount' => 20], 'last_amount' => ['amount' => 20], 'transaction_ids' => ['pr-t1', 'pr-t2']]),
            PlaidResponses::stream(['stream_id' => 'PR-OLD', 'account_id' => 'acc-2', 'description' => 'EARLIER OLD', 'is_active' => false, 'transaction_ids' => []]),
        ]);

        $this->travel(5)->minutes();
        $this->runRecurringCheck();
        $firstAsk = Carbon::now();
        $this->assertCount(1, $this->streamRequests($plaid), 'premise: asked once at the first run after the upgrade');
        $this->assertSame(2, DB::table('plaid_recurring_streams')->count(), 'premise: two streams stored');
        $this->assertNotNull(PlaidItem::findOrFail($itemId)->recurring_received_at);

        $this->travelTo($firstAsk->copy()->addMinutes(30));
        $this->syncAgain($itemId, $plaid, [PlaidResponses::syncPage(
            added: [PlaidResponses::transaction('pr-t3', 'acc-1', amount: 20, date: '2026-12-04', name: 'EARLIER BILL')],
            nextCursor: 'cursor-pr-2',
        )], $this->twoAccounts());
        $this->assertSame(1, (int) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('transactions_change_seq'), 'premise: a change is owed');
        $this->travelTo($firstAsk->copy()->addSeconds(3601));

        return ['owner' => $owner, 'plaid' => $plaid, 'itemId' => $itemId, 'askAt' => $firstAsk];
    }

    #[Test]
    public function a_predated_link_removed_with_its_data_while_its_next_request_is_answered_is_stopped_writes_nothing_and_loses_its_earlier_streams(): void
    {
        ['owner' => $owner, 'plaid' => $plaid, 'itemId' => $itemId] = $this->predatedLinkWithEarlierStreams();
        $before = DB::table('plaid_recurring_streams')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $during = [];
        $plaid->route(self::STREAMS_PATH, function () use ($owner, $itemId, &$during) {
            $during[] = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->getStatusCode();
            $this->workQueueOnce();

            return PlaidResponses::recurringGet([], [
                PlaidResponses::stream(['stream_id' => 'PR-OUT', 'account_id' => 'acc-1', 'description' => 'CHANGED BY ANSWER', 'average_amount' => ['amount' => 99], 'transaction_ids' => ['pr-t1']]),
                PlaidResponses::stream(['stream_id' => 'PR-NEW', 'account_id' => 'acc-1', 'description' => 'NEW IN ANSWER', 'transaction_ids' => []]),
            ]);
        });

        $this->runRecurringCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the request was in flight');
        $this->assertCount(2, $this->streamRequests($plaid), 'premise: the second request was made');
        $this->assertNoFailedJobs();
        $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome]);

        $after = DB::table('plaid_recurring_streams')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(2, $after, 'no stream was added by the answer');
        foreach ($after as $i => $row) {
            $this->assertNotNull($row['deleted_at'], 'each earlier stream is soft-deleted by the removal');
            unset($row['deleted_at'], $row['updated_at'], $before[$i]['deleted_at'], $before[$i]['updated_at']);
            $this->assertSame($before[$i], $row, 'the answer changed nothing in it');
        }
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($itemId)->trashed(), 'the removal went through');
        $this->assertSame([], $this->recurringList($owner)->assertOk()->json('data'));
        $this->recurringDetail($owner, $this->streamUuid($owner, 'PR-OUT'))->assertStatus(404);
    }

    #[Test]
    public function a_predated_link_removed_with_its_data_kept_while_its_next_request_is_answered_is_stopped_keeps_its_streams_and_is_never_asked_again(): void
    {
        ['owner' => $owner, 'plaid' => $plaid, 'itemId' => $itemId] = $this->predatedLinkWithEarlierStreams();
        $before = DB::table('plaid_recurring_streams')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $during = [];
        $plaid->route(self::STREAMS_PATH, function () use ($owner, $itemId, &$during) {
            $during[] = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'))->getStatusCode();
            $this->workQueueOnce();

            return PlaidResponses::recurringGet([], [
                PlaidResponses::stream(['stream_id' => 'PR-OUT', 'account_id' => 'acc-1', 'description' => 'CHANGED BY ANSWER', 'average_amount' => ['amount' => 99], 'transaction_ids' => ['pr-t1']]),
                PlaidResponses::stream(['stream_id' => 'PR-NEW', 'account_id' => 'acc-1', 'description' => 'NEW IN ANSWER', 'transaction_ids' => []]),
            ]);
        });

        $this->runRecurringCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the request was in flight');
        $this->assertNoFailedJobs();
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->status, 'premise: the removal finished');
        $check = PlaidRecurringCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome]);
        $this->assertSame($before, DB::table('plaid_recurring_streams')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'the earlier streams are exactly as they were: kept, none added, none changed');

        $list = $this->recurringList($owner)->assertOk();
        $this->assertCount(2, $list->json('data'));
        foreach ($list->json('data') as $row) {
            $this->assertTrue($row['link_removed']);
        }
        $link = array_column($list->json('links'), null, 'item_id')[$itemId];
        $this->assertSame(['removed', self::REMOVED_SENTENCE], [$link['state'], $link['message']]);

        $asked = count($this->streamRequests($plaid));
        $this->travel(3)->days();
        $this->runRecurringCheck();
        $this->travel(3)->days();
        $this->runRecurringCheck();
        $this->assertCount($asked, $this->streamRequests($plaid), 'no further request, whatever the day brings');
    }
}
