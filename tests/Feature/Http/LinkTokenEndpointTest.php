<?php

namespace Tests\Feature\Http;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * T028 — POST /link-token for a new link (contracts/api.md §POST /link-token;
 * FR-001, FR-006, FR-007). The real PlaidClient builds the request; only the
 * HTTP answer is scripted. The unreachable case uses the real Guzzle client
 * against a closed port (CLAUDE.md: external error text from the real path).
 */
class LinkTokenEndpointTest extends TestCase
{
    #[Test]
    public function without_keys_it_is_409_credentials_missing_and_plaid_is_not_called(): void
    {
        $user = $this->makeUser();
        $plaid = $this->scriptPlaid();

        $this->actingAs($user, 'api')->postJson($this->api('/link-token'), [])
            ->assertStatus(409)
            ->assertExactJson(['error' => 'credentials_missing']);

        $this->assertSame(0, $plaid->requestCount());
    }

    #[Test]
    public function with_keys_it_returns_the_link_token_and_expiration_only(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $this->scriptPlaid([PlaidResponses::linkTokenCreate('link-sandbox-fixture-0042', '2026-12-04T14:00:00Z')]);

        $response = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), []);

        $response->assertOk()->assertExactJson([
            'link_token' => 'link-sandbox-fixture-0042',
            'expiration' => '2026-12-04T14:00:00Z',
        ]);
        $this->assertStringNotContainsString(self::SENTINEL_SECRET, $response->getContent());
        $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $response->getContent());
    }

    #[Test]
    public function the_request_to_plaid_is_a_new_link_token_for_the_calling_user(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->sentinelCredentials($a);
        $this->sentinelCredentials($b);
        $plaid = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->actingAs($b, 'api')->postJson($this->api('/link-token'), [])->assertOk();

        $this->assertSame(['/link/token/create'], $plaid->paths());
        $request = $plaid->lastRequest();
        $this->assertSame('sandbox.plaid.com', $request['host']);
        $body = $request['body'];
        $this->assertSame(['client_user_id' => $b->id], $body['user'], 'client_user_id is the calling user');
        $this->assertSame(['transactions'], $body['products']);
        $this->assertSame(['days_requested' => 730], $body['transactions']);
        $this->assertSame(['US'], $body['country_codes']);
        $this->assertSame('en', $body['language']);
        $this->assertSame('Clarion', $body['client_name']);
        $this->assertArrayNotHasKey('redirect_uri', $body, 'no redirect_uri when none is stored');
        $this->assertArrayNotHasKey('access_token', $body, 'a new link has no access token');
        $this->assertSame(self::SENTINEL_CLIENT_ID, $body['client_id']);
        $this->assertSame(self::SENTINEL_SECRET, $body['secret']);
        $plaid->assertNoSecretInRequestsExcept([self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID], ['client_id', 'secret']);
    }

    #[Test]
    public function a_stored_redirect_uri_is_sent(): void
    {
        $user = $this->makeUser();
        $redirect = 'https://clarion.local/clarion-app/plaid-integration/oauth-return';
        $this->sentinelCredentials($user, 'sandbox', $redirect);
        $plaid = $this->scriptPlaid([PlaidResponses::linkTokenCreate()]);

        $this->actingAs($user, 'api')->postJson($this->api('/link-token'), [])->assertOk();

        $this->assertSame($redirect, $plaid->lastRequest()['body']['redirect_uri']);
    }

    #[Test]
    public function plaid_unreachable_is_502_plaid_unavailable_with_a_fixed_message_and_no_secret(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        PlaidStandInServer::bindRefused($this->app);

        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $response = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), []);

        $response->assertStatus(502)->assertJson(['error' => 'plaid_unavailable']);
        $this->assertEqualsCanonicalizing(['error', 'message'], array_keys($response->json()));
        $message = $response->json('message');
        $this->assertIsString($message);
        $this->assertNotSame('', trim($message));
        $this->assertLessThanOrEqual(255, mb_strlen($message));
        $this->assertStringNotContainsString('127.0.0.1', $message, 'the message is plain language, not transport text');
        $this->assertStringNotContainsStringIgnoringCase('curl', $message, 'the message is plain language, not transport text');

        foreach (['response' => $response->getContent(), 'log' => implode("\n", $logged)] as $where => $text) {
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, $text, "{$where} leaks the secret");
            $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $text, "{$where} leaks the client id");
        }
    }

    #[Test]
    public function a_plaid_server_error_gives_the_same_fixed_message(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);

        PlaidStandInServer::bindRefused($this->app);
        $refused = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), [])->assertStatus(502);

        $server = $this->startPlaidStandIn();
        $server->script(['mode' => 'html_502']);
        $server->bind($this->app);
        $html = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), [])->assertStatus(502);

        $this->assertCount(1, $server->requests(), 'the real client reached the stand-in');
        $this->assertSame($refused->json(), $html->json(), 'the message is fixed, not built from what Plaid or the transport said');
        $this->assertStringNotContainsString(self::SENTINEL_SECRET, $html->getContent(), 'the stand-in echoed the secret in its 502 body; it must not reach the response');
    }

    #[Test]
    public function unauthenticated_is_401(): void
    {
        $this->postJson($this->api('/link-token'), [])->assertStatus(401);
    }
}
