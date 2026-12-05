<?php

namespace Tests\Feature\Events;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ServesLogos;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T032 — PlaidItemStatusChanged on private-User.{id} (contracts/api.md
 * §Broadcast). Laravel's real broadcast pipeline runs; only the transport at
 * its end is a recorder. A transport that throws must not change the
 * exchange's 201 or what the job stores (CLAUDE.md).
 */
class ItemStatusBroadcastTest extends TestCase
{
    use LinksInstitutions, ServesLogos;

    private const EVENT = PlaidItemStatusChanged::class;

    private const ITEM_KEYS_WITHOUT_ACCOUNTS = [
        'id', 'institution_name', 'status', 'syncing', 'attention_reason', 'message',
        'no_transactions_reported', 'revoke_unconfirmed', 'last_success_at', 'last_attempt_at', 'connection_health', 'institution',
    ];

    private const INSTITUTION_KEYS = ['name', 'website', 'oauth', 'health', 'health_checked_at', 'problem_reported', 'logo_id'];

    private const CONNECTION_HEALTH_KEYS = [
        'consent_expires_at', 'consent_state', 'consent_warning', 'bank_last_success_at', 'bank_last_failure_at',
        'bank_latest_failed', 'stale', 'checked_at', 'problem',
    ];

    private function assertNoSecretIn(string $text): void
    {
        foreach ([self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'cursor', 'access_token'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
    }

    #[Test]
    public function creating_the_link_broadcasts_its_status_on_the_users_private_channel(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $recorder = $this->recordBroadcasts();

        $this->postItem($user, $plaid)->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();

        $this->assertNotSame([], $recorder->broadcasts, 'creating the link broadcasts');
        foreach ($recorder->broadcasts as $broadcast) {
            $this->assertSame(self::EVENT, $broadcast['event']);
            $this->assertSame(['private-User.'.$user->id], $broadcast['channels']);
        }
        $payload = end($recorder->broadcasts)['payload'];
        $this->assertEqualsCanonicalizing(self::ITEM_KEYS_WITHOUT_ACCOUNTS, array_keys($payload), 'the Item resource without accounts');
        $this->assertEqualsCanonicalizing(self::CONNECTION_HEALTH_KEYS, array_keys($payload['connection_health']));
        $this->assertNull($payload['institution'], 'a link never checked has no institution details');
        $this->assertSame($item->id, $payload['id']);
        $this->assertSame('syncing_history', $payload['status']);
        $this->assertNoSecretIn(json_encode($recorder->broadcasts));
    }

    #[Test]
    public function a_sync_broadcasts_when_it_starts_and_ends_and_when_the_status_changes(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->postItem($user, $plaid)->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();
        $recorder = $this->recordBroadcasts();

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1')], nextCursor: 'cursor-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-1')]);

        $payloads = $recorder->payloadsFor(self::EVENT);
        $this->assertGreaterThanOrEqual(2, count($payloads), 'one broadcast when the sync starts and one when it ends');
        foreach ($recorder->broadcasts as $broadcast) {
            $this->assertSame(['private-User.'.$user->id], $broadcast['channels']);
            $this->assertSame($item->id, $broadcast['payload']['id']);
        }
        $this->assertTrue($payloads[0]['syncing'], 'the first broadcast says a sync is running');
        $this->assertContains('active', array_column($payloads, 'status'), 'the change to active is broadcast');

        // The last broadcast equals what GET /items now reports, minus accounts.
        $last = end($payloads);
        $this->assertFalse($last['syncing']);
        $listed = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        unset($listed['accounts']);
        $this->assertEquals($listed, $last);

        $this->assertNoSecretIn(json_encode($recorder->broadcasts));
    }

    #[Test]
    public function a_broadcaster_that_throws_changes_neither_the_201_nor_the_jobs_results(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $recorder = $this->recordBroadcasts(throws: true);

        $response = $this->postItem($user, $plaid);
        $response->assertStatus(201);
        $this->assertGreaterThan(0, $recorder->attempts, 'the exchange tried to broadcast');
        $item = PlaidItem::where('user_id', $user->id)->sole();
        $this->assertSame(1, PlaidItemSecret::count());
        $this->assertSame(1, PlaidItemSyncState::count());
        $this->assertSame(1, DB::table('jobs')->count(), 'the sync is still queued');

        $attemptsBefore = $recorder->attempts;
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1')], nextCursor: 'cursor-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-1')]);

        $this->assertGreaterThan($attemptsBefore, $recorder->attempts, 'the job tried to broadcast');
        $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->sole();
        $this->assertSame('cursor-1', $state->cursor, 'the job stored its results');
        $this->assertSame('active', $state->status);
        $this->assertNotNull($state->sync_finished_at);
        $this->assertSame(1, PlaidTransaction::count());
    }

    /** @return array{0: \ClarionApp\Backend\Models\User, 1: string, 2: \Tests\Support\ScriptedPlaidTransport} */
    private function linkedWithInstitution(): array
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->postItem($user, $plaid, $this->linkRequestBody('ins_logo'))->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();
        DB::table('plaid_institutions')->insert([
            'id' => \ClarionApp\PlaidIntegration\Support\DeterministicId::institution($user->id, 'ins_logo'), 'user_id' => $user->id,
            'institution_id' => 'ins_logo', 'name' => 'Platypus Bank', 'website' => 'https://www.platypus.example', 'oauth' => false,
            'health' => 'healthy', 'health_checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$user, (string) $item->id, $plaid];
    }

    #[Test]
    public function the_broadcast_institution_object_has_exactly_the_keys_of_the_list_including_logo_id(): void
    {
        [$user, , $plaid] = $this->linkedWithInstitution();
        $served = $this->institutionPicture($user->id, 'ins_logo', $this->pictureBytes('png'))->served_id;
        $recorder = $this->recordBroadcasts();

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1')], nextCursor: 'cursor-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-1')]);

        $payloads = $recorder->payloadsFor(self::EVENT);
        $payload = end($payloads);
        $this->assertIsArray($payload['institution'], 'premise: the institution is in the broadcast');
        $this->assertEqualsCanonicalizing(self::INSTITUTION_KEYS, array_keys($payload['institution']));
        $this->assertArrayHasKey('logo_id', $payload['institution']);
        $this->assertSame($served, $payload['institution']['logo_id']);
        $this->assertStringNotContainsString('"data"', json_encode($payload['institution']), 'the picture itself is never broadcast');
    }

    #[Test]
    public function the_broadcast_logo_id_is_null_when_there_is_no_logo(): void
    {
        [, , $plaid] = $this->linkedWithInstitution();
        $recorder = $this->recordBroadcasts();

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-1', 'acc-1')], nextCursor: 'cursor-1', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-1')]);

        $payloads = $recorder->payloadsFor(self::EVENT);
        $payload = end($payloads);
        $this->assertIsArray($payload['institution']);
        $this->assertEqualsCanonicalizing(self::INSTITUTION_KEYS, array_keys($payload['institution']));
        $this->assertNull($payload['institution']['logo_id']);
    }
}
