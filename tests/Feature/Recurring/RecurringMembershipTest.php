<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Which transactions a stream shows, as downloads change them (spec 143 G13,
 * SC-004, FR-011, US3 scenarios 1 to 3, QS §4). Every transaction is built by
 * a real download job reading Plaid's /transactions/sync (added, modified,
 * removed, `pending_transaction_id`); the streams come from the real
 * `plaid:check-recurring`; nothing under test is replaced.
 */
class RecurringMembershipTest extends TestCase
{
    use ChecksRecurring;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function txId(string $plaidId, ?User $user = null): string
    {
        return DeterministicId::transaction((string) ($user ?? $this->owner)->id, $plaidId);
    }

    /** @return list<string> ids of the transactions the stream's detail lists, in the order given */
    private function detailIds(string $plaidStreamId): array
    {
        $detail = $this->recurringDetail($this->owner, $this->streamUuid($this->owner, $plaidStreamId))->assertOk();

        return array_column($detail->json('data.transactions'), 'id');
    }

    /** @return array<string, array> the detail's transaction rows keyed by id */
    private function detailRows(string $plaidStreamId): array
    {
        $rows = [];
        $detail = $this->recurringDetail($this->owner, $this->streamUuid($this->owner, $plaidStreamId))->assertOk();
        foreach ($detail->json('data.transactions') as $row) {
            $rows[$row['id']] = $row;
        }

        return $rows;
    }

    /** @param list<string> $ids */
    private function streamOf(string $streamId, array $ids, array $extra = []): array
    {
        return PlaidResponses::stream($extra + [
            'stream_id'       => $streamId,
            'description'     => 'GYM '.$streamId,
            'transaction_ids' => $ids,
        ]);
    }

    /** Ask Plaid again, past the hourly gate, after the downloads have moved the change counter. */
    private function askAgain(): void
    {
        $this->travel(3601)->seconds();
        $this->runRecurringCheck();
    }

    /** A link holding two posted payments and one pending one; one stream names all three. Returns the item id. */
    private function linkWithPending(array $extraHeld = [], array $streamIds = ['gym-1', 'gym-2', 'gym-pending']): string
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, array_merge([
            PlaidResponses::transaction('gym-1', 'acc-1', amount: 30, date: '2026-10-01', name: 'GYM', merchantName: 'Gym'),
            PlaidResponses::transaction('gym-2', 'acc-1', amount: 30, date: '2026-11-01', name: 'GYM', merchantName: 'Gym'),
            PlaidResponses::transaction('gym-pending', 'acc-1', amount: 30, date: '2026-12-01', name: 'GYM', merchantName: 'Gym', pending: true),
        ], $extraHeld));
        $this->answerStreams($this->plaid, [], [$this->streamOf('GYM', $streamIds)]);
        $this->runRecurringCheck();

        return $itemId;
    }

    /** The posted version of the pending payment, as Plaid sends it. */
    private function posted(?string $logoUrl = null): array
    {
        return PlaidResponses::transaction('gym-posted', 'acc-1', amount: 30, date: '2026-12-02', name: 'GYM', merchantName: 'Gym', pendingTransactionId: 'gym-pending', logoUrl: $logoUrl);
    }

    private function download(string $itemId, array $added = [], array $removed = [], array $modified = [], string $cursor = 'cursor-two-2'): void
    {
        $this->syncAgain($itemId, $this->plaid, [
            PlaidResponses::syncPage(added: $added, modified: $modified, removed: $removed, nextCursor: $cursor),
        ], $this->twoAccounts());
    }

    #[Test]
    public function a_pending_payment_replaced_by_its_posted_version_is_listed_once_as_the_posted_one_before_the_next_streams_request(): void
    {
        $itemId = $this->linkWithPending();

        $before = $this->detailRows('GYM');
        $this->assertSame([$this->txId('gym-pending'), $this->txId('gym-2'), $this->txId('gym-1')], array_keys($before), 'premise: the pending payment is listed while it is pending');
        $this->assertTrue($before[$this->txId('gym-pending')]['pending'], 'premise: shown as pending');
        $this->assertCount(1, $this->streamRequests($this->plaid), 'premise: one streams request so far');

        // Plaid sends the posted row naming the pending one, and removes the pending one.
        $this->download($itemId, added: [$this->posted()], removed: ['gym-pending']);

        $rows = $this->detailRows('GYM');
        $this->assertSame([$this->txId('gym-posted'), $this->txId('gym-2'), $this->txId('gym-1')], array_keys($rows), 'the posted row once, in the pending one\'s place, with no streams request in between');
        $this->assertFalse($rows[$this->txId('gym-posted')]['pending']);
        $this->assertCount(1, $this->streamRequests($this->plaid), 'the detail read asked Plaid nothing');
    }

    #[Test]
    public function while_both_the_pending_and_the_posted_row_exist_only_the_posted_one_is_listed(): void
    {
        $itemId = $this->linkWithPending();

        // The posted row has arrived; the pending one is not yet removed.
        $this->download($itemId, added: [$this->posted()]);
        $this->assertSame(2, DB::table('plaid_transactions')->whereIn('plaid_transaction_id', ['gym-pending', 'gym-posted'])->whereNull('deleted_at')->count(), 'premise: both rows exist');

        $ids = $this->detailIds('GYM');
        $this->assertContains($this->txId('gym-posted'), $ids, 'the posted row is listed');
        $this->assertNotContains($this->txId('gym-pending'), $ids, 'the pending row is not listed beside it');
        $this->assertSame(3, count($ids), 'three payments, not four');
    }

    #[Test]
    public function an_answer_naming_both_the_pending_and_the_posted_id_still_lists_one_row(): void
    {
        $itemId = $this->linkWithPending();
        $this->download($itemId, added: [$this->posted()]);

        $this->answerStreams($this->plaid, [], [$this->streamOf('GYM', ['gym-1', 'gym-2', 'gym-pending', 'gym-posted'])]);
        $this->askAgain();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'premise: Plaid was asked again');

        $ids = $this->detailIds('GYM');
        $this->assertSame([$this->txId('gym-posted'), $this->txId('gym-2'), $this->txId('gym-1')], $ids, 'each payment once, the posted one for the pair');
        $this->assertSame(count($ids), count(array_unique($ids)), 'no row twice');
    }

    #[Test]
    public function after_the_next_answer_names_the_posted_id_the_posted_row_is_still_listed_once(): void
    {
        $itemId = $this->linkWithPending();
        $this->download($itemId, added: [$this->posted()], removed: ['gym-pending']);

        $this->answerStreams($this->plaid, [], [$this->streamOf('GYM', ['gym-1', 'gym-2', 'gym-posted'])]);
        $this->askAgain();
        $this->assertCount(2, $this->streamRequests($this->plaid), 'premise: Plaid was asked again');

        $this->assertSame([$this->txId('gym-posted'), $this->txId('gym-2'), $this->txId('gym-1')], $this->detailIds('GYM'));
    }

    #[Test]
    public function a_member_removed_by_a_download_disappears_and_nothing_takes_its_place(): void
    {
        $itemId = $this->linkWithPending();

        $this->download($itemId, removed: ['gym-1']);

        $this->assertSame([$this->txId('gym-pending'), $this->txId('gym-2')], $this->detailIds('GYM'), 'only the removed payment is gone, with no placeholder');
        $this->assertSame(1, DB::table('plaid_transactions')->where('plaid_transaction_id', 'gym-1')->whereNotNull('deleted_at')->count(), 'premise: the download soft-deleted it');
    }

    #[Test]
    public function an_id_not_yet_downloaded_is_absent_and_appears_once_a_download_brings_it(): void
    {
        $itemId = $this->linkWithPending(streamIds: ['gym-1', 'gym-2', 'gym-pending', 'gym-later']);

        $this->assertNotContains($this->txId('gym-later'), $this->detailIds('GYM'), 'not held yet: not listed');
        $this->assertCount(3, $this->detailIds('GYM'));

        $this->download($itemId, added: [PlaidResponses::transaction('gym-later', 'acc-1', amount: 30, date: '2026-12-04', name: 'GYM', merchantName: 'Gym')]);

        $ids = $this->detailIds('GYM');
        $this->assertSame($this->txId('gym-later'), $ids[0], 'the download that brings it makes it appear, newest first');
        $this->assertCount(4, $ids);
        $this->assertCount(1, $this->streamRequests($this->plaid), 'with no further streams request');
    }

    #[Test]
    public function a_transaction_in_two_streams_is_listed_in_both(): void
    {
        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, [
            PlaidResponses::transaction('shared-1', 'acc-1', amount: 12, date: '2026-11-05', name: 'BUNDLE'),
            PlaidResponses::transaction('only-a', 'acc-1', amount: 12, date: '2026-11-04', name: 'BUNDLE'),
            PlaidResponses::transaction('only-b', 'acc-1', amount: 12, date: '2026-11-03', name: 'BUNDLE'),
        ]);
        $this->assertNotSame('', $itemId);
        $this->answerStreams($this->plaid, [], [
            $this->streamOf('STREAM-A', ['shared-1', 'only-a']),
            $this->streamOf('STREAM-B', ['shared-1', 'only-b']),
        ]);
        $this->runRecurringCheck();

        $this->assertSame([$this->txId('shared-1'), $this->txId('only-a')], $this->detailIds('STREAM-A'));
        $this->assertSame([$this->txId('shared-1'), $this->txId('only-b')], $this->detailIds('STREAM-B'));
    }

    #[Test]
    public function a_payment_removed_and_then_added_again_is_listed_again(): void
    {
        $itemId = $this->linkWithPending();

        $this->download($itemId, removed: ['gym-1'], cursor: 'cursor-two-2');
        $this->assertNotContains($this->txId('gym-1'), $this->detailIds('GYM'), 'premise: gone while removed');

        $this->download($itemId, added: [PlaidResponses::transaction('gym-1', 'acc-1', amount: 30, date: '2026-10-01', name: 'GYM', merchantName: 'Gym')], cursor: 'cursor-two-3');

        $this->assertSame([$this->txId('gym-pending'), $this->txId('gym-2'), $this->txId('gym-1')], $this->detailIds('GYM'));
    }

    #[Test]
    public function another_users_transactions_never_appear_even_with_the_same_plaid_ids(): void
    {
        $itemId = $this->linkWithPending();

        // The other user holds a payment with the same Plaid id as one the stream names,
        // and the posted replacement of the stream's pending payment.
        $other = $this->makeUser();
        $this->sentinelCredentials($other);
        $this->answerStreamsWith($this->plaid, fn (array $body) => ($body['access_token'] ?? '') === $this->accessTokenFor('other')
            ? PlaidResponses::recurringGet([], [])
            : PlaidResponses::recurringGet([], [$this->streamOf('GYM', ['gym-1', 'gym-2', 'gym-pending'])]));
        $otherItem = $this->linkForRecurring($other, $this->plaid, 'other');
        $this->syncAgain($otherItem, $this->plaid, [
            PlaidResponses::syncPage(added: [
                PlaidResponses::transaction('gym-1', 'acc-other', amount: 99, date: '2026-12-03', name: 'OTHER USERS GYM'),
                PlaidResponses::transaction('other-posted', 'acc-other', amount: 99, date: '2026-12-03', name: 'OTHER USERS POSTED', pendingTransactionId: 'gym-pending'),
            ], nextCursor: 'cursor-other-2'),
        ], [PlaidResponses::account('acc-other', mask: $this->maskFor('other'))]);
        $this->assertSame(2, DB::table('plaid_transactions')->where('user_id', (string) $other->id)->whereIn('plaid_transaction_id', ['gym-1', 'other-posted'])->count(), 'premise: the other user holds them');

        $this->download($itemId, added: [$this->posted()], removed: ['gym-pending']);

        $ids = $this->detailIds('GYM');
        $this->assertSame([$this->txId('gym-posted'), $this->txId('gym-2'), $this->txId('gym-1')], $ids, 'only the owner\'s rows');
        $this->assertNotContains($this->txId('gym-1', $other), $ids);
        $this->assertNotContains($this->txId('other-posted', $other), $ids);
    }

    #[Test]
    public function the_list_logo_follows_the_posted_replacement_of_the_newest_pending_member(): void
    {
        $pendingUrl = 'https://logos.example.test/gym-pending.png';
        $postedUrl = 'https://logos.example.test/gym-posted.png';
        $pendingImage = (string) Str::uuid();
        $postedImage = (string) Str::uuid();

        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, [
            PlaidResponses::transaction('gym-1', 'acc-1', amount: 30, date: '2026-11-01', name: 'GYM'),
            PlaidResponses::transaction('gym-pending', 'acc-1', amount: 30, date: '2026-12-01', name: 'GYM', pending: true, logoUrl: $pendingUrl),
        ]);
        foreach ([$pendingUrl => $pendingImage, $postedUrl => $postedImage] as $url => $image) {
            DB::table('plaid_merchant_logos')->updateOrInsert(['url' => $url], [
                'id' => (string) Str::uuid(), 'status' => 'stored', 'attempts' => 0, 'image_id' => $image,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->answerStreams($this->plaid, [], [$this->streamOf('GYM', ['gym-1', 'gym-pending'])]);
        $this->runRecurringCheck();

        $logo = fn () => $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'))[$this->streamUuid($this->owner, 'GYM')]['logo_id'];
        $this->assertSame($pendingImage, $logo(), 'premise: the pending member\'s logo while it is pending');

        $this->download($itemId, added: [$this->posted($postedUrl)], removed: ['gym-pending']);

        $this->assertSame($postedImage, $logo(), 'the posted replacement\'s logo, before the next streams request');
        $this->assertCount(1, $this->streamRequests($this->plaid));
    }

    /** Spec 143 reconciliation: the detail's logo_id follows the same rule as the list's (API RecurringStream `logo_id`). */
    #[Test]
    public function the_detail_shows_the_same_logo_as_the_list_after_the_newest_pending_member_is_replaced(): void
    {
        $pendingUrl = 'https://logos.example.test/gym-pending.png';
        $postedUrl = 'https://logos.example.test/gym-posted.png';
        $pendingImage = (string) Str::uuid();
        $postedImage = (string) Str::uuid();

        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, [
            PlaidResponses::transaction('gym-1', 'acc-1', amount: 30, date: '2026-11-01', name: 'GYM'),
            PlaidResponses::transaction('gym-pending', 'acc-1', amount: 30, date: '2026-12-01', name: 'GYM', pending: true, logoUrl: $pendingUrl),
        ]);
        foreach ([$pendingUrl => $pendingImage, $postedUrl => $postedImage] as $url => $image) {
            DB::table('plaid_merchant_logos')->updateOrInsert(['url' => $url], [
                'id' => (string) Str::uuid(), 'status' => 'stored', 'attempts' => 0, 'image_id' => $image,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->answerStreams($this->plaid, [], [$this->streamOf('GYM', ['gym-1', 'gym-pending'])]);
        $this->runRecurringCheck();
        $streamId = $this->streamUuid($this->owner, 'GYM');
        $detailLogo = fn () => $this->recurringDetail($this->owner, $streamId)->assertOk()->json('data.logo_id');
        $this->assertSame($pendingImage, $detailLogo(), 'premise: the pending member\'s logo in the detail while it is pending');

        $this->download($itemId, added: [$this->posted($postedUrl)], removed: ['gym-pending']);

        $listLogo = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'))[$streamId]['logo_id'];
        $this->assertSame($postedImage, $listLogo, 'premise: the list shows the posted replacement\'s logo');
        $this->assertSame($listLogo, $detailLogo(), 'the detail shows the list\'s logo: the posted replacement\'s, before the next streams request');
        $this->assertCount(1, $this->streamRequests($this->plaid));
    }

    /** Spec 143 reconciliation: a superseded pending row lends its logo to neither the list nor the detail, even when it is dated later. */
    #[Test]
    public function while_both_rows_exist_the_list_and_the_detail_take_the_posted_rows_logo_even_if_the_pending_one_is_dated_later(): void
    {
        $pendingUrl = 'https://logos.example.test/gym-pending-late.png';
        $postedUrl = 'https://logos.example.test/gym-posted-early.png';
        $pendingImage = (string) Str::uuid();
        $postedImage = (string) Str::uuid();

        $itemId = $this->linkTwoAccounts($this->owner, $this->plaid, [
            PlaidResponses::transaction('gym-1', 'acc-1', amount: 30, date: '2026-11-01', name: 'GYM'),
            PlaidResponses::transaction('gym-pending', 'acc-1', amount: 30, date: '2026-12-03', name: 'GYM', pending: true, logoUrl: $pendingUrl),
        ]);
        foreach ([$pendingUrl => $pendingImage, $postedUrl => $postedImage] as $url => $image) {
            DB::table('plaid_merchant_logos')->updateOrInsert(['url' => $url], [
                'id' => (string) Str::uuid(), 'status' => 'stored', 'attempts' => 0, 'image_id' => $image,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->answerStreams($this->plaid, [], [$this->streamOf('GYM', ['gym-1', 'gym-pending'])]);
        $this->runRecurringCheck();

        // The posted row arrives dated before the pending one; the pending one is not removed yet.
        $this->download($itemId, added: [PlaidResponses::transaction('gym-posted', 'acc-1', amount: 30, date: '2026-12-01', name: 'GYM', pendingTransactionId: 'gym-pending', logoUrl: $postedUrl)]);
        $this->assertSame(2, DB::table('plaid_transactions')->whereIn('plaid_transaction_id', ['gym-pending', 'gym-posted'])->whereNull('deleted_at')->count(), 'premise: both rows exist');

        $streamId = $this->streamUuid($this->owner, 'GYM');
        $listLogo = $this->streamsByPlaidId($this->owner, $this->recurringList($this->owner)->assertOk()->json('data'))[$streamId]['logo_id'];
        $this->assertSame($postedImage, $listLogo, 'the list takes the posted row\'s logo, not the superseded pending row\'s');
        $this->assertSame($postedImage, $this->recurringDetail($this->owner, $streamId)->assertOk()->json('data.logo_id'), 'the detail agrees');
    }
}
