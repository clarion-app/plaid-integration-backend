<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Another user's statements are invisible (read side): another user's list
 * never carries the owner's link, accounts or statements; another user's link
 * or account is a 404, never a 403 and never an empty list; with no sign-in
 * the answer is the usual 401. The data is written by the real
 * `plaid:check-statements`; every read is a route. The document half (the end
 * of the class) holds the same for the document route: another user's id and
 * an unknown id are the same 404 and no file is opened, a trashed statement
 * is a 404 and a request with no sign-in is the usual 401.
 */
class StatementPrivacyTest extends TestCase
{
    use DownloadsStatements;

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

    // ---- the document half ----------------------------------------------------------------------

    /** Store each link's two documents through the scripted transport and real workers. */
    private function storeBothUsersDocuments(): void
    {
        $this->answerStatementPdf($this->plaid, fn (string $plaidId) => PlaidResponses::statementPdf(3000, $plaidId));
        $this->runStatementDownloads();
        $this->assertSame(4, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'premise: all four documents are stored');
        $this->assertNoFailedJobs();
    }

    private function idOf(User $user, string $key, string $period): string
    {
        return DeterministicId::statement((string) $user->id, 'stmt-'.$key.'-'.$period);
    }

    #[Test]
    public function another_users_statement_id_and_a_random_id_answer_the_same_404_and_no_file_is_opened(): void
    {
        $this->storeBothUsersDocuments();
        $ownersId = $this->idOf($this->owner, 'owner', 'march');
        $this->openStatement($this->owner, $ownersId)->assertOk();
        $store = $this->statementStore()->directory();
        chmod($store, 0000);
        try {
            $this->assertFalse(is_readable($store), 'premise: the store cannot be read at all');

            $foreign = $this->openStatement($this->other, $ownersId);
            $unknown = $this->openStatement($this->other, (string) Str::uuid());

            $this->assertSame(404, $foreign->getStatusCode(), 'not 500: the store was never opened');
            $this->assertSame(404, $unknown->getStatusCode());
            $this->assertSame(['error' => 'not_found'], $foreign->json());
            $this->assertSame($unknown->getContent(), $foreign->getContent(), 'one body for both');
            $this->assertStringNotContainsString('%PDF', $foreign->getContent());
        } finally {
            chmod($store, 0700);
        }
        $this->openStatement($this->owner, $ownersId)->assertOk();
    }

    #[Test]
    public function the_other_user_cannot_open_the_owners_document_with_the_download_flag_either_and_each_opens_their_own(): void
    {
        $this->storeBothUsersDocuments();

        foreach ([true, false] as $download) {
            $this->openStatement($this->other, $this->idOf($this->owner, 'owner', 'april'), $download)->assertStatus(404);
            $this->openStatement($this->owner, $this->idOf($this->other, 'other', 'april'), $download)->assertStatus(404);
        }
        $this->assertStringContainsString('stmt-other-april', $this->openStatement($this->other, $this->idOf($this->other, 'other', 'april'))->streamedContent());
        $this->assertStringContainsString('stmt-owner-april', $this->openStatement($this->owner, $this->idOf($this->owner, 'owner', 'april'))->streamedContent());
    }

    #[Test]
    public function a_trashed_statement_is_a_404_not_found_even_though_its_file_is_still_there(): void
    {
        $this->storeBothUsersDocuments();
        $id = $this->idOf($this->owner, 'owner', 'march');
        $this->openStatement($this->owner, $id)->assertOk();
        $files = $this->storeListing();
        DB::table('plaid_statements')->where('id', $id)->update(['deleted_at' => Carbon::now()]);

        $response = $this->openStatement($this->owner, $id);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => 'not_found'], $response->json());
        $this->assertSame($files, $this->storeListing(), 'premise: the file is still on disk');
    }

    #[Test]
    public function with_no_sign_in_the_document_route_is_the_usual_401_json_with_no_document_byte(): void
    {
        $this->storeBothUsersDocuments();
        $id = $this->idOf($this->owner, 'owner', 'march');
        $this->openStatement($this->owner, $id)->assertOk();
        $this->app['auth']->forgetGuards();
        $items = $this->getJson($this->api('/items'));
        $this->assertSame(401, $items->getStatusCode(), 'premise: an existing route answers 401 without a sign-in');

        $response = $this->get($this->api('/statements/'.$id.'/document'), ['Accept' => 'application/pdf']);
        $download = $this->get($this->api('/statements/'.$id.'/document?download=1'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(401, $download->getStatusCode());
        $this->assertSame($items->getContent(), $response->getContent(), 'the same refusal body as the other routes');
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('%PDF', $response->getContent());
        $this->assertStringNotContainsString('stmt-owner', $response->getContent());
    }
}
