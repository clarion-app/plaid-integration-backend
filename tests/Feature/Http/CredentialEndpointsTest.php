<?php

namespace Tests\Feature\Http;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T027 — the Plaid keys endpoints (contracts/api.md §Plaid keys; FR-029 to
 * FR-031, SC-007, SC-008). The response is always the secret-free GET shape;
 * no sentinel ever appears in a response, including a 422.
 */
class CredentialEndpointsTest extends TestCase
{
    private const PUBLIC_KEYS = ['configured', 'environment', 'client_id_last4', 'has_secret', 'secret_updated_at', 'redirect_uri'];

    private function assertNoSentinel(string $text, string $where): void
    {
        $this->assertStringNotContainsString(self::SENTINEL_SECRET, $text, "{$where} leaks the secret");
        $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $text, "{$where} leaks the client id");
    }

    private function liveRow(string $userId): ?PlaidCredential
    {
        return PlaidCredential::where('user_id', $userId)->first();
    }

    #[Test]
    public function get_with_no_keys_reports_not_configured(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user, 'api')->getJson($this->api('/credentials'))
            ->assertOk()
            ->assertExactJson(['configured' => false]);
    }

    #[Test]
    public function creating_without_a_secret_is_422_and_the_body_never_echoes_input(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
        ]);

        $response->assertStatus(422);
        $this->assertNoSentinel($response->getContent(), 'the 422 body');
        $this->assertNull($this->liveRow($user->id), 'nothing is stored');
    }

    #[Test]
    public function an_invalid_environment_is_422_and_the_body_never_echoes_the_secret(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'development',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => self::SENTINEL_SECRET,
        ]);

        $response->assertStatus(422);
        $this->assertNoSentinel($response->getContent(), 'the 422 body');
        $this->assertNull($this->liveRow($user->id), 'nothing is stored');
    }

    #[Test]
    public function creating_returns_the_get_shape_with_last4_and_has_secret_and_no_sentinel(): void
    {
        $user = $this->makeUser();
        $redirect = 'https://clarion.local/clarion-app/plaid-integration/oauth-return';

        $response = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'redirect_uri' => $redirect,
        ]);

        $response->assertOk();
        $this->assertNoSentinel($response->getContent(), 'the PUT response');
        $this->assertEqualsCanonicalizing(self::PUBLIC_KEYS, array_keys($response->json()));
        $response->assertJson([
            'configured'      => true,
            'environment'     => 'sandbox',
            'client_id_last4' => '-137',
            'has_secret'      => true,
            'redirect_uri'    => $redirect,
        ]);
        $this->assertIsString($response->json('secret_updated_at'));

        // The same shape comes back from GET.
        $get = $this->getJson($this->api('/credentials'))->assertOk();
        $this->assertSame($response->json(), $get->json());
        $this->assertNoSentinel($get->getContent(), 'the GET response');

        // Stored encrypted, with the fingerprint computed from the keys.
        $row = $this->liveRow($user->id);
        $this->assertNotNull($row);
        $this->assertSame(self::SENTINEL_CLIENT_ID, $row->client_id);
        $this->assertSame(self::SENTINEL_SECRET, $row->secret);
        $this->assertSame(KeyFingerprint::of('sandbox', self::SENTINEL_CLIENT_ID), $row->key_fingerprint);
        $raw = DB::table('plaid_credentials')->where('id', $row->id)->first();
        $this->assertNotSame(self::SENTINEL_SECRET, $raw->secret, 'the secret is encrypted at rest');
        $this->assertNotSame(self::SENTINEL_CLIENT_ID, $raw->client_id, 'the client id is encrypted at rest');
    }

    #[Test]
    public function an_empty_secret_keeps_the_stored_one_and_its_timestamp(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $before = $this->liveRow($user->id);

        $this->travelTo('2026-12-04 11:00:00');
        $response = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => '',
        ]);

        $response->assertOk()->assertJson(['configured' => true, 'has_secret' => true]);
        $this->assertNoSentinel($response->getContent(), 'the PUT response');

        $after = $this->liveRow($user->id);
        $this->assertSame(self::SENTINEL_SECRET, $after->secret, 'the stored secret is kept');
        $this->assertTrue($before->secret_updated_at->equalTo($after->secret_updated_at), 'secret_updated_at is unchanged');
        $this->assertSame(1, PlaidCredential::withTrashed()->where('user_id', $user->id)->count(), 'updated in place');
    }

    #[Test]
    public function a_new_secret_replaces_the_stored_one_and_keeps_the_fingerprint(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $fingerprint = $this->liveRow($user->id)->key_fingerprint;

        $this->travelTo('2026-12-04 11:00:00');
        $rotated = self::SENTINEL_SECRET.'-ROTATED';
        $response = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => $rotated,
        ]);

        $response->assertOk();
        $this->assertStringNotContainsString($rotated, $response->getContent());
        $after = $this->liveRow($user->id);
        $this->assertSame($rotated, $after->secret);
        $this->assertSame('2026-12-04 11:00:00', $after->secret_updated_at->format('Y-m-d H:i:s'));
        $this->assertSame($fingerprint, $after->key_fingerprint, 'rotating only the secret keeps the fingerprint (R1)');
    }

    #[Test]
    public function a_different_client_id_recomputes_the_fingerprint(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);

        $other = self::SENTINEL_CLIENT_ID.'-OTHER';
        $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'production',
            'client_id'   => $other,
            'secret'      => '',
        ])->assertOk()->assertJson(['environment' => 'production', 'client_id_last4' => 'THER']);

        $this->assertSame(KeyFingerprint::of('production', $other), $this->liveRow($user->id)->key_fingerprint);
    }

    #[Test]
    public function a_non_https_redirect_uri_is_422(): void
    {
        $user = $this->makeUser();

        $response = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'redirect_uri' => 'http://clarion.local/clarion-app/plaid-integration/oauth-return',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['redirect_uri']);
        $this->assertNoSentinel($response->getContent(), 'the 422 body');
        $this->assertNull($this->liveRow($user->id));
    }

    #[Test]
    public function another_user_never_sees_or_changes_my_keys(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->sentinelCredentials($a);

        $this->actingAs($b, 'api')->getJson($this->api('/credentials'))
            ->assertOk()->assertExactJson(['configured' => false]);

        $this->actingAs($b, 'api')->deleteJson($this->api('/credentials'))->assertStatus(204);
        $this->assertNotNull($this->liveRow($a->id), "B's DELETE leaves A's keys alone");

        $this->actingAs($b, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => 'client-id-of-b-0001',
            'secret'      => 'secret-of-b-0001',
        ])->assertOk()->assertJson(['client_id_last4' => '0001']);

        $this->assertSame(self::SENTINEL_SECRET, $this->liveRow($a->id)->secret, "B's PUT does not touch A's row");
        $this->assertSame('secret-of-b-0001', $this->liveRow($b->id)->secret);
    }

    /**
     * T081 regression (reconciliation defect D5): removing the keys (FR-030)
     * must not leave the encrypted secret and client id at rest in a
     * soft-deleted row, as an access token is not left either
     * (data-model.md PlaidItemSecret: force delete).
     */
    #[Test]
    public function delete_leaves_no_key_material_at_rest(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);

        $this->actingAs($user, 'api')->deleteJson($this->api('/credentials'))->assertStatus(204);

        $this->assertSame(0, DB::table('plaid_credentials')->where('user_id', $user->id)->count(), 'no row, live or soft-deleted, still holds the keys');
    }

    /**
     * T081 regression (D5): one live key set per user. A unique
     * (user_id, deleted_at) index never enforced that (NULLs are distinct in
     * a unique index on MariaDB and SQLite), so two first saves racing (a
     * double-clicked Save) stored two live rows, and DELETE removed only one
     * of them. Here the second save arrives while the first is being written;
     * both succeed and exactly one row remains, holding the later keys.
     */
    #[Test]
    public function two_first_saves_racing_leave_exactly_one_key_set(): void
    {
        $user = $this->makeUser();
        $nested = null;
        PlaidCredential::creating(function () use (&$nested, $user) {
            if ($nested !== null) {
                return;
            }
            $nested = false;
            $nested = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
                'environment' => 'sandbox',
                'client_id'   => 'client-id-second-save-0001',
                'secret'      => 'second-save-secret',
            ]);
        });

        $first = $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => self::SENTINEL_SECRET,
        ]);

        $this->assertNotNull($nested, 'premise: the second save ran during the first');
        $nested->assertOk();
        $first->assertOk();
        $this->assertSame(1, DB::table('plaid_credentials')->where('user_id', $user->id)->count(), 'one key set per user');

        $this->actingAs($user, 'api')->deleteJson($this->api('/credentials'))->assertStatus(204);
        $this->getJson($this->api('/credentials'))->assertOk()->assertExactJson(['configured' => false]);
    }

    #[Test]
    public function delete_returns_204_and_the_keys_are_gone(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);

        $this->actingAs($user, 'api')->deleteJson($this->api('/credentials'))->assertStatus(204);

        $this->assertNull($this->liveRow($user->id), 'no live row remains');
        $this->getJson($this->api('/credentials'))->assertOk()->assertExactJson(['configured' => false]);

        // Keys can be entered again afterwards (the row was force-deleted, D5).
        $this->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => self::SENTINEL_SECRET,
        ])->assertOk()->assertJson(['configured' => true]);
    }

    #[Test]
    public function unauthenticated_requests_are_401(): void
    {
        $this->getJson($this->api('/credentials'))->assertStatus(401);
        $this->putJson($this->api('/credentials'), [
            'environment' => 'sandbox',
            'client_id'   => self::SENTINEL_CLIENT_ID,
            'secret'      => self::SENTINEL_SECRET,
        ])->assertStatus(401);
        $this->deleteJson($this->api('/credentials'))->assertStatus(401);
        $this->assertSame(0, PlaidCredential::withTrashed()->count());
    }
}
