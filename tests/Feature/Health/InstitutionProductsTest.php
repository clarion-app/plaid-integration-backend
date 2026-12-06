<?php

namespace Tests\Feature\Health;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\TestCase;

/**
 * Whether an institution offers liabilities is recorded by the institution
 * check, from /institutions/get_by_id. Links are made through POST /items;
 * the checks run through `plaid:check-health` against a real Guzzle client
 * talking to the stand-in server.
 */
class InstitutionProductsTest extends TestCase
{
    use ChecksLiabilities;

    private const T0 = '2026-12-05 09:00:00';
    private const INSTITUTION = 'ins_fixture_1';

    private User $owner;
    private PlaidStandInServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkPollable($this->owner, $plaid, 'one', self::INSTITUTION);

        $this->server = $this->startPlaidStandIn();
        $this->server->bind($this->app);
        $this->server->scriptFor('/item/get', ['mode' => 'item_get']);
    }

    /** What /institutions/get_by_id answers from now on (a PlaidResponses::institution() call's arguments). */
    private function institutionAnswers(array ...$arguments): void
    {
        $this->server->scriptFor('/institutions/get_by_id', ...array_map(
            fn (array $named) => ['mode' => 'ok_json', 'body' => PlaidResponses::institution(...$named)['body']],
            $arguments
        ));
    }

    private function institutionRow(?User $owner = null): ?PlaidInstitution
    {
        return PlaidInstitution::where('user_id', ($owner ?? $this->owner)->id)->where('institution_id', self::INSTITUTION)->first();
    }

    private function institutionCalls(): int
    {
        return count(array_filter($this->server->requests(), fn (array $r) => $r['path'] === '/institutions/get_by_id'));
    }

    #[Test]
    public function the_first_run_after_linking_records_that_an_institution_without_liabilities_does_not_offer_it(): void
    {
        $this->institutionAnswers(['products' => ['transactions']]);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(1, $this->institutionCalls(), 'premise: the real client asked the stand-in');
        $row = $this->institutionRow();
        $this->assertNotNull($row, 'the owner\'s institution row exists');
        $this->assertFalse($row->supports_liabilities, 'false, not null: Plaid answered');
        $this->assertSame(DeterministicId::institution($this->owner->id, self::INSTITUTION), $row->id);
    }

    #[Test]
    public function the_next_institution_check_a_day_later_records_that_it_now_offers_liabilities(): void
    {
        $this->institutionAnswers(['products' => ['transactions']], ['products' => ['transactions', 'liabilities']]);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertFalse($this->institutionRow()->supports_liabilities, 'premise');

        $this->travelTo(Carbon::now()->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(2, $this->institutionCalls(), 'premise: the second check was made');
        $this->assertTrue($this->institutionRow()->supports_liabilities);
    }

    #[Test]
    public function an_answer_without_products_keeps_the_stored_value(): void
    {
        $this->institutionAnswers(
            ['products' => ['transactions', 'liabilities']],
            ['omit' => ['institution.products']],
        );
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertTrue($this->institutionRow()->supports_liabilities, 'premise');

        $this->travelTo(Carbon::now()->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(2, $this->institutionCalls(), 'premise: the second check was made');
        $this->assertArrayNotHasKey('products', json_decode((string) $this->server->lastResponseBody(), true)['institution'], 'premise: the answer carried no products');
        $this->assertTrue($this->institutionRow()->supports_liabilities, 'kept');
        $this->assertSame(Carbon::now()->toDateTimeString(), $this->institutionRow()->health_checked_at->toDateTimeString(), 'but the check was recorded');
    }

    #[Test]
    public function the_checks_other_columns_and_its_poll_row_behave_as_before(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'liabilities']]);

        $this->assertSame(0, $this->runHealthCheck());

        $row = $this->institutionRow();
        $this->assertSame('First Platypus Bank', $row->name);
        $this->assertSame('https://www.platypus.example', $row->website);
        $this->assertFalse($row->oauth);
        $this->assertSame('healthy', $row->health);
        $this->assertSame(Carbon::now()->toDateTimeString(), $row->health_checked_at->toDateTimeString());
        $poll = DB::table('plaid_institution_polls')->where('user_id', $this->owner->id)->where('institution_id', self::INSTITUTION)->first();
        $this->assertNotNull($poll, 'the institution poll row exists');
        $this->assertSame(Carbon::now()->addHours(24)->toDateTimeString(), Carbon::parse($poll->next_check_at)->toDateTimeString());
        $this->assertSame(1, DB::table('plaid_institutions')->count());
    }

    #[Test]
    public function each_pollable_link_of_the_institution_is_broadcast_once_by_an_institution_only_check(): void
    {
        $this->linkPollable($this->owner, $this->scriptPlaidRoutes(), 'two', self::INSTITUTION);
        $this->server->bind($this->app);
        $this->institutionAnswers(['products' => ['transactions']], ['products' => ['transactions', 'liabilities']]);
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertFalse($this->institutionRow()->supports_liabilities, 'premise');

        // Only the institution is due: the links were checked a moment ago.
        DB::table('plaid_item_health_polls')->update(['next_check_at' => Carbon::now()->addDays(10)]);
        DB::table('plaid_institution_polls')->update(['next_check_at' => Carbon::now()->subMinute()]);
        $itemCalls = count(array_filter($this->server->requests(), fn (array $r) => $r['path'] === '/item/get'));
        $broadcasts = $this->recordBroadcasts();

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame($itemCalls, count(array_filter($this->server->requests(), fn (array $r) => $r['path'] === '/item/get')), 'premise: no link was checked');
        $this->assertTrue($this->institutionRow()->supports_liabilities, 'premise: the value changed');
        $this->assertCount(2, $broadcasts->payloadsFor(PlaidItemStatusChanged::class), 'one per pollable link of that institution, as today');
    }

    #[Test]
    public function the_published_institution_row_carries_the_flag_as_a_boolean(): void
    {
        $this->institutionAnswers(['products' => ['transactions', 'liabilities']]);
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $published = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(1, $published, 'one publish');
        $data = $published[0]['tableData'] ?? [];
        $this->assertArrayHasKey('supports_liabilities', $data);
        $this->assertSame(true, $data['supports_liabilities'], 'a boolean');
    }

    #[Test]
    public function another_owners_link_at_the_same_institution_id_gets_a_row_of_its_own(): void
    {
        $bob = $this->makeUser();
        $this->sentinelCredentials($bob);
        $this->linkPollable($bob, $this->scriptPlaidRoutes(), 'bob', self::INSTITUTION);
        $this->server->bind($this->app);
        // The first owner asked takes the first answer, the second takes the second.
        $this->institutionAnswers(['products' => ['transactions']], ['products' => ['transactions', 'liabilities']]);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(2, $this->institutionCalls(), 'one call per owner');
        $mine = $this->institutionRow();
        $theirs = $this->institutionRow($bob);
        $this->assertNotNull($mine);
        $this->assertNotNull($theirs);
        $this->assertNotSame($mine->id, $theirs->id, 'a row per owner');
        $this->assertSame(DeterministicId::institution($bob->id, self::INSTITUTION), $theirs->id);
        $this->assertEqualsCanonicalizing([false, true], [$mine->supports_liabilities, $theirs->supports_liabilities], 'each row holds the answer of its own owner\'s call');
    }
}
