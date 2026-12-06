<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\PlaidIntegration\Events\PlaidAccountChanged;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsOnDemand;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Feature\Concerns\ReadsRealtimeBalance;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T066 (G11, FR-024, SC-006): the sentinel secret, access token and
 * client id appear in none of the two routes' answers (202, 200, 409), none of
 * the broadcasts, none of the new rows and none of what the assistant reads
 * through links.list and links.show. The stand-in echoes the request's own
 * secret and access token inside its error text, so anything that kept Plaid's
 * text would leak them.
 */
class OnDemandSecretsTest extends TestCase
{
    use FailsOnDemand, FetchesFromBank, LinksInstitutions, ReadsRealtimeBalance;

    private const KEYS = [self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID];

    #[Test]
    public function no_secret_reaches_an_answer_a_broadcast_a_row_the_bridge_a_log_or_the_assistant_on_success_refusal_or_failure(): void
    {
        $this->setUpFailureLink();
        $this->observeEverything();
        $bodies = [];
        $remember = function (\Illuminate\Testing\TestResponse $response) use (&$bodies) {
            $bodies[] = (string) $response->getContent();

            return $response;
        };

        // A fetch accepted, a double click refused, a reading ended and its double click refused.
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $remember($this->postFetch())->assertStatus(202);
        $remember($this->postFetch())->assertStatus(409);
        $this->scriptReading('acc-2', 400.5, 599.5);
        $remember($this->postBalance('acc-2'))->assertStatus(202);
        $remember($this->postBalance('acc-2'))->assertStatus(409);
        $this->travel(5)->seconds();
        $this->runReadingJob();
        $this->assertSame('realtime', $this->sourceOf('acc-2'), 'premise: the reading was stored');
        $remember($this->postBalance('acc-2'))->assertStatus(409);

        // Both billed requests carried the keys only where Plaid requires them (R6).
        $this->plaid->assertNoSecretInRequestsExcept(self::KEYS);
        foreach (self::BILLED_PATHS as $path) {
            $bodies_ = $this->plaid->bodiesFor($path);
            $this->assertCount(1, $bodies_, "premise: one {$path} request");
            $this->assertSame(self::SENTINEL_CLIENT_ID, $bodies_[0]['client_id'] ?? null, 'the keys went where Plaid requires them');
            $this->assertSame(self::SENTINEL_SECRET, $bodies_[0]['secret'] ?? null);
        }

        // Then each action fails, for real, with an answer that echoes the secret and token in its own text.
        $this->travel(31)->minutes();
        $this->server = $this->startPlaidStandIn();
        $this->server->script(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCT_NOT_ENABLED']);
        $this->server->bind($this->app);
        $remember($this->postFetch())->assertStatus(200);
        $this->assertStandInAnswerCarriedTheText(['behaviour' => ['mode' => 'plaid_error']]);
        $memo = $this->memoRow('fetch');
        $this->assertNotNull($memo, 'premise: the not-available answer left a memo row, which is a new row to search');
        $remember($this->postFetch())->assertStatus(409);

        $this->server->script(['mode' => 'html_502']);
        $remember($this->postBalance('acc-2'))->assertStatus(202);
        $this->travel(5)->seconds();
        $this->runReadingJob();
        $this->assertSame('failed', $this->readingRow('acc-2')->outcome, 'premise: the reading failed');

        // Broadcasts and the bridge: payloads exist, and none carries a key or Plaid's text.
        $statuses = $this->recorder->payloadsFor(PlaidItemStatusChanged::class);
        $accounts = $this->recorder->payloadsFor(PlaidAccountChanged::class);
        $this->assertNotSame([], $statuses, 'premise: link broadcasts were sent');
        $this->assertNotSame([], $accounts, 'premise: account broadcasts were sent');
        foreach ([...$statuses, ...$accounts] as $i => $payload) {
            $this->assertNothingForbidden(["broadcast {$i}" => (string) json_encode($payload)]);
        }
        $this->assertNotSame('', $this->bridge->allPayloadText(), 'premise: the reading was bridged to peers');

        // Every new row, every response, the assistant's reads (links.list, links.show), the bridge and the log.
        $surfaces = $this->surfaces($bodies);
        foreach (['plaid_bank_fetches', 'plaid_balance_reads', 'plaid_action_memos'] as $table) {
            $this->assertNotSame('[]', $surfaces["table {$table}"], "premise: {$table} has rows");
        }
        $this->assertNothingForbidden($surfaces);
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function the_list_and_the_single_link_load_no_secret_row(): void
    {
        $this->setUpFailureLink();
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $this->postFetch()->assertStatus(202);
        $this->readBalance('acc-2', 400.5, 599.5);
        $this->assertSame(1, $this->secretCount(), 'premise: the link has its secret row');

        $retrieved = 0;
        Event::listen('eloquent.retrieved: '.PlaidItemSecret::class, function () use (&$retrieved) {
            $retrieved++;
        });
        $list = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk();
        $show = $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk();

        $this->assertSame(0, $retrieved, 'ItemController loads only withExists(\'secret\'), never the secret row');
        $this->assertTrue($list->json('data.0.bank_fetch.state') === 'in_progress' || $list->json('data.0.bank_fetch.state') === 'ended', 'premise: the on-demand objects are listed');
        $this->assertNotNull($show->json('data.bank_fetch'));
        $this->assertSame(1, DB::table('plaid_item_secrets')->count());
        $this->assertNothingForbidden(['list' => $list->getContent(), 'show' => $show->getContent()]);
    }
}
