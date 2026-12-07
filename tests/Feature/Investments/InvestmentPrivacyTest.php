<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidInvestmentsChanged;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Another user's investment data is invisible (read side): another user's list never carries the owner's link,
 * accounts, holdings or record; another user's link or account is a 404,
 * never a 403 and never an empty list; two users holding one Plaid security
 * each have their own row and see only their own description of it. The data
 * is written by the real `plaid:check-investments`; every read is a route.
 */
class InvestmentPrivacyTest extends TestCase
{
    use ChecksInvestments;

    private User $owner;
    private User $other;
    private ScriptedPlaidTransport $plaid;
    private string $ownerItem;
    private string $otherItem;

    /** @var array<string, string> link key => the name its owner's data gives the shared security */
    private array $names = ['owner' => 'Owner Name Fund', 'other' => 'Other Name Fund'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->sentinelCredentials($this->other);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->ownerItem = $this->linkInvestmentsLink($this->owner, $this->plaid, 'owner');
        $this->otherItem = $this->linkInvestmentsLink($this->other, $this->plaid, 'other');
        $this->recordInvestmentConsent([$this->ownerItem, $this->otherItem]);

        $this->plaid->routeAlways(self::HOLDINGS_PATH, function ($request) {
            $key = $this->linkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $account = 'acc-'.$key.'-brokerage';
            $quantity = ['owner' => 1111.0, 'other' => 2222.0][$key];

            return PlaidResponses::investmentHoldings(
                [PlaidResponses::account($account, name: 'Fixture brokerage', mask: $this->maskFor($key.'-brokerage'), type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
                [PlaidResponses::investmentHolding($account, 'sec-shared', ['quantity' => $quantity, 'institution_price' => 1.0, 'institution_value' => $quantity, 'cost_basis' => $quantity])],
                [PlaidResponses::investmentSecurity('sec-shared', ['name' => $this->names[$key], 'ticker_symbol' => 'SHRD'])],
            );
        });
        $this->answerInvestmentEntries($this->plaid, fn () => []);
        $this->runInvestmentCheck();
        $this->assertCount(2, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: both links were asked');
    }

    #[Test]
    public function another_users_items_never_carry_the_owners_link_accounts_or_investments_block(): void
    {
        $response = $this->actingAs($this->other, 'api')->getJson($this->api('/items'))->assertOk();

        $this->assertSame([$this->otherItem], array_column($response->json('data'), 'id'));
        foreach ([$this->ownerItem, 'acc-owner-brokerage', 'Owner Name Fund', $this->maskFor('owner-brokerage'), $this->owner->id] as $word) {
            $this->assertStringNotContainsString($word, $response->getContent(), "the other user's answer never carries {$word}");
        }
        $this->assertSame('current', $response->json('data.0.investments.state'), 'premise: their own block is there');

        $this->actingAs($this->makeUser(), 'api')->getJson($this->api('/items'))->assertOk()->assertExactJson(['data' => []]);
    }

    #[Test]
    public function another_users_investments_list_holds_only_their_own_accounts_holdings_and_link(): void
    {
        foreach ([[$this->owner, $this->ownerItem, 'owner', '1111.0000000000', 'Owner Name Fund', 'Other Name Fund', '2222'], [$this->other, $this->otherItem, 'other', '2222.0000000000', 'Other Name Fund', 'Owner Name Fund', '1111']] as [$user, $itemId, $key, $quantity, $mine, $theirs, $theirNumber]) {
            $response = $this->actingAs($user, 'api')->getJson($this->api('/investments'))->assertOk();
            $json = $response->json();

            $this->assertCount(1, $json['data'], "{$key}: one account, their own");
            $this->assertSame($itemId, $json['data'][0]['item_id']);
            $this->assertSame([$itemId], array_column($json['links'], 'item_id'), "{$key}: one link, their own");
            $this->assertSame($quantity, $json['data'][0]['holdings'][0]['quantity'], "{$key}: their own quantity");
            $this->assertSame($mine, $json['data'][0]['holdings'][0]['security']['name'], "{$key}: their own description of the shared security");
            $this->assertStringNotContainsString($theirs, $response->getContent(), "{$key}: never the other user's description");
            $this->assertStringNotContainsString('acc-'.($key === 'owner' ? 'other' : 'owner'), $response->getContent());
            $this->assertStringNotContainsString($theirNumber.'.0000000000', $response->getContent(), "{$key}: never the other user's quantity");
        }

        $this->assertSame([], $this->listInvestments($this->makeUser(), allowEmpty: true)['data'], 'a user with nothing sees nothing');
    }

    #[Test]
    public function another_users_link_or_account_is_a_404_never_a_403_with_the_body_of_an_unknown_id(): void
    {
        $this->actingAs($this->owner, 'api')->getJson($this->api('/investments').'?item_id='.$this->ownerItem)->assertOk();
        $ownersAccount = DeterministicId::account((string) $this->owner->id, 'acc-owner-brokerage');
        $this->assertSame(1, DB::table('plaid_accounts')->where('id', $ownersAccount)->count(), 'premise: the owner\'s account exists');

        $cases = [
            'item_id'                  => [$this->api('/investments').'?item_id=', $this->ownerItem],
            'account_id'               => [$this->api('/investments').'?account_id=', $ownersAccount],
            'transactions account_id'  => [$this->api('/investments/transactions').'?account_id=', $ownersAccount],
        ];
        foreach ($cases as $label => [$url, $foreignId]) {
            $foreign = $this->actingAs($this->other, 'api')->getJson($url.$foreignId);
            $unknown = $this->actingAs($this->other, 'api')->getJson($url.Str::uuid());

            $this->assertSame(404, $foreign->getStatusCode(), "{$label}: 404, never 403, never an empty list");
            $this->assertSame(404, $unknown->getStatusCode(), "{$label}: an unknown id is a 404 too");
            $this->assertSame($unknown->getContent(), $foreign->getContent(), "{$label}: one body for both");
            foreach (['Owner Name Fund', 'acc-owner', '1111'] as $word) {
                $this->assertStringNotContainsString($word, $foreign->getContent(), "{$label}: nothing of the owner's");
            }
        }
    }

    #[Test]
    public function two_users_holding_one_plaid_security_have_two_rows_and_each_sees_only_their_own_description_after_a_change(): void
    {
        $rows = DB::table('plaid_securities')->where('plaid_security_id', 'sec-shared')->orderBy('user_id')->get();
        $this->assertCount(2, $rows, 'one security row per owner');
        $this->assertNotSame($rows[0]->id, $rows[1]->id, 'with different ids');
        $this->assertEqualsCanonicalizing([(string) $this->owner->id, (string) $this->other->id], $rows->pluck('user_id')->all());

        // The owner's bank renames the security; a day later the owner's link is read again.
        $this->names['owner'] = 'Owner Renamed Fund';
        $this->travel(25)->hours();
        $this->runInvestmentCheck();
        $this->assertCount(4, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: both links were read again');

        $ownerView = $this->listInvestments($this->owner)['data'][0]['holdings'][0]['security'];
        $otherView = $this->listInvestments($this->other)['data'][0]['holdings'][0]['security'];
        $this->assertSame('Owner Renamed Fund', $ownerView['name'], 'the owner sees the new description');
        $this->assertSame('Other Name Fund', $otherView['name'], 'the other user\'s own description is untouched');
        $this->assertNotSame($ownerView['id'], $otherView['id']);
        $this->assertSame(DeterministicId::security((string) $this->owner->id, 'sec-shared'), $ownerView['id']);
        $this->assertSame(DeterministicId::security((string) $this->other->id, 'sec-shared'), $otherView['id']);
    }

    #[Test]
    public function an_investment_announcement_goes_only_to_the_channel_of_the_user_whose_link_it_is(): void
    {
        // A day later both links are owed again; both are asked and each answer is announced.
        $this->travel(25)->hours();
        $recorder = $this->recordBroadcasts();

        $this->runInvestmentCheck();

        $this->assertCount(4, $this->investmentRequests($this->plaid, self::HOLDINGS_PATH), 'premise: both links were asked again');
        $events = array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === PlaidInvestmentsChanged::class));
        $this->assertNotEmpty($events, 'premise: the checks were announced');
        $perChannel = [];
        foreach ($events as $event) {
            $this->assertCount(1, $event['channels'], 'one channel each');
            $perChannel[$event['channels'][0]][] = $event['payload'];
        }
        ksort($perChannel);
        $this->assertEqualsCanonicalizing(['private-User.'.$this->owner->id, 'private-User.'.$this->other->id], array_keys($perChannel), 'exactly the two owners\' channels');
        $this->assertArrayHasKey('private-User.'.$this->owner->id, $perChannel);
        $this->assertArrayHasKey('private-User.'.$this->other->id, $perChannel);
        $this->assertSame([['item_id' => $this->ownerItem]], array_values(array_unique($perChannel['private-User.'.$this->owner->id], SORT_REGULAR)), 'the owner hears only of their own link');
        $this->assertSame([['item_id' => $this->otherItem]], array_values(array_unique($perChannel['private-User.'.$this->other->id], SORT_REGULAR)), 'and the other user only of theirs');
        $this->assertSame(count($perChannel['private-User.'.$this->owner->id]), count($perChannel['private-User.'.$this->other->id]), 'each link was announced as often as the other');
    }
}
