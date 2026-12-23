<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LegacyRows;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * The one-time detail re-download starts one link per spacing window, the
 * oldest link first: sync states ordered by created_at, then by id. created_at
 * is stored to the second, so links made in the same second are ordered by
 * their ids, and which link goes first depends on the id generator. A state
 * made on Laravel 11 sits here beside states made now; with the same ordered
 * generator on both lines the older one still goes first. The version 7 data
 * set shows what a node drawing version 7 ids would do instead: its newer
 * links would go ahead of the older one.
 *
 * Only the re-download step acts: every link has just downloaded (nothing
 * ordinary is due inside sync_interval_hours) and its keys match.
 */
class DetailBackfillTieOrderTest extends TestCase
{
    use LegacyRows;

    private string $fingerprint;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
        $app['config']->set('plaid-integration.sync_interval_hours', 1);
        $app['config']->set('plaid-integration.detail_backfill_spacing_minutes', 10);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(UpgradeFixtures::captureInstant());
        Queue::fake();

        // The fixture owner and the fixture credential, as Laravel 11 stored them.
        $this->insertLegacyRows(['users', 'plaid_credentials']);
        $credential = PlaidCredential::where('user_id', $this->ownerId())->sole();
        $this->fingerprint = (string) LinkAvailability::fingerprintOf($credential);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function newIds(): array
    {
        return [
            'ordered ids made on Laravel 11 and now'  => ['ordered'],
            'version 7 ids beside an ordered id'      => ['version 7'],
        ];
    }

    #[Test]
    #[DataProvider('newIds')]
    public function links_made_in_the_same_second_are_started_in_id_order(string $newIds): void
    {
        $legacy = $this->legacyStateOfLinkB();
        if ($newIds === 'ordered') {
            $new = [$this->newState('n1'), $this->newState('n2')];
        } else {
            $uuid7 = $this->legacyIds()['uuid7_examples'];
            $new = [$this->rawState('n1', $uuid7[0]), $this->rawState('n2', $uuid7[1])];
        }
        $states = array_merge([$legacy], $new);
        $this->makeEligible($states);

        $createdAt = DB::table('plaid_item_sync_states')->whereIn('id', $states)->pluck('created_at')->unique()->values()->all();
        $this->assertSame([UpgradeFixtures::CAPTURE_INSTANT], $createdAt, 'premise: the three states share one created_at');

        $byId = $states;
        sort($byId, SORT_STRING);
        if ($newIds === 'ordered') {
            $this->assertSame($legacy, $byId[0], 'premise: the state made on Laravel 11 sorts before the states made now');
            $expected = [$legacy, $new[0], $new[1]];
        } else {
            $this->assertSame($legacy, $byId[2], 'premise: both version 7 ids sort before the ordered id');
            $expected = [$new[0], $new[1], $legacy];
        }
        $this->assertSame($expected, $byId);

        $this->assertStartedOneAtATimeIn($expected);
    }

    #[Test]
    public function links_made_at_different_times_are_started_oldest_first_whatever_their_ids(): void
    {
        $uuid7 = $this->legacyIds()['uuid7_examples'];
        $legacy = $this->legacyStateOfLinkB();
        $middle = $this->newState('n1');
        $newest = $this->rawState('n2', $uuid7[0]);
        $states = [$legacy, $middle, $newest];
        $this->makeEligible($states);

        $t0 = UpgradeFixtures::captureInstant();
        DB::table('plaid_item_sync_states')->where('id', $legacy)->update(['created_at' => $t0->copy()->subSeconds(2)->toDateTimeString()]);
        DB::table('plaid_item_sync_states')->where('id', $middle)->update(['created_at' => $t0->copy()->subSecond()->toDateTimeString()]);

        $byId = $states;
        sort($byId, SORT_STRING);
        $this->assertSame($newest, $byId[0], 'premise: the newest state has the id that sorts first');
        $createdAt = DB::table('plaid_item_sync_states')->whereIn('id', $states)->orderBy('created_at')->pluck('id')->all();
        $this->assertSame([$legacy, $middle, $newest], $createdAt, 'premise: the three states were made a second apart');

        $this->assertStartedOneAtATimeIn([$legacy, $middle, $newest]);
    }

    /**
     * Sweeps at the capture instant and then past each spacing window: each
     * starts exactly one re-download, in $expected order, none twice, and no
     * ordinary download is requested for a link not yet started.
     *
     * @param list<string> $expected sync state ids
     */
    private function assertStartedOneAtATimeIn(array $expected): void
    {
        $itemOf = DB::table('plaid_item_sync_states')->whereIn('id', $expected)->pluck('plaid_item_id', 'id')->map(fn ($id) => (string) $id)->all();
        $t0 = UpgradeFixtures::captureInstant();

        foreach ([0, 11, 22, 33] as $sweep => $minutes) {
            Carbon::setTestNow($t0->copy()->addMinutes($minutes));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));

            $startedSoFar = array_slice($expected, 0, min($sweep + 1, count($expected)));
            $this->assertSame(
                array_map(fn (string $state) => $itemOf[$state], $startedSoFar),
                $this->pushedItemIds(),
                "after the sweep at +{$minutes} min, one re-download per sweep, in order",
            );

            foreach ($expected as $state) {
                $row = DB::table('plaid_item_sync_states')->where('id', $state)->first();
                if (in_array($state, $startedSoFar, true)) {
                    $this->assertSame('running', $row->detail_backfill, "state {$state} was started");
                } else {
                    $this->assertSame('pending', $row->detail_backfill, "state {$state} is not started yet");
                    $this->assertNull($row->sync_requested_at, "no ordinary download was requested for state {$state}");
                }
            }
        }
    }

    /** @return list<string> the link of every download job pushed so far, in push order */
    private function pushedItemIds(): array
    {
        return array_values(array_map(
            fn (SyncPlaidItemJob $job) => $job->itemId,
            Queue::pushed(SyncPlaidItemJob::class)->all(),
        ));
    }

    private function ownerId(): string
    {
        return (string) $this->legacyIds()['owner']['id'];
    }

    /** Link b and its sync state, inserted as Laravel 11 stored them. Returns the state's id. */
    private function legacyStateOfLinkB(): string
    {
        $link = $this->legacyLink('b');
        $this->assertSame($this->legacyIds()['hand_set']['id'], $link['sync_state_id'], 'premise: link b carries the pending state');
        $this->insertLegacyRows(
            ['plaid_items', 'plaid_item_sync_states'],
            fn (string $table, array $row) => $row['id'] === $link['id'] || $row['id'] === $link['sync_state_id'],
        );

        return (string) $link['sync_state_id'];
    }

    /** A link and its sync state made now through Eloquent. Returns the state's id. */
    private function newState(string $key): string
    {
        $item = $this->newItem($key);

        $state = new PlaidItemSyncState();
        $state->plaid_item_id = $item->id;
        $state->user_id = $this->ownerId();
        $state->status = PlaidItemSyncState::STATUS_ACTIVE;
        $state->cursor = 'cursor-'.$key;
        $state->save();

        return (string) $state->id;
    }

    /** A link made now with a sync state inserted raw under $id. Returns the state's id. */
    private function rawState(string $key, string $id): string
    {
        $item = $this->newItem($key);
        $template = $this->legacyRow('plaid_item_sync_states', 'id', $this->legacyLink('b')['sync_state_id']);

        DB::table('plaid_item_sync_states')->insert(array_merge($template, [
            'id'            => $id,
            'plaid_item_id' => $item->id,
            'cursor'        => 'cursor-'.$key,
        ]));

        return $id;
    }

    private function newItem(string $key): PlaidItem
    {
        $item = new PlaidItem();
        $item->user_id = $this->ownerId();
        $item->plaid_item_id = 'item-tie-'.$key;
        $item->institution_id = 'ins_tie_'.$key;
        $item->institution_name = 'Tie Bank '.$key;
        $item->key_fingerprint = $this->fingerprint;
        $item->save();

        return $item;
    }

    /**
     * Every state as a link that existed before the detail was kept and has
     * just downloaded, whatever its origin; then each is checked against
     * every candidate condition of the re-download step.
     *
     * @param list<string> $states
     */
    private function makeEligible(array $states): void
    {
        $t0 = UpgradeFixtures::CAPTURE_INSTANT;
        foreach ($states as $id) {
            $changed = DB::table('plaid_item_sync_states')->where('id', $id)->update([
                'status'                     => PlaidItemSyncState::STATUS_ACTIVE,
                'detail_backfill'            => 'pending',
                'detail_backfill_started_at' => null,
                'next_retry_at'              => null,
                'sync_requested_at'          => null,
                'last_success_at'            => $t0,
            ]);
            $this->assertSame(1, $changed);
        }

        $credential = PlaidCredential::where('user_id', $this->ownerId())->sole();
        foreach ($states as $id) {
            $row = DB::table('plaid_item_sync_states')->where('id', $id)->first();
            $this->assertSame('pending', $row->detail_backfill, "premise: state {$id} is pending");
            $this->assertNotNull($row->cursor, "premise: state {$id} has a cursor");
            $this->assertSame(PlaidItemSyncState::STATUS_ACTIVE, $row->status, "premise: state {$id} is active");
            $this->assertNull($row->next_retry_at, "premise: state {$id} has no retry");
            $this->assertNull($row->sync_requested_at, "premise: state {$id} has no download requested");
            $this->assertSame($t0, $row->last_success_at, "premise: state {$id} has just downloaded");

            $item = PlaidItem::findOrFail($row->plaid_item_id);
            $this->assertNull($item->disconnected_at, "premise: the link of state {$id} is connected");
            $this->assertFalse(
                LinkAvailability::keysChangedAgainst($item, LinkAvailability::fingerprintOf($credential)),
                "premise: the link of state {$id} was made with the owner's keys",
            );
        }
        $this->assertCount(count($states), array_unique($states));
        $this->assertSame(count($states), DB::table('plaid_item_sync_states')->count(), 'premise: no other state exists');
    }
}
