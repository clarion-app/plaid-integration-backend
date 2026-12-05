<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Sync\ItemStatusBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\TestCase;

/**
 * Two owners linked to the same institution id each see only their own
 * institution row: its health, website and the outage message that follows
 * from it. Another user's link is a 404, and a broadcast reaches only the
 * owner's channel.
 */
class HealthPrivacyTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    private const FAILURE = 'Clarion could not reach Plaid. It will try again shortly.';

    private User $alice;
    private User $bob;
    private string $aliceItem;
    private string $bobItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $this->alice = $this->makeUser();
        $this->sentinelCredentials($this->alice);
        $this->bob = $this->makeUser();
        $this->sentinelCredentials($this->bob);
        $this->aliceItem = $this->linkPollable($this->alice, $plaid, 'alice', 'ins_x');
        $this->bobItem = $this->linkPollable($this->bob, $plaid, 'bob', 'ins_x');

        $this->storeInstitution($this->alice->id, 'ins_x', ['name' => 'Alice Bank', 'website' => 'https://alice.example', 'health' => 'degraded', 'oauth' => true]);
        $this->storeInstitution($this->bob->id, 'ins_x', ['name' => 'Bob Bank', 'website' => 'https://bob.example', 'health' => 'healthy', 'oauth' => false]);
        foreach ([$this->aliceItem, $this->bobItem] as $id) {
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update([
                'status' => 'failed', 'last_error_message' => self::FAILURE, 'last_error_code' => 'network',
            ]);
        }
    }

    private function assertAlices(array $item): void
    {
        $this->assertSame('Alice Bank', $item['institution']['name']);
        $this->assertSame('https://alice.example', $item['institution']['website']);
        $this->assertSame('degraded', $item['institution']['health']);
        $this->assertTrue($item['institution']['oauth']);
        $this->assertTrue($item['institution']['problem_reported']);
        $this->assertSame('Plaid reports that Alice Bank is having problems right now. '.self::FAILURE, $item['message']);
    }

    private function assertBobs(array $item): void
    {
        $this->assertSame('Bob Bank', $item['institution']['name']);
        $this->assertSame('https://bob.example', $item['institution']['website']);
        $this->assertSame('healthy', $item['institution']['health']);
        $this->assertFalse($item['institution']['oauth']);
        $this->assertFalse($item['institution']['problem_reported']);
        $this->assertSame(self::FAILURE, $item['message']);
    }

    #[Test]
    public function each_owner_sees_only_their_own_institution_in_the_list_and_in_the_single_read(): void
    {
        $aliceList = $this->actingAs($this->alice, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $bobList = $this->actingAs($this->bob, 'api')->getJson($this->api('/items'))->assertOk()->json('data');

        $this->assertCount(1, $aliceList);
        $this->assertCount(1, $bobList);
        $this->assertAlices($aliceList[0]);
        $this->assertBobs($bobList[0]);

        $this->assertAlices($this->actingAs($this->alice, 'api')->getJson($this->api('/items/'.$this->aliceItem))->assertOk()->json('data'));
        $this->assertBobs($this->actingAs($this->bob, 'api')->getJson($this->api('/items/'.$this->bobItem))->assertOk()->json('data'));

        foreach ([$aliceList, $bobList] as $list) {
            $text = json_encode($list);
            $this->assertStringNotContainsString($list === $aliceList ? 'Bob Bank' : 'Alice Bank', $text);
            $this->assertStringNotContainsString($list === $aliceList ? 'bob.example' : 'alice.example', $text);
        }
    }

    #[Test]
    public function another_owners_link_is_a_404_and_a_link_without_an_institution_row_of_its_own_shows_none(): void
    {
        $this->actingAs($this->bob, 'api')->getJson($this->api('/items/'.$this->aliceItem))->assertStatus(404);
        $this->actingAs($this->alice, 'api')->getJson($this->api('/items/'.$this->bobItem))->assertStatus(404);

        DB::table('plaid_institutions')->where('user_id', $this->bob->id)->delete();
        $item = $this->actingAs($this->bob, 'api')->getJson($this->api('/items/'.$this->bobItem))->assertOk()->json('data');

        $this->assertNull($item['institution'], 'alice\'s row for the same institution id is never borrowed');
        $this->assertSame(self::FAILURE, $item['message']);
    }

    #[Test]
    public function a_broadcast_carries_the_owners_institution_and_goes_only_to_the_owners_channel(): void
    {
        $recorder = $this->recordBroadcasts();

        ItemStatusBroadcast::send($this->itemRow($this->aliceItem));
        ItemStatusBroadcast::send($this->itemRow($this->bobItem));

        $this->assertCount(2, $recorder->broadcasts);
        foreach ($recorder->broadcasts as $broadcast) {
            $this->assertSame(PlaidItemStatusChanged::class, $broadcast['event']);
            $this->assertCount(1, $broadcast['channels']);
            if ($broadcast['payload']['id'] === $this->aliceItem) {
                $this->assertSame(['private-User.'.$this->alice->id], $broadcast['channels']);
                $this->assertAlices($broadcast['payload']);
                $this->assertStringNotContainsString('Bob Bank', json_encode($broadcast));
            } else {
                $this->assertSame($this->bobItem, $broadcast['payload']['id']);
                $this->assertSame(['private-User.'.$this->bob->id], $broadcast['channels']);
                $this->assertBobs($broadcast['payload']);
                $this->assertStringNotContainsString('Alice Bank', json_encode($broadcast));
            }
        }
    }
}
