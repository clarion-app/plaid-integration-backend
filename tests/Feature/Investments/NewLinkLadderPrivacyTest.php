<?php

namespace Tests\Feature\Investments;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksInvestments;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * One owner's ladder refusals, explicit and inferred, never change another
 * owner's token, link or consent offer, and no route lets a second owner
 * read or clear them. Both owners hold the same keys, so only the owner id
 * keeps their refusals apart. The shipped default (both products on) is set
 * in every test; Plaid's answers come from the local stand-in through the
 * real client, links from POST /items with the rest scripted.
 */
class NewLinkLadderPrivacyTest extends TestCase
{
    use ChecksInvestments;

    private const T0 = '2026-12-06 09:00:00';
    private const TOKEN_PATH = '/link/token/create';

    private User $alice;
    private User $bob;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        config([
            'plaid-integration.liabilities_on_new_links' => true,
            'plaid-integration.investments_on_new_links' => true,
        ]);
        $this->alice = $this->makeUser();
        $this->sentinelCredentials($this->alice);
        $this->bob = $this->makeUser();
        $this->sentinelCredentials($this->bob);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
    }

    private function ok(string $token): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    private function plan(): array
    {
        return ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT'];
    }

    private function answers(array ...$behaviours): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$behaviours, ...[$this->ok('link-sandbox-spare-1'), $this->ok('link-sandbox-spare-2')]);
    }

    private function click(User $as)
    {
        return $this->actingAs($as, 'api')->postJson($this->api('/link-token'), []);
    }

    /** @return list<array> */
    private function tokenCalls(): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::TOKEN_PATH));
    }

    private function rowsOf(User $user): array
    {
        return DB::table('plaid_product_refusals')->where('user_id', $user->id)->orderBy('product')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function investmentsOf(User $user, string $itemId): array
    {
        foreach ($this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk()->json('data') as $item) {
            if ($item['id'] === $itemId) {
                return $item['investments'];
            }
        }
        $this->fail("item {$itemId} is not listed");
    }

    private function linkFor(User $user, string $key): string
    {
        $this->plaid->bind($this->app);
        $id = $this->linkInvestmentsLink($user, $this->plaid, $key);
        $this->server->bind($this->app);

        return $id;
    }

    #[Test]
    public function an_inferred_refusal_of_one_owner_leaves_the_other_owners_next_click_asking_for_both(): void
    {
        $this->answers($this->plan(), $this->ok('link-sandbox-alice'), $this->ok('link-sandbox-bob'));
        $this->click($this->alice)->assertOk();
        $this->assertSame(['investments:inferred'], array_column($this->rowsOf($this->alice), 'product'), 'premise: alice has the inferred refusal');
        $this->assertCount(2, $this->tokenCalls(), 'premise');

        $this->click($this->bob)->assertOk()->assertJson(['link_token' => 'link-sandbox-bob']);

        $calls = $this->tokenCalls();
        $this->assertCount(3, $calls, 'bob\'s first click is one call');
        $this->assertSame(['liabilities', 'investments'], $calls[2]['body']['optional_products'] ?? null, 'both products, as if nobody had been refused');
        $this->assertSame([], $this->rowsOf($this->bob), 'nothing remembered for bob');
    }

    #[Test]
    public function explicit_refusals_of_one_owner_leave_the_other_owners_next_click_asking_for_both(): void
    {
        $this->answers($this->plan(), $this->plan(), $this->plan(), $this->ok('link-sandbox-alice'), $this->ok('link-sandbox-bob'));
        $this->click($this->alice)->assertOk();
        $this->assertSame(['investments', 'liabilities'], array_column($this->rowsOf($this->alice), 'product'), 'premise: both refused for alice');
        $this->assertCount(4, $this->tokenCalls(), 'premise');

        $this->click($this->bob)->assertOk();

        $calls = $this->tokenCalls();
        $this->assertCount(5, $calls);
        $this->assertSame(['liabilities', 'investments'], $calls[4]['body']['optional_products'] ?? null);
        $this->assertSame([], $this->rowsOf($this->bob));
    }

    #[Test]
    public function another_owners_refusals_change_neither_the_block_nor_the_consent_offer_of_an_owners_link(): void
    {
        $this->answers($this->plan(), $this->plan(), $this->plan(), $this->ok('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $this->assertSame(['investments', 'liabilities'], array_column($this->rowsOf($this->alice), 'product'), 'premise');
        $aliceLink = $this->linkFor($this->alice, 'alice');
        $bobLink = $this->linkFor($this->bob, 'bob');

        $bobView = $this->investmentsOf($this->bob, $bobLink);
        $this->assertSame('not_consented', $bobView['state']);
        $this->assertTrue($bobView['consent_offered'], 'bob is still offered the action');
        $this->assertNotSame(OnDemandCatalog::PLAN_MESSAGES['investments'], $bobView['message']);
        $aliceView = $this->investmentsOf($this->alice, $aliceLink);
        $this->assertSame('plan', $aliceView['reason'], 'premise: alice\'s own link shows her refusal');
    }

    #[Test]
    public function the_other_owner_cannot_read_or_clear_a_refusal_through_any_route(): void
    {
        $this->answers($this->plan(), $this->ok('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $before = $this->rowsOf($this->alice);
        $this->assertSame(['investments:inferred'], array_column($before, 'product'), 'premise: the inferred row');
        $aliceLink = $this->linkFor($this->alice, 'alice');
        $bobLink = $this->linkFor($this->bob, 'bob');

        $items = $this->actingAs($this->bob, 'api')->getJson($this->api('/items'))->assertOk();
        $this->assertSame([$bobLink], array_column($items->json('data'), 'id'), 'bob lists only his own link');
        $this->assertStringNotContainsString('investments:inferred', (string) $items->getContent());
        $this->assertStringNotContainsString($aliceLink, (string) $items->getContent());
        $this->actingAs($this->bob, 'api')->getJson($this->api('/items/'.$aliceLink))->assertNotFound();
        $this->actingAs($this->bob, 'api')->postJson($this->api('/link-token'), ['item_id' => $aliceLink, 'mode' => 'consent', 'product' => 'investments'])->assertNotFound();
        $this->actingAs($this->bob, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $this->actingAs($this->bob, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => 'BOB-OTHER-CLIENT', 'secret' => 'BOB-OTHER-SECRET', 'redirect_uri' => null,
        ])->assertOk();

        $this->assertSame($before, $this->rowsOf($this->alice), 'alice\'s refusal row is untouched, byte for byte');
        $this->assertCount(1, DB::table('plaid_product_refusals')->get(), 'and no row was added for bob');
    }
}
