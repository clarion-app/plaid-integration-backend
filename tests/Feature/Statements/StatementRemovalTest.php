<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Removal and statements: a link removed with its data soft-deletes its
 * statements through the model (each published as a delete), deletes its
 * download rows and, after the commit, its files, and leaves another link's
 * statements alone; a download in flight and a list record that arrive after
 * the removal write nothing and leave no file; a link removed with its data
 * kept serves what is stored, says what was never downloaded is no longer
 * updated, and is never asked again; a statement the removed link held is
 * brought back, waiting, by another link of the owner that lists it. The
 * checks and downloads are the real command and queued job; every removal is
 * a DELETE over the HTTP kernel run by the queue worker, and the in-flight
 * cases make it from inside the transport while Plaid is answering.
 *
 * Link "a" lists a-march and a-april; link "b" lists b-march and b-april.
 */
class StatementRemovalTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';

    private const REMOVED_STATEMENT_SENTENCE = 'This statement was not downloaded and is no longer updated because the link was removed.';

    private const REMOVED_LINK_SENTENCE = 'Statements are no longer updated because the link was removed.';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    /** @var array<string, string> key => link id */
    private array $links = [];

    /** @var array<string, list<array{0: string, 1: int, 2: int}>> link key => [plaid statement id, month, year] Plaid lists for it */
    private array $listed = [];

    /** @var ?\Closure(string): void called with the link key when its list is asked */
    private ?\Closure $onList = null;

    /** @var ?\Closure(string): void called with the Plaid statement id when its document is asked */
    private ?\Closure $onDocument = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->plaid->routeAlways('/item/remove', fn () => PlaidResponses::itemRemove());
        foreach (['a', 'b'] as $key) {
            $this->links[$key] = $this->linkStatementsLink($this->owner, $this->plaid, $key);
        }
        $this->recordStatementConsent(array_values($this->links));
        $this->listed = [
            'a' => [['a-april', 4, 2026], ['a-march', 3, 2026]],
            'b' => [['b-april', 4, 2026], ['b-march', 3, 2026]],
        ];

        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $this->statementRequestLog[] = ['path' => self::STATEMENTS_LIST_PATH, 'at' => Carbon::now()->getTimestamp()];
            if ($this->onList !== null) {
                ($this->onList)($key);
            }

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', array_map(
                    fn (array $s) => PlaidResponses::statement($s[0], $s[1], $s[2], sprintf('%04d-%02d-28', $s[2], $s[1])),
                    $this->listed[$key],
                )),
            ]);
        });
        $this->answerStatementPdf($this->plaid, function (string $plaidId) {
            if ($this->onDocument !== null) {
                ($this->onDocument)($plaidId);
            }

            return PlaidResponses::statementPdf(3000, $plaidId);
        });
    }

    private function idOf(string $plaidId): string
    {
        return DeterministicId::statement((string) $this->owner->id, $plaidId);
    }

    /** Both links listed and every document stored; the premise of most cases. */
    private function storeEverything(): void
    {
        $this->runStatementDownloads();
        $this->assertNoFailedJobs();
        $this->assertSame(['a-april', 'a-march', 'b-april', 'b-march'], $this->plaidIdsInState('stored'), 'premise: four documents are stored');
        $this->assertCount(4, $this->storeListing(), 'premise: four files');
    }

    private function remove(string $key, bool $keepData): void
    {
        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links[$key].'?keep_data='.($keepData ? 'true' : 'false')))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    /** @return array{live: int, trashed: int} */
    private function statementRowsOf(string $key): array
    {
        return [
            'live'    => DB::table('plaid_statements')->where('plaid_item_id', $this->links[$key])->whereNull('deleted_at')->count(),
            'trashed' => DB::table('plaid_statements')->where('plaid_item_id', $this->links[$key])->whereNotNull('deleted_at')->count(),
        ];
    }

    /** @return list<string> the file names the link's download rows name, sorted, asserted to be some */
    private function filesOf(string $key): array
    {
        $names = DB::table('plaid_statement_downloads')->where('plaid_item_id', $this->links[$key])->whereNotNull('file_name')->pluck('file_name')->all();
        $this->assertNotEmpty($names, "filesOf: link {$key} has stored files");
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function deletesPublished(RecordingMultiChain $bridge): array
    {
        $ids = [];
        foreach ($bridge->payloadsFor('plaid_statements') as $entry) {
            if (($entry['tableData']['deleted_at'] ?? null) !== null) {
                $ids[] = (string) $entry['tableData']['id'];
            }
        }
        sort($ids);

        return $ids;
    }

    private function statementsRequestedFor(string $key, string $path): int
    {
        return count(array_filter(
            $this->statementRequests($this->plaid, $path),
            fn (array $body) => ($body['access_token'] ?? null) === $this->accessTokenFor($key),
        ));
    }

    // ---- removal with the data ------------------------------------------------------------------

    #[Test]
    public function removing_with_the_data_soft_deletes_the_links_statements_publishes_each_delete_once_deletes_its_download_rows_and_files_and_leaves_the_other_link_alone(): void
    {
        $this->storeEverything();
        $aIds = [$this->idOf('a-april'), $this->idOf('a-march')];
        sort($aIds);
        $aFiles = $this->filesOf('a');
        $bFiles = $this->filesOf('b');
        $bBefore = $this->statementSnapshot($this->links['b']);
        unset($bBefore['store']);
        $bridge = $this->enableRecordingBridge();
        $bridge->reset();

        $this->remove('a', keepData: false);

        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->links['a'])->trashed(), 'premise: the link is gone');
        $this->assertSame(['live' => 0, 'trashed' => 2], $this->statementRowsOf('a'), 'both statements are soft-deleted, not removed');
        $this->assertSame($aIds, $this->deletesPublished($bridge), 'each delete is published once');
        $this->assertSame(0, DB::table('plaid_statement_downloads')->where('plaid_item_id', $this->links['a'])->count(), 'no download row is left');
        $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $this->links['a'])->first();
        $this->assertNotNull($check, 'premise: the link has its check row');
        $this->assertSame([null, null, null, null], [$check->download_attempt_id, $check->download_statement_id, $check->download_started_at, $check->download_queued_at], 'the check row holds no download');
        $files = array_keys($this->storeListing());
        sort($files);
        $this->assertSame($bFiles, $files, 'every file of the link is gone and no other');
        foreach ($aFiles as $name) {
            $this->assertFileDoesNotExist($this->statementStore()->path($name));
        }

        $bAfter = $this->statementSnapshot($this->links['b']);
        unset($bAfter['store']);
        $this->assertSame($bBefore, $bAfter, 'the other link\'s statements, download rows and check row are as they were');
        $listed = $this->listStatements($this->owner);
        $this->assertSame([$this->links['b']], array_column($listed['links'], 'item_id'), 'only b is listed');
        $listedIds = array_column($listed['accounts'][0]['statements'], 'id');
        sort($listedIds);
        $expected = [$this->idOf('b-april'), $this->idOf('b-march')];
        sort($expected);
        $this->assertSame($expected, $listedIds, 'and only its statements');
        $this->openStatement($this->owner, $this->idOf('a-april'))->assertStatus(404);
        $this->assertSame(200, $this->openStatement($this->owner, $this->idOf('b-april'))->getStatusCode(), 'the other link\'s document still opens');
    }

    #[Test]
    public function files_are_unlinked_after_the_commit_and_never_before_it(): void
    {
        $this->storeEverything();
        $before = $this->storeListing();
        $atTheLastWrite = null;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$atTheLastWrite): void {
            if (str_starts_with(ltrim(strtolower($query->sql)), 'update') && str_contains($query->sql, 'plaid_item_sync_states') && in_array('disconnected', $query->bindings, true)) {
                $atTheLastWrite = $this->storeListing();
            }
        });

        $this->remove('a', keepData: false);

        $this->assertNotNull($atTheLastWrite, 'premise: the removal wrote the sync state as disconnected, the last write of its transaction');
        $this->assertSame($before, $atTheLastWrite, 'every file was still there when the transaction was about to commit');
        $this->assertCount(2, $this->storeListing(), 'and the link\'s two files went afterwards');
    }

    #[Test]
    public function a_removal_whose_transaction_is_rolled_back_loses_no_file_no_row_and_goes_through_when_run_again(): void
    {
        $this->storeEverything();
        $before = ['a' => $this->statementSnapshot($this->links['a']), 'b' => $this->statementSnapshot($this->links['b'])];
        $armed = true;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$armed): void {
            if ($armed && str_starts_with(ltrim(strtolower($query->sql)), 'update') && str_contains($query->sql, 'plaid_item_sync_states') && in_array('disconnected', $query->bindings, true)) {
                $armed = false;
                throw new RuntimeException('the last write of the removal failed (test)');
            }
        });

        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['a'].'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();

        $this->assertFalse($armed, 'premise: the failure was raised inside the transaction');
        $this->assertSame(1, DB::table('failed_jobs')->count(), 'premise: the removal job failed');
        $this->assertSame(PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::where('plaid_item_id', $this->links['a'])->sole()->status, 'premise: and the link is still being removed');
        $this->assertSame($before['a'], $this->statementSnapshot($this->links['a']), 'nothing of the link\'s statements, download rows or files was lost');
        $this->assertSame($before['b'], $this->statementSnapshot($this->links['b']));
        $this->assertSame(['live' => 2, 'trashed' => 0], $this->statementRowsOf('a'));

        DB::table('failed_jobs')->delete();
        DB::table('cache_locks')->delete();
        RemovePlaidItemJob::dispatch($this->links['a']);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();

        $this->assertSame(['live' => 0, 'trashed' => 2], $this->statementRowsOf('a'), 'run again, the removal goes through');
        $this->assertCount(2, $this->storeListing(), 'and takes the two files');
    }

    #[Test]
    public function a_list_record_arriving_after_the_removal_writes_nothing_and_asks_for_no_document(): void
    {
        $this->storeEverything();
        $rowsBefore = DB::table('plaid_statements')->where('plaid_item_id', $this->links['a'])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->listed['a'][] = ['a-may', 5, 2026];
        $this->travel(25)->hours();
        $during = [];
        $this->onList = function (string $key) use (&$during): void {
            if ($key === 'a' && $during === []) {
                $during[] = $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['a'].'?keep_data=false'))->getStatusCode();
                $this->workQueueOnce();
            }
        };
        $listsBefore = $this->statementsRequestedFor('a', self::STATEMENTS_LIST_PATH);

        $this->runStatementCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the list was in flight');
        $this->assertSame($listsBefore + 1, $this->statementsRequestedFor('a', self::STATEMENTS_LIST_PATH), 'premise: the list was asked');
        $this->assertNoFailedJobs();
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->links['a'])->trashed(), 'premise: the removal went through');
        $this->assertSame(0, DB::table('plaid_statements')->where('plaid_statement_id', 'a-may')->count(), 'the new statement was never written, not even trashed');
        $this->assertSame(2, DB::table('plaid_statements')->where('plaid_item_id', $this->links['a'])->count(), 'and no other row of the link appeared');
        $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $this->links['a'])->first();
        $this->assertNotNull($check);
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome], 'the late record was stopped');
        $this->assertSame(0, $this->queuedDownloadJobs(), 'no download was requested for it');
        $this->assertCount(0, array_filter($rowsBefore, fn (array $r) => $r['document_state'] !== 'stored'), 'premise: the rows were stored before');
    }

    #[Test]
    public function a_download_in_flight_when_the_link_is_removed_with_its_data_stores_nothing_and_deletes_its_own_file(): void
    {
        $this->listed['b'] = [];
        $this->runStatementCheck();
        $this->assertSame(['a-april', 'a-march'], DB::table('plaid_statements')->orderBy('plaid_statement_id')->pluck('plaid_statement_id')->all(), 'premise: the two statements wait');
        $during = [];
        $this->onDocument = function (string $plaidId) use (&$during): void {
            if ($during === []) {
                $during[] = $plaidId;
                $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['a'].'?keep_data=false'))->assertStatus(202);
                $this->workQueueOnce();
            }
        };

        $this->workStatementQueueOnce();

        $this->assertCount(1, $during, 'premise: the removal ran while the document was coming');
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->links['a'])->trashed(), 'premise: the removal went through');
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH), 'the document was asked for once and never again');
        $this->assertSame(['live' => 0, 'trashed' => 2], $this->statementRowsOf('a'), 'the statements are soft-deleted');
        $this->assertSame(0, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'and the arriving document was not recorded as stored');
        $this->assertSame(0, DB::table('plaid_statement_downloads')->count(), 'no download row is left');
        $this->assertSame([], $this->storeListing(), 'the job deleted the file it had written');
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count(), 'and nothing is queued');
    }

    // ---- removal with the data kept -------------------------------------------------------------

    #[Test]
    public function removing_and_keeping_the_data_on_the_node_that_made_the_link_serves_what_is_stored_says_the_rest_is_no_longer_updated_and_never_asks_again(): void
    {
        $this->listed['b'] = [];
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $this->assertSame(['a-april'], $this->plaidIdsInState('stored'), 'premise: the newest document is stored');
        $this->assertSame(['a-march'], $this->plaidIdsInState('waiting'), 'premise: the other still waits');
        $bridge = $this->enableRecordingBridge();
        $bridge->reset();
        $files = $this->storeListing();

        $this->remove('a', keepData: true);

        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $this->links['a'])->sole()->status, 'premise: the removal finished');
        $this->assertSame(0, DB::table('plaid_item_secrets')->where('plaid_item_id', $this->links['a'])->whereNull('deleted_at')->count(), 'premise: this node no longer holds the token');
        $this->assertSame(['live' => 2, 'trashed' => 0], $this->statementRowsOf('a'), 'no statement was deleted');
        $this->assertSame([], $bridge->payloadsFor('plaid_statements'), 'and nothing was published');
        $this->assertSame($files, $this->storeListing(), 'no file was deleted');

        $json = $this->listStatements($this->owner);
        $link = collect($json['links'])->firstWhere('item_id', $this->links['a']);
        $this->assertNotNull($link, 'the link is listed');
        $block = $link['status'];
        $this->assertSame('removed', $block['state']);
        $this->assertSame(self::REMOVED_LINK_SENTENCE, $block['message']);
        $this->assertFalse($block['downloading']);
        $this->assertNull($block['next_check_at'], 'no further check is promised');
        $byId = array_column($this->statementAccountIn($json, $this->owner, 'acc-a-checking')['statements'], null, 'id');
        $stored = $byId[$this->idOf('a-april')]['document'];
        $this->assertSame(['stored', null, true], [$stored['state'], $stored['message'], $stored['openable']], 'the stored document is stored and openable');
        $waiting = $byId[$this->idOf('a-march')]['document'];
        $this->assertSame('removed', $waiting['state'], 'the one still waiting is removed, never elsewhere');
        $this->assertSame(self::REMOVED_STATEMENT_SENTENCE, $waiting['message']);
        $this->assertFalse($waiting['openable']);
        $this->assertStringNotContainsString('elsewhere', json_encode($json));
        $this->assertStringNotContainsString('on the node where this link was made', json_encode($json));
        $this->assertSame(200, $this->documentOf($this->owner, 'a-april')->getStatusCode());
        $this->assertSame(404, $this->documentOf($this->owner, 'a-march')->getStatusCode(), 'the one never downloaded does not');

        $lists = $this->statementsRequestedFor('a', self::STATEMENTS_LIST_PATH);
        $downloads = $this->statementsRequestedFor('a', self::STATEMENTS_DOWNLOAD_PATH);
        for ($i = 0; $i < 3; $i++) {
            $this->travel(2)->days();
            $this->runStatementCheck();
            $this->runHealthCheck();
            $this->runStatementDownloads();
        }
        $this->assertSame($lists, $this->statementsRequestedFor('a', self::STATEMENTS_LIST_PATH), 'the removed link was never listed again');
        $this->assertSame($downloads, $this->statementsRequestedFor('a', self::STATEMENTS_DOWNLOAD_PATH), 'and no document was asked for');
        $this->assertSame(['a-march'], $this->plaidIdsInState('waiting'), 'the waiting statement is still waiting');
        $this->assertSame(0, DB::table('plaid_statement_downloads')->where('statement_id', $this->idOf('a-march'))->count(), 'with no download row made for it');
        $this->assertSame([], array_values(array_filter($this->plaid->bodiesFor('/item/get'), fn (array $b) => ($b['access_token'] ?? null) === $this->accessTokenFor('a'))), 'nor any request on its token');
    }

    // ---- a statement another link of the owner lists after the removal --------------------------

    #[Test]
    public function a_statement_the_removed_link_held_is_restored_waiting_under_the_link_that_lists_it_in_one_published_save_and_downloaded_once_through_it(): void
    {
        $this->listed['a'] = [['shared', 3, 2026]];
        $this->listed['b'] = [['b-april', 4, 2026]];
        $this->runStatementDownloads();
        $this->assertSame(['b-april', 'shared'], $this->plaidIdsInState('stored'), 'premise: both are stored');
        $row = $this->statementRowOf($this->owner, 'shared');
        $this->assertSame($this->links['a'], $row['plaid_item_id'], 'premise: a holds it');
        $oldFile = DB::table('plaid_statement_downloads')->where('statement_id', $row['id'])->value('file_name');
        $this->assertNotNull($oldFile, 'premise: a stores it');
        $this->assertCount(1, array_filter($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH), fn (array $b) => $b['statement_id'] === 'shared'), 'premise: asked once');
        $bridge = $this->enableRecordingBridge();
        $this->remove('a', keepData: false);
        $this->assertSame(1, DB::table('plaid_statements')->where('id', $row['id'])->whereNotNull('deleted_at')->count(), 'premise: removal with the data trashed it');
        $this->assertFileDoesNotExist($this->statementStore()->path($oldFile), 'premise: and took its file');

        // Link b lists it too, a day later.
        $this->listed['b'][] = ['shared', 3, 2026];
        $this->travel(25)->hours();
        $bridge->reset();
        $this->runStatementCheck();

        $restored = $this->statementRowOf($this->owner, 'shared');
        $this->assertNull($restored['deleted_at'], 'the statement is back');
        $this->assertSame($row['id'], $restored['id'], 'under its own id');
        $this->assertSame($this->links['b'], $restored['plaid_item_id'], 'under link b');
        $this->assertSame(DeterministicId::account((string) $this->owner->id, 'acc-b-checking'), $restored['plaid_account_id'], 'and its account');
        $this->assertSame('waiting', $restored['document_state']);
        $this->assertNull($restored['document_bytes']);
        $this->assertNull($restored['stored_at']);
        $published = array_values(array_filter($bridge->payloadsFor('plaid_statements'), fn (array $e) => $e['tableData']['id'] === $row['id']));
        $this->assertCount(1, $published, 'one publish for the restore');
        $this->assertSame([$this->links['b'], DeterministicId::account((string) $this->owner->id, 'acc-b-checking'), 'waiting', null], [
            $published[0]['tableData']['plaid_item_id'], $published[0]['tableData']['plaid_account_id'], $published[0]['tableData']['document_state'], $published[0]['tableData']['deleted_at'],
        ], 'carrying the new link, its account and waiting, in that one save');

        $sharedBefore = count(array_filter($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH), fn (array $b) => $b['statement_id'] === 'shared'));
        $this->runStatementDownloads();
        $this->assertNoFailedJobs();

        $after = count(array_filter($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH), fn (array $b) => $b['statement_id'] === 'shared'));
        $this->assertSame([1, 2], [$sharedBefore, $after], 'two downloads in all, one since the restore');
        $stored = $this->statementRowOf($this->owner, 'shared');
        $this->assertSame('stored', $stored['document_state']);
        $this->assertNotNull($stored['stored_at']);
        $download = $this->downloadRowOf($this->owner, 'shared');
        $this->assertNotNull($download);
        $this->assertSame($this->links['b'], $download['plaid_item_id'], 'the download row is link b\'s');
        $this->assertNotSame($oldFile, $download['file_name'], 'in a file of its own');
        $served = $this->documentOf($this->owner, 'shared');
        $this->assertSame(200, $served->getStatusCode());
        $this->assertSame(PlaidResponses::statementPdf(3000, 'shared'), $this->servedBytes($served), 'and served under link b');
        $this->assertCount(2, $this->storeListing(), 'b\'s own document and the restored one');
    }
    // ---- journeys on a link that predates the feature and then consents ----------------------------

    /**
     * A third link made through POST /items before the feature, with the statements consent given
     * the real way (POST /link-token, POST /items/{id}/repaired). The two other links list nothing.
     */
    private function predatedThenConsentedLink(array $statements): string
    {
        $this->listed['a'] = [];
        $this->listed['b'] = [];
        $id = $this->linkStatementsLink($this->owner, $this->plaid, 'c');
        $this->predateStatements($id, allowEmpty: true);
        $this->assertSame('transactions', DB::table('plaid_items')->where('id', $id)->value('consented_products'), 'premise: a link of before the feature');
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: ['statements', 'transactions'],
        ));
        $response = $this->completeConsent($this->owner, $id, 'statements');
        $this->assertSame('granted', $response->json('consent.outcome'), 'premise: the consent step granted it');
        $this->links['c'] = $id;
        $this->listed['c'] = $statements;

        return $id;
    }

    #[Test]
    public function a_predated_consented_link_removed_with_its_data_while_a_document_downloads_keeps_nothing_of_it_and_leaves_the_other_links_alone(): void
    {
        $this->predatedThenConsentedLink([['c-april', 4, 2026], ['c-march', 3, 2026]]);
        $this->runStatementCheck();
        $this->assertSame(['c-april', 'c-march'], DB::table('plaid_statements')->where('plaid_item_id', $this->links['c'])->orderBy('plaid_statement_id')->pluck('plaid_statement_id')->all(), 'premise: the two statements wait');
        $others = [$this->statementSnapshot($this->links['a'], allowEmpty: true), $this->statementSnapshot($this->links['b'], allowEmpty: true)];
        unset($others[0]['store'], $others[1]['store']);
        $during = [];
        $this->onDocument = function (string $plaidId) use (&$during): void {
            if ($during === []) {
                $during[] = $plaidId;
                $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['c'].'?keep_data=false'))->assertStatus(202);
                $this->workQueueOnce();
            }
        };

        $this->workStatementQueueOnce();

        $this->assertSame(['c-april'], $during, 'premise: the removal ran while the newest document was coming');
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($this->links['c'])->trashed(), 'premise: the removal went through');
        $this->assertSame(['live' => 0, 'trashed' => 2], $this->statementRowsOf('c'), 'both statements are soft-deleted');
        $this->assertSame(0, DB::table('plaid_statements')->where('document_state', 'stored')->count(), 'nothing arrived as stored');
        $this->assertSame(0, DB::table('plaid_statement_downloads')->count(), 'no download row');
        $this->assertSame([], $this->storeListing(), 'no file, not even the one being written');
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH), 'the document was asked for once');
        $this->assertNoFailedJobs();
        $this->assertSame(0, DB::table('jobs')->count());
        $this->openStatement($this->owner, $this->idOf('c-april'))->assertStatus(404);
        $after = [$this->statementSnapshot($this->links['a'], allowEmpty: true), $this->statementSnapshot($this->links['b'], allowEmpty: true)];
        unset($after[0]['store'], $after[1]['store']);
        $this->assertSame($others, $after, 'the other links\' statement data is as it was');

        // Nothing comes back later.
        for ($day = 0; $day < 3; $day++) {
            $this->travel(1)->days();
            $this->runStatementDownloads();
        }
        $this->assertSame(['live' => 0, 'trashed' => 2], $this->statementRowsOf('c'));
        $this->assertSame([], $this->storeListing());
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH), 'and nothing more was asked for');
    }

    #[Test]
    public function a_predated_consented_link_removed_with_its_data_while_its_list_is_being_answered_records_nothing_and_asks_for_no_document(): void
    {
        $id = $this->predatedThenConsentedLink([['c-april', 4, 2026]]);
        $this->runStatementDownloads();
        $this->assertSame(['c-april'], $this->plaidIdsInState('stored'), 'premise: its first statement is stored');
        $this->listed['c'][] = ['c-may', 5, 2026];
        $this->travel(25)->hours();
        $during = [];
        $this->onList = function (string $key) use (&$during): void {
            if ($key === 'c' && $during === []) {
                $during[] = $this->actingAs($this->owner, 'api')->deleteJson($this->api('/items/'.$this->links['c'].'?keep_data=false'))->getStatusCode();
                $this->workQueueOnce();
            }
        };
        $downloads = count($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH));

        $this->runStatementCheck();

        $this->assertSame([202], $during, 'premise: the removal was accepted while the list was in flight');
        $this->assertNoFailedJobs();
        $this->assertTrue(PlaidItem::withTrashed()->findOrFail($id)->trashed(), 'premise: the removal went through');
        $this->assertSame(0, DB::table('plaid_statements')->where('plaid_statement_id', 'c-may')->count(), 'the new statement was never written, not even trashed');
        $this->assertSame(['live' => 0, 'trashed' => 1], $this->statementRowsOf('c'), 'the stored one is soft-deleted');
        $this->assertSame([], $this->storeListing(), 'and its file is gone');
        $this->assertSame(0, DB::table('plaid_statement_downloads')->count());
        $check = DB::table('plaid_statement_checks')->where('plaid_item_id', $id)->first();
        $this->assertNotNull($check, 'premise: the link has its check row');
        $this->assertSame(['idle', 'stopped'], [$check->state, $check->outcome], 'the late record was stopped');
        $this->assertSame(0, DB::table('jobs')->count(), 'no download was queued for the late list');
        $this->assertSame($downloads, count($this->statementRequests($this->plaid, self::STATEMENTS_DOWNLOAD_PATH)), 'and none was asked for');
    }

    #[Test]
    public function a_predated_consented_link_removed_with_its_data_kept_shows_a_peer_the_records_as_removed_or_kept_elsewhere_and_the_peer_asks_nobody(): void
    {
        $bridge = $this->enableRecordingBridge();
        $id = $this->predatedThenConsentedLink([['c-april', 4, 2026], ['c-march', 3, 2026]]);
        $this->runStatementCheck();
        $this->workStatementQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertSame(['c-april'], $this->plaidIdsInState('stored'), 'premise: the newest document is stored');
        $this->assertSame(['c-march'], $this->plaidIdsInState('waiting'), 'premise: the other waits');
        $this->remove('c', keepData: true);
        $this->assertNotNull(DB::table('plaid_items')->where('id', $id)->value('disconnected_at'), 'premise: removed with the data kept');
        $this->assertContains('plaid_statements', array_column($bridge->published, 'stream'), 'premise: the statements were published');
        $published = $bridge->published;
        $storedId = $this->idOf('c-april');
        $waitingId = $this->idOf('c-march');

        // A peer: nothing of its own, only what the bridge brings, applied in the order it was published.
        foreach (DB::select("select name from sqlite_master where type = 'table' and name like 'plaid\\_%' escape '\\'") as $table) {
            DB::table($table->name)->delete();
        }
        DB::table('jobs')->delete();
        $this->plaid = $this->scriptPlaidRoutes();
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        foreach ($published as $entry) {
            $block = ['vout' => [['items' => [['data' => bin2hex($entry['raw'])]]]]];
            $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]));
        }
        $this->assertSame(0, DB::table('plaid_item_sync_states')->count() + DB::table('plaid_item_secrets')->count() + DB::table('plaid_credentials')->count() + DB::table('plaid_statement_checks')->count() + DB::table('plaid_statement_downloads')->count(), 'premise: the peer holds no per-node row');

        $list = $this->actingAs($this->owner, 'api')->getJson($this->api('/statements'))->assertOk()->json();
        $link = collect($list['links'])->firstWhere('item_id', $id);
        $this->assertNotNull($link, 'the link is listed on the peer');
        $this->assertSame(['removed', self::REMOVED_LINK_SENTENCE, false, null], [$link['status']['state'], $link['status']['message'], $link['status']['consent_offered'], $link['status']['next_check_at']]);
        $byId = array_column($this->statementAccountIn($list, $this->owner, 'acc-c-checking')['statements'], null, 'id');
        $this->assertSame(['elsewhere', 'This statement is kept on the node where this link was made.', false], [$byId[$storedId]['document']['state'], $byId[$storedId]['document']['message'], $byId[$storedId]['document']['openable']], 'the stored one is kept on the node that made the link');
        $this->assertSame(['removed', self::REMOVED_STATEMENT_SENTENCE, false], [$byId[$waitingId]['document']['state'], $byId[$waitingId]['document']['message'], $byId[$waitingId]['document']['openable']], 'the waiting one says the link was removed');
        $item = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$id))->assertOk()->json('data.statements');
        $this->assertSame(['removed', false], [$item['state'], $item['consent_offered']]);
        $document = $this->actingAs($this->owner, 'api')->get($this->api('/statements/'.$storedId.'/document'), ['Accept' => 'application/pdf']);
        $this->assertSame([404, ['error' => 'not_on_this_node']], [$document->getStatusCode(), $document->json()]);

        for ($day = 0; $day < 3; $day++) {
            $this->travel(1)->days();
            $this->runStatementDownloads();
            $this->runHealthCheck();
        }
        $this->assertSame(0, $this->plaid->requestCount(), 'a peer asks Plaid for nothing');
        $this->assertSame(0, DB::table('jobs')->count(), 'and queues nothing');
        $this->assertSame(0, DB::table('plaid_statement_checks')->count() + DB::table('plaid_statement_downloads')->count(), 'and writes no per-node row');
    }
}
