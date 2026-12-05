<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Feature\Concerns\StoresLogoBytes;
use Tests\TestCase;

/**
 * FR-016, SC-008, QS §10: the node's logo storage stays inside its budget.
 * The one formula is
 *   (merchant image bytes + non-deleted institution logo bytes) + logo_max_bytes
 *     <= logo_storage_bytes - logo_institution_reserve_bytes
 * used before a fetch is queued and again when the picture is stored. A small
 * budget (see StoresLogoBytes::smallBudget) lets a few hundred kilobytes fill
 * it. Everything runs through `plaid:tend-logos` and the queue.
 *
 * Red/green record (tasks.md T052): only the "cleanup frees space" case needs
 * the Phase 4 cleanup; the rest pin the budget checks Phase 3 already made.
 */
class LogoStorageBudgetTest extends TestCase
{
    use LogoJourneys, StoresLogoBytes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
        $this->smallBudget();
    }

    /** A live address whose stored picture is $bytes bytes. @return string the address */
    private function fillMerchantBytes(string $url, int $bytes): string
    {
        $this->storedRow($url, $this->imageRow($bytes));

        return $url;
    }

    #[Test]
    public function a_full_store_claims_nothing_downloads_nothing_and_uses_no_attempt(): void
    {
        $filler = $this->cdn->url('/filler.png');
        $target = $this->cdn->url('/target.png');
        $this->syncAddresses([$filler, $target]);
        $this->fillMerchantBytes($filler, 300000);

        $this->tendRepeatedly(5, 2);

        $this->assertLogoOutcome($target, 'pending', null, attempts: 0, message: 'the target was discovered but never claimed');
        $this->assertNull($this->rowOf($target)->claim_token);
        $this->assertSame(0, $this->cdn->requestCount(), 'nothing was downloaded');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(300000, DB::table('plaid_logo_images')->sum('byte_size'), 'the store did not grow');
    }

    #[Test]
    public function after_cleanup_frees_space_fetching_resumes(): void
    {
        $filler = $this->cdn->url('/filler.png');
        $target = $this->cdn->url('/target.png');
        $this->syncAddresses([$filler, $target]);
        $this->fillMerchantBytes($filler, 300000);
        $this->tendRepeatedly(2, 1);
        $this->assertSame(0, $this->cdn->requestCount(), 'premise: full, so no fetch');

        // The filler's address disappears from every live transaction.
        DB::table('plaid_transactions')->where('logo_url', $filler)->update(['deleted_at' => now()->toDateTimeString()]);
        $this->tendRepeatedly(3, 1);

        $this->assertSame(0, DB::table('plaid_logo_images')->where('byte_size', 300000)->count(), 'cleanup freed the filler');
        $this->assertLogoOutcome($target, 'stored', null, attempts: 1);
        $this->assertSame(1, $this->cdn->requestCount('/target.png'));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_budget_filled_between_claim_and_store_gives_retrying_storage_full_and_counts_an_attempt(): void
    {
        $target = $this->cdn->url('/late.png');
        $this->syncAddresses([$target]);

        // Another writer fills the store after this job's claim and before its store transaction.
        $filled = false;
        DB::listen(function ($query) use (&$filled) {
            if (!$filled && str_starts_with($query->sql, 'update "plaid_merchant_logos"') && str_contains($query->sql, 'attempts + 1')) {
                $filled = true;
                $this->imageRow(499999);
            }
        });

        $this->travel(1)->minutes();
        $this->tend();
        $this->assertSame(['FetchMerchantLogoJob'], $this->queuedJobNames(), 'premise: there was room when tend queued the job');
        $this->workQueueOnce();

        $this->assertTrue($filled, 'premise: the budget was filled after the claim');
        $this->assertLogoOutcome($target, 'retrying', 'storage_full', attempts: 1);
        $this->assertNull($this->rowOf($target)->image_id);
        $this->assertSame(1, DB::table('plaid_logo_images')->count(), 'only the other writer\'s picture is stored');
        $this->assertSame(1, $this->cdn->requestCount('/late.png'));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function institution_logos_count_towards_usage_and_a_soft_deleted_one_does_not(): void
    {
        $target = $this->cdn->url('/target.png');
        $this->syncAddresses([$target]);
        // Referenced by the user's link, so cleanup leaves it alone.
        $logo = $this->institutionLogoRow((string) $this->user->id, 'ins_fixture_1', 400000);

        $this->tendRepeatedly(3, 1);
        $this->assertLogoOutcome($target, 'pending', null, attempts: 0, message: 'no merchant bytes at all, yet institution bytes fill the budget');
        $this->assertSame(0, $this->cdn->requestCount());

        $logo->delete();
        $this->tendRepeatedly(3, 1);

        $this->assertLogoOutcome($target, 'stored', null, attempts: 1, message: 'a soft-deleted institution logo no longer counts');
    }

    #[Test]
    public function peer_overshoot_shrinks_merchant_room_and_the_total_never_exceeds_the_store(): void
    {
        // Reserve 100,000 but a peer's bridge blocks brought 150,000 of institution logos.
        // Room for a fetch needs merchant + 150,000 + 262,144 <= 500,000, so merchant <= 87,856.
        $this->institutionLogoRow((string) $this->user->id, 'ins_fixture_1', 150000);

        $filler = $this->cdn->url('/filler.png');
        $target = $this->cdn->url('/target.png');
        $this->syncAddresses([$filler, $target]);
        $fillerImage = $this->imageRow(90000);
        $this->storedRow($filler, $fillerImage);

        $this->tendRepeatedly(3, 1);
        $this->assertLogoOutcome($target, 'pending', null, attempts: 0, message: 'merchant 90,000 + institution 150,000 is over the shrunken room');
        $this->assertSame(0, $this->cdn->requestCount());

        // With the same merchant bytes and only the reserve's worth of institution bytes, there is room.
        DB::table('plaid_institution_logos')->update(['byte_size' => 100000]);
        $this->tendRepeatedly(3, 1);
        $this->assertLogoOutcome($target, 'stored', null, attempts: 1, message: 'institution bytes within the reserve leave room');

        $total = (int) DB::table('plaid_logo_images')->sum('byte_size') + (int) DB::table('plaid_institution_logos')->whereNull('deleted_at')->sum('byte_size');
        $this->assertLessThanOrEqual(600000, $total, 'the total stays inside logo_storage_bytes');
    }

    #[Test]
    public function institution_bytes_that_arrive_mid_fetch_make_the_store_refuse_the_picture(): void
    {
        // A peer's block lands mid-fetch and takes institution bytes to within a byte of the
        // ceiling (500,000): the 64x64 picture that was about to be stored no longer fits.
        $this->institutionLogoRow((string) $this->user->id, 'ins_fixture_1', 100000);
        $target = $this->cdn->url('/tight.png');
        $this->syncAddresses([$target]);

        $overshot = false;
        DB::listen(function ($query) use (&$overshot) {
            if (!$overshot && str_starts_with($query->sql, 'update "plaid_merchant_logos"') && str_contains($query->sql, 'attempts + 1')) {
                $overshot = true;
                DB::table('plaid_institution_logos')->update(['byte_size' => 499999]);
            }
        });

        $this->travel(1)->minutes();
        $this->tend();
        $this->workQueueOnce();

        $this->assertTrue($overshot);
        $this->assertLogoOutcome($target, 'retrying', 'storage_full', attempts: 1);
        $this->assertSame(0, DB::table('plaid_logo_images')->count());
    }
}
