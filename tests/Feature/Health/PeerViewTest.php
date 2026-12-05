<?php

namespace Tests\Feature\Health;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\ServesLogos;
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
    use ChecksHealth, ServesLogos;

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

    /** The logo row exactly as the writing node's bridge delivers it: the bridged columns only. */
    private function deliverLogoRow(string $servedId, array $overrides = []): void
    {
        $bytes = $this->pictureBytes('png');
        DB::table('plaid_institution_logos')->insert($overrides + [
            'id'             => DeterministicId::institutionLogo($this->owner->id, 'ins_peer'),
            'user_id'        => $this->owner->id,
            'institution_id' => 'ins_peer',
            'served_id'      => $servedId,
            'content_sha256' => hash('sha256', $bytes),
            'format'         => 'png',
            'width'          => 6,
            'height'         => 6,
            'byte_size'      => strlen($bytes),
            'data'           => base64_encode($bytes),
            'created_at'     => Carbon::parse(self::T0)->subDay(),
            'updated_at'     => Carbon::parse(self::T0)->subDay(),
        ]);
    }

    #[Test]
    public function a_peer_that_receives_the_bridged_logo_row_shows_and_serves_it_and_its_own_health_check_calls_nothing(): void
    {
        $served = (string) \Illuminate\Support\Str::uuid();
        $this->deliverLogoRow($served);
        $this->assertSame(0, DB::table('plaid_item_secrets')->count() + DB::table('plaid_credentials')->count(), 'premise: a peer');

        $institution = $this->item()['institution'];
        $this->assertArrayHasKey('logo_id', $institution);
        $this->assertSame($served, $institution['logo_id'], 'the link shows the logo it received');
        $response = $this->fetchLogo($this->owner, $served);
        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertNotSame('', (string) $response->getContent());

        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(0, $this->plaid->requestCount(), 'the peer calls nothing, logo or not');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    #[Test]
    public function peer_applies_removal_before_the_logo_row(): void
    {
        $bridge = $this->enableRecordingBridge();
        $served = (string) \Illuminate\Support\Str::uuid();

        // The writing node's removal block arrives first: the link is soft-deleted here.
        DB::table('plaid_items')->where('id', $this->itemId)->update(['deleted_at' => Carbon::now(), 'disconnected_at' => Carbon::now()]);
        $this->assertSame(0, Artisan::call('plaid:tend-logos'));

        // Then the logo row arrives, and tend runs again.
        $this->deliverLogoRow($served);
        $this->assertSame(0, Artisan::call('plaid:tend-logos'));

        $row = DB::table('plaid_institution_logos')->first();
        $this->assertNotNull($row, 'the logo row is still there');
        $this->assertGreaterThan(0, (int) $row->byte_size, 'the peer never emptied it');
        $this->assertSame('', $row->deleted_at === null ? '' : (string) $row->deleted_at, 'and never soft-deleted it');
        $this->assertNotSame('', (string) $row->data);
        $this->assertSame([], $bridge->payloadsFor('plaid_institution_logos'), 'and published nothing');

        // Only the writing node's own empty and soft-delete, applied afterwards, remove it.
        DB::table('plaid_institution_logos')->where('id', $row->id)->update(['data' => '', 'byte_size' => 0]);
        DB::table('plaid_institution_logos')->where('id', $row->id)->update(['deleted_at' => Carbon::now()]);
        $this->assertSame(0, Artisan::call('plaid:tend-logos'));

        $after = DB::table('plaid_institution_logos')->where('id', $row->id)->first();
        $this->assertSame('', (string) $after->data);
        $this->assertNotNull($after->deleted_at);
        $this->assertSame([], $bridge->payloadsFor('plaid_institution_logos'), 'the peer still publishes nothing');
        $this->fetchLogo($this->owner, $served)->assertNotFound();
    }
}
