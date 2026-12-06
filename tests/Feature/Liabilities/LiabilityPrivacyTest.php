<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidLiabilitiesChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Another user's liability detail is invisible (spec 144 G22, FR-025, SC-007
 * read side): another user's list never carries the owner's link, accounts,
 * liabilities or record; another user's link is a 404, never a 403, with the
 * same body as an unknown id; two users who each hold a card each see only
 * their own detail. The consent-mode cases come with the consent step. The
 * detail is written by the real `plaid:check-liabilities`; every read is a
 * route.
 */
class LiabilityPrivacyTest extends TestCase
{
    use ChecksLiabilities;

    private User $owner;
    private User $other;
    private ScriptedPlaidTransport $plaid;
    private string $ownerItem;
    private string $otherItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->sentinelCredentials($this->other);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->ownerItem = $this->linkCardLink($this->owner, $this->plaid, 'owner');
        $this->otherItem = $this->linkCardLink($this->other, $this->plaid, 'other');
        $this->recordConsent([$this->ownerItem, $this->otherItem]);

        $balances = ['owner' => 1111.11, 'other' => 2222.22];
        $this->answerLiabilitiesWith($this->plaid, function (array $body) use ($balances) {
            $key = $this->linkKeyOfToken((string) ($body['access_token'] ?? ''));

            return PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$key.'-card', ['last_statement_balance' => $balances[$key]])]);
        });
        $this->runLiabilityCheck();
        $this->assertCount(2, $this->liabilityRequests($this->plaid), 'premise: both links were asked');
    }

    #[Test]
    public function another_users_list_never_carries_the_owners_link_accounts_liabilities_or_record(): void
    {
        $response = $this->actingAs($this->other, 'api')->getJson($this->api('/items'))->assertOk();

        $this->assertSame([$this->otherItem], array_column($response->json('data'), 'id'));
        foreach ([$this->ownerItem, 'acc-owner-card', '1111.1100', $this->maskFor('owner-card'), $this->owner->id] as $word) {
            $this->assertStringNotContainsString($word, $response->getContent(), "the other user's answer never carries {$word}");
        }
        $this->assertStringContainsString('2222.2200', $response->getContent(), 'premise: their own detail is there');

        $this->actingAs($this->makeUser(), 'api')->getJson($this->api('/items'))->assertOk()->assertExactJson(['data' => []]);
    }

    #[Test]
    public function another_users_link_is_a_404_never_a_403_with_the_body_of_an_unknown_id(): void
    {
        $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$this->ownerItem))->assertOk();

        $foreign = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$this->otherItem));
        $unknown = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.Str::uuid()));

        $this->assertSame(404, $foreign->getStatusCode(), '404, never 403');
        $this->assertSame(404, $unknown->getStatusCode());
        $this->assertSame($unknown->getContent(), $foreign->getContent(), 'one body for both');
        foreach (['2222.2200', 'acc-other-card', 'liability'] as $word) {
            $this->assertStringNotContainsString($word, $foreign->getContent());
        }
    }

    #[Test]
    public function two_users_who_each_hold_a_card_each_see_only_their_own_liability(): void
    {
        foreach ([[$this->owner, $this->ownerItem, 'owner', '1111.1100', '2222.2200'], [$this->other, $this->otherItem, 'other', '2222.2200', '1111.1100']] as [$user, $itemId, $key, $mine, $theirs]) {
            $item = $this->listedItem($user, $itemId);
            $account = $this->accountOf($item, $user, 'acc-'.$key.'-card');

            $this->assertIsArray($account['liability'], "{$key}: the card has detail");
            $this->assertSame($mine, $account['liability']['last_statement_balance'], "{$key}: their own balance");
            $show = $this->actingAs($user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk();
            $this->assertStringNotContainsString($theirs, $show->getContent(), "{$key}: never the other user's balance");
            $this->assertSame($mine, $show->json('data.accounts.0.liability.last_statement_balance'));
        }
    }

    // ---- the consent modes (G22, FR-025) ---------------------------------

    /** The stand-in answers the two calls the consent step makes; the scripted transport is no longer bound. */
    private function standIn(): \Tests\Support\PlaidStandInServer
    {
        $server = $this->startPlaidStandIn();
        $server->bind($this->app);

        return $server;
    }

    private function tokenOk(string $token): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    private function consentStart(User $as, string $itemId): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as, 'api')->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities']);
    }

    private function consentFinish(User $as, string $itemId): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as, 'api')->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities']);
    }

    #[Test]
    public function another_users_consent_start_and_completion_are_404_never_403_with_no_plaid_call_and_no_step_row(): void
    {
        $this->predateLiabilities($this->ownerItem);
        $server = $this->standIn();
        $server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-owner'));
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['liabilities', 'transactions']]);
        $unknown = (string) Str::uuid();

        $answers = [
            'start, the owner\'s link' => $this->consentStart($this->other, $this->ownerItem),
            'start, an unknown id'     => $this->consentStart($this->other, $unknown),
            'finish, the owner\'s link' => $this->consentFinish($this->other, $this->ownerItem),
            'finish, an unknown id'    => $this->consentFinish($this->other, $unknown),
        ];

        foreach ($answers as $which => $response) {
            $this->assertSame(404, $response->getStatusCode(), "{$which}: 404, never 403");
            $this->assertStringNotContainsString($this->ownerItem, $response->getContent(), "{$which}: names nothing of the link");
        }
        $this->assertSame($answers['start, an unknown id']->json(), $answers['start, the owner\'s link']->json(), 'one body for the start');
        $this->assertSame([], $server->requests(), 'no Plaid call for any of them');
        $this->assertSame(0, DB::table('plaid_consent_steps')->count(), 'no step row was written');
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $this->ownerItem)->value('consented_products'), 'the owner\'s record is untouched');

        // The control: the owner is allowed, so the 404s above were about who asked, not about the link.
        $this->consentStart($this->owner, $this->ownerItem)->assertOk();
        $this->assertSame('started', DB::table('plaid_consent_steps')->where('plaid_item_id', $this->ownerItem)->value('state'));
        $this->assertCount(1, $server->requests(), 'premise: the owner\'s own start reached Plaid');
    }

    #[Test]
    public function the_owner_cannot_reach_another_users_link_through_either_consent_mode_either(): void
    {
        $this->predateLiabilities($this->otherItem);
        $server = $this->standIn();

        $this->consentStart($this->owner, $this->otherItem)->assertStatus(404);
        $this->consentFinish($this->owner, $this->otherItem)->assertStatus(404);

        $this->assertSame([], $server->requests());
        $this->assertSame(0, DB::table('plaid_consent_steps')->count());
    }

    #[Test]
    public function a_liability_announcement_goes_only_to_the_channel_of_the_user_whose_link_it_is(): void
    {
        // A day later both links are owed again; both are asked, each answer is announced.
        $this->travel(25)->hours();
        $recorder = $this->recordBroadcasts();

        $this->runLiabilityCheck();

        $this->assertCount(4, $this->liabilityRequests($this->plaid), 'premise: both links were asked again');
        $events = array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === PlaidLiabilitiesChanged::class));
        $this->assertCount(2, $events, 'one announcement per link');
        $byChannel = [];
        foreach ($events as $event) {
            $this->assertCount(1, $event['channels'], 'one channel each');
            $byChannel[$event['channels'][0]] = $event['payload'];
        }
        ksort($byChannel);
        $expected = [
            'private-User.'.$this->owner->id => ['item_id' => $this->ownerItem],
            'private-User.'.$this->other->id => ['item_id' => $this->otherItem],
        ];
        ksort($expected);
        $this->assertSame($expected, $byChannel, 'each link is announced to its own owner and to nobody else');
    }

    #[Test]
    public function a_consent_completion_announces_the_link_only_to_its_owner(): void
    {
        $this->predateLiabilities($this->ownerItem);
        $server = $this->standIn();
        $server->scriptFor('/link/token/create', $this->tokenOk('link-sandbox-owner'));
        $server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['liabilities', 'transactions']]);
        $this->consentStart($this->owner, $this->ownerItem)->assertOk();
        $recorder = $this->recordBroadcasts();

        $this->consentFinish($this->owner, $this->ownerItem)->assertOk();

        $this->assertSame('liabilities,transactions', DB::table('plaid_items')->where('id', $this->ownerItem)->value('consented_products'), 'premise: the consent was recorded');
        $events = array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === PlaidItemStatusChanged::class));
        $this->assertNotSame([], $events, 'the completion announces the link');
        foreach ($events as $event) {
            $this->assertSame(['private-User.'.$this->owner->id], $event['channels'], 'to the owner only');
            $this->assertSame($this->ownerItem, $event['payload']['id'] ?? null);
        }
        $this->assertStringNotContainsString($this->other->id, json_encode($recorder->broadcasts), 'nothing names the other user');
        $this->assertStringNotContainsString($this->otherItem, json_encode($recorder->broadcasts));
    }

    #[Test]
    public function another_users_keys_refusal_never_changes_the_owners_link_token_or_status(): void
    {
        $this->predateLiabilities($this->ownerItem);
        $before = $this->listedItem($this->owner, $this->ownerItem);
        $server = $this->standIn();
        // The other user's first token request is refused for the product and asked again without it; the owner's is fine.
        $server->scriptFor('/link/token/create',
            ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT'],
            $this->tokenOk('link-sandbox-other-second'),
            $this->tokenOk('link-sandbox-owner-first'),
            $this->tokenOk('link-sandbox-owner-consent'),
        );

        $this->actingAs($this->other, 'api')->postJson($this->api('/link-token'), [])->assertOk();
        $this->assertSame([$this->other->id], DB::table('plaid_product_refusals')->pluck('user_id')->all(), 'premise: only the other user\'s keys are remembered as refused');
        $this->assertSame($before, $this->listedItem($this->owner, $this->ownerItem), 'the owner\'s link reads as it did');
        $this->assertTrue($this->listedItem($this->owner, $this->ownerItem)['liabilities']['consent_offered'], 'and the action is still offered to the owner');

        $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), [])->assertOk()->assertJsonPath('link_token', 'link-sandbox-owner-first');
        $calls = array_values(array_filter($server->requests(), fn (array $r) => $r['path'] === '/link/token/create'));
        $this->assertCount(3, $calls, 'the owner\'s new-link token took one call, not a second one without the product');
        $this->assertArrayHasKey('optional_products', $calls[2]['body'], 'it still asked for the optional product');
        $this->assertSame(1, DB::table('plaid_product_refusals')->count(), 'and left no refusal of its own');

        $this->consentStart($this->owner, $this->ownerItem)->assertOk()->assertJsonPath('link_token', 'link-sandbox-owner-consent');
    }
}
