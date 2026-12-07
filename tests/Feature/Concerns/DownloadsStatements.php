<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\HandlesStatementDocuments;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links, a stand-in Plaid and readers for the tests of statement downloads.
 * A link is made the way a user makes it and its statements are listed and
 * downloaded by the real command and the real queued job, against the
 * stand-in through the real Guzzle client; a document is read back only
 * through the document route.
 *
 * For a Tests\TestCase. Use it instead of ChecksStatements and
 * HandlesStatementDocuments (it includes both).
 */
trait DownloadsStatements
{
    use ChecksStatements, HandlesStatementDocuments;

    /**
     * The eight statements of the stand-in's list that a link made by
     * linkWithStatementAccounts() holds, in the order they are downloaded:
     * newest period first, then the Plaid statement id.
     */
    protected const STAND_IN_ORDER = [
        'stmt-brokerage-2026-03',
        'stmt-card-2026-03',
        'stmt-checking-2026-03',
        'stmt-checking-2026-03-b',
        'stmt-savings-2026-03',
        'stmt-checking-2026-02',
        'stmt-closed-2026-02',
        'stmt-checking-2026-01',
    ];

    /**
     * A stand-in Plaid answering /statements/list and /statements/download as
     * given, bound as the container's client.
     *
     * @param array<string, mixed> $pdf  a behaviour for the download path
     * @param array<string, mixed> $list a behaviour for the list path
     */
    protected function downloadStandIn(array $pdf = ['mode' => 'statement_pdf'], float $timeout = 5.0, array $list = ['mode' => 'statements_list']): PlaidStandInServer
    {
        $server = $this->startPlaidStandIn();
        $server->scriptFor(self::STATEMENTS_LIST_PATH, $list);
        $server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, $pdf);
        $server->bind($this->app, $timeout);

        return $server;
    }

    /** Make the stand-in's list answer carry only $keep (a Plaid statement id of STAND_IN_ORDER). */
    protected function listOnly(PlaidStandInServer $server, string $keep): void
    {
        $this->assertContains($keep, self::STAND_IN_ORDER, 'listOnly: a statement of the stand-in list');
        $server->changeStatements(['drop' => array_values(array_diff(self::STAND_IN_ORDER, [$keep, 'stmt-unknown-2026-03']))]);
    }

    /** A consenting link with the six statement accounts, its history complete. Returns its id. */
    protected function consentedStatementLink(User $owner, ScriptedPlaidTransport $plaid): string
    {
        $itemId = $this->linkWithStatementAccounts($owner, $plaid);
        $this->recordStatementConsent([$itemId]);

        return $itemId;
    }

    /** How many statement download jobs are on the queue, running ones included (a running job's row stays until it ends). */
    protected function queuedDownloadJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->count();
    }

    /**
     * A database queue hands a job's reservation to the next worker after
     * retry_after (90 s by default). A test that holds one job inside its
     * transfer while the clock runs on and works the queue meanwhile needs the
     * reservation to outlast that.
     */
    protected function holdReservationsPastATransfer(): void
    {
        config(['queue.connections.database.retry_after' => 600]);
        $this->app->forgetInstance('queue');
        $this->app->forgetInstance('queue.worker');
        \Illuminate\Support\Facades\Queue::clearResolvedInstance('queue');
    }

    /** The rows of every statement download job on the queue. @return list<object> */
    protected function queuedDownloadRows(): array
    {
        return DB::table('jobs')->where('payload', 'like', '%DownloadStatementJob%')->orderBy('id')->get()->all();
    }

    /** The oldest statement download job on the queue, asserted to exist. */
    protected function firstDownloadRow(): object
    {
        $rows = $this->queuedDownloadRows();
        $this->assertNotEmpty($rows, 'premise: a statement download job is queued');

        return $rows[0];
    }

    /** One worker takes one job (any) off the queue the statements jobs use. */
    protected function workStatementQueueOnce(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'a job must be queued before the worker runs');
        \Illuminate\Support\Facades\Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
            '--sleep'    => 0,
            '--queue'    => (string) config('plaid-integration.statements_queue', 'default'),
        ]);
    }

    /** The replicated statement row of $owner's Plaid statement id, asserted to exist. */
    protected function statementRowOf(User $owner, string $plaidStatementId): array
    {
        $row = DB::table('plaid_statements')->where('id', DeterministicId::statement((string) $owner->id, $plaidStatementId))->first();
        $this->assertNotNull($row, "premise: a statement row for {$plaidStatementId}");

        return (array) $row;
    }

    /** This node's download row of the statement, or null when none exists. */
    protected function downloadRowOf(User $owner, string $plaidStatementId): ?array
    {
        $row = DB::table('plaid_statement_downloads')->where('statement_id', DeterministicId::statement((string) $owner->id, $plaidStatementId))->first();

        return $row === null ? null : (array) $row;
    }

    /** @return list<string> the Plaid ids of $owner's statements whose replicated document state is $state, sorted */
    protected function plaidIdsInState(string $state): array
    {
        $ids = DB::table('plaid_statements')->where('document_state', $state)->pluck('plaid_statement_id')->all();
        sort($ids);

        return $ids;
    }

    /** GET the document of a statement of $owner's and return its response. */
    protected function documentOf(User $owner, string $plaidStatementId, bool $download = false): TestResponse
    {
        return $this->openStatement($owner, DeterministicId::statement((string) $owner->id, $plaidStatementId), $download);
    }

    /** The bytes the document route served, from the response's stream. */
    protected function servedBytes(TestResponse $response): string
    {
        return $response->streamedContent();
    }

    /** The queued download job of a jobs row, unserialized. */
    protected function jobCommandOf(object $row): object
    {
        $payload = json_decode((string) $row->payload, true);
        $this->assertIsArray($payload, 'premise: the queue row has a payload');

        return unserialize($payload['data']['command']);
    }

    /** The unique lock lifetime of a queued job, whether the class keeps it as a property or a method. */
    protected function uniqueForOf(object $job): int
    {
        return (int) (method_exists($job, 'uniqueFor') ? $job->uniqueFor() : $job->uniqueFor);
    }

    /** Settings that put the stand-in's per-statement count in one place. */
    protected function downloadCounts(PlaidStandInServer $server): array
    {
        return $server->statementDownloads();
    }
}
