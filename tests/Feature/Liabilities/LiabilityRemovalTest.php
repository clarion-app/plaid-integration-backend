<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * A removal that commits while Plaid is answering a liability request (spec
 * 144 G24 first clause, LC Record step 2, edge case "removed during a
 * request"). The keep-data and published-delete cases come with the removal
 * phase. The request is the real `plaid:check-liabilities`; the DELETE goes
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
}
