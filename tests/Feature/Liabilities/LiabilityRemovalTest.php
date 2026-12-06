<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidLiability;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\LiabilityStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Removal and liability detail (spec 144 G23, G24, FR-028): a removal that
 * commits while Plaid is answering a liability request, a removal that
 * drops the data (every liability row is soft-deleted through the model and
 * published as a delete) and one that keeps it (the detail is still served,
 * labelled as no longer updated, and nothing is ever asked again). The request is the real `plaid:check-liabilities`; the DELETE goes
 * through the HTTP kernel from inside the scripted transport, and the removal
 * job is run by a real worker.
 */
class LiabilityRemovalTest extends TestCase
{
    use ChecksLiabilities;

    private const T0 = '2026-12-06 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
    }

    private function answer(): array
    {
        return PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-card')],
            student: [PlaidResponses::studentLiability('acc-student')],
            mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')],
        );
    }

    #[Test]
    public function a_removal_that_finishes_while_plaid_answers_stops_the_record_and_writes_no_liability_row(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkWithLiabilityAccounts($owner, $plaid);
        $this->recordConsent([$itemId]);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());

        $during = [];
        $plaid->route(self::LIABILITIES_PATH, function () use ($owner, $itemId, &$during) {
            $during[] = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->getStatusCode();
            $this->workQueueOnce();

            return $this->answer();
        });

        $this->runLiabilityCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the request was in flight');
        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: the request was made');
        $this->assertNoFailedJobs();

        $check = PlaidLiabilityCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame('idle', $check->state);
        $this->assertSame('stopped', $check->outcome, 'the link was removed while Plaid answered');
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'no liability row is written for a removed link');
        $this->assertNull($check->received_at, 'detail was never received');

        // The removal went through as it does without a liability request.
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($itemId)->trashed(), 'the removal with its data dropped went through');
    }

    #[Test]
    public function a_link_that_is_only_removing_when_plaid_answers_is_also_stopped_and_the_removal_then_proceeds(): void
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkWithLiabilityAccounts($owner, $plaid);
        $this->recordConsent([$itemId]);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());

        $plaid->route(self::LIABILITIES_PATH, function () use ($owner, $itemId) {
            // The removal is accepted and queued; its job has not run yet.
            $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'))->assertStatus(202);

            return $this->answer();
        });

        $this->runLiabilityCheck();

        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: the request was made');
        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->status, 'premise: the job has not run');
        $check = PlaidLiabilityCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome]);
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'nothing is written for a link that is being removed');
        $this->assertNull($check->received_at);

        // The removal proceeds as today.
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->status);
        $this->assertSame(0, DB::table('plaid_liabilities')->count());
    }

    // ---- the finished removal (G23, FR-028) --------------------------------

    /** Two links of one owner: "a" with a card, a student loan and a mortgage, "b" with a card. Both consented, both asked. */
    private function twoLinksWithDetail(): array
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $a = $this->linkAccountsLink($owner, $plaid, 'a', [['card', 'credit', 'credit card'], ['student', 'loan', 'student'], ['mortgage', 'loan', 'mortgage']]);
        $b = $this->linkCardLink($owner, $plaid, 'b');
        $this->recordConsent([$a, $b]);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->answerLiabilitiesWith($plaid, function (array $body) {
            $key = $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));

            return $key === 'a'
                ? PlaidResponses::liabilitiesGet(
                    credit: [PlaidResponses::creditLiability('acc-a-card')],
                    student: [PlaidResponses::studentLiability('acc-a-student')],
                    mortgage: [PlaidResponses::mortgageLiability('acc-a-mortgage')],
                )
                : PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-b-card')]);
        });
        $this->runLiabilityCheck();
        $this->assertSame(4, DB::table('plaid_liabilities')->count(), 'premise: the detail of both links was stored');

        return [$plaid, $owner, $a, $b];
    }

    #[Test]
    public function removing_with_the_data_soft_deletes_every_liability_row_of_the_link_through_the_model_and_publishes_one_delete_each(): void
    {
        [$plaid, $owner, $a, $b] = $this->twoLinksWithDetail();
        $bridge = $this->enableRecordingBridge();
        $aIds = array_map(fn (string $account) => DeterministicId::liability((string) $owner->id, $account), ['acc-a-card', 'acc-a-student', 'acc-a-mortgage']);
        $bId = DeterministicId::liability((string) $owner->id, 'acc-b-card');
        $this->assertEqualsCanonicalizing($aIds, PlaidLiability::where('plaid_item_id', $a)->pluck('id')->all(), 'premise: the link holds those three rows');
        $recordBefore = (string) DB::table('plaid_items')->where('id', $a)->value('consented_products');
        $bridge->reset();

        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$a.'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame(0, PlaidLiability::where('plaid_item_id', $a)->count(), 'no live liability row is left on the removed link');
        $rows = PlaidLiability::withTrashed()->where('plaid_item_id', $a)->get();
        $this->assertCount(3, $rows, 'the rows are soft-deleted, not removed');
        foreach ($rows as $row) {
            $this->assertNotNull($row->deleted_at, 'row '.$row->id.' is soft-deleted');
        }
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($a)->trashed(), 'the link is soft-deleted');
        $this->assertSame($recordBefore, (string) PlaidItem::withTrashed()->findOrFail($a)->getRawOriginal('consented_products'), 'with its record as it was');

        $deletes = [];
        foreach ($bridge->payloadsFor('plaid_liabilities') as $entry) {
            if (($entry['tableData']['deleted_at'] ?? null) !== null) {
                $deletes[] = $entry['tableData']['id'];
            }
        }
        sort($deletes);
        $expected = $aIds;
        sort($expected);
        $this->assertSame($expected, $deletes, 'each liability row is published as a delete exactly once');
        $this->assertSame([$a], array_values(array_unique(array_map(
            fn (array $e) => $e['tableData']['id'],
            array_filter($bridge->payloadsFor('plaid_items'), fn (array $e) => ($e['tableData']['deleted_at'] ?? null) !== null),
        ))), 'and the link\'s own delete is published');

        $other = PlaidLiability::findOrFail($bId);
        $this->assertNull($other->deleted_at, 'the other link\'s liability is untouched');
        $this->assertSame($b, $other->plaid_item_id);
        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $b)->value('consented_products'));
        $this->assertNull(PlaidItem::findOrFail($b)->deleted_at);
        $listed = array_column($this->listItems($owner), 'id');
        $this->assertSame([$b], $listed, 'only the other link is still listed');
    }

    #[Test]
    public function removing_and_keeping_the_data_still_serves_the_detail_labelled_as_no_longer_updated_and_never_asks_again(): void
    {
        [$plaid, $owner, $a, $b] = $this->twoLinksWithDetail();
        $before = $this->listedItem($owner, $a);
        $card = $this->accountOf($before, $owner, 'acc-a-card')['liability'];
        $this->assertIsArray($card, 'premise: the card has detail');

        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$a.'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $a)->sole()->status, 'premise: the removal finished');
        $this->assertSame(3, PlaidLiability::where('plaid_item_id', $a)->count(), 'no row was deleted');
        $checkBefore = DB::table('plaid_liability_checks')->where('plaid_item_id', $a)->first();
        $this->assertNotNull($checkBefore, 'premise: the link has its check row');
        $this->assertSame(1, array_count_values($this->liabilityRequestTokens($plaid))[$this->accessTokenFor('a')] ?? 0, 'premise: the link was asked once before the removal');

        $show = $this->actingAs($owner, 'api')->getJson($this->api('/items/'.$a))->assertOk();
        $this->assertSame(LiabilityStatus::STATE_REMOVED, $show->json('data.liabilities.state'));
        $this->assertSame(LiabilityStatus::REMOVED_MESSAGE, $show->json('data.liabilities.message'));
        $this->assertFalse($show->json('data.liabilities.consent_offered'), 'no consent action is offered');
        $this->assertNull($show->json('data.liabilities.next_check_at'), 'no further check is promised');
        $this->assertSame($card, $this->accountOf($show->json('data'), $owner, 'acc-a-card')['liability'], 'the detail is still served as it was');
        $listed = $this->accountOf($this->listedItem($owner, $a), $owner, 'acc-a-card')['liability'];
        $this->assertSame($card, $listed, 'and in the list');

        // A day and a half of everything that could ask.
        for ($i = 0; $i < 3; $i++) {
            $this->travel(12)->hours();
            $this->runLiabilityCheck();
            $this->runHealthCheck();
            $this->runSweep(2);
        }
        $tokens = array_count_values($this->liabilityRequestTokens($plaid));
        $this->assertArrayHasKey($this->accessTokenFor('b'), $tokens);
        $this->assertGreaterThan(1, $tokens[$this->accessTokenFor('b')], 'premise: the other link was asked again over those days');
        $this->assertArrayHasKey($this->accessTokenFor('a'), $tokens);
        $this->assertSame(1, $tokens[$this->accessTokenFor('a')], 'the removed link was never asked again');
        $this->assertEqualsCanonicalizing([$this->accessTokenFor('a'), $this->accessTokenFor('b')], array_keys($tokens), 'and no request carried any other token');
        $this->assertEquals($checkBefore, DB::table('plaid_liability_checks')->where('plaid_item_id', $a)->first(), 'its check row was never claimed again');
        $this->assertSame(0, count(array_filter($plaid->bodiesFor('/item/get'), fn (array $body) => ($body['access_token'] ?? null) === $this->accessTokenFor('a'))), 'nor any other request on its token');

        // The consent step is not reachable for it either way.
        $scripted = $plaid->requestCount();
        $this->actingAs($owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $a, 'mode' => 'consent', 'product' => 'liabilities'])->assertStatus(409)->assertJsonPath('error', 'link_unavailable');
        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$a.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities'])->assertStatus(409)->assertJsonPath('error', 'link_unavailable');
        $this->assertSame(0, DB::table('plaid_consent_steps')->where('plaid_item_id', $a)->count(), 'no step row');
        $this->assertSame($scripted, $plaid->requestCount(), 'and neither call reached Plaid');
        $this->assertSame(3, PlaidLiability::where('plaid_item_id', $a)->count(), 'the rows are still there');
    }

    // ---- journeys from earlier state: predated, consented through the steps ----

    /**
     * A link made before the feature that took the consent step through the
     * real endpoints (the local stand-in answers its two calls) and has been
     * asked for its liabilities once: its detail is stored. Returns
     * [plaid transport, owner, link id]. The scripted transport is bound again
     * afterwards.
     */
    private function predatedThenConsented(): array
    {
        $plaid = $this->scriptPlaidRoutes();
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $itemId = $this->linkWithLiabilityAccounts($owner, $plaid);
        $this->predateLiabilities($itemId);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());

        $server = $this->startPlaidStandIn();
        $server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['liabilities', 'transactions']]);
        $server->bind($this->app);
        $this->assertSame('granted', $this->completeConsent($owner, $itemId)->json('consent.outcome'), 'premise: the step was granted');
        $plaid->bind($this->app);

        $plaid->route(self::LIABILITIES_PATH, $this->answer());
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($plaid), 'premise: the first request was made');
        $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'premise: its detail was stored');

        return [$plaid, $owner, $itemId];
    }

    #[Test]
    public function a_link_removed_with_its_data_while_a_later_request_is_answered_is_stopped_writes_nothing_and_loses_its_earlier_liabilities(): void
    {
        [$plaid, $owner, $itemId] = $this->predatedThenConsented();
        $received = DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId)->value('received_at');
        $this->travel(25)->hours();

        $during = [];
        $plaid->route(self::LIABILITIES_PATH, function () use ($owner, $itemId, &$during) {
            $during[] = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->getStatusCode();
            $this->workQueueOnce();

            return $this->answer();
        });
        $this->runLiabilityCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while Plaid was answering');
        $this->assertCount(2, $this->liabilityRequests($plaid), 'premise: the second request was made');
        $this->assertNoFailedJobs();
        $check = PlaidLiabilityCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome]);
        $this->assertSame($received, DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId)->value('received_at'), 'the answer was not recorded as received');
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($itemId)->trashed(), 'the link is gone');
        $this->assertSame(0, PlaidLiability::where('plaid_item_id', $itemId)->count(), 'no live liability row');
        $rows = PlaidLiability::withTrashed()->where('plaid_item_id', $itemId)->get();
        $this->assertCount(3, $rows, 'the answer wrote no new row and revived none');
        foreach ($rows as $row) {
            $this->assertNotNull($row->deleted_at, 'the earlier row '.$row->id.' is soft-deleted');
        }
        $this->assertSame([], $this->listItems($owner), 'nothing is listed');
        $this->travel(3)->days();
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->liabilityRequests($plaid), 'never asked again');
    }

    #[Test]
    public function a_link_removed_with_its_data_kept_while_a_later_request_is_answered_is_stopped_keeps_its_earlier_detail_and_is_never_asked_again(): void
    {
        [$plaid, $owner, $itemId] = $this->predatedThenConsented();
        $card = $this->accountOf($this->listedItem($owner, $itemId), $owner, 'acc-card')['liability'];
        $this->assertIsArray($card, 'premise: the card has detail');
        $this->travel(25)->hours();

        $during = [];
        $plaid->route(self::LIABILITIES_PATH, function () use ($owner, $itemId, &$during) {
            $during[] = $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=true'))->getStatusCode();
            $this->workQueueOnce();

            return $this->answer();
        });
        $this->runLiabilityCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while Plaid was answering');
        $this->assertCount(2, $this->liabilityRequests($plaid));
        $this->assertNoFailedJobs();
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $itemId)->sole()->status, 'premise: the removal finished');
        $check = PlaidLiabilityCheck::where('plaid_item_id', $itemId)->sole();
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome]);
        $this->assertSame(3, PlaidLiability::where('plaid_item_id', $itemId)->count(), 'the earlier rows are kept');

        $show = $this->actingAs($owner, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
        $this->assertSame(LiabilityStatus::STATE_REMOVED, $show->json('data.liabilities.state'));
        $this->assertSame(LiabilityStatus::REMOVED_MESSAGE, $show->json('data.liabilities.message'));
        $this->assertSame($card, $this->accountOf($show->json('data'), $owner, 'acc-card')['liability'], 'the earlier detail is served as it was');
        $this->assertNull($show->json('data.liabilities.next_check_at'));

        for ($day = 0; $day < 3; $day++) {
            $this->travel(1)->days();
            $this->runLiabilityCheck();
            $this->runHealthCheck();
        }
        $this->assertCount(2, $this->liabilityRequests($plaid), 'no further request');
        $this->assertSame(3, PlaidLiability::where('plaid_item_id', $itemId)->count());
    }
}
