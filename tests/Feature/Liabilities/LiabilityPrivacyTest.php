<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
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
}
