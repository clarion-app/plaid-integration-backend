<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Another user's statements are invisible (read side): another user's list
 * never carries the owner's link, accounts or statements; another user's link
 * or account is a 404, never a 403 and never an empty list; with no sign-in
 * the answer is the usual 401. The data is written by the real
 * `plaid:check-statements`; every read is a route.
 */
class StatementPrivacyTest extends TestCase
{
    use ChecksStatements;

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
        $this->ownerItem = $this->linkStatementsLink($this->owner, $this->plaid, 'owner');
        $this->otherItem = $this->linkStatementsLink($this->other, $this->plaid, 'other');
        $this->recordStatementConsent([$this->ownerItem, $this->otherItem]);

        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [
                    PlaidResponses::statement('stmt-'.$key.'-march', 3, 2026, '2026-04-01'),
                    PlaidResponses::statement('stmt-'.$key.'-april', 4, 2026, '2026-05-01'),
                ]),
            ]);
        });
        $this->runStatementCheck();
        $this->assertCount(2, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'premise: both links were asked');
        $this->assertSame(4, DB::table('plaid_statements')->count(), 'premise: two statements each');
    }

    #[Test]
    public function another_users_list_holds_only_their_own_link_accounts_and_statements(): void
    {
        foreach ([[$this->owner, $this->ownerItem, 'owner', 'other'], [$this->other, $this->otherItem, 'other', 'owner']] as [$user, $itemId, $key, $theirs]) {
            $response = $this->actingAs($user, 'api')->getJson($this->api('/statements'))->assertOk();
            $json = $response->json();

            $this->assertSame([$itemId], array_column($json['links'], 'item_id'), "{$key}: one link, their own");
            $this->assertCount(1, $json['accounts'], "{$key}: one account, their own");
            $this->assertSame($itemId, $json['accounts'][0]['item_id']);
            $this->assertCount(2, $json['accounts'][0]['statements'], "{$key}: their two statements");
            $mine = array_column($json['accounts'][0]['statements'], 'id');
            sort($mine);
            $expected = array_map(fn (string $s) => DeterministicId::statement((string) $user->id, 'stmt-'.$key.'-'.$s), ['march', 'april']);
            sort($expected);
            $this->assertSame($expected, $mine, "{$key}: their own statements");
            foreach ([$theirs === 'owner' ? $this->ownerItem : $this->otherItem, 'acc-'.$theirs, 'stmt-'.$theirs, DeterministicId::statement((string) ($theirs === 'owner' ? $this->owner : $this->other)->id, 'stmt-'.$theirs.'-march'), (string) ($theirs === 'owner' ? $this->owner : $this->other)->id] as $word) {
                $this->assertStringNotContainsString($word, $response->getContent(), "{$key}: never {$word} of the other user's");
            }
        }

        $this->assertSame(['links' => [], 'accounts' => []], $this->listStatements($this->makeUser(), allowEmpty: true), 'a user with nothing sees nothing');
    }

    #[Test]
    public function another_users_items_carry_only_their_own_statements_block(): void
    {
        $response = $this->actingAs($this->other, 'api')->getJson($this->api('/items'))->assertOk();

        $this->assertSame([$this->otherItem], array_column($response->json('data'), 'id'));
        foreach ([$this->ownerItem, 'acc-owner', 'stmt-owner', (string) $this->owner->id] as $word) {
            $this->assertStringNotContainsString($word, $response->getContent(), "the other user's answer never carries {$word}");
        }
        $this->assertSame('current', $response->json('data.0.statements.state'), 'premise: their own block is there');
    }

    #[Test]
    public function another_users_link_or_account_is_a_404_never_a_403_with_the_body_of_an_unknown_id(): void
    {
        $ownersAccount = DeterministicId::account((string) $this->owner->id, 'acc-owner-checking');
        $this->assertSame(1, DB::table('plaid_accounts')->where('id', $ownersAccount)->count(), 'premise: the owner\'s account exists');
        $this->actingAs($this->owner, 'api')->getJson($this->api('/statements').'?item_id='.$this->ownerItem)->assertOk();
        $this->actingAs($this->owner, 'api')->getJson($this->api('/statements').'?account_id='.$ownersAccount)->assertOk();

        $cases = [
            'item_id'    => ['?item_id=', $this->ownerItem],
            'account_id' => ['?account_id=', $ownersAccount],
        ];
        foreach ($cases as $label => [$query, $foreignId]) {
            $foreign = $this->actingAs($this->other, 'api')->getJson($this->api('/statements').$query.$foreignId);
            $unknown = $this->actingAs($this->other, 'api')->getJson($this->api('/statements').$query.Str::uuid());

            $this->assertSame(404, $foreign->getStatusCode(), "{$label}: 404, never 403, never an empty list");
            $this->assertSame(404, $unknown->getStatusCode(), "{$label}: an unknown id is a 404 too");
            $this->assertSame(['error' => 'not_found'], $foreign->json(), "{$label}: the documented body");
            $this->assertSame($unknown->getContent(), $foreign->getContent(), "{$label}: one body for both");
            foreach (['acc-owner', 'stmt-owner', 'Fixture'] as $word) {
                $this->assertStringNotContainsString($word, $foreign->getContent(), "{$label}: nothing of the owner's");
            }
        }
    }

    #[Test]
    public function with_no_sign_in_the_list_is_the_usual_401_json(): void
    {
        // The sign-ins of setUp() stay on the guard until it is reset.
        $this->app['auth']->forgetGuards();
        $items = $this->getJson($this->api('/items'));
        $this->assertSame(401, $items->getStatusCode(), 'premise: an existing route answers 401 without a sign-in');

        $list = $this->getJson($this->api('/statements'));
        $filtered = $this->getJson($this->api('/statements').'?item_id='.$this->ownerItem);

        $this->assertSame(401, $list->getStatusCode());
        $this->assertSame(401, $filtered->getStatusCode());
        $this->assertSame($items->getContent(), $list->getContent(), 'the same refusal body as the other routes');
        $this->assertStringContainsString('application/json', (string) $list->headers->get('Content-Type'));
        foreach (['acc-owner', 'stmt-owner', $this->ownerItem] as $word) {
            $this->assertStringNotContainsString($word, $filtered->getContent());
        }
    }
}
