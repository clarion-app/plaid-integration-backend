<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LegacyRows;
use Tests\Support\PlaidStandInServer;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * Keys, access tokens and sync states stored on Laravel 11, under the ids
 * and ciphertexts that line made, sit beside ones made now and are read and
 * acted on the same way: each link's download is made with its owner's keys
 * and its own access token, from its own cursor, and advances its own state.
 */
class MixedIdReadTest extends TestCase
{
    use LegacyRows;

    private const NEW_CLIENT_ID = self::SENTINEL_CLIENT_ID.'-new';
    private const NEW_SECRET = self::SENTINEL_SECRET.'-new';
    private const NEW_ACCESS_TOKEN = self::SENTINEL_ACCESS_TOKEN.'-new';

    private PlaidStandInServer $server;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function rows_stored_on_laravel_11_are_read_and_acted_on_like_rows_made_now(): void
    {
        $this->insertLegacyRows();
        foreach (['a', 'b'] as $key) {
            $this->assertSame(1, DB::table('plaid_item_sync_states')->where('id', $this->legacyLink($key)['sync_state_id'])->count(), "premise: link {$key}'s state is stored under its Laravel 11 id");
        }

        $new = $this->newLinkThroughTheApi();
        $this->assertNotSame($new['secret_id'], $this->legacyLink('a')['secret_id']);
        $this->assertSame(3, DB::table('plaid_item_secrets')->count(), 'premise: three links, each with its own token');
        $this->assertSame(2, DB::table('plaid_credentials')->count(), 'premise: two owners, each with their own keys');

        Carbon::setTestNow(UpgradeFixtures::captureInstant()->addHours(2));

        $owner = $this->legacyIds()['owner'];
        $links = [
            'legacy a' => ['key' => 'a', 'id' => $this->legacyLink('a')['id'], 'client_id' => $owner['client_id'], 'secret' => $owner['secret'], 'access_token' => $this->legacyLink('a')['access_token'], 'cursor' => $this->legacyLink('a')['cursor'], 'account' => $this->legacyLink('a')['plaid_account_id']],
            'legacy b' => ['key' => 'b', 'id' => $this->legacyLink('b')['id'], 'client_id' => $owner['client_id'], 'secret' => $owner['secret'], 'access_token' => $this->legacyLink('b')['access_token'], 'cursor' => $this->legacyLink('b')['cursor'], 'account' => $this->legacyLink('b')['plaid_account_id']],
            'new'      => ['key' => 'new', 'id' => $new['id'], 'client_id' => self::NEW_CLIENT_ID, 'secret' => self::NEW_SECRET, 'access_token' => self::NEW_ACCESS_TOKEN, 'cursor' => 'cursor-mixed-new-0', 'account' => 'acc-mixed-new'],
        ];

        $outcomes = [];
        foreach ($links as $name => $link) {
            $outcomes[$name] = $this->downloadOnce($link);
        }

        $this->assertSame($outcomes['new'], $outcomes['legacy a'], 'link a, stored on Laravel 11, is downloaded like the link made now');
        $this->assertSame($outcomes['new'], $outcomes['legacy b'], 'link b, stored on Laravel 11, is downloaded like the link made now');
        $this->assertSame([
            'client_id_sent'        => true,
            'secret_sent'           => true,
            'access_token_sent'     => true,
            'cursor_sent'           => true,
            'status'                => PlaidItemSyncState::STATUS_ACTIVE,
            'cursor_advanced'       => true,
            'last_success_is_now'   => true,
            'transactions_stored'   => 1,
            'failed_jobs'           => 0,
        ], $outcomes['new']);
    }

    /**
     * One ordinary download of $link through the queue, scripted with a
     * transaction and a next cursor of its own, and what it did compared
     * with what that link should have used.
     *
     * @param array{key: string, id: string, client_id: string, secret: string, access_token: string, cursor: string, account: string} $link
     * @return array<string, mixed>
     */
    private function downloadOnce(array $link): array
    {
        $key = $link['key'];
        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json'] + PlaidResponses::syncPage(
            added: [PlaidResponses::transaction('tx-mixed-'.$key, $link['account'])],
            nextCursor: 'cursor-mixed-'.$key.'-1',
        ));
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json'] + PlaidResponses::accountsGet(
            [PlaidResponses::account($link['account'])],
            'item-mixed-'.$key,
        ));
        $seen = count($this->server->requests());

        $this->assertSame(SyncDispatcher::QUEUED, app(SyncDispatcher::class)->request($link['id']), "premise: link {$key}'s download is queued");
        $this->workQueueOnce();
        $this->assertSame(0, DB::table('jobs')->count(), "link {$key}'s download left nothing queued");

        $syncCalls = array_values(array_filter(
            array_slice($this->server->requests(), $seen),
            fn (array $request) => $request['path'] === '/transactions/sync',
        ));
        $this->assertCount(1, $syncCalls, "link {$key}'s download asked Plaid for one page");
        $body = $syncCalls[0]['body'];

        $state = DB::table('plaid_item_sync_states')->where('plaid_item_id', $link['id'])->sole();
        $accountId = (string) DB::table('plaid_accounts')->where('plaid_item_id', $link['id'])->value('id');

        return [
            'client_id_sent'        => ($body['client_id'] ?? null) === $link['client_id'],
            'secret_sent'           => ($body['secret'] ?? null) === $link['secret'],
            'access_token_sent'     => ($body['access_token'] ?? null) === $link['access_token'],
            'cursor_sent'           => ($body['cursor'] ?? null) === $link['cursor'],
            'status'                => $state->status,
            'cursor_advanced'       => $state->cursor === 'cursor-mixed-'.$key.'-1',
            'last_success_is_now'   => $state->last_success_at === Carbon::now()->toDateTimeString(),
            'transactions_stored'   => DB::table('plaid_transactions')->where('plaid_account_id', $accountId)->where('plaid_transaction_id', 'tx-mixed-'.$key)->count(),
            'failed_jobs'           => DB::table('failed_jobs')->count(),
        ];
    }

    /**
     * A second owner's keys, link and first download, made now through the
     * API. Its state ends at cursor-mixed-new-0.
     *
     * @return array{id: string, secret_id: string}
     */
    private function newLinkThroughTheApi(): array
    {
        $user = $this->makeUser();
        $this->actingAs($user, 'api')->putJson($this->api('/credentials'), [
            'environment'  => 'sandbox',
            'client_id'    => self::NEW_CLIENT_ID,
            'secret'       => self::NEW_SECRET,
            'redirect_uri' => null,
        ])->assertOk();

        $this->server->scriptFor('/item/public_token/exchange', ['mode' => 'ok_json'] + PlaidResponses::publicTokenExchange(self::NEW_ACCESS_TOKEN, 'item-mixed-new'));
        $response = $this->actingAs($user, 'api')->postJson($this->api('/items'), [
            'public_token' => 'public-sandbox-mixed-new',
            'institution'  => ['id' => 'ins_mixed_new', 'name' => 'Mixed New Bank'],
            'accounts'     => [['id' => 'acc-mixed-new', 'mask' => '3303', 'type' => 'depository', 'subtype' => 'checking']],
        ]);
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json'] + PlaidResponses::syncPage(nextCursor: 'cursor-mixed-new-0'));
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json'] + PlaidResponses::accountsGet(
            [PlaidResponses::account('acc-mixed-new', mask: '3303')],
            'item-mixed-new',
            'ins_mixed_new',
        ));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('cursor-mixed-new-0', DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->value('cursor'));

        return [
            'id'        => $itemId,
            'secret_id' => (string) DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->value('id'),
        ];
    }
}
