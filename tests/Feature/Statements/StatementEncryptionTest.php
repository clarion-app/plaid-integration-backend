<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Statements\DocumentCipherException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Documents at rest (G20, FR-025): through the sink and the store, nothing
 * readable is ever on disk, and a file opens only for the key and the
 * statement it was written for. The feature cases at the end follow a
 * document the real command and the queued job downloaded from the stand-in
 * and read it back through the route.
 */
class StatementEncryptionTest extends TestCase
{
    use DownloadsStatements;

    private const STATEMENT = '88888888-8888-4888-8888-888888888888';

    /** Store one document and return [file name, bytes, marker]. */
    private function storeDocument(?string $attempt = null, string $statementId = self::STATEMENT, int $size = 90000): array
    {
        $marker = 'MARKER-'.bin2hex(random_bytes(8));
        $bytes = PlaidResponses::statementPdf($size, $marker);
        $attempt ??= (string) Str::uuid();
        $sink = $this->newSink($attempt, $statementId);

        $this->feedSink($sink, $bytes, 20000);
        $this->assertIsArray($sink->result(), 'premise: the document was stored');

        return [$attempt.'.cps', $bytes, $marker];
    }

    #[Test]
    public function a_stored_document_leaves_no_file_holding_its_marker_or_the_pdf_header(): void
    {
        [$name, $bytes, $marker] = $this->storeDocument();

        $this->assertSame([$name], $this->storedFileNames(), 'premise: the document is in the store');
        $this->assertNoPlaintextOnDisk([$marker], 'in the store or the temporary directory');
        $this->assertNotSame($bytes, file_get_contents($this->statementStore()->path($name)));
    }

    #[Test]
    public function no_file_holds_the_marker_or_the_pdf_header_in_the_middle_of_a_transfer_either(): void
    {
        $marker = 'MARKER-'.bin2hex(random_bytes(8));
        $bytes = PlaidResponses::statementPdf(200000, $marker);
        $sink = $this->newSink((string) Str::uuid(), self::STATEMENT);
        $sink->begin($this->documentHeaders(strlen($bytes)));

        $pieces = str_split($bytes, 30000);
        $this->assertGreaterThan(4, count($pieces), 'premise: the transfer has several pieces');
        foreach ($pieces as $index => $piece) {
            $this->assertSame(strlen($piece), $sink->write($piece));
            if ($index >= 3) {
                $this->assertNotEmpty($this->storedFileNames(), 'premise: the store already holds the file being written');
            }
            $this->assertNoPlaintextOnDisk([$marker], 'after piece '.$index.' of the transfer');
        }
        $sink->finish();
        $this->assertNoPlaintextOnDisk([$marker], 'after the transfer');
    }

    #[Test]
    public function verification_succeeds_only_with_the_right_key_and_statement_id(): void
    {
        [$name] = $this->storeDocument();
        $store = $this->statementStore();

        $this->assertTrue($store->verify($name, self::STATEMENT));
        $this->assertFalse($store->verify($name, '99999999-9999-4999-8999-999999999999'), 'another statement id');

        $copy = (string) Str::uuid().'.cps';
        copy($store->path($name), $store->path($copy));
        $this->assertFalse($store->verify($copy, '99999999-9999-4999-8999-999999999999'), 'a file copied under another statement id');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertFalse($store->verify($name, self::STATEMENT), 'another key');
    }

    #[Test]
    public function a_missing_or_damaged_file_does_not_verify_and_does_not_throw(): void
    {
        [$name] = $this->storeDocument();
        $store = $this->statementStore();

        $this->assertFalse($store->verify((string) Str::uuid().'.cps', self::STATEMENT), 'no such file');

        $damaged = (string) Str::uuid().'.cps';
        $bytes = (string) file_get_contents($store->path($name));
        file_put_contents($store->path($damaged), substr($bytes, 0, strlen($bytes) - 40));
        $this->assertFalse($store->verify($damaged, self::STATEMENT), 'a file cut short');
    }

    #[Test]
    public function with_the_app_key_rotated_and_the_old_key_listed_the_document_still_verifies_and_streams(): void
    {
        [$name, $bytes] = $this->storeDocument();
        $store = $this->statementStore();
        $old = config('app.key');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);

        $this->assertTrue($store->verify($name, self::STATEMENT));
        $streamed = '';
        foreach ($store->stream($name, self::STATEMENT) as $piece) {
            $this->assertLessThanOrEqual(65536, strlen($piece), 'pieces of at most 64 KiB');
            $streamed .= $piece;
        }
        $this->assertSame($bytes, $streamed);

        config(['app.previous_keys' => []]);
        $this->assertFalse($store->verify($name, self::STATEMENT), 'once the old key is dropped the document cannot be read');
    }

    #[Test]
    public function streaming_with_the_wrong_statement_id_refuses_with_the_ciphers_exception_and_never_yields_a_whole_document(): void
    {
        [$name] = $this->storeDocument(size: 200000);
        $got = '';

        try {
            foreach ($this->statementStore()->stream($name, '99999999-9999-4999-8999-999999999999') as $piece) {
                $got .= $piece;
            }
            $this->fail('streaming with the wrong statement id must be refused');
        } catch (DocumentCipherException) {
            $this->assertSame('', $got, 'not one byte of plaintext was released');
        }
    }

    #[Test]
    public function usage_sums_the_file_bytes_of_stored_download_rows_on_this_node_only(): void
    {
        $store = $this->statementStore();
        $this->assertSame(0, $store->usage(), 'an empty store uses nothing');

        $now = now();
        $itemId = (string) Str::uuid();
        $row = fn (string $outcome, ?int $bytes) => [
            'statement_id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'attempts' => 1, 'outcome' => $outcome,
            'file_name' => $outcome === 'stored' ? (string) Str::uuid().'.cps' : null, 'file_bytes' => $bytes,
            'stored_at' => $outcome === 'stored' ? $now : null, 'created_at' => $now, 'updated_at' => $now,
        ];
        DB::table('plaid_statement_downloads')->insert([$row('stored', 1000), $row('stored', 2500), $row('retrying', null), $row('refused', null), $row('storage_full', null)]);

        // A replicated record of a document some other node holds is not this node's usage.
        DB::table('plaid_statements')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'plaid_item_id' => $itemId, 'plaid_account_id' => (string) Str::uuid(),
            'plaid_statement_id' => 'stmt-elsewhere', 'period_year' => 2026, 'period_month' => 3, 'posted_on' => '2026-04-01',
            'document_state' => 'stored', 'document_bytes' => 9999999, 'stored_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->assertSame(3500, $store->usage());
    }

    #[Test]
    public function delete_removes_only_the_named_cps_files(): void
    {
        [$keep] = $this->storeDocument();
        [$gone] = $this->storeDocument();
        [$goneToo] = $this->storeDocument();
        $store = $this->statementStore();
        $other = $store->path('notes.txt');
        file_put_contents($other, 'not a document');
        $outside = dirname($store->path($keep)).'/../'.basename(sys_get_temp_dir()).'-outside-'.bin2hex(random_bytes(4)).'.cps';
        file_put_contents($outside, 'outside the store');

        try {
            $store->delete([$gone, $goneToo, 'notes.txt', '../'.basename($outside), (string) Str::uuid().'.cps']);

            $this->assertSame([$keep], array_values(array_filter($this->storedFileNames(), fn (string $n) => str_ends_with($n, '.cps'))), 'only the named documents are gone');
            $this->assertFileExists($other, 'a file that is not a .cps document is left alone');
            $this->assertFileExists($outside, 'a name that climbs out of the store is not followed');
            $this->assertTrue($store->verify($keep, self::STATEMENT), 'the unnamed document is intact');
        } finally {
            @unlink($outside);
        }
    }

    // ---- the feature half: a real download, read back through the route -------------------------

    /** A user with a consenting link, the stand-in answering with a unique marker in every document. @return array{0: User, 1: \Tests\Support\PlaidStandInServer, 2: string} */
    private function downloadedWithMarker(int $count = 1): array
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $marker = 'MARKER-'.bin2hex(random_bytes(8));
        $this->consentedStatementLink($owner, $this->scriptPlaidRoutes());
        $server = $this->downloadStandIn(['mode' => 'statement_pdf', 'marker' => $marker, 'size' => 90000]);
        $this->runStatementCheck();
        for ($i = 0; $i < $count; $i++) {
            if ($this->queuedDownloadJobs() === 0) {
                $this->runStatementCheck();
            }
            $this->workStatementQueueOnce();
        }
        $this->assertCount($count, $this->plaidIdsInState('stored'), 'premise: the documents are stored');

        return [$owner, $server, $marker];
    }

    #[Test]
    public function after_a_real_download_neither_the_marker_nor_the_pdf_header_is_in_any_file_under_the_store_or_the_temporary_directory(): void
    {
        [$owner, $server, $marker] = $this->downloadedWithMarker();

        $this->assertNotEmpty($this->storeListing(), 'premise: a document is in the store');
        $this->assertSame(hash('sha256', $server->downloadedBytes(self::STAND_IN_ORDER[0])), hash('sha256', $this->servedBytes($this->documentOf($owner, self::STAND_IN_ORDER[0]))), 'premise: the route returns the plaintext, which holds the marker');
        $this->assertStringContainsString($marker, $server->downloadedBytes(self::STAND_IN_ORDER[0]));
        $this->assertNoPlaintextOnDisk([$marker], 'after a real download');
    }

    #[Test]
    public function a_stored_file_moved_onto_another_statements_download_row_is_a_500_with_no_byte(): void
    {
        [$owner, $server] = $this->downloadedWithMarker(2);
        [$first, $second] = [self::STAND_IN_ORDER[0], self::STAND_IN_ORDER[1]];
        $this->documentOf($owner, $first)->assertOk();
        $firstFile = $this->downloadRowOf($owner, $first)['file_name'];
        $secondId = \ClarionApp\PlaidIntegration\Support\DeterministicId::statement((string) $owner->id, $second);
        DB::table('plaid_statement_downloads')->where('statement_id', $secondId)->update(['file_name' => $firstFile]);

        $response = $this->documentOf($owner, $second);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['error' => 'document_unreadable'], $response->json());
        $this->assertStringNotContainsString('%PDF', $response->getContent());
    }

    #[Test]
    public function with_the_app_key_rotated_and_the_old_key_listed_the_stored_document_is_served_unchanged(): void
    {
        [$owner, $server] = $this->downloadedWithMarker();
        $plain = hash('sha256', $server->downloadedBytes(self::STAND_IN_ORDER[0]));
        $this->assertSame($plain, hash('sha256', $this->servedBytes($this->documentOf($owner, self::STAND_IN_ORDER[0]))), 'premise: served before the rotation');
        $old = config('app.key');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);

        $response = $this->documentOf($owner, self::STAND_IN_ORDER[0]);
        $response->assertOk();
        $this->assertSame($plain, hash('sha256', $this->servedBytes($response)));

        config(['app.previous_keys' => []]);
        $this->assertSame(500, $this->documentOf($owner, self::STAND_IN_ORDER[0])->getStatusCode(), 'with the old key dropped it cannot be read');
    }

    #[Test]
    public function the_stored_files_are_0600_and_their_directory_0700(): void
    {
        $this->downloadedWithMarker(2);

        $this->assertNotEmpty($this->storeListing(), 'premise: files exist');
        $this->assertSame(0700, fileperms($this->statementStore()->directory()) & 0777);
        foreach (array_keys($this->storeListing()) as $name) {
            $this->assertSame(0600, fileperms($this->statementStore()->path($name)) & 0777, "{$name}");
        }
    }
}
