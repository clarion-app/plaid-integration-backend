<?php

namespace Tests\Feature\Health;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\LiabilityStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\ServesLogos;
use Tests\Support\Fixtures\PlaidResponses;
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
    use \Tests\Feature\Concerns\ChecksRecurring;
    use \Tests\Feature\Concerns\ChecksInvestments;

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

    /** The account row exactly as the writing node's bridge delivers it: the bridged columns only. */
    private function deliverAccountRow(?Carbon $realtimeAt): string
    {
        $id = DeterministicId::account($this->owner->id, 'acc-peer');
        DB::table('plaid_accounts')->insert([
            'id'                   => $id,
            'user_id'              => $this->owner->id,
            'plaid_item_id'        => $this->itemId,
            'plaid_account_id'     => 'acc-peer',
            'name'                 => 'Peer Checking',
            'mask'                 => '0000',
            'type'                 => 'depository',
            'subtype'              => 'checking',
            'currency_code'        => 'USD',
            'currency_is_official' => true,
            'current_balance'      => '400.5000',
            'available_balance'    => '399.5000',
            'balance_updated_at'   => $realtimeAt ?? Carbon::parse(self::T0)->subHours(3),
            'balance_realtime_at'  => $realtimeAt,
            'created_at'           => Carbon::parse(self::T0)->subDays(30),
            'updated_at'           => Carbon::parse(self::T0)->subHours(2),
        ]);

        return $id;
    }

    #[Test]
    public function a_peer_shows_the_replicated_reading_and_offers_neither_action_and_both_routes_refuse_other_node_without_a_call(): void
    {
        $readAt = Carbon::parse(self::T0)->subMinutes(20);
        $accountId = $this->deliverAccountRow($readAt);
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count()
            + DB::table('plaid_credentials')->count() + DB::table('plaid_bank_fetches')->count()
            + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count(), 'premise: only the bridged rows are here');

        $item = $this->item();

        $this->assertSame($this->itemId, $item['id']);
        $this->assertFalse($item['bank_fetch']['offered']);
        $this->assertSame('other_node', $item['bank_fetch']['reason']);
        $this->assertSame('Fetching from the bank is available on the node where this link was made.', $item['bank_fetch']['message']);
        $this->assertSame('idle', $item['bank_fetch']['state']);
        $this->assertCount(1, $item['accounts']);
        $account = $item['accounts'][0];
        $this->assertSame($accountId, $account['id']);
        $this->assertSame('realtime', $account['balance_source'], 'the replicated mark shows');
        $this->assertTrue(Carbon::parse($account['balance_realtime_at'])->equalTo($readAt));
        $this->assertSame('400.5000', $account['current_balance']);
        $this->assertFalse($account['realtime_balance']['offered']);
        $this->assertSame('other_node', $account['realtime_balance']['reason']);
        $this->assertSame('Real-time balance is available on the node where this link was made.', $account['realtime_balance']['message']);

        $fetch = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/bank-fetch'));
        $fetch->assertStatus(409);
        $this->assertSame('other_node', $fetch->json('error'));
        $this->assertSame('Fetching from the bank is available on the node where this link was made.', $fetch->json('message'));
        $balance = $this->actingAs($this->owner, 'api')->postJson($this->api('/accounts/'.$accountId.'/realtime-balance'));
        $balance->assertStatus(409);
        $this->assertSame('other_node', $balance->json('error'));
        $this->assertSame('Real-time balance is available on the node where this link was made.', $balance->json('message'));

        $this->assertSame(0, $this->plaid->requestCount(), 'neither refusal called Plaid');
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing was queued');
        $this->assertSame(0, DB::table('plaid_bank_fetches')->count() + DB::table('plaid_balance_reads')->count() + DB::table('plaid_action_memos')->count(), 'nothing was written');
    }

    #[Test]
    public function a_peer_shows_an_account_that_was_never_read_as_cached(): void
    {
        $this->deliverAccountRow(null);

        $account = $this->item()['accounts'][0];

        $this->assertSame('cached', $account['balance_source']);
        $this->assertNull($account['balance_realtime_at']);
        $this->assertSame('other_node', $account['realtime_balance']['reason']);
    }

    /**
     * What node A's bridge delivers for recurring streams: the bridged rows only
     * (the link, its account, two transactions with a posted replacement of a
     * pending one, and two streams, one of them ended). No sync state, keys,
     * check row or memo (spec 143 T083).
     *
     * @return array{account: string, live: string, ended: string}
     */
    private function deliverStreams(string $itemId, string $suffix = 'a'): array
    {
        $received = Carbon::parse(self::T0)->subMinutes(30);
        DB::table('plaid_items')->where('id', $itemId)->update(['recurring_received_at' => $received]);
        $accountId = DeterministicId::account($this->owner->id, 'acc-peer-'.$suffix);
        $now = Carbon::parse(self::T0)->subHours(2);
        DB::table('plaid_accounts')->insert([
            'id' => $accountId, 'user_id' => $this->owner->id, 'plaid_item_id' => $itemId, 'plaid_account_id' => 'acc-peer-'.$suffix,
            'name' => 'Peer Checking '.$suffix, 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking',
            'currency_code' => 'USD', 'currency_is_official' => true, 'current_balance' => '10.0000', 'available_balance' => '10.0000',
            'balance_updated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([
            ['peer-pay-1-'.$suffix, null, '2026-11-01', 'PEER BILL'],
            // The posted row that replaced the pending one the stream still names.
            ['peer-posted-2-'.$suffix, 'peer-pending-2-'.$suffix, '2026-12-01', 'PEER BILL POSTED'],
        ] as [$plaidId, $pendingId, $date, $name]) {
            DB::table('plaid_transactions')->insert([
                'id' => DeterministicId::transaction($this->owner->id, $plaidId), 'user_id' => $this->owner->id, 'plaid_account_id' => $accountId,
                'plaid_transaction_id' => $plaidId, 'pending_transaction_id' => $pendingId, 'date' => $date, 'name' => $name, 'amount' => '15.0000',
                'currency_code' => 'USD', 'currency_is_official' => true, 'pending' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $stream = fn (string $plaidStreamId, array $overrides) => DB::table('plaid_recurring_streams')->insert($overrides + [
            'id' => DeterministicId::recurringStream($this->owner->id, $plaidStreamId), 'user_id' => $this->owner->id, 'plaid_item_id' => $itemId,
            'plaid_account_id' => $accountId, 'plaid_stream_id' => $plaidStreamId, 'direction' => 'outflow', 'description' => 'PEER BILL',
            'merchant_name' => 'Peer Biller', 'frequency' => 'MONTHLY', 'category_primary' => null, 'category_detailed' => null,
            'average_amount' => '15.0000', 'average_currency_code' => 'USD', 'average_currency_is_official' => true,
            'last_amount' => '15.0000', 'last_currency_code' => 'USD', 'last_currency_is_official' => true,
            'first_date' => '2026-10-01', 'last_date' => '2026-12-01', 'predicted_next_date' => '2027-01-01',
            'plaid_is_active' => true, 'plaid_status' => 'MATURE', 'ended_at' => null, 'end_reason' => null,
            'transaction_ids' => json_encode(['peer-pay-1-'.$suffix, 'peer-pending-2-'.$suffix]),
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
        ]);
        $stream('PEER-LIVE-'.$suffix, []);
        $stream('PEER-ENDED-'.$suffix, [
            'description' => 'PEER OLD', 'plaid_is_active' => false, 'plaid_status' => 'TOMBSTONED', 'predicted_next_date' => null,
            'ended_at' => Carbon::parse(self::T0)->subDays(3), 'end_reason' => 'inactive', 'transaction_ids' => json_encode(['peer-pay-1-'.$suffix]),
        ]);

        return [
            'account' => $accountId,
            'live'    => DeterministicId::recurringStream($this->owner->id, 'PEER-LIVE-'.$suffix),
            'ended'   => DeterministicId::recurringStream($this->owner->id, 'PEER-ENDED-'.$suffix),
        ];
    }

    private function assertPeerAsked(string $why): void
    {
        $this->assertSame(0, $this->runRecurringCheck());
        $this->assertSame(0, $this->plaid->requestCount(), "$why: a node without the keys asks Plaid for nothing");
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame(0, DB::table('plaid_recurring_checks')->count(), "$why: and writes no check row");
        $this->assertSame(0, DB::table('plaid_action_memos')->count(), "$why: or memo");
    }

    #[Test]
    public function a_peer_with_the_bridged_rows_shows_the_streams_the_ended_marks_and_the_time_received_resolves_the_transactions_and_asks_nothing(): void
    {
        $ids = $this->deliverStreams($this->itemId);
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count()
            + DB::table('plaid_credentials')->count() + DB::table('plaid_recurring_checks')->count() + DB::table('plaid_action_memos')->count(), 'premise: only the bridged rows are here');

        $list = $this->recurringList($this->owner)->assertOk();

        $this->assertEqualsCanonicalizing([$ids['live'], $ids['ended']], array_column($list->json('data'), 'id'), 'both streams, ended included');
        $byId = array_column($list->json('data'), null, 'id');
        $this->assertSame(['active', null], [$byId[$ids['live']]['state'], $byId[$ids['live']]['ended_at']]);
        $this->assertSame('ended', $byId[$ids['ended']]['state']);
        $this->assertSame('inactive', $byId[$ids['ended']]['end_reason']);
        $this->assertNotNull($byId[$ids['ended']]['ended_at']);
        $this->assertSame('Peer Checking a', $byId[$ids['live']]['account_name']);
        $this->assertSame('Peer Bank', $byId[$ids['live']]['institution_name']);
        $this->assertCount(1, $list->json('links'));
        $link = $list->json('links.0');
        $this->assertSame($this->itemId, $link['item_id']);
        $this->assertSame(['other_node', 'Recurring payments are checked on the node where this link was made.'], [$link['state'], $link['message']]);
        $this->assertSame(Carbon::parse(self::T0)->subMinutes(30)->toIso8601ZuluString(), $link['received_at']);
        $this->assertNull($link['next_check_at']);

        $detail = $this->recurringDetail($this->owner, $ids['live'])->assertOk();
        $this->assertSame(['2026-12-01', '2026-11-01'], array_column($detail->json('data.transactions'), 'date'), 'the held transactions resolve, the posted replacement of the pending id included');
        $this->assertSame(['PEER BILL POSTED', 'PEER BILL'], array_column($detail->json('data.transactions'), 'name'));
        $this->assertSame('other_node', $detail->json('data.link.state'));
        $this->recurringDetail($this->owner, $ids['ended'])->assertOk();

        $this->assertPeerAsked('with streams on the peer');
    }

    #[Test]
    public function a_peer_that_applies_the_stream_delete_blocks_no_longer_lists_them_and_the_detail_answers_404(): void
    {
        $removed = $this->deliverStreams($this->itemId, 'a');
        $keptItem = '7c1f2a64-3b5e-4d0a-8a41-2f6d9b8c0e55';
        DB::table('plaid_items')->insert([
            'id' => $keptItem, 'user_id' => $this->owner->id, 'plaid_item_id' => 'item-kept-other-node', 'institution_id' => 'ins_peer2',
            'institution_name' => 'Kept Bank', 'key_fingerprint' => str_repeat('a', 64), 'created_at' => Carbon::parse(self::T0)->subDays(20), 'updated_at' => Carbon::parse(self::T0)->subDays(20),
        ]);
        $kept = $this->deliverStreams($keptItem, 'b');
        $this->assertCount(4, $this->recurringList($this->owner)->assertOk()->json('data'), 'premise: both links\' streams are listed');
        $this->assertCount(2, $this->recurringList($this->owner)->json('links'), 'premise: both links are listed');

        // Node A's blocks arrive: the stream deletes, the transactions and account, then the link's own removal.
        $at = Carbon::now();
        foreach ([$removed['live'], $removed['ended']] as $id) {
            DB::table('plaid_recurring_streams')->where('id', $id)->update(['deleted_at' => $at, 'updated_at' => $at]);
        }
        DB::table('plaid_transactions')->where('plaid_account_id', $removed['account'])->update(['deleted_at' => $at]);
        DB::table('plaid_accounts')->where('id', $removed['account'])->update(['deleted_at' => $at]);
        DB::table('plaid_items')->where('id', $this->itemId)->update(['deleted_at' => $at, 'disconnected_at' => $at]);

        $list = $this->recurringList($this->owner)->assertOk();
        $this->assertEqualsCanonicalizing([$kept['live'], $kept['ended']], array_column($list->json('data'), 'id'), 'only the other link\'s streams');
        $this->assertSame([$keptItem], array_column($list->json('links'), 'item_id'), 'and no entry for the removed link');
        foreach ([$removed['live'], $removed['ended']] as $id) {
            $response = $this->recurringDetail($this->owner, $id);
            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame(['message' => 'Not found.'], $response->json());
        }
        $this->assertSame([], $this->recurringList($this->owner, ['item_id' => $this->itemId])->json('data'));
        $this->recurringDetail($this->owner, $kept['live'])->assertOk();
        $this->recurringDetail($this->owner, $kept['ended'])->assertOk();

        $this->assertPeerAsked('after the removal blocks');
    }

    #[Test]
    public function a_peer_applying_the_published_consent_record_and_institution_flag_stores_them_and_its_own_health_check_writes_nothing(): void
    {
        // Node A: the owner's own node, with the keys, links the bank and learns from its health check
        // that the link consented to liabilities and that the institution offers them.
        $alice = $this->makeUser();
        $this->sentinelCredentials($alice);
        $plaidA = $this->scriptPlaidRoutes();
        $linkId = $this->linkPollable($alice, $plaidA, 'peerlink', 'ins_grant');
        $bridge = $this->enableRecordingBridge();
        $plaidA->routeAlways('/item/get', fn () => \Tests\Support\Fixtures\PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            institutionId: 'ins_grant',
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $plaidA->routeAlways('/institutions/get_by_id', fn () => \Tests\Support\Fixtures\PlaidResponses::institution('ins_grant', products: ['transactions', 'liabilities']));
        $this->assertSame(0, $this->runHealthCheck());

        $itemPayloads = array_values(array_filter($bridge->payloadsFor('plaid_items'), fn (array $p) => ($p['tableData']['id'] ?? null) === $linkId));
        $institutionPayloads = array_values(array_filter($bridge->payloadsFor('plaid_institutions'), fn (array $p) => ($p['tableData']['user_id'] ?? null) === $alice->id));
        $this->assertNotSame([], $itemPayloads, 'premise: node A published the link');
        $this->assertNotSame([], $institutionPayloads, 'premise: node A published the institution');
        $itemRow = end($itemPayloads)['tableData'];
        $institutionRow = end($institutionPayloads)['tableData'];
        $this->assertSame('liabilities,transactions', $itemRow['consented_products'] ?? null, 'premise: A published the record');
        $this->assertSame(true, $institutionRow['supports_liabilities'] ?? null, 'premise: A published the flag');

        // Node B: only what the bridge delivers. A's own rows and keys are not here.
        foreach (['plaid_item_sync_states', 'plaid_item_secrets', 'plaid_item_health_polls', 'plaid_accounts', 'plaid_transactions'] as $table) {
            DB::table($table)->where($table === 'plaid_transactions' || $table === 'plaid_accounts' ? 'user_id' : 'plaid_item_id', $table === 'plaid_transactions' || $table === 'plaid_accounts' ? $alice->id : $linkId)->delete();
        }
        foreach (['plaid_items', 'plaid_institutions', 'plaid_credentials', 'plaid_institution_polls'] as $table) {
            DB::table($table)->where('user_id', $alice->id)->delete();
        }
        $this->assertSame(0, DB::table('plaid_items')->where('id', $linkId)->count(), 'premise: A\'s rows are gone');
        DB::table('plaid_items')->insert($itemRow);
        DB::table('plaid_institutions')->insert($institutionRow);

        $stored = DB::table('plaid_items')->where('id', $linkId)->first();
        $this->assertSame('liabilities,transactions', $stored->consented_products);
        $this->assertNotNull($stored->consented_products_at);
        $this->assertSame(1, (int) DB::table('plaid_institutions')->where('user_id', $alice->id)->value('supports_liabilities'));

        $before = [
            'items'        => DB::table('plaid_items')->orderBy('id')->get()->all(),
            'institutions' => DB::table('plaid_institutions')->orderBy('id')->get()->all(),
        ];
        $calls = $plaidA->requestCount();
        $this->travelTo(Carbon::now()->addDays(2));

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame($calls, $plaidA->requestCount(), 'the peer makes no call');
        $this->assertSame(0, $this->plaid->requestCount());
        $this->assertSame(0, DB::table('plaid_item_health_polls')->count() + DB::table('plaid_institution_polls')->count(), 'and creates no poll row');
        $this->assertEquals($before['items'], DB::table('plaid_items')->orderBy('id')->get()->all(), 'the replicated link rows are untouched');
        $this->assertEquals($before['institutions'], DB::table('plaid_institutions')->orderBy('id')->get()->all(), 'and so are the institution rows');
    }

    // ---- liability detail on a peer (spec 144 G23, US6.2, SC-009) -----------

    /**
     * What node A's bridge delivers for a link with a card and a student
     * loan that consented to liabilities: the record on the link, both
     * accounts and both liability rows (bridged columns only). No sync state,
     * keys, check row, step or memo.
     *
     * @return array{card: string, student: string, cardRow: string, studentRow: string}
     */
    private function deliverLiabilities(): array
    {
        $received = Carbon::parse(self::T0)->subHours(5);
        $now = Carbon::parse(self::T0)->subHours(6);
        DB::table('plaid_items')->where('id', $this->itemId)->update([
            'consented_products'    => 'liabilities,transactions',
            'consented_products_at' => $received->copy()->subDay(),
        ]);
        DB::table('plaid_institutions')->where('user_id', $this->owner->id)->update(['supports_liabilities' => true]);

        $ids = [];
        foreach ([['card', 'credit', 'credit card'], ['student', 'loan', 'student']] as [$suffix, $type, $subtype]) {
            $accountId = DeterministicId::account($this->owner->id, 'acc-peer-'.$suffix);
            DB::table('plaid_accounts')->insert([
                'id' => $accountId, 'user_id' => $this->owner->id, 'plaid_item_id' => $this->itemId, 'plaid_account_id' => 'acc-peer-'.$suffix,
                'name' => 'Peer '.$suffix, 'mask' => $suffix === 'card' ? '4444' : '5555', 'type' => $type, 'subtype' => $subtype,
                'currency_code' => 'USD', 'currency_is_official' => true, 'current_balance' => '250.0000', 'available_balance' => null,
                'balance_updated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $ids[$suffix] = $accountId;
            $rowId = DeterministicId::liability($this->owner->id, 'acc-peer-'.$suffix);
            DB::table('plaid_liabilities')->insert([
                'id' => $rowId, 'user_id' => $this->owner->id, 'plaid_item_id' => $this->itemId, 'plaid_account_id' => $accountId,
                'kind' => $suffix === 'card' ? 'credit' : 'student',
                'aprs' => $suffix === 'card' ? json_encode([['type' => 'purchase_apr', 'percentage' => '15.2400', 'balance_subject_to_apr' => '1200.0000', 'interest_charge_amount' => '15.2100']]) : '[]',
                'last_statement_balance' => $suffix === 'card' ? '712.3300' : null,
                'minimum_payment_amount' => $suffix === 'card' ? '35.0000' : null,
                'next_payment_due_date' => '2026-12-28',
                'loan_name' => $suffix === 'student' ? 'Peer Direct Loan' : null,
                'next_monthly_payment' => $suffix === 'student' ? '120.0000' : null,
                'received_at' => $received, 'created_at' => $now, 'updated_at' => $received, 'deleted_at' => null,
            ]);
            $ids[$suffix.'Row'] = $rowId;
        }

        return $ids;
    }

    private function assertPeerAskedNothingOfLiabilities(string $why): void
    {
        $this->assertSame(0, Artisan::call('plaid:check-liabilities'), "{$why}: the command exits 0");
        $this->assertSame(0, $this->plaid->requestCount(), "{$why}: a node without the keys asks Plaid for nothing");
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame(0, DB::table('plaid_liability_checks')->count(), "{$why}: and writes no check row");
        $this->assertSame(0, DB::table('plaid_consent_steps')->count() + DB::table('plaid_action_memos')->count() + DB::table('plaid_product_refusals')->count(), "{$why}: or any per-node row");
    }

    #[Test]
    public function a_peer_with_the_bridged_rows_shows_each_accounts_detail_and_time_received_and_the_record_but_offers_nothing_and_both_consent_modes_refuse_other_node(): void
    {
        $ids = $this->deliverLiabilities();
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count()
            + DB::table('plaid_credentials')->count() + DB::table('plaid_liability_checks')->count()
            + DB::table('plaid_consent_steps')->count() + DB::table('plaid_action_memos')->count(), 'premise: only the bridged rows are here');

        $item = $this->item();

        $this->assertSame(['liabilities', 'transactions'], $item['consented_products'], 'the record');
        $this->assertSame(Carbon::parse(self::T0)->subHours(5)->subDay()->toIso8601ZuluString(), $item['consented_products_at']);
        $liabilities = $item['liabilities'];
        $this->assertSame(LiabilityStatus::STATE_OTHER_NODE, $liabilities['state']);
        $this->assertSame(LiabilityStatus::OTHER_NODE_MESSAGE, $liabilities['message']);
        $this->assertArrayHasKey('checked_at', $liabilities);
        $this->assertNull($liabilities['checked_at'], 'this node never checked');
        $this->assertFalse($liabilities['consent_offered']);
        $this->assertSame(Carbon::parse(self::T0)->subHours(5)->toIso8601ZuluString(), $liabilities['received_at'], 'the time the replicated detail was received');
        $this->assertNull($liabilities['next_check_at']);

        $accounts = array_column($item['accounts'], null, 'id');
        $card = $accounts[$ids['card']]['liability'];
        $this->assertIsArray($card, 'the card shows its detail');
        $this->assertSame('credit', $card['kind']);
        $this->assertSame('712.3300', $card['last_statement_balance']);
        $this->assertSame('35.0000', $card['minimum_payment_amount']);
        $this->assertSame('2026-12-28', $card['next_payment_due_date']);
        $this->assertSame(Carbon::parse(self::T0)->subHours(5)->toIso8601ZuluString(), $card['received_at'], 'with the time it was received');
        $this->assertSame([['type' => 'purchase_apr', 'percentage' => '15.2400', 'balance_subject_to_apr' => '1200.0000', 'interest_charge_amount' => '15.2100']], $card['aprs']);
        $student = $accounts[$ids['student']]['liability'];
        $this->assertSame('Peer Direct Loan', $student['loan_name']);
        $this->assertSame('120.0000', $student['next_monthly_payment']);

        foreach ([
            'start'  => $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'liabilities']),
            'finish' => $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities']),
        ] as $which => $response) {
            $this->assertSame(409, $response->getStatusCode(), "{$which}: refused");
            $this->assertSame('other_node', $response->json('error'), "{$which}: because another node holds the link");
        }

        $this->assertSame(0, DB::table('jobs')->count(), 'nothing was queued');
        $this->assertPeerAskedNothingOfLiabilities('with detail on the peer');
    }

    #[Test]
    public function a_peer_whose_record_lacks_liabilities_still_offers_no_action_and_asks_nothing(): void
    {
        $this->deliverAccountRow(null);
        DB::table('plaid_accounts')->where('plaid_item_id', $this->itemId)->update(['type' => 'credit', 'subtype' => 'credit card']);

        $liabilities = $this->item()['liabilities'];

        $this->assertSame(LiabilityStatus::STATE_OTHER_NODE, $liabilities['state']);
        $this->assertFalse($liabilities['consent_offered'], 'the action is for the node where the link was made');
        $this->assertNull($liabilities['received_at'], 'nothing was ever received');
        $this->assertNull($this->item()['accounts'][0]['liability']);
        $this->assertPeerAskedNothingOfLiabilities('without detail');
    }

    #[Test]
    public function a_peer_that_applies_node_as_delete_blocks_serves_none_of_the_detail_and_lists_no_such_link(): void
    {
        $ids = $this->deliverLiabilities();
        $this->assertNotNull($this->item()['accounts'][0]['liability'], 'premise: the detail is shown');
        $at = Carbon::now();

        // The liability deletes arrive (node A's removal with its data), then the link's own block.
        foreach ([$ids['cardRow'], $ids['studentRow']] as $id) {
            DB::table('plaid_liabilities')->where('id', $id)->update(['deleted_at' => $at, 'updated_at' => $at]);
        }
        $item = $this->item();
        foreach ($item['accounts'] as $account) {
            $this->assertNull($account['liability'], 'no account serves liability detail once its row is deleted');
        }
        $this->assertNull($item['liabilities']['received_at'], 'and the link has no received time');
        $this->assertStringNotContainsString('712.3300', json_encode($item));
        $this->assertStringNotContainsString('Peer Direct Loan', json_encode($item));

        DB::table('plaid_accounts')->where('plaid_item_id', $this->itemId)->update(['deleted_at' => $at]);
        DB::table('plaid_items')->where('id', $this->itemId)->update(['deleted_at' => $at, 'disconnected_at' => $at]);

        $list = $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk();
        $this->assertSame([], $list->json('data'), 'the link is no longer listed');
        $this->assertStringNotContainsString('712.3300', $list->getContent());
        $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$this->itemId))->assertNotFound();
        $this->assertPeerAskedNothingOfLiabilities('after the removal blocks');
    }

    // ---- investments (spec 145 G25, FR-030, US7.3, SC-011) ----------------------

    /**
     * The order a peer that catches up hostilely receives the blocks in: the
     * investment rows before the account, the security, the institution and
     * the link they belong to.
     */
    private const HOSTILE_ORDER = [
        'plaid_investment_accounts', 'plaid_investment_transactions', 'plaid_investment_receipts', 'plaid_securities',
        'plaid_accounts', 'plaid_transactions', 'plaid_institutions', 'plaid_items',
    ];

    private function applyBlock(string $raw): void
    {
        $block = ['vout' => [['items' => [['data' => bin2hex($raw)]]]]];
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]));
    }

    /**
     * Apply what node A published, one block per row write, in the order given
     * by `$order` (streams first to last; inside a stream, publish order).
     *
     * @param list<array{stream: string, raw: string}> $published
     * @param list<string> $order
     * @param ?callable(string): void $after called with the stream after each block
     */
    private function applyPublished(array $published, array $order, ?callable $after = null): void
    {
        $rank = array_flip($order);
        $indexed = [];
        foreach ($published as $i => $entry) {
            $indexed[] = [$rank[$entry['stream']] ?? PHP_INT_MAX, $i, $entry];
        }
        usort($indexed, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        foreach ($indexed as [, , $entry]) {
            $this->applyBlock($entry['raw']);
            if ($after !== null) {
                $after($entry['stream']);
            }
        }
    }

    /** Empty every plaid table, as a node that has received nothing yet. */
    private function becomeAPeer(): void
    {
        foreach (DB::select("select name from sqlite_master where type = 'table' and name like 'plaid\\_%' escape '\\'") as $table) {
            DB::table($table->name)->delete();
        }
        DB::table('jobs')->delete();
        $this->plaid = $this->scriptPlaid();
    }

    /**
     * Node A: a writing node (keys, a link with investment accounts, the bridge
     * recording from before the link exists). Stage one is the first check,
     * stage two a check a day later that finds the cash position sold. With
     * $withRemoval a third stage is the removal of the link with its data.
     * Each stage carries the blocks it published and what the owner saw after it.
     *
     * @return array{user: User, itemId: string, accounts: array<string, string>, bridge: \Tests\Support\RecordingMultiChain, stages: list<array{published: list<array>, investments: array, transactions: array}>}
     */
    private function nodeA(bool $withRemoval = false): array
    {
        $this->travelTo(Carbon::parse(self::T0));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkWithInvestmentAccounts($user, $plaid);
        $this->grantInvestmentsByHealthCheck($plaid);
        $entries = [
            PlaidResponses::investmentTransaction('itx-a', 'acc-brokerage', 'sec-fund', '2026-12-04'),
            PlaidResponses::investmentTransaction('itx-b', 'acc-brokerage', 'sec-cash', '2026-12-03', ['type' => 'cash', 'subtype' => 'dividend', 'amount' => -12.25]),
            PlaidResponses::investmentTransaction('itx-c', 'acc-401k', 'sec-fund', '2026-12-02'),
        ];
        $this->answerHoldings($plaid, $this->fullHoldingsAnswer());
        $this->answerInvestmentEntries($plaid, fn () => $entries);
        $accounts = ['brokerage' => DeterministicId::account((string) $user->id, 'acc-brokerage'), '401k' => DeterministicId::account((string) $user->id, 'acc-401k')];

        $view = fn () => [
            'investments'  => $this->listInvestments($user),
            'transactions' => $this->listInvestmentTransactions($user, $accounts['brokerage']),
        ];

        $this->runInvestmentCheck();
        $stages = [['published' => $bridge->published] + $view()];
        $bridge->reset();

        $sold = $this->fullHoldingsAnswer();
        $sold['body']['holdings'] = array_values(array_filter($sold['body']['holdings'], fn (array $h) => $h['security_id'] !== 'sec-cash'));
        $this->answerHoldings($plaid, $sold);
        $this->travel(25)->hours();
        $this->runInvestmentCheck();
        $stages[] = ['published' => $bridge->published] + $view();
        $bridge->reset();

        if ($withRemoval) {
            $plaid->route('/item/remove', PlaidResponses::itemRemove());
            $this->actingAs($user, 'api')->deleteJson($this->api('/items/'.$itemId.'?keep_data=false'))->assertStatus(202);
            $this->workQueueOnce();
            $this->assertNoFailedJobs();
            $stages[] = ['published' => $bridge->published, 'investments' => ['data' => [], 'links' => []], 'transactions' => ['data' => []]];
            $bridge->reset();
        }

        return compact('user', 'itemId', 'accounts', 'bridge', 'stages');
    }

    /** GET /items and GET /investments* answer 200 for $user, for every investment account whose row has arrived. */
    private function assertPeerAnswers(User $user, string $when): void
    {
        $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        $this->actingAs($user, 'api')->getJson($this->api('/investments'))->assertOk();
        $this->actingAs($user, 'api')->getJson($this->api('/investments/transactions').'?account_id=00000000-0000-4000-8000-000000000000')->assertStatus(404);
        $known = array_merge(
            DB::table('plaid_investment_accounts')->pluck('plaid_account_id')->all(),
            DB::table('plaid_investment_receipts')->pluck('plaid_account_id')->all(),
        );
        foreach (array_unique($known) as $accountId) {
            $response = $this->actingAs($user, 'api')->getJson($this->api('/investments/transactions').'?account_id='.$accountId);
            $this->assertSame(200, $response->getStatusCode(), "{$when}: transactions of an account whose investment row has arrived answer 200");
        }
    }

    #[Test]
    public function a_peer_applying_node_as_blocks_in_a_hostile_order_answers_throughout_then_shows_the_same_holdings_securities_transactions_and_times_and_asks_nobody(): void
    {
        $a = $this->nodeA();
        $user = $a['user'];
        $first = $a['stages'][0];
        $this->assertSame(3, count($first['investments']['data']), 'premise: node A shows three investment accounts');
        $this->becomeAPeer();
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count() + DB::table('plaid_credentials')->count() + DB::table('plaid_investment_checks')->count(), 'premise: a peer has only what the bridge brings');

        $blocks = 0;
        $this->applyPublished($first['published'], self::HOSTILE_ORDER, function (string $stream) use ($user, &$blocks) {
            $blocks++;
            $this->assertPeerAnswers($user, "after block {$blocks} ({$stream})");
        });
        $this->assertGreaterThan(10, $blocks, 'premise: many blocks were applied');

        $this->assertSame($first['investments']['data'], $this->listInvestments($user)['data'], 'the same accounts, holdings, securities and times as node A');
        $this->assertSame($first['transactions']['data'], $this->listInvestmentTransactions($user, $a['accounts']['brokerage'])['data'], 'the same transactions');
        $peerLinks = $this->listInvestments($user)['links'];
        $this->assertCount(1, $peerLinks);
        $this->assertSame('other_node', $peerLinks[0]['state']);
        $this->assertFalse($peerLinks[0]['consent_offered']);
        $item = $this->investmentLinkOf($user, $a['itemId']);
        $this->assertSame('other_node', $item['investments']['state']);
        $this->assertFalse($item['investments']['consent_offered'], 'no action is offered on a peer');
        $this->assertNotNull($item['investments']['holdings_received_at'], 'with the time node A received them');
        $this->assertNotNull($item['investments']['transactions_received_at']);

        // The peer asks nobody, and refuses both consent modes.
        $this->assertSame(0, $this->runInvestmentCheck());
        $this->assertSame(0, $this->plaid->requestCount(), 'a node without the keys asks Plaid for nothing');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame(0, DB::table('plaid_investment_checks')->count() + DB::table('plaid_consent_steps')->count() + DB::table('plaid_action_memos')->count() + DB::table('plaid_product_refusals')->count(), 'and writes no per-node row');
        foreach ([
            'start'  => $this->actingAs($user, 'api')->postJson($this->api('/link-token'), ['item_id' => $a['itemId'], 'mode' => 'consent', 'product' => 'investments']),
            'finish' => $this->actingAs($user, 'api')->postJson($this->api('/items/'.$a['itemId'].'/repaired'), ['mode' => 'consent', 'product' => 'investments']),
        ] as $which => $response) {
            $this->assertSame(409, $response->getStatusCode(), "{$which}: refused");
            $this->assertSame('other_node', $response->json('error'), "{$which}: because another node holds the link");
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing was queued');
        $this->assertSame(0, $this->plaid->requestCount(), 'and no call was made');
    }

    #[Test]
    public function a_peer_shows_a_sold_position_gone_after_node_as_next_replacement_and_none_of_the_data_after_node_as_removal_blocks(): void
    {
        $a = $this->nodeA(withRemoval: true);
        $user = $a['user'];
        [$first, $second, $removal] = $a['stages'];
        $this->assertCount(4, $this->investmentAccountIn($first['investments'], $user, 'acc-brokerage')['holdings'], 'premise: node A first held four positions in the brokerage');
        $this->assertCount(3, $this->investmentAccountIn($second['investments'], $user, 'acc-brokerage')['holdings'], 'premise: and three once the cash was sold');
        $this->becomeAPeer();

        $this->applyPublished($first['published'], self::HOSTILE_ORDER);
        $this->assertSame($first['investments']['data'], $this->listInvestments($user)['data'], 'premise: the peer shows the first set');

        $this->applyPublished($second['published'], self::HOSTILE_ORDER, fn (string $stream) => $this->assertPeerAnswers($user, 'second stage'));
        $this->assertSame($second['investments']['data'], $this->listInvestments($user)['data'], 'the sold position is gone, and the times are the new ones');
        $this->assertStringNotContainsString('U S Dollar', json_encode($this->investmentAccountIn($this->listInvestments($user), $user, 'acc-brokerage')['holdings']), 'no trace of the sold position in the brokerage');

        $this->applyPublished($removal['published'], self::HOSTILE_ORDER, fn (string $stream) => $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk());
        $listed = $this->actingAs($user, 'api')->getJson($this->api('/investments'))->assertOk();
        $this->assertSame([], $listed->json('data'), 'no account is listed once node A\'s removal blocks are applied');
        $this->assertSame([], $listed->json('links'), 'nor a link');
        foreach (['Fixture Index Fund', 'Bitcoin', '1000.0000', $a['itemId']] as $word) {
            $this->assertStringNotContainsString($word, $listed->getContent(), "nothing of the data: {$word}");
        }
        $this->actingAs($user, 'api')->getJson($this->api('/investments').'?item_id='.$a['itemId'])->assertStatus(404);
        $this->actingAs($user, 'api')->getJson($this->api('/investments/transactions').'?account_id='.$a['accounts']['brokerage'])->assertStatus(404);
        $this->assertSame([], $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data'));
        $this->assertSame(0, $this->plaid->requestCount(), 'the peer asked nobody at any point');
    }

    /**
     * The bridge's known limitation, pinned so a change is visible (D46,
     * person check P11): a peer applies each row write with raw SQL in the
     * order its blocks are handled, with no check of which write is newer.
     * Two updates of one investment-account row applied newest first leave the
     * peer on the older complete set, and an update applied after the row's
     * delete brings the row back. A per-row version guard added to the bridge
     * turns this test red on purpose; it is then replaced by one that pins the
     * guard.
     */
    #[Test]
    public function two_updates_of_one_investment_account_row_applied_newest_first_leave_the_older_set_and_an_update_after_a_delete_brings_the_row_back(): void
    {
        $a = $this->nodeA();
        $user = $a['user'];
        $brokerageRow = DeterministicId::investmentAccount((string) $user->id, 'acc-brokerage');
        $rowWrites = fn (array $stage) => array_values(array_filter($stage['published'], fn (array $p) => $p['stream'] === 'plaid_investment_accounts' && $p['entry']['tableData']['id'] === $brokerageRow));
        $older = $rowWrites($a['stages'][0]);
        $newer = $rowWrites($a['stages'][1]);
        $this->assertCount(1, $older, 'premise: the first check published the row once');
        $this->assertCount(1, $newer, 'premise: the second published it once, whole');
        $this->assertCount(4, json_decode($older[0]['entry']['tableData']['holdings'], true), 'premise: the older set has four positions');
        $this->assertCount(3, json_decode($newer[0]['entry']['tableData']['holdings'], true), 'premise: the newer set has three');

        // Newest first.
        $this->becomeAPeer();
        $this->applyBlock($newer[0]['raw']);
        $this->assertCount(3, json_decode((string) DB::table('plaid_investment_accounts')->where('id', $brokerageRow)->value('holdings'), true), 'premise: the newer set arrived');
        $this->applyBlock($older[0]['raw']);
        $row = DB::table('plaid_investment_accounts')->where('id', $brokerageRow)->first();
        $this->assertCount(4, json_decode((string) $row->holdings, true), 'the older complete set was applied after the newer one and stays');
        $this->assertNull($row->deleted_at);

        // An update after the delete.
        $this->becomeAPeer();
        $this->applyBlock($older[0]['raw']);
        $deleted = array_replace_recursive($newer[0]['entry'], ['tableData' => ['deleted_at' => '2026-12-07 10:00:00']]);
        $this->applyBlock(json_encode($deleted));
        $this->assertNotNull(DB::table('plaid_investment_accounts')->where('id', $brokerageRow)->value('deleted_at'), 'premise: the delete was applied');
        $this->applyBlock($newer[0]['raw']);
        $this->assertNull(DB::table('plaid_investment_accounts')->where('id', $brokerageRow)->value('deleted_at'), 'an update applied after the delete brings the row back');
        $this->assertSame(1, DB::table('plaid_investment_accounts')->where('id', $brokerageRow)->count());
    }

    // ---- statements -------------------------------------------------------------------------------

    /** Statements before the account, the institution and the link they belong to. */
    private const STATEMENTS_HOSTILE_ORDER = ['plaid_statements', 'plaid_transactions', 'plaid_accounts', 'plaid_institutions', 'plaid_items'];

    /**
     * Node A for statements: a writing node (keys, a link with a checking
     * account and the bridge recording from before the link exists). Three
     * statements are listed and the newest document is downloaded; the other
     * two still wait. Returns the blocks published and what the owner saw.
     *
     * @return array{user: User, itemId: string, published: list<array>, list: array, item: array}
     */
    private function statementsNodeA(): array
    {
        $this->travelTo(Carbon::parse(self::T0));
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->linkWithInvestmentAccounts($user, $plaid);
        // Through the model, as a health check records it, so the record is published too.
        \ClarionApp\PlaidIntegration\Models\PlaidItem::findOrFail($itemId)->forceFill(['consented_products' => 'statements,transactions', 'consented_products_at' => Carbon::now()])->save();
        $plaid->routeAlways('/statements/list', fn () => PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-checking', [
                PlaidResponses::statement('stmt-peer-may', 5, 2026, '2026-06-01'),
                PlaidResponses::statement('stmt-peer-april', 4, 2026, '2026-05-01'),
                PlaidResponses::statement('stmt-peer-march', 3, 2026, '2026-04-01'),
            ]),
        ]));
        $plaid->routeAlways('/statements/download', function ($request) {
            $bytes = PlaidResponses::statementPdf(3000, (string) (json_decode((string) $request->getBody(), true)['statement_id'] ?? ''));

            return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes), 'Plaid-Content-Hash' => hash('sha256', $bytes)], $bytes);
        });

        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(['stmt-peer-may'], DB::table('plaid_statements')->where('document_state', 'stored')->pluck('plaid_statement_id')->all(), 'premise: the newest document is stored');
        $this->assertSame(2, DB::table('plaid_statements')->where('document_state', 'waiting')->count(), 'premise: two wait');

        return [
            'user'      => $user,
            'itemId'    => $itemId,
            'published' => $bridge->published,
            'list'      => $this->actingAs($user, 'api')->getJson($this->api('/statements'))->assertOk()->json(),
            'item'      => $this->actingAs($user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->json('data'),
        ];
    }

    #[Test]
    public function a_peer_applying_node_as_statement_blocks_in_a_hostile_order_answers_throughout_lists_the_records_as_elsewhere_serves_no_document_and_asks_nobody(): void
    {
        $a = $this->statementsNodeA();
        $user = $a['user'];
        $this->assertContains('plaid_statements', array_column($a['published'], 'stream'), 'premise: node A published its statements');
        $this->assertSame(['stored', 'waiting', 'waiting'], array_column(array_column($a['list']['accounts'][0]['statements'], 'document'), 'state'), 'premise: node A shows a stored and two waiting statements');
        $statementIds = array_column($a['list']['accounts'][0]['statements'], 'id');
        $this->assertCount(3, $statementIds, 'premise: node A lists three statements');
        $this->becomeAPeer();
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count() + DB::table('plaid_credentials')->count() + DB::table('plaid_statement_checks')->count() + DB::table('plaid_statement_downloads')->count(), 'premise: a peer has only what the bridge brings');
        $storedId = DeterministicId::statement((string) $user->id, 'stmt-peer-may');

        $blocks = 0;
        $this->applyPublished($a['published'], self::STATEMENTS_HOSTILE_ORDER, function (string $stream) use ($user, &$blocks) {
            $blocks++;
            $list = $this->actingAs($user, 'api')->getJson($this->api('/statements'))->assertOk()->json();
            $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
            foreach ($list['accounts'] as $account) {
                foreach ($account['statements'] as $statement) {
                    $this->assertSame('elsewhere', $statement['document']['state'], "after block {$blocks} ({$stream}): never openable here");
                    $this->assertFalse($statement['document']['openable']);
                }
            }
        });
        $this->assertGreaterThan(3, $blocks, 'premise: several blocks were applied');

        $list = $this->actingAs($user, 'api')->getJson($this->api('/statements'))->assertOk()->json();
        $this->assertCount(1, $list['accounts']);
        $byId = array_column($list['accounts'][0]['statements'], null, 'id');
        $this->assertEqualsCanonicalizing($statementIds, array_keys($byId), 'the same three records');
        $this->assertSame(['elsewhere', 'This statement is kept on the node where this link was made.', false], [
            $byId[$storedId]['document']['state'], $byId[$storedId]['document']['message'], $byId[$storedId]['document']['openable'],
        ], 'a stored statement says it is kept where the link was made');
        foreach (array_diff(array_keys($byId), [$storedId]) as $id) {
            $this->assertSame(['elsewhere', 'This statement has not been downloaded yet on the node where this link was made.', false], [
                $byId[$id]['document']['state'], $byId[$id]['document']['message'], $byId[$id]['document']['openable'],
            ], 'a waiting one says it has not been downloaded yet there');
        }
        $this->assertSame(['year' => 2026, 'month' => 5], $byId[$storedId]['period'], 'with the period node A had');
        $item = $this->actingAs($user, 'api')->getJson($this->api('/items/'.$a['itemId']))->assertOk()->json('data.statements');
        $this->assertSame('other_node', $item['state'], 'the block says another node holds the link');
        $this->assertFalse($item['consent_offered'], 'no action is offered on a peer');
        $this->assertSame('other_node', collect($list['links'])->firstWhere('item_id', $a['itemId'])['status']['state'], 'and so does the list');

        $document = $this->actingAs($user, 'api')->get($this->api('/statements/'.$storedId.'/document'), ['Accept' => 'application/pdf']);
        $this->assertSame(404, $document->getStatusCode());
        $this->assertSame(['error' => 'not_on_this_node'], $document->json());
        $this->assertStringNotContainsString('%PDF', $document->getContent());

        $this->assertSame(0, Artisan::call('plaid:check-statements'));
        $this->assertSame(0, $this->plaid->requestCount(), 'a node without the keys asks Plaid for nothing');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $this->assertSame(0, DB::table('jobs')->count(), 'and queues nothing');
        $this->assertSame(0, DB::table('plaid_statement_checks')->count() + DB::table('plaid_statement_downloads')->count() + DB::table('plaid_consent_steps')->count() + DB::table('plaid_action_memos')->count() + DB::table('plaid_product_refusals')->count(), 'and writes no per-node row');
        foreach ([
            'start'  => $this->actingAs($user, 'api')->postJson($this->api('/link-token'), ['item_id' => $a['itemId'], 'mode' => 'consent', 'product' => 'statements']),
            'finish' => $this->actingAs($user, 'api')->postJson($this->api('/items/'.$a['itemId'].'/repaired'), ['mode' => 'consent', 'product' => 'statements']),
        ] as $which => $response) {
            $this->assertSame(409, $response->getStatusCode(), "{$which}: refused");
            $this->assertSame('other_node', $response->json('error'), "{$which}: because another node holds the link");
        }
        $this->assertSame(0, DB::table('jobs')->count(), 'nothing was queued by the refusals');
        $this->assertSame(0, $this->plaid->requestCount(), 'and no call was made');
    }

    #[Test]
    public function a_peer_that_received_only_the_statement_blocks_answers_the_list_with_null_safe_groups_and_the_document_route_with_not_on_this_node(): void
    {
        $a = $this->statementsNodeA();
        $user = $a['user'];
        $statementBlocks = array_values(array_filter($a['published'], fn (array $p) => $p['stream'] === 'plaid_statements'));
        $this->assertNotEmpty($statementBlocks, 'premise: statement blocks were published');
        $this->becomeAPeer();

        $this->applyPublished($statementBlocks, ['plaid_statements']);

        $list = $this->actingAs($user, 'api')->getJson($this->api('/statements'))->assertOk()->json();
        $this->assertNotEmpty($list['accounts'], 'the statements are listed although neither the account nor the link has arrived');
        foreach ($list['accounts'] as $account) {
            $this->assertNull($account['name'], 'the account\'s name is null, not an error');
            $this->assertCount(3, $account['statements']);
            foreach ($account['statements'] as $statement) {
                $this->assertSame('elsewhere', $statement['document']['state']);
                $this->assertFalse($statement['document']['openable']);
            }
        }
        $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        $stored = DB::table('plaid_statements')->where('document_state', 'stored')->value('id');
        $this->assertNotNull($stored, 'premise: the stored record arrived');
        $response = $this->actingAs($user, 'api')->get($this->api('/statements/'.$stored.'/document'), ['Accept' => 'application/pdf']);
        $this->assertSame([404, ['error' => 'not_on_this_node']], [$response->getStatusCode(), $response->json()]);
        $this->assertSame(0, $this->plaid->requestCount());
    }
}

