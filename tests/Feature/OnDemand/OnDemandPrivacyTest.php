<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T076 (G16, FR-026, SC-007, QS section 9): the two actions are the
 * owner's alone. Another user, or an id that does not exist, gets 404 from both
 * routes and nothing happens: no row, no job, no broadcast, no Plaid call. What
 * the owner asks for reaches only the owner's channel and only the owner's
 * lists.
 */
class OnDemandPrivacyTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private const NO_SUCH_ID = '00000000-0000-4000-8000-000000000000';

    private User $other;
    private string $otherItemId;

    /** The owner's link (two accounts) and a second user with a link of their own. */
    private function setUpTwoOwners(): void
    {
        $this->setUpBalanceLink();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->other);
        $this->otherItemId = $this->linkAndSync($this->other, $this->plaid, [
            PlaidResponses::transaction('tx-other', 'acc-1', name: 'Other Persons Purchase'),
        ], [PlaidResponses::account('acc-1', name: 'Other Persons Account')], plaidItemId: 'item-fixture-other');
        $this->travel(1)->minutes();
    }

    /** @return array<string, mixed> everything an action could write or queue */
    private function snapshot(): array
    {
        $tables = [];
        foreach (['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_items', 'plaid_transactions', 'jobs', 'failed_jobs'] as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return $tables;
    }

    #[Test]
    public function another_users_link_and_account_and_ids_that_do_not_exist_answer_404_and_nothing_happens(): void
    {
        $this->setUpTwoOwners();
        $recorder = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();
        $before = $this->snapshot();
        $callsBefore = $this->plaid->paths();

        $this->postFetch($this->other, $this->itemId)->assertStatus(404);
        $this->postBalanceTo($this->accountId('acc-2', $this->user), $this->other)->assertStatus(404);
        $this->postBalanceTo($this->accountId('acc-1', $this->user), $this->other)->assertStatus(404);
        $this->postFetch($this->user, self::NO_SUCH_ID)->assertStatus(404);
        $this->postBalanceTo(self::NO_SUCH_ID, $this->user)->assertStatus(404);
        $this->postFetch($this->other, self::NO_SUCH_ID)->assertStatus(404);
        $this->postBalanceTo(self::NO_SUCH_ID, $this->other)->assertStatus(404);
        // The owner's own account id on the fetch route and the owner's link id on the balance route are not matches either.
        $this->postFetch($this->user, $this->accountId('acc-2'))->assertStatus(404);
        $this->postBalanceTo($this->itemId, $this->user)->assertStatus(404);

        $this->assertEquals($before, $this->snapshot(), 'no row was written and no job queued');
        $this->assertSame($callsBefore, $this->plaid->paths(), 'no Plaid call of any kind');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame([], $recorder->broadcasts, 'nothing was broadcast to anyone');
        $this->assertSame([], $bridge->published, 'nothing was published');
    }

    #[Test]
    public function the_owners_actions_are_broadcast_to_the_owners_channel_only(): void
    {
        $this->setUpTwoOwners();
        $recorder = $this->recordBroadcasts();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $this->scriptReading('acc-2', 400.5, 599.5);

        $this->postFetch()->assertStatus(202);
        $this->requestReading('acc-2');
        $this->travel(5)->seconds();
        $this->runReadingJob();

        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
        $this->assertSame(1, $this->balanceCalls());
        $this->assertNotSame([], $recorder->broadcasts, 'premise: the actions were broadcast');
        $events = array_unique(array_column($recorder->broadcasts, 'event'));
        $this->assertGreaterThanOrEqual(2, count($events), 'premise: both an item and an account event were sent');
        foreach ($recorder->broadcasts as $broadcast) {
            $this->assertSame(['private-User.'.$this->user->id], $broadcast['channels'], $broadcast['event'].' goes to the owner only');
            $this->assertStringNotContainsString($this->other->id, json_encode($broadcast['payload']), 'no payload names the other user');
            $this->assertStringNotContainsString($this->otherItemId, json_encode($broadcast['payload']), 'no payload names the other link');
        }
    }

    #[Test]
    public function another_users_list_never_carries_the_owners_fetch_or_reading(): void
    {
        $this->setUpTwoOwners();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $this->postFetch()->assertStatus(202);
        $this->readBalance('acc-2', 400.5, 599.5);
        $ownersFetch = $this->bankFetchJson($this->user);
        $this->assertSame('in_progress', $ownersFetch['state'], 'premise: the owner sees the fetch');
        $this->assertSame('realtime', $this->sourceOf('acc-2', $this->user), 'premise: the owner sees the reading');

        $response = $this->actingAs($this->other, 'api')->getJson($this->api('/items'))->assertOk();
        $list = $response->json('data');

        $this->assertCount(1, $list, 'only their own link');
        $this->assertSame($this->otherItemId, $list[0]['id']);
        $this->assertSame('idle', $list[0]['bank_fetch']['state'], 'their link shows no fetch');
        foreach ($list[0]['accounts'] as $account) {
            $this->assertSame('cached', $account['balance_source']);
            $this->assertNull($account['balance_realtime_at']);
            $this->assertSame('idle', $account['realtime_balance']['state']);
        }
        $text = $response->getContent();
        foreach ([$this->itemId, $this->accountId('acc-2'), $this->accountId('acc-1'), $this->readingRow()->attempt_id, $this->fetchRow()->attempt_id, '400.5'] as $ownersValue) {
            $this->assertStringNotContainsString((string) $ownersValue, $text, 'nothing of the owner appears in their list');
        }
        $this->actingAs($this->other, 'api')->getJson($this->api('/items/'.$this->itemId))->assertStatus(404);
    }
}
