<?php

namespace Tests\Feature\Health;

use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionPoll;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * An institution is checked once per owner per day, however many of that
 * owner's links point at it, and its record is the owner's own.
 */
class InstitutionSharingTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    #[Test]
    public function two_links_of_one_owner_share_one_call_and_another_owner_gets_a_row_of_their_own(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);
        $alice = $this->makeUser();
        $this->sentinelCredentials($alice);
        $bob = $this->makeUser();
        $this->sentinelCredentials($bob);
        $this->linkPollable($alice, $plaid, 'a1', 'ins_x');
        $this->linkPollable($alice, $plaid, 'a2', 'ins_x');
        $this->linkPollable($bob, $plaid, 'b1', 'ins_x');

        $this->assertSame(0, $this->runHealthCheck());
        $this->travelTo(Carbon::now()->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(2, $this->institutionCallCount('ins_x'), 'one call per owner per 24 h, not one per link');
        $this->assertEqualsCanonicalizing(
            [DeterministicId::institution($alice->id, 'ins_x'), DeterministicId::institution($bob->id, 'ins_x')],
            DB::table('plaid_institutions')->pluck('id')->all(),
            'one row per owner, with the deterministic id'
        );
        $this->assertSame(2, DB::table('plaid_institutions')->count());
        $this->assertSame(2, PlaidInstitutionPoll::count(), 'one poll row per (user, institution)');
        $this->assertEqualsCanonicalizing([$alice->id, $bob->id], PlaidInstitutionPoll::pluck('user_id')->all());
        $this->assertSame(['ins_x', 'ins_x'], PlaidInstitutionPoll::pluck('institution_id')->all());

        $this->travelTo(Carbon::parse(self::T0)->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(4, $this->institutionCallCount('ins_x'), 'a day later, once more per owner');
        $this->assertSame(2, DB::table('plaid_institutions')->count(), 'still one row per owner');
    }

    #[Test]
    public function a_link_that_predates_institution_ids_gains_its_id_and_its_institution_in_the_same_run_among_twenty_others(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);

        // The oldest link, made before Link reported an institution id.
        $oldId = $this->linkPollable($owner, $plaid, 'old', 'ins_old');
        $this->predateHealth($oldId, true);
        $this->healthInstitutions[$this->accessTokenFor('old')] = 'ins_late';
        $this->assertNull($this->itemRow($oldId)->institution_id, 'premise: no institution id yet');

        // Twenty newer links to one institution that was checked a few hours ago.
        for ($i = 0; $i < 20; $i++) {
            $this->travelTo(Carbon::parse(self::T0)->addMinutes($i + 1));
            $this->linkPollable($owner, $plaid, sprintf('m%02d', $i), 'ins_many');
        }
        $this->travelTo(Carbon::parse(self::T0)->addHour());
        PlaidInstitutionPoll::create(['user_id' => $owner->id, 'institution_id' => 'ins_many', 'next_check_at' => Carbon::now()->addHours(20)]);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertCount(9, array_filter($this->healthCallLog, fn (array $c) => $c['path'] === '/item/get'), 'nine item calls: twenty-one links were due');
        $this->assertSame('ins_late', $this->itemRow($oldId)->institution_id, 'the id arrived with the answer of /item/get');
        $this->assertSame(1, $this->institutionCallCount('ins_late'), 'and its institution was checked in the same run');
        $this->assertSame(0, $this->institutionCallCount('ins_many'), 'the other institution was not due');

        $row = PlaidInstitution::where('user_id', $owner->id)->where('institution_id', 'ins_late')->first();
        $this->assertNotNull($row, 'the institution row exists');
        $this->assertSame(DeterministicId::institution($owner->id, 'ins_late'), $row->id);
        $this->assertSame('First Platypus Bank', $row->name);
    }

    #[Test]
    public function a_second_successful_check_with_the_same_answer_still_saves_the_time_it_was_made(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid);
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $this->linkPollable($owner, $plaid, 'steady', 'ins_steady');

        $this->assertSame(0, $this->runHealthCheck());
        $first = DB::table('plaid_institutions')->where('user_id', $owner->id)->first();
        $this->assertNotNull($first, 'premise: stored by the first check');

        $this->travelTo(Carbon::parse(self::T0)->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());
        $second = DB::table('plaid_institutions')->where('user_id', $owner->id)->first();

        $this->assertSame(2, $this->institutionCallCount('ins_steady'));
        $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse($second->health_checked_at)->toDateTimeString(), 'health_checked_at moved to the new check');
        $this->assertNotSame($first->health_checked_at, $second->health_checked_at);
        foreach (['name', 'website', 'oauth', 'health', 'id', 'institution_id'] as $column) {
            $this->assertSame($first->$column, $second->$column, "{$column} is unchanged by an identical answer");
        }
    }
}
