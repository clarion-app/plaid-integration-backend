<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Feature\Concerns\StoresLogoBytes;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\TestCase;

/**
 * Research R7, QS §10: what `plaid:tend-logos` deletes, what it keeps and who
 * may do it. Links are made by POST /items and the queued download, removed
 * by DELETE /items/{id} and the queued RemovePlaidItemJob, and every cleanup
 * is one run of the command (tasks.md "Drive the job").
 *
 * Red/green record (tasks.md T052). Red against the empty Phase 3 cleanUp():
 * the deletions (removal of merchant rows and images, the tombstone purge, the
 * institution empty and soft-delete on a writing node). Green by design, and
 * kept as guards for T053: keep_data=true keeps everything, referenced and
 * recent tombstones stay and are never claimed or reset, a pending row with
 * attempts is not deleted as "never attempted", and a peer leaves an
 * institution logo untouched.
 */
class LogoCleanupTest extends TestCase
{
    use LogoJourneys, StoresLogoBytes;

    private ?RecordingMultiChain $bridge = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
    }

    /** DELETE /items/{id}?keep_data=… and the queued removal on a real worker. */
    private function removeLink(string $itemId, bool $keepData): void
    {
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->travel(1)->minutes();
        $this->actingAs($this->user, 'api')
            ->deleteJson($this->api('/items/'.$itemId.'?keep_data='.($keepData ? 'true' : 'false')))
            ->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /**
     * One link with a stored address A, a stored address E and, later, an
     * address B that was never attempted. D (another user's live transaction)
     * has the same bytes as A, so A and D share one picture.
     *
     * @return array{item: string, a: string, b: string, d: string, e: string}
     */
    private function linkWithLogos(): array
    {
        $a = $this->cdn->url('/a.png');
        $d = $this->cdn->url('/d.png');
        $e = $this->cdn->url('/e.png');
        $b = $this->cdn->url('/b.png');
        $this->cdn->script('/a.png', ['mode' => 'png', 'color' => [10, 20, 30]]);
        $this->cdn->script('/d.png', ['mode' => 'png', 'color' => [10, 20, 30]]);
        $this->cdn->script('/e.png', ['mode' => 'png', 'color' => [200, 100, 50]]);

        $item = $this->syncAddresses([$a, $e]);
        $this->peerTransaction((string) Str::uuid(), $d);
        $this->tendRepeatedly(8, 1);
        foreach ([$a, $d, $e] as $url) {
            $this->assertLogoOutcome($url, 'stored', null, attempts: 1);
        }
        $this->assertSame(2, DB::table('plaid_logo_images')->count(), 'premise: A and D share one picture, E has its own');

        $this->syncAgain($item, $this->plaid, [
            PlaidResponses::syncPage(added: [PlaidResponses::transaction('tx-b', 'acc-1', logoUrl: $b)], nextCursor: 'cursor-b', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-1')]);
        $this->merchantRow($b); // pending, never attempted: the state the download leaves a new address in
        $this->assertSame(4, DB::table('plaid_merchant_logos')->count());

        return ['item' => $item, 'a' => $a, 'b' => $b, 'd' => $d, 'e' => $e];
    }

    #[Test]
    public function removing_a_link_and_its_data_lets_the_next_run_delete_its_rows_and_orphaned_images(): void
    {
        $r = $this->linkWithLogos();
        $sharedImage = $this->rowOf($r['a'])->image_id;
        $ownImage = $this->rowOf($r['e'])->image_id;

        $this->removeLink($r['item'], keepData: false);
        $this->tend();

        $this->assertNull($this->logoRow($r['a']), 'A: stored and no longer referenced');
        $this->assertNull($this->logoRow($r['e']), 'E: stored and no longer referenced');
        $this->assertNull($this->logoRow($r['b']), 'B: pending with no attempt and no longer referenced');
        $this->assertLogoOutcome($r['d'], 'stored', null, attempts: 1, message: 'D is still used by another user');
        $this->assertNotNull(DB::table('plaid_logo_images')->where('id', $sharedImage)->first(), 'the picture D still uses stays');
        $this->assertNull(DB::table('plaid_logo_images')->where('id', $ownImage)->first(), 'E\'s picture is orphaned and deleted');
        $this->assertSame(1, DB::table('plaid_logo_images')->count());
    }

    #[Test]
    public function removing_a_link_but_keeping_its_data_keeps_every_row_and_picture(): void
    {
        $r = $this->linkWithLogos();
        $images = DB::table('plaid_logo_images')->pluck('id')->all();

        $this->removeLink($r['item'], keepData: true);
        $this->tendRepeatedly(3, 1);

        $this->assertSame(4, DB::table('plaid_merchant_logos')->count(), 'the transactions are kept, so their addresses are still referenced');
        foreach (['a', 'd', 'e'] as $key) {
            $this->assertLogoOutcome($r[$key], 'stored', null, attempts: 1, message: $key);
        }
        $this->assertSame([], array_diff($images, DB::table('plaid_logo_images')->pluck('id')->all()), 'no picture was deleted');
        $this->assertLogoOutcome($r['b'], 'stored', null, attempts: 1, message: 'b: still referenced, so still fetched');
    }

    #[Test]
    public function tombstones_stay_while_referenced_are_never_claimed_unreferenced_and_are_purged_after_the_retention_days(): void
    {
        $days = (int) config('plaid-integration.logo_tombstone_days');
        $this->assertSame(90, $days);
        $now = now()->toDateTimeString();
        $kinds = [
            'refused'            => ['status' => 'refused', 'attempts' => 1, 'failure' => 'address_refused'],
            'unavailable'        => ['status' => 'unavailable', 'attempts' => 1, 'failure' => 'not_found', 'http_status' => 404],
            'retrying'           => ['status' => 'retrying', 'attempts' => 2, 'failure' => 'timeout', 'next_attempt_at' => now()->subHour()->toDateTimeString()],
            'pending_attempted'  => ['status' => 'pending', 'attempts' => 1, 'failure' => 'unreachable', 'next_attempt_at' => now()->subHour()->toDateTimeString()],
        ];
        $urls = [];
        foreach ($kinds as $name => $attributes) {
            $urls[$name] = $this->cdn->url("/tomb-{$name}.png");
            $this->merchantRow($urls[$name], $attributes + ['last_attempt_at' => $now]);
        }

        // Unreferenced: nothing claims them, and an attempted pending row is not "never attempted".
        $this->tendRepeatedly(3, 1);
        $this->assertSame(0, $this->cdn->requestCount(), 'an unreferenced tombstone is never claimed');
        $this->assertSame(4, DB::table('plaid_merchant_logos')->count(), 'all four stay within the retention');
        foreach ($kinds as $name => $attributes) {
            $this->assertSame($attributes['attempts'], (int) $this->rowOf($urls[$name])->attempts, "{$name} untouched");
        }

        $this->travel($days - 2)->days();
        $this->tend();
        $this->assertSame(4, DB::table('plaid_merchant_logos')->count(), 'still inside the retention');

        $this->travel(3)->days();
        $this->tend();
        $this->assertSame(0, DB::table('plaid_merchant_logos')->count(), 'purged once last_attempt_at is more than logo_tombstone_days ago');
        $this->assertSame(0, $this->cdn->requestCount());
    }

    #[Test]
    public function a_referenced_tombstone_is_not_purged_however_old_it_is(): void
    {
        $url = $this->cdn->url('/old.png');
        $this->merchantRow($url, ['status' => 'unavailable', 'attempts' => 1, 'failure' => 'not_found', 'http_status' => 404, 'last_attempt_at' => now()->toDateTimeString()]);
        $this->peerTransaction((string) Str::uuid(), $url);

        $this->travel(200)->days();
        $this->tend();

        $this->assertLogoOutcome($url, 'unavailable', 'not_found', attempts: 1, httpStatus: 404);
    }

    #[Test]
    public function an_address_that_returns_is_not_attempted_again_after_its_tombstone_outlived_the_link(): void
    {
        $url = $this->cdn->url('/gone.png');
        $this->cdn->script('/gone.png', ['mode' => 'status', 'status' => 404]);
        $item = $this->syncAddresses([$url]);
        $this->tendRepeatedly(3, 1);
        $this->assertLogoOutcome($url, 'refused', 'not_found', attempts: 1, httpStatus: 404);
        $this->assertSame(1, $this->cdn->requestCount('/gone.png'));

        $this->removeLink($item, keepData: false);
        $this->tend();
        $this->assertLogoOutcome($url, 'refused', 'not_found', attempts: 1, httpStatus: 404, message: 'the tombstone outlives the address');

        // The same address comes back on a new link.
        $this->cdn->script('/gone.png', ['mode' => 'png']);
        $this->syncAddresses([$url], 'item-fixture-0002');
        $this->tendRepeatedly(10, 1);

        $this->assertSame(1, $this->cdn->requestCount('/gone.png'), 'SC-005: no second request');
        $this->assertLogoOutcome($url, 'refused', 'not_found', attempts: 1, httpStatus: 404);
    }

    #[Test]
    public function an_institution_logo_with_no_live_link_is_emptied_then_soft_deleted_in_two_bridged_publishes_without_the_image(): void
    {
        $this->bridge = $this->enableRecordingBridge();
        $item = $this->syncAddresses([]);
        $logo = $this->institutionLogoRow((string) $this->user->id, 'ins_fixture_1', 2000);
        $data = $logo->data;
        $this->assertNotSame('', $data);

        $this->tend();
        $this->assertNull(PlaidInstitutionLogo::withTrashed()->sole()->deleted_at, 'control: a link still uses it, so tend leaves it');

        $this->removeLink($item, keepData: false);
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($item)->trashed(), 'premise: the link is removed');
        $this->assertSame(0, PlaidItemSecret::withTrashed()->count(), 'premise: RemovePlaidItemJob force-deleted the secret');
        $this->bridge->reset();

        $this->tend();

        $row = PlaidInstitutionLogo::withTrashed()->sole();
        $this->assertTrue($row->data === '', 'emptied');
        $this->assertSame(0, (int) $row->byte_size);
        $this->assertNotNull($row->deleted_at, 'then soft-deleted');

        $publishes = $this->bridge->payloadsFor('plaid_institution_logos');
        $this->assertCount(2, $publishes, 'one publish for the empty and one for the soft-delete');
        $this->assertTrue($publishes[0]['tableData']['data'] === '', 'the first publish is the empty');
        $this->assertArrayHasKey('deleted_at', $publishes[0]['tableData'], 'the publish carries deleted_at');
        $this->assertNull($publishes[0]['tableData']['deleted_at']);
        $this->assertNotNull($publishes[1]['tableData']['deleted_at'] ?? null);
        $this->assertStringNotContainsString($data, $this->bridge->allPayloadText(), 'the picture is never published again');
    }

    // ---- T050a: only the writing node cleans up an institution logo

    /** A live link on ins_fixture_1, and a logo for an institution no link uses. */
    private function unreferencedLogo(): PlaidInstitutionLogo
    {
        $this->bridge = $this->enableRecordingBridge();
        $this->syncAddresses([]);
        $logo = $this->institutionLogoRow((string) $this->user->id, 'ins_unused', 1500);
        $this->bridge->reset();

        return $logo;
    }

    private function assertCleanedUp(string $message): void
    {
        $row = PlaidInstitutionLogo::withTrashed()->where('institution_id', 'ins_unused')->sole();
        $this->assertTrue($row->data === '', $message);
        $this->assertNotNull($row->deleted_at, $message);
        $this->assertCount(2, $this->bridge->payloadsFor('plaid_institution_logos'), $message);
    }

    private function assertUntouched(PlaidInstitutionLogo $logo, string $message): void
    {
        $row = PlaidInstitutionLogo::withTrashed()->whereKey($logo->id)->sole();
        $this->assertTrue($logo->data === $row->data, $message);
        $this->assertNull($row->deleted_at, $message);
        $this->assertSame([], $this->bridge->payloadsFor('plaid_institution_logos'), $message.': nothing published');
    }

    #[Test]
    public function institution_cleanup_only_on_the_writing_node_secret_held(): void
    {
        $logo = $this->unreferencedLogo();
        $this->assertSame(1, PlaidItemSecret::count(), 'premise: this node holds the link\'s secret');

        $this->tend();

        $this->assertCleanedUp('a node holding a secret of the owner\'s link cleans up');
    }

    #[Test]
    public function institution_cleanup_only_on_the_writing_node_credentials_held(): void
    {
        $logo = $this->unreferencedLogo();
        PlaidItemSecret::withTrashed()->get()->each->forceDelete();
        $this->assertSame(1, PlaidCredential::where('user_id', $this->user->id)->count(), 'premise: only the owner\'s keys remain');

        $this->tend();

        $this->assertCleanedUp('the owner\'s keys alone make this the writing node');
    }

    #[Test]
    public function institution_cleanup_only_on_the_writing_node_peer_leaves_it_alone(): void
    {
        $logo = $this->unreferencedLogo();
        PlaidItemSecret::withTrashed()->get()->each->forceDelete();
        PlaidCredential::withTrashed()->where('user_id', $this->user->id)->get()->each->forceDelete();
        $this->bridge->reset();

        $this->tend();
        $this->tendRepeatedly(3, 1);

        $this->assertUntouched($logo, 'a peer neither empties, deletes nor publishes');
    }

    #[Test]
    public function institution_cleanup_only_on_the_writing_node_another_owners_keys_do_not_count(): void
    {
        $logo = $this->unreferencedLogo();
        PlaidItemSecret::withTrashed()->get()->each->forceDelete();
        PlaidCredential::withTrashed()->where('user_id', $this->user->id)->get()->each->forceDelete();

        // Someone else's keys and link live on this node; the logo's owner has neither here.
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $this->actingAs($other, 'api');
        $this->postItem($other, $this->plaid, null, 'item-other-0001')->assertStatus(201);
        $this->assertSame(1, PlaidItemSecret::count(), 'premise: this node holds the other user\'s secret');
        $this->bridge->reset();

        $this->tend();

        $this->assertUntouched($logo, 'only the owner\'s own keys or secrets make a node the writing node');
    }

    #[Test]
    public function the_logo_of_a_removed_link_is_cleaned_up_on_a_node_that_keeps_the_owners_keys(): void
    {
        $this->bridge = $this->enableRecordingBridge();
        $item = $this->syncAddresses([]);
        $this->institutionLogoRow((string) $this->user->id, 'ins_fixture_1', 1500);
        $this->removeLink($item, keepData: false);
        $this->assertSame(0, PlaidItemSecret::withTrashed()->count(), 'premise: the removal force-deleted the secret');
        $this->assertSame(1, PlaidCredential::where('user_id', $this->user->id)->count(), 'premise: the keys remain');
        $this->bridge->reset();

        $this->tend();

        $row = PlaidInstitutionLogo::withTrashed()->sole();
        $this->assertTrue($row->data === '', 'emptied');
        $this->assertNotNull($row->deleted_at);
        $this->assertCount(2, $this->bridge->payloadsFor('plaid_institution_logos'));
    }

    /** Script the two health calls; every institution answer carries a picture. */
    private function scriptHealthWithLogo(): void
    {
        $logo = base64_encode($this->healthPicture());
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(null, now()->subHour()->toIso8601ZuluString(), null, 'ins_fixture_1'));
        $this->plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution('ins_fixture_1', logo: $logo));
    }

    private function healthPicture(): string
    {
        $image = imagecreatetruecolor(6, 6);
        imagefill($image, 0, 0, imagecolorallocate($image, 60, 120, 180));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    /** A second link of the same user to the same institution. */
    private function secondLink(): string
    {
        $created = $this->postItem(
            $this->user, $this->plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [['id' => 'acc-9', 'mask' => '9999', 'type' => 'depository', 'subtype' => 'savings']], 'public-two'),
            'item-fixture-0002', self::SENTINEL_ACCESS_TOKEN.'-two',
        );
        $created->assertStatus(201);
        $this->runQueuedSync($this->plaid, [
            PlaidResponses::syncPage(added: [], nextCursor: 'cursor-two', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], [PlaidResponses::account('acc-9', mask: '9999')]);

        return (string) $created->json('data.id');
    }

    #[Test]
    public function a_logo_made_by_the_real_health_check_is_emptied_and_soft_deleted_after_its_last_link_is_removed(): void
    {
        $this->bridge = $this->enableRecordingBridge();
        $item = $this->syncAddresses([]);
        $this->scriptHealthWithLogo();
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, PlaidInstitutionLogo::count(), 'premise: the health check kept the logo');
        $this->assertGreaterThan(0, (int) PlaidInstitutionLogo::sole()->byte_size);

        $this->removeLink($item, keepData: false);
        $this->bridge->reset();
        $this->tend();

        $row = PlaidInstitutionLogo::withTrashed()->sole();
        $this->assertTrue($row->data === '', 'emptied');
        $this->assertSame(0, (int) $row->byte_size);
        $this->assertNotNull($row->deleted_at, 'soft-deleted');
        $this->assertCount(2, $this->bridge->payloadsFor('plaid_institution_logos'), 'the empty and the delete are published');
    }

    /**
     * Reconciliation (spec 141 T097). Contract §Institution logo: a trashed
     * row is restored and rewritten "and save (one bridged publish)". A
     * restore() followed by a save() is two publishes, the first carrying the
     * emptied row with its old served id.
     */
    #[Test]
    public function a_cleaned_up_logo_comes_back_at_the_next_check_after_relinking_in_one_publish(): void
    {
        $this->bridge = $this->enableRecordingBridge();
        $item = $this->syncAddresses([]);
        $this->scriptHealthWithLogo();
        $this->assertSame(0, $this->runHealthCheck());
        $this->removeLink($item, keepData: false);
        $this->tend();
        $this->assertNotNull(PlaidInstitutionLogo::withTrashed()->sole()->deleted_at, 'premise: cleaned up after the last link went');

        $this->secondLink();
        $this->travel(25)->hours();
        $this->bridge->reset();
        $this->assertSame(0, $this->runHealthCheck());

        $row = PlaidInstitutionLogo::withTrashed()->sole();
        $this->assertNull($row->deleted_at, 'restored');
        $this->assertGreaterThan(0, (int) $row->byte_size);
        $payloads = $this->bridge->payloadsFor('plaid_institution_logos');
        $this->assertCount(1, $payloads, 'restored and rewritten in one publish');
        $this->assertArrayHasKey('deleted_at', $payloads[0]['tableData']);
        $this->assertNull($payloads[0]['tableData']['deleted_at']);
        $this->assertSame($row->served_id, $payloads[0]['tableData']['served_id']);
        $this->assertNotSame('', (string) $payloads[0]['tableData']['data']);
    }

    #[Test]
    public function that_logo_is_kept_while_another_link_to_the_institution_remains(): void
    {
        $item = $this->syncAddresses([]);
        $this->secondLink();
        $this->scriptHealthWithLogo();
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(1, PlaidInstitutionLogo::count(), 'premise: the health check kept one logo for both links');
        $before = PlaidInstitutionLogo::sole()->only(['served_id', 'byte_size', 'data', 'deleted_at']);

        $this->removeLink($item, keepData: false);
        $this->tend();

        $row = PlaidInstitutionLogo::withTrashed()->sole();
        $this->assertEquals($before, $row->only(['served_id', 'byte_size', 'data', 'deleted_at']), 'untouched while a live link remains');
    }
}
