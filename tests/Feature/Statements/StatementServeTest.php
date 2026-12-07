<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\DownloadsStatements;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * What the document route says and sends (G23, G25), for documents the real
 * command and the real queued job stored from the stand-in: Clarion's own
 * headers, the two dispositions, a file that fails verification answering
 * 500 with no document byte, the 404 bodies for a document that is not
 * here, and no Plaid client on the way.
 */
class StatementServeTest extends TestCase
{
    use DownloadsStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private PlaidStandInServer $server;
    private string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->itemId = $this->consentedStatementLink($this->owner, $this->plaid);
        $this->server = $this->downloadStandIn();
    }

    /** List and download the first $count statements (newest first). */
    private function store(int $count): void
    {
        $this->runStatementCheck();
        for ($i = 0; $i < $count; $i++) {
            if ($this->queuedDownloadJobs() === 0) {
                $this->runStatementCheck();
            }
            $this->workQueueOnce();
        }
        $this->assertCount($count, $this->plaidIdsInState('stored'), 'premise: the documents are stored');
        $this->assertNoFailedJobs();
    }

    private function fileOf(string $plaidId): string
    {
        $row = $this->downloadRowOf($this->owner, $plaidId);
        $this->assertNotNull($row, "premise: a download row for {$plaidId}");
        $this->assertNotEmpty($row['file_name'], "premise: {$plaidId} has a stored file");
        $path = $this->statementStore()->path($row['file_name']);
        $this->assertFileExists($path);

        return $path;
    }

    #[Test]
    public function a_stored_document_has_exactly_clarions_headers_and_none_of_plaids(): void
    {
        $this->store(1);
        $plaidId = self::STAND_IN_ORDER[0];
        $row = $this->statementRowOf($this->owner, $plaidId);

        $response = $this->documentOf($this->owner, $plaidId);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame((string) $row['document_bytes'], $response->headers->get('Content-Length'), 'the plaintext size');
        $this->assertSame('none', $response->headers->get('Accept-Ranges'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString('sandbox', $csp, 'sandbox is deliberately not sent');
        foreach ($response->headers->keys() as $name) {
            $this->assertStringNotContainsStringIgnoringCase('plaid', $name, 'no header copied from Plaid\'s answer');
        }
        $this->assertSame(strlen($this->servedBytes($response)), (int) $row['document_bytes'], 'and the body has that length');
    }

    #[Test]
    public function inline_is_the_default_and_download_one_makes_an_attachment_of_the_same_document(): void
    {
        $this->store(1);
        $plaidId = self::STAND_IN_ORDER[0];

        $inline = $this->documentOf($this->owner, $plaidId);
        $attachment = $this->documentOf($this->owner, $plaidId, download: true);

        $this->assertStringStartsWith('inline;', (string) $inline->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment;', (string) $attachment->headers->get('Content-Disposition'));
        $this->assertSame($this->servedBytes($inline), $this->servedBytes($attachment));
    }

    #[Test]
    public function the_file_name_has_an_ascii_fallback_and_a_utf8_form_and_no_id_or_long_number(): void
    {
        $this->store(1);
        $plaidId = self::STAND_IN_ORDER[0];
        $row = $this->statementRowOf($this->owner, $plaidId);
        DB::table('plaid_accounts')->where('id', $row['plaid_account_id'])->update(['name' => 'Café Épargne 123456789012 Plan', 'mask' => '8801']);

        $disposition = (string) $this->documentOf($this->owner, $plaidId, download: true)->headers->get('Content-Disposition');

        $this->assertMatchesRegularExpression('/^attachment; filename="[\x20-\x7e]+"; filename\*=UTF-8\'\'[A-Za-z0-9%._~-]+$/', $disposition);
        $this->assertStringContainsString('Caf_ _pargne', $disposition, 'the ASCII fallback replaces what it cannot carry');
        $this->assertStringContainsString("filename*=UTF-8''".rawurlencode('First Platypus Bank'), $disposition);
        $this->assertStringContainsString(rawurlencode('Café Épargne'), $disposition, 'the UTF-8 form keeps it');
        $this->assertStringContainsString('2026-03.pdf', rawurldecode($disposition));
        $this->assertStringNotContainsString('123456789012', $disposition, 'a long run of digits is dropped');
        $this->assertStringContainsString('8801', $disposition, 'the mask stays');
        $this->assertStringNotContainsString($plaidId, $disposition);
        $this->assertStringNotContainsString($row['id'], $disposition);
    }

    /** @return array<string, array{0: string}> */
    public static function damages(): array
    {
        return ['a truncated file' => ['truncated'], 'a flipped byte' => ['flipped'], 'a file swapped from another statement' => ['swapped']];
    }

    #[Test]
    #[DataProvider('damages')]
    public function a_file_that_does_not_verify_is_a_500_with_no_document_byte_and_the_log_names_the_statement_id_only(string $damage): void
    {
        $this->store(2);
        [$plaidId, $other] = [self::STAND_IN_ORDER[0], self::STAND_IN_ORDER[1]];
        $this->documentOf($this->owner, $plaidId)->assertOk();
        $path = $this->fileOf($plaidId);
        $bytes = (string) file_get_contents($path);
        if ($damage === 'truncated') {
            file_put_contents($path, substr($bytes, 0, strlen($bytes) - 40));
        } elseif ($damage === 'flipped') {
            $at = intdiv(strlen($bytes), 2);
            $bytes[$at] = chr(ord($bytes[$at]) ^ 0x01);
            file_put_contents($path, $bytes);
        } else {
            file_put_contents($path, (string) file_get_contents($this->fileOf($other)));
        }
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $response = $this->documentOf($this->owner, $plaidId);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(['error' => 'document_unreadable'], $response->json(), 'the documented body, in the usual JSON');
        $this->assertStringNotContainsString('%PDF', $response->getContent(), 'no document byte');
        $this->assertStringNotContainsString($plaidId, (string) $response->getContent());
        $statementId = DeterministicId::statement((string) $this->owner->id, $plaidId);
        $about = array_values(array_filter($logged, fn (string $line) => str_contains($line, $statementId)));
        $this->assertNotEmpty($about, 'the log names the statement id');
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($plaidId, $line, 'never the Plaid statement id');
            $this->assertStringNotContainsString('.cps', $line, 'never a file name');
            $this->assertStringNotContainsString('%PDF', $line);
        }
        $this->documentOf($this->owner, $other)->assertOk();
    }

    #[Test]
    public function a_statement_that_is_waiting_retrying_or_refused_answers_404_not_stored(): void
    {
        $this->store(1);
        $this->documentOf($this->owner, self::STAND_IN_ORDER[0])->assertOk();

        // waiting: listed, never downloaded.
        $waiting = $this->documentOf($this->owner, self::STAND_IN_ORDER[7]);
        $this->assertSame(404, $waiting->getStatusCode());
        $this->assertSame(['error' => 'not_stored'], $waiting->json());

        // retrying: a real transient failure.
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null]);
        $this->runStatementCheck();
        $this->workQueueOnce();
        $this->assertSame('retrying', $this->downloadRowOf($this->owner, self::STAND_IN_ORDER[1])['outcome'] ?? null, 'premise: retrying');
        $retrying = $this->documentOf($this->owner, self::STAND_IN_ORDER[1]);
        $this->assertSame(404, $retrying->getStatusCode());
        $this->assertSame(['error' => 'not_stored'], $retrying->json());

        // refused: not a PDF.
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf', 'not_pdf' => 'html']);
        $this->runStatementCheck();
        $this->workQueueOnce();
        $this->assertSame('refused_not_pdf', $this->statementRowOf($this->owner, self::STAND_IN_ORDER[2])['document_state'], 'premise: refused');
        $refused = $this->documentOf($this->owner, self::STAND_IN_ORDER[2]);
        $this->assertSame(404, $refused->getStatusCode());
        $this->assertSame(['error' => 'not_stored'], $refused->json());
    }

    #[Test]
    public function a_replicated_stored_row_with_no_stored_download_row_here_answers_404_not_on_this_node(): void
    {
        $this->store(1);
        $this->documentOf($this->owner, self::STAND_IN_ORDER[0])->assertOk();
        $row = $this->statementRowOf($this->owner, self::STAND_IN_ORDER[7]);
        DB::table('plaid_statements')->where('id', $row['id'])->update(['document_state' => 'stored', 'document_bytes' => 1234, 'stored_at' => Carbon::now()]);
        $this->assertNull($this->downloadRowOf($this->owner, self::STAND_IN_ORDER[7]), 'premise: nothing stored on this node for it');

        $response = $this->documentOf($this->owner, self::STAND_IN_ORDER[7]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => 'not_on_this_node'], $response->json());
    }

    #[Test]
    public function serving_constructs_no_plaid_client(): void
    {
        $this->store(1);
        $this->app->bind(PlaidClient::class, fn () => throw new \LogicException('a Plaid client was constructed'));
        $this->app->bind(PlaidClientFactory::class, fn () => throw new \LogicException('a Plaid client factory was constructed'));

        $response = $this->documentOf($this->owner, self::STAND_IN_ORDER[0]);

        $response->assertOk();
        $this->assertSame((int) $this->statementRowOf($this->owner, self::STAND_IN_ORDER[0])['document_bytes'], strlen($this->servedBytes($response)));
    }
}
