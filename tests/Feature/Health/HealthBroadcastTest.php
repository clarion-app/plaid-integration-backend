<?php

namespace Tests\Feature\Health;

use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Sync\HealthWriter;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\ServesLogos;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * What a health write tells the rest of the world: one bridge payload and one
 * broadcast per changed link, a moved check time alone for an unchanged
 * answer, nothing for a repeated identical failure, and no effect on the
 * command's result when the broadcaster is down.
 */
class HealthBroadcastTest extends TestCase
{
    use ChecksHealth, ServesLogos;

    private const T0 = '2026-12-05 09:00:00';
    private const EVENT = PlaidItemStatusChanged::class;

    /** The same answer every time. */
    private function steadyItem(): callable
    {
        return fn (array $body) => PlaidResponses::itemGet(
            '2027-03-01T00:00:00Z',
            '2026-12-05T08:00:00Z',
            null,
            $this->healthInstitutions[$body['access_token']] ?? 'ins_fixture_1',
        );
    }

    /** Keep the link's institution out of the way: it was checked a moment ago. */
    private function institutionRecentlyChecked(string $userId, string $institutionId): void
    {
        PlaidInstitutionPoll::create(['user_id' => $userId, 'institution_id' => $institutionId, 'next_check_at' => Carbon::now()->addDays(10)]);
    }

    #[Test]
    public function a_broadcaster_that_throws_changes_neither_the_result_nor_what_is_stored(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, $this->steadyItem());
        $id = $this->linkPollable($owner, $plaid, 'loud', 'ins_loud');
        $broadcaster = $this->recordBroadcasts(throws: true);

        $this->assertSame(0, $this->runHealthCheck(), 'the command still succeeds');

        $this->assertGreaterThan(0, $broadcaster->attempts, 'premise: a broadcast was tried');
        $item = $this->itemRow($id);
        $this->assertNotNull($item->health_checked_at, 'the health values are stored');
        $this->assertSame('2027-03-01', $item->consent_expires_at->toDateString());
        $poll = $this->pollRow($id);
        $this->assertNotNull($poll, 'the poll row is written');
        $this->assertTrue($poll->next_check_at->equalTo(Carbon::now()->addHours(12)), 'and advanced');
        $this->assertSame(0, (int) $poll->consecutive_failures);
        $this->assertNull($poll->last_error_code);
        $this->assertNotNull(DB::table('plaid_institutions')->where('user_id', $owner->id)->first(), 'the institution row is stored');
    }

    #[Test]
    public function a_broadcaster_that_throws_does_not_change_what_a_write_returns_or_stop_the_poll_bookkeeping_after_it(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, $this->steadyItem());
        $id = $this->linkPollable($owner, $plaid, 'quiet', 'ins_quiet');
        $this->institutionRecentlyChecked($owner->id, 'ins_quiet');
        PlaidItemHealthPoll::create([
            'plaid_item_id'        => $id,
            'user_id'              => $owner->id,
            'consecutive_failures' => 3,
            'last_error_code'      => 'NETWORK_ERROR',
        ]);
        $this->recordBroadcasts(throws: true);

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertNotNull($this->itemRow($id)->health_checked_at, 'premise: the answer was stored');
        $poll = $this->pollRow($id);
        $this->assertSame(0, (int) $poll->consecutive_failures, 'the success was recorded after the broadcast failed');
        $this->assertNull($poll->last_error_code);

        $item = PlaidItem::query()->with(['syncState', 'secret'])->findOrFail($id);
        $this->assertTrue(
            $this->app->make(HealthWriter::class)->item($item, PlaidResponses::itemGet('2027-03-01T00:00:00Z', '2026-12-05T08:00:00Z', null, 'ins_quiet')),
            'the write still reports that it saved'
        );
    }

    #[Test]
    public function a_changed_value_is_broadcast_once_to_the_owner_and_an_unchanged_answer_moves_only_the_check_time(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, $this->steadyItem());
        $id = $this->linkPollable($owner, $plaid, 'steady', 'ins_steady');
        $this->institutionRecentlyChecked($owner->id, 'ins_steady');
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $payloads = $broadcasts->payloadsFor(self::EVENT);
        $this->assertCount(1, $payloads, 'a changed health column broadcasts once');
        $this->assertSame($id, $payloads[0]['id']);
        $this->assertSame(['private-User.'.$owner->id], $broadcasts->broadcasts[0]['channels']);
        $this->assertCount(1, $bridge->payloadsFor('plaid_items'), 'and publishes once');

        // Twelve hours later Plaid says the same thing.
        $before = $this->rowOf('plaid_items', 'id', $id);
        $broadcasts->reset();
        $bridge->reset();
        $this->travelTo(Carbon::parse(self::T0)->addHours(12)->addMinute());
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(2, $this->itemCallCount('steady'), 'premise: the second check was made');

        $after = $this->rowOf('plaid_items', 'id', $id);
        $this->assertNotSame($before['health_checked_at'], $after['health_checked_at']);
        $this->assertSame(Carbon::now()->toDateTimeString(), Carbon::parse($after['health_checked_at'])->toDateTimeString(), 'health_checked_at moved to the new time');
        $moved = fn (array $row) => array_diff_key($row, array_flip(['health_checked_at', 'consented_products_at', 'updated_at']));
        $this->assertSame($moved($before), $moved($after), 'no other column was written');
        $this->assertCount(1, $bridge->payloadsFor('plaid_items'), 'exactly one payload is published');
        $this->assertCount(1, $broadcasts->payloadsFor(self::EVENT), 'and exactly one broadcast is sent');
    }

    #[Test]
    public function a_value_another_writer_stored_during_the_health_call_is_in_the_published_row(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $id = '';
        $steady = $this->steadyItem();
        $this->scriptHealth($plaid, function (array $body) use (&$id, $steady) {
            // A repair is confirmed while Plaid is still answering.
            DB::table('plaid_items')->where('id', $id)->update(['repaired_at' => Carbon::now()->toDateTimeString()]);

            return $steady($body);
        });
        $id = $this->linkPollable($owner, $plaid, 'mid', 'ins_mid');
        $this->institutionRecentlyChecked($owner->id, 'ins_mid');
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertNotNull($this->itemRow($id)->repaired_at, 'premise: the repair is stored');
        $published = $bridge->payloadsFor('plaid_items');
        $this->assertCount(1, $published);
        $this->assertNotNull($published[0]['tableData']['repaired_at'] ?? null, 'the published row carries the repair, not the row as it was before the call');
    }

    #[Test]
    public function the_same_failure_twice_in_a_row_writes_publishes_and_broadcasts_nothing_the_second_time(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $down = fn () => new ConnectException('cURL error 28: timed out', new Request('POST', 'https://sandbox.plaid.com/item/get'));
        $this->scriptHealth($plaid, $down);
        $id = $this->linkPollable($owner, $plaid, 'down', 'ins_down');
        $this->institutionRecentlyChecked($owner->id, 'ins_down');
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();

        $this->assertSame(0, $this->runHealthCheck());
        $first = $this->rowOf('plaid_items', 'id', $id);
        $this->assertNotNull($first['health_problem'], 'premise: the first failure is stored');
        $this->assertCount(1, $broadcasts->payloadsFor(self::EVENT), 'and broadcast');
        $this->assertCount(1, $bridge->payloadsFor('plaid_items'), 'and published');

        $broadcasts->reset();
        $bridge->reset();
        $this->travelTo(Carbon::parse(self::T0)->addHours(12)->addMinute());
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(2, $this->itemCallCount('down'), 'premise: the second check failed the same way');

        $this->assertSame($first, $this->rowOf('plaid_items', 'id', $id), 'nothing was written, not even updated_at');
        $this->assertSame([], $bridge->streams(), 'nothing was published');
        $this->assertSame([], $broadcasts->broadcasts, 'nothing was broadcast');
        $this->assertSame(2, (int) $this->pollRow($id)->consecutive_failures, 'only the poll row records the repeat');
    }

    /** @return array<string, array{0: bool}> */
    public static function answers(): array
    {
        return ['an unchanged answer' => [false], 'a changed answer' => [true]];
    }

    #[DataProvider('answers')]
    #[Test]
    public function an_institution_check_saves_its_row_once_and_broadcasts_each_of_the_owners_own_links_only(bool $changes): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $alice = $this->makeUser();
        $this->sentinelCredentials($alice);
        $bob = $this->makeUser();
        $this->sentinelCredentials($bob);
        $plaid = $this->scriptPlaidRoutes();
        $name = 'First Platypus Bank';
        $this->scriptHealth($plaid, $this->steadyItem(), function (array $body) use (&$name) {
            return PlaidResponses::institution((string) $body['institution_id'], $name);
        });
        $a1 = $this->linkPollable($alice, $plaid, 'a1', 'ins_x');
        $a2 = $this->linkPollable($alice, $plaid, 'a2', 'ins_x');
        $b1 = $this->linkPollable($bob, $plaid, 'b1', 'ins_x');

        $this->assertSame(0, $this->runHealthCheck());
        // Items next fall due at +25 h; the institutions at +24 h. At +24.5 h only institutions are due.
        $this->travelTo(Carbon::parse(self::T0)->addHours(13));
        $this->assertSame(0, $this->runHealthCheck());
        $this->travelTo(Carbon::parse(self::T0)->addHours(24)->addMinutes(30));
        $itemCalls = $this->itemCallCount('a1');
        if ($changes) {
            $name = 'Second Platypus Bank';
        }
        $broadcasts = $this->recordBroadcasts();
        $bridge = $this->enableRecordingBridge();
        $updates = 0;
        DB::listen(function ($query) use (&$updates) {
            if (stripos(ltrim($query->sql), 'update') === 0 && str_contains($query->sql, 'plaid_institutions')) {
                $updates++;
            }
        });

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame($itemCalls, $this->itemCallCount('a1'), 'premise: only institutions were due');
        $this->assertSame(2, $this->institutionCallCount('ins_x') - 2, 'premise: one call per owner in this run');
        $this->assertSame(2, $updates, 'each owner\'s institution row is saved once, changed or not');
        $this->assertCount(2, $bridge->payloadsFor('plaid_institutions'), 'and published once each');

        $byChannel = [];
        foreach ($broadcasts->broadcasts as $broadcast) {
            $this->assertSame(self::EVENT, $broadcast['event']);
            $byChannel[$broadcast['channels'][0]][] = $broadcast['payload']['id'];
        }
        $this->assertEqualsCanonicalizing([$a1, $a2], $byChannel['private-User.'.$alice->id] ?? [], 'each of alice\'s links, once');
        $this->assertSame([$b1], $byChannel['private-User.'.$bob->id] ?? [], 'bob\'s link on bob\'s channel only');
        $this->assertCount(2, $byChannel);
        $this->assertSame($changes ? 'Second Platypus Bank' : 'First Platypus Bank', DB::table('plaid_institutions')->where('user_id', $alice->id)->value('name'));
    }

    /** Answer every institution check with a picture. */
    private function institutionWithLogo(): callable
    {
        $logo = base64_encode($this->pictureBytes('png'));

        return fn (array $body) => PlaidResponses::institution((string) $body['institution_id'], logo: $logo);
    }

    #[Test]
    public function the_broadcast_after_a_health_check_carries_the_new_logo_id(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, $this->steadyItem(), $this->institutionWithLogo());
        $id = $this->linkPollable($owner, $plaid, 'pic', 'ins_pic');
        $broadcasts = $this->recordBroadcasts();

        $this->assertSame(0, $this->runHealthCheck());

        $served = DB::table('plaid_institution_logos')->where('user_id', $owner->id)->value('served_id');
        $this->assertNotNull($served, 'premise: the logo was kept');
        $mine = array_values(array_filter($broadcasts->payloadsFor(self::EVENT), fn (array $p) => $p['id'] === $id));
        $this->assertNotSame([], $mine);
        $last = end($mine);
        $this->assertIsArray($last['institution']);
        $this->assertSame($served, $last['institution']['logo_id'], 'the broadcast that follows the institution check shows the logo');
    }

    #[Test]
    public function a_broadcaster_that_throws_still_keeps_the_logo_and_the_institution_write(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, $this->steadyItem(), $this->institutionWithLogo());
        $this->linkPollable($owner, $plaid, 'loudpic', 'ins_loudpic');
        $broadcaster = $this->recordBroadcasts(throws: true);

        $this->assertSame(0, $this->runHealthCheck(), 'the command still succeeds');

        $this->assertGreaterThan(0, $broadcaster->attempts, 'premise: a broadcast was tried');
        $this->assertNotNull(DB::table('plaid_institutions')->where('user_id', $owner->id)->first(), 'the institution write stays');
        $logo = DB::table('plaid_institution_logos')->where('user_id', $owner->id)->first();
        $this->assertNotNull($logo, 'the logo stays');
        $this->assertGreaterThan(0, (int) $logo->byte_size);
    }
}
