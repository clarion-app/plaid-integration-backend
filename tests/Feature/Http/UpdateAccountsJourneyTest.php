<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T067 — changing which accounts a link shares (FR-034, research R11;
 * contracts/api.md §POST /link-token mode "accounts", §POST
 * /items/{id}/repaired). A journey from real earlier state: link two
 * accounts and download through the real endpoints and the queued job, get
 * an account-selection link token, report success with /repaired, and let the
 * requested download run on a real worker.
 */
class UpdateAccountsJourneyTest extends TestCase
{
    use LinksInstitutions;

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();

        $this->itemId = $this->linkAndSync($this->user, $this->plaid, [
            PlaidResponses::transaction('tx-1', 'acc-1', name: 'Checking Purchase'),
            PlaidResponses::transaction('tx-2', 'acc-2', name: 'Savings Transfer', amount: -100.0),
        ], $this->twoAccounts(), $this->linkRequestBody(accounts: [
            ['id' => 'acc-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking'],
            ['id' => 'acc-2', 'mask' => '1111', 'type' => 'depository', 'subtype' => 'savings'],
        ]));
        $this->assertSame('active', $this->state()->status, 'premise');
    }

    private function twoAccounts(): array
    {
        return [
            PlaidResponses::account('acc-1', 'Fixture Checking', '0000'),
            PlaidResponses::account('acc-2', 'Fixture Savings', '1111', subtype: 'savings'),
        ];
    }

    private function state(?string $itemId = null): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $itemId ?? $this->itemId)->sole();
    }

    private function accountsToken(?string $itemId = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId ?? $this->itemId, 'mode' => 'accounts']);
    }

    private function repaired(?string $itemId = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user, 'api')
            ->postJson($this->api('/items/'.($itemId ?? $this->itemId).'/repaired'), ['mode' => 'accounts']);
    }

    #[Test]
    public function sharing_a_new_account_and_unsharing_one_updates_the_link(): void
    {
        // The account-selection token.
        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate('link-sandbox-fixture-accounts'));
        $this->accountsToken()->assertOk()->assertJson(['link_token' => 'link-sandbox-fixture-accounts']);
        $body = $this->plaid->bodiesFor('/link/token/create')[0];
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $body['access_token'] ?? null, 'update mode carries the access token');
        $this->assertArrayNotHasKey('products', $body, 'update mode sends no products');
        $this->assertSame(['account_selection_enabled' => true], $body['update'] ?? null, 'account selection is enabled (R11)');

        // Link succeeds; the client reports it.
        $this->travel(1)->minutes();
        $response = $this->repaired();
        $response->assertOk();
        $this->assertSame($this->itemId, $response->json('data.id'));
        $this->assertSame('active', $response->json('data.status'));
        $this->assertTrue($response->json('data.syncing'), 'a download is requested');
        $this->assertSame(1, DB::table('jobs')->count(), 'exactly one download is queued');
        $this->assertSame(Carbon::now()->toDateTimeString(), $this->state()->sync_requested_at?->toDateTimeString(),
            'requested through SyncDispatcher, which stamps the request');

        // A second report while that download is queued requests nothing more.
        $this->repaired()->assertOk();
        $this->assertSame(1, DB::table('jobs')->count(), 'still one download (SyncDispatcher already_syncing)');

        // The download: Plaid now shares acc-1 and the new acc-3, not acc-2.
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-3', 'acc-3', name: 'Brokerage Fee', amount: 2.5)], nextCursor: 'cursor-accounts-2'),
        ], [
            PlaidResponses::account('acc-1', 'Fixture Checking', '0000'),
            PlaidResponses::account('acc-3', 'Fixture Brokerage', '3333', 'investment', 'brokerage'),
        ]);

        $acc3 = PlaidAccount::where('plaid_account_id', 'acc-3')->sole();
        $this->assertSame(DeterministicId::account($this->user->id, 'acc-3'), $acc3->id);
        $this->assertSame($this->itemId, $acc3->plaid_item_id);
        $this->assertNull($acc3->closed_at);
        $tx3 = PlaidTransaction::where('plaid_transaction_id', 'tx-3')->sole();
        $this->assertSame($acc3->id, $tx3->plaid_account_id, 'the new account\'s transactions are stored');

        $acc2 = PlaidAccount::where('plaid_account_id', 'acc-2')->sole();
        $this->assertNotNull($acc2->closed_at, 'the unshared account is marked no longer updated');
        $this->assertSame(1, PlaidTransaction::where('plaid_account_id', $acc2->id)->count(), 'and keeps its history');

        $item = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data.0');
        $accounts = collect($item['accounts'])->keyBy('name');
        $this->assertFalse($accounts['Fixture Checking']['closed']);
        $this->assertTrue($accounts['Fixture Savings']['closed']);
        $this->assertFalse($accounts['Fixture Brokerage']['closed']);

        $listed = collect($this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data'))
            ->pluck('name')->sort()->values()->all();
        $this->assertSame(['Brokerage Fee', 'Checking Purchase', 'Savings Transfer'], $listed,
            'the unshared account\'s history stays listed');
        $this->assertSame('active', $this->state()->status);
    }

    #[Test]
    public function a_failed_link_may_update_its_accounts(): void
    {
        $this->requestSync($this->itemId);
        $this->plaid->route('/transactions/sync', PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame('failed', $this->state()->status, 'premise');

        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate());
        $this->accountsToken()->assertOk();

        $this->travel(1)->minutes();
        $this->repaired()->assertOk();
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public static function notUpdatable(): array
    {
        return [
            'syncing_history' => ['syncing_history'],
            'needs_attention' => ['needs_attention'],
            'keys_changed'    => ['keys_changed'],
            'removing'        => ['removing'],
            'disconnected'    => ['disconnected'],
        ];
    }

    #[DataProvider('notUpdatable')]
    #[Test]
    public function accounts_mode_on_a_link_that_is_not_active_or_failed_is_409(string $case): void
    {
        $itemId = $this->bringTo($case);
        $before = $this->state($itemId)->getAttributes();
        $plaidCalls = $this->plaid->requestCount();
        $jobs = DB::table('jobs')->count();
        $this->travel(1)->minutes();

        $this->accountsToken($itemId)->assertStatus(409);
        $this->assertSame($plaidCalls, $this->plaid->requestCount(), 'no account-selection token is requested from Plaid');

        $this->repaired($itemId)->assertStatus(409);
        $this->assertSame($before, $this->state($itemId)->getAttributes(), 'repaired writes nothing');
        $this->assertSame($jobs, DB::table('jobs')->count(), 'and requests nothing');
    }

    /** Put a link into $case by the real path where one exists. Returns its id. */
    private function bringTo(string $case): string
    {
        switch ($case) {
            case 'syncing_history':
                // A second institution, linked but not downloaded yet.
                $response = $this->postItem($this->user, $this->plaid,
                    $this->linkRequestBody('ins_fixture_9', 'Fresh Echidna Bank', [['id' => 'acc-9', 'mask' => '9999', 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-fixture-0009'),
                    'item-fixture-0009');
                $response->assertStatus(201);
                $id = (string) $response->json('data.id');
                $this->assertSame('syncing_history', $this->state($id)->status, 'premise');

                return $id;

            case 'needs_attention':
                $this->requestSync($this->itemId);
                $this->plaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'));
                $this->workQueueOnce();
                $this->assertNoFailedJobs();
                $this->assertSame('needs_attention', $this->state()->status, 'premise: ITEM_LOGIN_REQUIRED');

                return $this->itemId;

            case 'keys_changed':
                $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
                    'environment'  => 'sandbox',
                    'client_id'    => self::SENTINEL_CLIENT_ID.'-OTHER',
                    'secret'       => '',
                    'redirect_uri' => null,
                ])->assertOk();

                return $this->itemId;

            default:
                // removing / disconnected: their writers arrive in Phase 7
                // (T078) and with the item-error transitions (T070).
                $this->state()->forceFill(['status' => $case])->save();

                return $this->itemId;
        }
    }

    #[Test]
    public function another_users_link_is_404(): void
    {
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $before = $this->state()->getAttributes();
        $plaidCalls = $this->plaid->requestCount();

        $this->accountsToken(null, $other)->assertStatus(404);
        $this->repaired(null, $other)->assertStatus(404);

        $this->assertSame($plaidCalls, $this->plaid->requestCount());
        $this->assertSame($before, $this->state()->getAttributes());
        $this->assertSame(0, DB::table('jobs')->count());
    }
}
