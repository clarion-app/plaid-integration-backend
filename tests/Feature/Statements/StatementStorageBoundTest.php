<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Http\Resources\StatementResource;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The bound on what the node keeps (G22, FR-026): the claim's conservative
 * gate and its edge, the record's exact check, what the screens say while
 * the store is full, and the hourly (never weekly) wait that follows a full
 * store. Usage is the encrypted bytes on disk of the stored downloads; the
 * documents come from the stand-in, or from the scripted transport where a
 * second link must store while the first is in transfer.
 */
class StatementStorageBoundTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';
    private const CAP = 1048576;

    private User $owner;
    private User $other;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        config(['plaid-integration.statements_max_document_bytes' => self::CAP]);
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->sentinelCredentials($this->other);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->holdReservationsPastATransfer();
    }

    /** The most a file can exceed its plaintext, for the cap in force. */
    private function overhead(): int
    {
        return 68 + 21 * ((int) ceil(self::CAP / 65536) + 1);
    }

    /** The command, then a worker for a job it queued, if it queued one. */
    private function step(): void
    {
        $this->runStatementCheck();
        if ($this->queuedDownloadJobs() > 0) {
            $this->workStatementQueueOnce();
        }
    }

    private function usage(): int
    {
        return (int) DB::table('plaid_statement_downloads')->where('outcome', 'stored')->sum('file_bytes');
    }

    private function block(string $itemId): array
    {
        return $this->statementLinkOf($this->owner, $itemId)['statements'];
    }

    /** A link with one document stored; returns [link id, stand-in]. */
    private function linkWithOneStored(): array
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $server = $this->downloadStandIn();
        $this->step();
        $this->assertCount(1, $this->plaidIdsInState('stored'), 'premise: one document is stored');

        return [$itemId, $server];
    }

    #[Test]
    public function with_no_room_the_claim_asks_plaid_for_nothing_keeps_every_document_and_the_screens_say_the_store_is_full(): void
    {
        [$itemId, $server] = $this->linkWithOneStored();
        $stored = self::STAND_IN_ORDER[0];
        $listing = $this->storeListing();
        $asked = count($this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH));
        config(['plaid-integration.statements_storage_bytes' => $this->usage() + self::CAP + $this->overhead() - 1]);

        $this->step();

        $this->assertSame($asked, count($this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH)), 'Plaid was not asked for a download that could not be kept');
        $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($check->storage_full_at, 'the link is marked full');
        $block = $this->block($itemId);
        $this->assertSame(StatementStatus::STATE_STORAGE_FULL, $block['state']);
        $this->assertSame(StatementStatus::STORAGE_FULL_MESSAGE, $block['message']);
        $this->assertSame(StatementStatus::STORAGE_FULL_MESSAGE, $this->listStatements($this->owner)['links'][0]['status']['message'], 'GET /statements says the same');
        $waiting = $this->statementRowOf($this->owner, self::STAND_IN_ORDER[1]);
        $document = $this->statementAccountIn($this->listStatements($this->owner), $this->owner, 'acc-card')['statements'][0]['document'];
        $this->assertSame(['state' => 'waiting', 'message' => StatementResource::WAITING_MESSAGE, 'bytes' => null, 'stored_at' => null, 'openable' => false], $document, 'waiting statements keep "waiting"');
        $this->assertSame('waiting', $waiting['document_state']);
        $this->assertSame($listing, $this->storeListing(), 'no stored document was deleted to make room');
        $this->documentOf($this->owner, $stored)->assertOk();
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function raising_the_bound_resumes_downloads_and_the_next_stored_document_clears_the_mark(): void
    {
        [$itemId, $server] = $this->linkWithOneStored();
        config(['plaid-integration.statements_storage_bytes' => $this->usage() + self::CAP + $this->overhead() - 1]);
        $this->step();
        $this->assertNotNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('storage_full_at'), 'premise: full');
        $asked = count($this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH));

        config(['plaid-integration.statements_storage_bytes' => 5368709120]);
        $this->step();

        $this->assertSame($asked + 1, count($this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH)), 'downloads resumed at the next run');
        $this->assertCount(2, $this->plaidIdsInState('stored'));
        $this->assertNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('storage_full_at'), 'the stored document cleared the mark');
        $this->assertNotSame(StatementStatus::STATE_STORAGE_FULL, $this->block($itemId)['state']);
    }

    #[Test]
    public function the_gate_edge_refuses_one_byte_short_of_the_cap_plus_overhead_and_claims_at_exactly_that_and_a_cap_sized_document_fits(): void
    {
        $itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $server = $this->downloadStandIn(['mode' => 'statement_pdf', 'size' => self::CAP]);
        $this->listOnly($server, self::STAND_IN_ORDER[2]);
        $room = self::CAP + $this->overhead();

        config(['plaid-integration.statements_storage_bytes' => $room - 1]);
        $this->step();
        $this->assertSame([], $this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH), 'one byte short: the stand-in sees no download');
        $this->assertNotNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->value('storage_full_at'));

        config(['plaid-integration.statements_storage_bytes' => $room]);
        $this->step();

        $this->assertCount(1, $this->statementRequests($server, self::STATEMENTS_DOWNLOAD_PATH), 'at exactly cap + overhead it claims');
        $this->assertSame([self::STAND_IN_ORDER[2]], $this->plaidIdsInState('stored'), 'and a cap-sized document is stored');
        $this->assertLessThanOrEqual($room, $this->usage(), 'without crossing the bound');
        $this->assertSame(self::CAP, (int) $this->statementRowOf($this->owner, self::STAND_IN_ORDER[2])['document_bytes']);
    }

    /**
     * Two links of two owners, one statement each, answered by the scripted
     * transport. While the first document is in transfer the claim lapses
     * (161 s) and the other link's job runs and stores first, so the first
     * record meets a store that no longer has room.
     *
     * @return array{0: string, 1: string, 2: array} the link in transfer, the link that stores first, what the callback saw
     */
    private function raceForTheLastRoom(): array
    {
        $links = [
            'a' => $this->linkStatementsLink($this->owner, $this->plaid, 'a'),
            'b' => $this->linkStatementsLink($this->other, $this->plaid, 'b'),
        ];
        $this->recordStatementConsent(array_values($links));
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [PlaidResponses::statement('stmt-'.$key.'-1', 3, 2026, '2026-04-01')]),
            ]);
        });
        config(['plaid-integration.statements_storage_bytes' => self::CAP + $this->overhead()]);
        $seen = ['jobs_for_other' => null];
        $inTransfer = null;
        $this->answerStatementPdf($this->plaid, function (string $plaidId) use (&$inTransfer, &$seen, $links) {
            if ($inTransfer === null) {
                $inTransfer = $plaidId;
                $this->travelTo(Carbon::now()->addSeconds(161));
                $otherKey = $plaidId === 'stmt-a-1' ? 'b' : 'a';
                $seen['other'] = $otherKey;
                $seen['answer'] = $this->app->make(SyncDispatcher::class)->requestStatementDownload($links[$otherKey]);
                $this->workStatementQueueOnce();
            }

            return PlaidResponses::statementPdf(600000, $plaidId);
        });

        $this->runStatementCheck();
        $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: one job queued for the first link');
        $this->workStatementQueueOnce();
        $this->assertSame('queued', $seen['answer'] ?? null, 'premise: the other link\'s request went through once the claim had lapsed');

        $first = $inTransfer === 'stmt-a-1' ? 'a' : 'b';

        return [$links[$first], $links[$seen['other']], [$first, $seen['other'], $inTransfer]];
    }

    #[Test]
    public function a_record_that_would_cross_the_bound_is_refused_with_the_file_deleted_the_statement_waiting_and_the_attempt_not_counted(): void
    {
        [$inTransfer, $stored, [$firstKey, $storedKey, $plaidId]] = $this->raceForTheLastRoom();

        $storedOwner = $storedKey === 'a' ? $this->owner : $this->other;
        $firstOwner = $firstKey === 'a' ? $this->owner : $this->other;
        $this->assertSame('stored', $this->statementRowOf($storedOwner, 'stmt-'.$storedKey.'-1')['document_state'], 'the other link stored first');
        $this->assertSame('waiting', $this->statementRowOf($firstOwner, $plaidId)['document_state'], 'the statement stays waiting');
        $row = $this->downloadRowOf($firstOwner, $plaidId);
        $this->assertSame('storage_full', $row['outcome']);
        $this->assertSame(0, (int) $row['attempts'], 'waiting for room is not an attempt at the document');
        $this->assertNull($row['file_name']);
        $this->assertCount(1, $this->storeListing(), 'the refused file was deleted: only the stored one remains');
        $this->assertLessThanOrEqual(self::CAP + $this->overhead(), $this->usage(), 'usage never exceeds the bound');
        $this->assertNotNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $inTransfer)->value('storage_full_at'));
        $this->assertNoFailedJobs();
    }

    #[Test]
    public function that_statement_is_due_again_at_exactly_an_hour_and_is_downloaded_once_there_is_room(): void
    {
        [$inTransfer, $stored, [$firstKey, , $plaidId]] = $this->raceForTheLastRoom();
        $firstOwner = $firstKey === 'a' ? $this->owner : $this->other;
        $refusedAt = Carbon::now();
        $row = $this->downloadRowOf($firstOwner, $plaidId);
        $this->assertSame($refusedAt->copy()->addSeconds(3600)->toDateTimeString(), Carbon::parse($row['next_attempt_at'])->toDateTimeString(), 'due an hour after the refusal');
        config(['plaid-integration.statements_storage_bytes' => 5368709120]);
        $asked = count($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH));

        $this->travelTo($refusedAt->copy()->addSeconds(3599));
        $this->step();
        $this->assertSame($asked, count($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH)), 'not due at +3599 s');

        $this->travelTo($refusedAt->copy()->addSeconds(3600));
        $this->step();
        $this->assertSame($asked + 1, count($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH)), 'due at +3600 s');
        $this->assertSame('stored', $this->statementRowOf($firstOwner, $plaidId)['document_state']);
        $this->assertNull(DB::table('plaid_statement_checks')->where('plaid_item_id', $inTransfer)->value('storage_full_at'));
    }

    #[Test]
    public function over_a_day_of_a_full_store_a_statement_is_asked_for_at_most_once_an_hour_and_never_reaches_the_weekly_ladder(): void
    {
        [$inTransfer, $stored, [$firstKey, , $plaidId]] = $this->raceForTheLastRoom();
        $firstOwner = $firstKey === 'a' ? $this->owner : $this->other;
        $start = Carbon::now();
        $before = count($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH));
        $times = [];

        for ($minute = 1; $minute <= 24 * 60; $minute += 10) {
            $this->travelTo($start->copy()->addMinutes($minute));
            $this->step();
            $row = $this->downloadRowOf($firstOwner, $plaidId);
            $this->assertSame(0, (int) $row['attempts'], 'minute '.$minute.': never counted as an attempt');
            $this->assertLessThanOrEqual(
                $start->copy()->addMinutes($minute)->getTimestamp() + 3600,
                Carbon::parse($row['next_attempt_at'])->getTimestamp(),
                'minute '.$minute.': never further away than an hour, so never the weekly wait'
            );
        }

        $log = $this->statementRequestTimes($this->plaid, self::STATEMENTS_DOWNLOAD_PATH);
        $after = array_slice($log, $before);
        for ($i = 1; $i < count($after); $i++) {
            $this->assertGreaterThanOrEqual(3600, $after[$i] - $after[$i - 1], 'asked for at most once an hour');
        }
        $this->assertLessThanOrEqual(24, count($after), 'at most one request an hour for the day');
        $this->assertNoFailedJobs();
    }
}
