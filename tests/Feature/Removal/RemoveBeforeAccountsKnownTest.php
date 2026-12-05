<?php

namespace Tests\Feature\Removal;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * T081 regression (reconciliation defect D1): transactions stored before the
 * link's accounts are known.
 *
 * Account rows come only from /accounts/get, called after the whole sync loop
 * (research R5). A first download whose pages committed but whose
 * /accounts/get never succeeded (Plaid failed it, or a removal committed
 * between pages) leaves transactions whose account row does not exist yet.
 * Removal reached them only through the link's accounts, so "delete them"
 * left them listed in GET /transactions for good (FR-024, FR-025, US5 AS3),
 * and "keep" left them unmarked (FR-026).
 *
 * Built from real state: POST /items, the queued first download on a real
 * worker with /accounts/get failing, DELETE through the real route, and the
 * queued RemovePlaidItemJob.
 */
class RemoveBeforeAccountsKnownTest extends TestCase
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

        $response = $this->postItem($this->user, $this->plaid);
        $response->assertStatus(201);
        $this->itemId = (string) $response->json('data.id');

        // The first download: its one page commits, then /accounts/get fails
        // (a transient Plaid error), so no account row is ever written.
        $this->plaid->route('/transactions/sync', PlaidResponses::syncPage(
            added: [
                PlaidResponses::transaction('tx-1', 'acc-1'),
                PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund'),
            ],
            nextCursor: 'cursor-1',
            updateStatus: 'INITIAL_UPDATE_COMPLETE',
        ));
        $this->plaid->route('/accounts/get', PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', status: 500));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame(2, PlaidTransaction::count(), 'premise: the page committed');
        $this->assertCount(2, $this->transactions(), 'premise: the transactions are listed');

        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->travel(1)->minutes();
    }

    private function transactions(): array
    {
        return $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->json('data');
    }

    private function removeAndRun(string $keepData): void
    {
        $this->actingAs($this->user, 'api')
            ->deleteJson($this->api('/items/'.$this->itemId.'?keep_data='.$keepData))
            ->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function deleting_the_data_removes_transactions_stored_before_the_accounts_were_known(): void
    {
        $this->removeAndRun('false');

        $response = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk();
        $this->assertSame([], $response->json('data'), 'a link removed with "delete them" leaves no transaction listed (US5 AS3)');
        $this->assertSame(0, $response->json('meta.total'));
        $this->assertSame(0, PlaidTransaction::count(), 'every transaction of the link is soft-deleted');
    }

    #[Test]
    public function keeping_the_data_marks_transactions_stored_before_the_accounts_were_known(): void
    {
        $this->removeAndRun('true');

        $rows = $this->transactions();
        $this->assertCount(2, $rows, 'kept data stays listed (FR-018)');
        foreach ($rows as $row) {
            $this->assertTrue($row['account_disconnected'], $row['id'].': kept data of a removed link is marked disconnected (FR-026)');
        }
    }
}
