<?php

namespace Tests\Feature\OnDemand;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FetchesFromBank;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Spec 142 T026, fetch half: one billed call per link under repeated requests
 * and the refusals that never reach Plaid (G6, G7, FR-015/016, user story 1
 * scenarios 4 to 6, the edge case "still downloading its first history").
 * The balance half is added by T047.
 */
class DuplicateRequestTest extends TestCase
{
    use FetchesFromBank, LinksInstitutions;

    private const IN_PROGRESS_SENTENCE = 'A fetch from the bank is already under way for this link.';
    private const TOO_SOON_SENTENCE = 'A fetch from the bank was made recently.';
    private const OTHER_NODE_SENTENCE = 'Fetching from the bank is available on the node where this link was made.';
    private const HISTORY_SENTENCE = 'This link is still downloading its history. Fetching from the bank will be available when it finishes.';

    private function setUpLink(): void
    {
        $this->setUpFetchLink();
        $this->scriptQuietDownloads();
    }

    private function secondScreen(): User
    {
        return User::findOrFail($this->user->id);
    }

    private function state(): PlaidItemSyncState
    {
        return PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
    }

    private function assertRefused(\Illuminate\Testing\TestResponse $response, string $error): array
    {
        $response->assertStatus(409);
        $body = $response->json();
        $this->assertSame($error, $body['error'] ?? null, 'the refusal code');
        $this->assertArrayHasKey('message', $body, '409 always carries message');

        return $body;
    }

    /** Let the accepted fetch run all its checks and end. */
    private function endTheFetch(): void
    {
        $this->sweepMinutes(20);
        $this->assertSame('ended', $this->fetchRow()->state, 'premise: the fetch ended');
    }

    #[Test]
    public function a_double_click_is_answered_in_progress_without_a_second_call(): void
    {
        $this->setUpLink();
        $this->acceptFetch();
        $requestedAt = $this->fetchRow()->requested_at;

        $body = $this->assertRefused($this->postFetch(), 'in_progress');

        $this->assertSame(self::IN_PROGRESS_SENTENCE, $body['message']);
        $this->assertArrayHasKey('retry_at', $body);
        $this->assertNull($body['retry_at'], 'there is no time to ask again while one is under way');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
        $this->assertSame($requestedAt, $this->fetchRow()->requested_at, 'a refused request does not move requested_at');
    }

    #[Test]
    public function a_second_screen_of_the_same_owner_gets_the_same_answer(): void
    {
        $this->setUpLink();
        $this->acceptFetch();

        $body = $this->assertRefused($this->postFetch($this->secondScreen()), 'in_progress');

        $this->assertSame(self::IN_PROGRESS_SENTENCE, $body['message']);
        $this->assertArrayHasKey('retry_at', $body);
        $this->assertNull($body['retry_at']);
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    #[Test]
    public function after_the_fetch_ends_a_request_inside_thirty_minutes_is_too_soon_and_one_at_thirty_is_accepted(): void
    {
        $this->setUpLink();
        $this->acceptFetch();
        $requestedAt = Carbon::parse($this->fetchRow()->requested_at);
        $this->endTheFetch();

        $this->travelTo($requestedAt->copy()->addMinutes(25));
        $body = $this->assertRefused($this->postFetch(), 'too_soon');
        $this->assertSame(self::TOO_SOON_SENTENCE, $body['message']);
        $this->assertTrue(Carbon::parse($body['retry_at'])->equalTo($requestedAt->copy()->addMinutes(30)), 'retry_at = requested_at + 30 minutes');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'a refused request makes no call');
        $this->assertSame($requestedAt->toDateTimeString(), Carbon::parse($this->fetchRow()->requested_at)->toDateTimeString(), 'and does not move requested_at');

        $this->travelTo($requestedAt->copy()->addMinutes(30)->subSecond());
        $this->assertRefused($this->postFetch($this->secondScreen()), 'too_soon');

        $this->travelTo($requestedAt->copy()->addMinutes(30));
        $this->plaid->route('/transactions/refresh', PlaidResponses::transactionsRefresh());
        $this->postFetch()->assertStatus(202)->assertJsonPath('data.bank_fetch.state', 'in_progress');
        $this->assertSame(2, $this->callsTo('/transactions/refresh'));
        $this->assertSame($requestedAt->copy()->addMinutes(30)->toDateTimeString(), Carbon::parse($this->fetchRow()->requested_at)->toDateTimeString());
    }

    #[Test]
    public function a_failed_call_also_starts_the_interval(): void
    {
        $this->setUpLink();
        $this->plaid->route('/transactions/refresh', PlaidResponses::error('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING', status: 400));
        $first = $this->postFetch();
        $first->assertStatus(200)->assertJsonPath('data.bank_fetch.state', 'ended')->assertJsonPath('data.bank_fetch.outcome', 'failed');
        $requestedAt = Carbon::now();

        $this->travelTo($requestedAt->copy()->addMinutes(2));
        $body = $this->assertRefused($this->postFetch(), 'too_soon');
        $this->assertTrue(Carbon::parse($body['retry_at'])->equalTo($requestedAt->copy()->addMinutes(30)), 'a failed call counts: retry_at = requested_at + 30 minutes');
        $this->assertSame(1, $this->callsTo('/transactions/refresh'));
    }

    /** @return array<string, array{0: string}> */
    public static function linksThatCannotBeFetched(): array
    {
        return [
            'needs_attention' => ['needs_attention'],
            'removing'        => ['removing'],
            'disconnected'    => ['disconnected'],
            'keys_changed'    => ['keys_changed'],
        ];
    }

    #[DataProvider('linksThatCannotBeFetched')]
    #[Test]
    public function a_link_that_cannot_be_synced_is_refused_not_syncable_with_its_status_and_stored_message(string $kind): void
    {
        $this->setUpLink();
        $stored = 'Your institution needs you to sign in again. Use Repair to reconnect this link.';
        match ($kind) {
            'needs_attention' => $this->state()->forceFill([
                'status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED', 'last_error_message' => $stored,
            ])->save(),
            'removing'     => $this->state()->forceFill(['status' => 'removing'])->save(),
            'disconnected' => $this->state()->forceFill(['status' => 'disconnected', 'last_error_message' => 'Plaid no longer accepts this link. Remove it and link the institution again.'])->save(),
            'keys_changed' => $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
                'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
            ])->assertOk(),
        };

        $body = $this->assertRefused($this->postFetch(), 'not_syncable');

        match ($kind) {
            'needs_attention' => [
                $this->assertSame('needs_attention', $body['status']),
                $this->assertSame('ITEM_LOGIN_REQUIRED', $body['attention_reason']),
                $this->assertSame($stored, $body['message']),
            ],
            'removing' => $this->assertSame('removing', $body['status']),
            'disconnected' => [
                $this->assertSame('disconnected', $body['status']),
                $this->assertSame('Plaid no longer accepts this link. Remove it and link the institution again.', $body['message']),
            ],
            'keys_changed' => [
                $this->assertSame('needs_attention', $body['status']),
                $this->assertSame(LinkAvailability::REASON_KEYS_CHANGED, $body['attention_reason']),
                $this->assertSame(LinkAvailability::KEYS_CHANGED_MESSAGE, $body['message']),
            ],
        };
        $this->assertSame(0, $this->callsTo('/transactions/refresh'));
        $this->assertNull($this->fetchRow()?->requested_at, 'a refused request does not move requested_at');
    }

    /** @return array<string, array{0: ?string}> */
    public static function historyStatuses(): array
    {
        return [
            'initial update only' => ['INITIAL_UPDATE_COMPLETE'],
            'not ready'           => ['NOT_READY'],
            'no status yet'       => [null],
        ];
    }

    #[DataProvider('historyStatuses')]
    #[Test]
    public function a_link_still_downloading_its_first_history_is_refused_whatever_its_status(?string $updateStatus): void
    {
        $this->setUpLink();
        foreach (['active', 'syncing_history', 'failed'] as $status) {
            $this->state()->forceFill(['status' => $status, 'update_status' => $updateStatus])->save();

            $body = $this->assertRefused($this->postFetch(), 'history_downloading');
            $this->assertSame(self::HISTORY_SENTENCE, $body['message'], "status {$status}");
        }
        $this->assertSame(0, $this->callsTo('/transactions/refresh'));
        $this->assertNull($this->fetchRow()?->requested_at);
    }

    #[Test]
    public function a_node_without_the_links_secret_refuses_other_node(): void
    {
        $this->setUpLink();
        PlaidItemSecret::where('plaid_item_id', $this->itemId)->forceDelete();

        $body = $this->assertRefused($this->postFetch(), 'other_node');

        $this->assertSame(self::OTHER_NODE_SENTENCE, $body['message']);
        $this->assertSame(0, $this->callsTo('/transactions/refresh'));
        $this->assertNull($this->fetchRow()?->requested_at);
    }

    #[Test]
    public function refusals_are_checked_in_the_apis_order_and_none_reaches_plaid_or_moves_requested_at(): void
    {
        $this->setUpLink();
        // Every refusal at once, then lifted one by one in the API's order.
        $this->state()->forceFill(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED',
            'last_error_message' => 'Sign in again.', 'update_status' => 'NOT_READY'])->save();
        PlaidItemSecret::where('plaid_item_id', $this->itemId)->forceDelete();

        $this->assertRefused($this->postFetch(), 'not_syncable');

        $this->state()->forceFill(['status' => 'active', 'attention_reason' => null, 'last_error_message' => null])->save();
        $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();
        $body = $this->assertRefused($this->postFetch(), 'not_syncable');
        $this->assertSame(LinkAvailability::REASON_KEYS_CHANGED, $body['attention_reason'], 'keys changed comes before other_node');

        $this->actingAs($this->user, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID, 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();
        $this->assertRefused($this->postFetch(), 'other_node');

        $secret = new PlaidItemSecret();
        $secret->plaid_item_id = $this->itemId;
        $secret->user_id = $this->user->id;
        $secret->access_token = self::SENTINEL_ACCESS_TOKEN;
        $secret->save();
        $this->assertRefused($this->postFetch(), 'history_downloading');

        $this->state()->forceFill(['update_status' => 'HISTORICAL_UPDATE_COMPLETE'])->save();
        $this->acceptFetch();
        $this->assertRefused($this->postFetch(), 'in_progress');

        $this->assertSame(1, $this->callsTo('/transactions/refresh'), 'only the accepted request reached /transactions/refresh');
    }

    #[Test]
    public function a_stale_attempt_records_nothing(): void
    {
        $this->setUpLink();
        // The first POST's call to Plaid is answered through a transport
        // callback that takes 31 minutes and, meanwhile, sends a second POST
        // through the HTTP kernel (its own call answered 200). The first call
        // is then answered 200 as well.
        $second = null;
        $secondRow = null;
        $this->plaid->route('/transactions/refresh',
            function () use (&$second, &$secondRow) {
                $this->travel(31)->minutes();
                $second = $this->postFetch();
                $secondRow = (array) $this->fetchRow();

                return PlaidResponses::transactionsRefresh();
            },
            PlaidResponses::transactionsRefresh(),
        );

        $first = $this->postFetch();

        $this->assertNotNull($second, 'premise: the nested request ran');
        $this->assertSame(202, $second->status(), 'premise: the newer attempt was accepted');
        $this->assertLessThan(500, $first->status(), 'the stale attempt answers without a server error');
        $this->assertSame(2, $this->callsTo('/transactions/refresh'), 'exactly two calls to /transactions/refresh');
        $row = (array) $this->fetchRow();
        $this->assertNotNull($secondRow['attempt_id']);
        foreach (['attempt_id', 'requested_at', 'accepted_at', 'state', 'checks_used', 'next_check_at'] as $column) {
            $this->assertSame($secondRow[$column], $row[$column], "the first record wrote nothing: {$column} is the second attempt's");
        }
        $this->assertSame('following_up', $row['state']);
        $this->assertSame(1, DB::table('plaid_bank_fetches')->count());
    }
}
