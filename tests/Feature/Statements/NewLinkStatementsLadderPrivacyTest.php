<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AsksForNewLinkTokens;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * One owner's remembered refusals, explicit and inferred, never change
 * another owner's new-link body, ladder or statements block. Both owners
 * hold the same keys, so only the owner id keeps their refusals apart. All
 * three products are on in every test; Plaid's answers to the token request
 * come from the local stand-in through the real client, links from
 * POST /items with the rest scripted.
 */
class NewLinkStatementsLadderPrivacyTest extends TestCase
{
    use AsksForNewLinkTokens, ChecksStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private User $alice;
    private User $bob;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->switches(true, true, true);
        $this->useHours();
        $this->alice = $this->makeUser();
        $this->sentinelCredentials($this->alice);
        $this->bob = $this->makeUser();
        $this->sentinelCredentials($this->bob);
        $this->owner = $this->alice;
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
    }

    private function linkFor(User $user, string $key): string
    {
        $this->plaid->bind($this->app);
        $id = $this->linkStatementsLink($user, $this->plaid, $key);
        $this->server->bind($this->app);

        return $id;
    }

    private function bobAsksForAllThree(string $why): void
    {
        $this->tokenAnswers($this->okToken('link-sandbox-bob'));
        $before = count($this->tokenCalls());

        $this->click($this->bob)->assertOk()->assertJson(['link_token' => 'link-sandbox-bob']);

        $calls = $this->tokenCalls();
        $this->assertCount($before + 1, $calls, "{$why}: bob's first click is one call");
        $this->assertAsked($calls[$before], ['liabilities', 'investments', 'statements'], $why);
        $this->assertSame([], $this->refusalKeys($this->bob), 'nothing is remembered for bob');
    }

    #[Test]
    public function an_inferred_statements_refusal_of_one_owner_leaves_the_other_owners_next_click_asking_for_all_three(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $this->assertSame(['statements:inferred'], $this->refusalKeys($this->alice), 'premise: alice has the inferred refusal');

        $this->bobAsksForAllThree('after alice\'s inferred refusal');
    }

    #[Test]
    public function explicit_refusals_of_one_owner_leave_the_other_owners_next_click_asking_for_all_three(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->okToken('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $this->assertSame(['investments', 'liabilities', 'statements'], $this->refusalKeys($this->alice), 'premise: all three refused for alice');
        $this->assertCount(6, $this->tokenCalls(), 'premise');

        $this->bobAsksForAllThree('after alice\'s explicit refusals');
    }

    #[Test]
    public function a_dropped_date_object_of_one_owner_leaves_the_other_owners_next_click_asking_for_all_three(): void
    {
        $this->tokenAnswers($this->refusal('INVALID_REQUEST', 'INVALID_FIELD'), $this->okToken('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $this->assertSame(['statements:inferred'], $this->refusalKeys($this->alice), 'premise: alice dropped statements');

        $this->bobAsksForAllThree('after alice\'s dropped statements');
    }

    #[Test]
    public function the_other_owners_ladder_is_his_own_and_leaves_alices_rows_untouched_byte_for_byte(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->okToken('link-sandbox-alice'), $this->planRefusal());
        $this->click($this->alice)->assertOk();
        $before = $this->refusalsByProduct($this->alice);
        $this->assertSame(['liabilities', 'statements:inferred'], array_keys($before), 'premise: alice is refused l and, inferred, s');
        $calls = count($this->tokenCalls());

        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-bob'));
        $this->click($this->bob)->assertOk()->assertJson(['link_token' => 'link-sandbox-bob']);

        $seen = $this->tokenCalls();
        $this->assertCount($calls + 2, $seen, 'bob asks for all three, then for two');
        $this->assertAsked($seen[$calls], ['liabilities', 'investments', 'statements'], 'bob first call');
        $this->assertAsked($seen[$calls + 1], ['liabilities', 'investments'], 'bob second call');
        $this->assertSame(['statements:inferred'], $this->refusalKeys($this->bob), 'bob learned his own inferred refusal');
        $this->assertSame($before, $this->refusalsByProduct($this->alice), 'alice\'s rows are untouched');
    }

    #[Test]
    public function another_owners_statements_refusals_change_neither_the_block_nor_the_offer_of_an_owners_link(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->planRefusal(), $this->okToken('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $this->assertContains('statements', $this->refusalKeys($this->alice), 'premise: statements refused for alice\'s keys');
        $aliceLink = $this->linkFor($this->alice, 'alice');
        $bobLink = $this->linkFor($this->bob, 'bob');

        $bob = $this->statementLinkOf($this->bob, $bobLink)['statements'];
        $this->assertSame('not_consented', $bob['state']);
        $this->assertNotSame('plan', $bob['reason'] ?? null);
        $this->assertTrue($bob['consent_offered'], 'bob is still offered the action');
        $alice = $this->statementLinkOf($this->alice, $aliceLink)['statements'];
        $this->assertSame('plan', $alice['reason'] ?? null, 'premise: alice\'s own link shows her refusal');
    }

    #[Test]
    public function the_other_owner_cannot_read_or_clear_a_refusal_through_any_route(): void
    {
        $this->tokenAnswers($this->planRefusal(), $this->okToken('link-sandbox-alice'));
        $this->click($this->alice)->assertOk();
        $before = $this->refusalsByProduct($this->alice);
        $this->assertSame(['statements:inferred'], array_keys($before), 'premise');
        $aliceLink = $this->linkFor($this->alice, 'alice');
        $bobLink = $this->linkFor($this->bob, 'bob');

        $items = $this->actingAs($this->bob, 'api')->getJson($this->api('/items'))->assertOk();
        $this->assertSame([$bobLink], array_column($items->json('data'), 'id'), 'bob lists only his own link');
        $this->assertStringNotContainsString('statements:inferred', (string) $items->getContent());
        $this->assertStringNotContainsString($aliceLink, (string) $items->getContent());
        $this->actingAs($this->bob, 'api')->postJson($this->api('/link-token'), ['item_id' => $aliceLink, 'mode' => 'consent', 'product' => 'statements'])->assertNotFound();

        $this->assertSame($before, $this->refusalsByProduct($this->alice), 'alice\'s refusal row is untouched, byte for byte');
        $this->assertSame(1, DB::table('plaid_product_refusals')->count(), 'and no row was added for bob');
    }
}
