<?php

namespace Tests\Feature\Health;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What another node shows. That node holds only the rows the bridge
 * replicates (plaid_items and plaid_institutions): no sync state, keys,
 * credentials or poll rows. It shows the stored health and institution and
 * works out the consent state and staleness from its own clock, and it never
 * calls Plaid, whatever a call would answer.
 */
class PeerViewTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private string $itemId = '5a3a7d0e-6f0b-4a3e-9d84-0d1c3c1f7a01';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        // The client that fails every request: any call is recorded and refused.
        $this->plaid = $this->scriptPlaid();

        DB::table('plaid_items')->insert([
            'id'                   => $this->itemId,
            'user_id'              => $this->owner->id,
            'plaid_item_id'        => 'item-from-the-other-node',
            'institution_id'       => 'ins_peer',
            'institution_name'     => 'Peer Bank',
            'key_fingerprint'      => str_repeat('a', 64),
            'consent_expires_at'   => Carbon::parse(self::T0)->addDays(10),
            'bank_last_success_at' => Carbon::parse(self::T0)->subHour(),
            'bank_last_failure_at' => null,
            'health_checked_at'    => Carbon::parse(self::T0)->subHours(2),
            'health_problem'       => null,
            'created_at'           => Carbon::parse(self::T0)->subDays(30),
            'updated_at'           => Carbon::parse(self::T0)->subHours(2),
        ]);
        $this->storeInstitution($this->owner->id, 'ins_peer', [
            'name' => 'Peer Bank Inc', 'website' => 'https://peer.example', 'oauth' => true,
            'health' => 'degraded', 'health_checked_at' => Carbon::parse(self::T0)->subHours(3),
        ]);
    }

    private function item(): array
    {
        return $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
    }

    #[Test]
    public function the_peer_shows_the_stored_health_and_institution_and_works_out_the_consent_state_and_staleness_from_its_own_clock(): void
    {
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count()
            + DB::table('plaid_credentials')->count() + DB::table('plaid_item_health_polls')->count(), 'premise: a peer has only the bridged rows');

        $item = $this->item();

        $this->assertSame($this->itemId, $item['id']);
        $this->assertSame('ok', $item['connection_health']['consent_state'], '10 days before the expiry');
        $this->assertFalse($item['connection_health']['stale']);
        $this->assertNotNull($item['connection_health']['checked_at']);
        $this->assertSame('Peer Bank Inc', $item['institution']['name']);
        $this->assertSame('https://peer.example', $item['institution']['website']);
        $this->assertTrue($item['institution']['oauth']);
        $this->assertSame('degraded', $item['institution']['health']);
        $this->assertTrue($item['institution']['problem_reported'], 'checked 3 hours ago');

        // Six days before the expiry the consent is expiring.
        $this->travelTo(Carbon::parse(self::T0)->addDays(4)->addHour());
        $item = $this->item();
        $this->assertSame('expiring_soon', $item['connection_health']['consent_state']);
        $this->assertTrue($item['connection_health']['stale'], 'the stored bank update is now more than 48 hours old');
        $this->assertFalse($item['institution']['problem_reported'], 'the stored institution report is now older than 26 hours');
        $this->assertSame('degraded', $item['institution']['health'], 'but it is still shown, with its date');

        // After the date.
        $this->travelTo(Carbon::parse(self::T0)->addDays(10)->addMinute());
        $this->assertSame('expired', $this->item()['connection_health']['consent_state']);

        $this->assertSame(0, $this->plaid->requestCount(), 'showing the link calls Plaid for nothing');
    }

    #[Test]
    public function the_peers_health_command_makes_no_call_and_creates_no_poll_row(): void
    {
        $this->travelTo(Carbon::parse(self::T0)->addDays(2));
        $before = [
            'items'        => DB::table('plaid_items')->get()->all(),
            'institutions' => DB::table('plaid_institutions')->get()->all(),
        ];

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(0, $this->plaid->requestCount(), 'a node without the keys has nothing to ask Plaid with');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame(0, DB::table('plaid_item_health_polls')->count());
        $this->assertSame(0, DB::table('plaid_institution_polls')->count());
        $this->assertEquals($before['items'], DB::table('plaid_items')->get()->all(), 'the replicated rows are untouched');
        $this->assertEquals($before['institutions'], DB::table('plaid_institutions')->get()->all());
        $this->assertSame(DeterministicId::institution($this->owner->id, 'ins_peer'), DB::table('plaid_institutions')->value('id'));
    }
}
