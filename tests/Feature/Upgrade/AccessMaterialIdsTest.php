<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * The ids of the access material (a user's Plaid keys and a link's access
 * token) never leave the node: no answer, no published payload and no log
 * message carries them, nor the values stored under them. No route takes one,
 * so a guessed id gains nothing.
 */
class AccessMaterialIdsTest extends TestCase
{
    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    private RecordingMultiChain $chain;

    private PlaidStandInServer $server;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = ['level' => $event->level, 'message' => (string) $event->message, 'context' => $event->context];
        });

        $this->chain = $this->enableRecordingBridge();
        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
        $this->owner = $this->makeUser();
    }

    #[Test]
    public function no_answer_payload_or_log_message_carries_the_access_material_or_its_ids(): void
    {
        $itemId = $this->linkThroughTheApi();
        $credential = DB::table('plaid_credentials')->where('user_id', $this->owner->id)->sole();
        $secret = DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->sole();

        $forbidden = [
            'the credential id'          => (string) $credential->id,
            'the item secret id'         => (string) $secret->id,
            'the stored client id'       => (string) $credential->client_id,
            'the stored secret'          => (string) $credential->secret,
            'the stored access token'    => (string) $secret->access_token,
            'the client id plaintext'    => self::SENTINEL_CLIENT_ID,
            'the secret plaintext'       => self::SENTINEL_SECRET,
            'the access token plaintext' => self::SENTINEL_ACCESS_TOKEN,
        ];

        $accountId = (string) DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->value('id');
        $answers = [];
        foreach (['/credentials', '/items', '/items/'.$itemId, '/transactions', '/recurring', '/investments', '/investments/transactions?account_id='.$accountId, '/statements'] as $path) {
            $response = $this->actingAs($this->owner, 'api')->getJson($this->api($path));
            $response->assertOk();
            $answers[$path] = (string) $response->getContent();
        }
        $this->assertStringContainsString($itemId, $answers['/items'], 'premise: the links list shows the link');
        $this->assertNotSame([], $this->chain->published, 'premise: the bridge published the link');

        $haystacks = [
            'GET answers'        => $answers,
            'published payloads' => $this->chain->allPayloadText(),
            'log messages'       => json_encode($this->logged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        ];
        foreach ($haystacks as $where => $haystack) {
            foreach ((array) $haystack as $source => $text) {
                foreach ($forbidden as $what => $value) {
                    $this->assertStringNotContainsString($value, (string) $text, "{$where} ({$source}) carry {$what}");
                }
            }
        }
    }

    #[Test]
    public function no_route_takes_a_credential_or_item_secret_id(): void
    {
        $itemId = $this->linkThroughTheApi();
        $credentialId = (string) DB::table('plaid_credentials')->where('user_id', $this->owner->id)->value('id');
        $secretId = (string) DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->value('id');

        $routes = array_values(array_filter(
            $this->app['router']->getRoutes()->getRoutes(),
            fn (Route $route) => str_starts_with($route->uri(), 'api/clarion-app/plaid-integration'),
        ));
        $this->assertGreaterThan(10, count($routes), 'premise: the package routes are registered');

        foreach ($routes as $route) {
            foreach ($route->signatureParameters() as $parameter) {
                $type = $parameter->getType();
                $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                $this->assertNotContains($name, [PlaidCredential::class, PlaidItemSecret::class], "{$route->uri()} binds {$name}");
            }
            foreach (explode('/', $route->uri()) as $segment) {
                $this->assertNotContains($segment, [$credentialId, $secretId], "{$route->uri()} names an access material id");
            }
        }

        // Guessing the ids as a link id finds nothing.
        foreach ([$credentialId, $secretId] as $guess) {
            $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$guess))->assertNotFound();
        }
    }

    #[Test]
    public function removing_the_keys_removes_only_the_signed_in_users_own_row(): void
    {
        $this->saveSentinelKeys();
        $ownId = (string) DB::table('plaid_credentials')->where('user_id', $this->owner->id)->value('id');

        $last = hexdec(substr($ownId, -1));
        $neighbourId = substr($ownId, 0, -1).dechex($last === 15 ? 14 : $last + 1);
        $other = $this->makeUser();
        $neighbour = new PlaidCredential();
        $neighbour->forceFill([
            'id'                => $neighbourId,
            'user_id'           => $other->id,
            'environment'       => 'sandbox',
            'client_id'         => self::SENTINEL_CLIENT_ID.'-other',
            'secret'            => self::SENTINEL_SECRET.'-other',
            'key_fingerprint'   => str_repeat('b', 64),
            'secret_updated_at' => now(),
        ])->save();
        $this->assertSame($neighbourId, (string) $neighbour->id, 'premise: the other user\'s row has the guessed id');

        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/credentials'))->assertNoContent();

        $this->assertSame(0, DB::table('plaid_credentials')->where('id', $ownId)->count(), 'the signed-in user\'s keys are removed');
        $this->assertSame(1, DB::table('plaid_credentials')->where('id', $neighbourId)->whereNull('deleted_at')->count(), 'the other user\'s keys are untouched');
    }

    private function saveSentinelKeys(): void
    {
        $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::SENTINEL_CLIENT_ID,
            'secret'       => self::SENTINEL_SECRET,
            'redirect_uri' => null,
        ])->assertOk();
    }

    /** Keys, a link and its first download, the way a user makes them. Returns the link's id. */
    private function linkThroughTheApi(): string
    {
        $this->saveSentinelKeys();

        $this->server->scriptFor('/item/public_token/exchange', ['mode' => 'ok_json'] + PlaidResponses::publicTokenExchange(self::SENTINEL_ACCESS_TOKEN, 'item-access-material'));
        $response = $this->actingAs($this->owner, 'api')->postJson($this->api('/items'), [
            'public_token' => 'public-sandbox-access-material',
            'institution'  => ['id' => 'ins_access_material', 'name' => 'Access Material Bank'],
            'accounts'     => [['id' => 'acc-access-material', 'mask' => '4242', 'type' => 'depository', 'subtype' => 'checking']],
        ]);
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json'] + PlaidResponses::syncPage(
            added: [PlaidResponses::transaction('tx-access-material', 'acc-access-material')],
            nextCursor: 'cursor-access-material',
        ));
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json'] + PlaidResponses::accountsGet(
            [PlaidResponses::account('acc-access-material', mask: '4242')],
            'item-access-material',
            'ins_access_material',
        ));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(1, DB::table('plaid_transactions')->count(), 'premise: the first download stored the transaction');

        return $itemId;
    }
}
