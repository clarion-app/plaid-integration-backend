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
}
