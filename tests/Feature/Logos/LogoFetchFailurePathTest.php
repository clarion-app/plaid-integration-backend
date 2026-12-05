<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Support\LogoStandInServer;
use Tests\TestCase;

/**
 * FR-017, FR-019, QS §6 (CLAUDE.md: external error text must be produced by
 * the real client's real failure path). The queued job runs against every
 * stand-in failure mode; what the node remembers is a catalogue code, and
 * nothing of the address, its query or the answer's text reaches a row, the
 * log or the API.
 */
class LogoFetchFailurePathTest extends TestCase
{
    use LogoJourneys;

    private const SECRET = 'STANDIN-LOGO-SECRET-141';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney(['private.stand-in.test' => ['10.0.0.5'], 'gone.stand-in.test' => []]);
        config(['plaid-integration.logo_fetch_seconds' => 2, 'plaid-integration.logo_connect_seconds' => 1]);
    }

    /** @return array<string, array{0: string, 1: string, 2: ?string, 3: ?int}> label => [url suffix, status, failure, http] */
    private function cases(): array
    {
        $host = LogoStandInServer::HOST;

        return [
            'a 404'                  => ["https://{$host}/nf?token=Q-1", 'refused', 'not_found', 404],
            'a 410'                  => ["https://{$host}/gone?token=Q-2", 'refused', 'not_found', 410],
            'a 429'                  => ["https://{$host}/rate?token=Q-3", 'retrying', 'http_error', 429],
            'a 500 echoing a secret' => ["https://{$host}/boom?token=Q-4", 'retrying', 'http_error', 500],
            'a 403'                  => ["https://{$host}/forbidden?token=Q-5", 'refused', 'http_error', 403],
            'an SVG'                 => ["https://{$host}/svg?token=Q-6", 'refused', 'unsupported_format', null],
            'an HTML page'           => ["https://{$host}/html?token=Q-7", 'refused', 'unsupported_format', null],
            'huge dimensions'        => ["https://{$host}/bigdim?token=Q-8", 'refused', 'too_large_dimensions', null],
            'a corrupt image'        => ["https://{$host}/corrupt?token=Q-9", 'refused', 'corrupt', null],
            'oversized by length'    => ["https://{$host}/oversize-len?token=Q-10", 'refused', 'too_large', null],
            'oversized chunked'      => ["https://{$host}/oversize-chunk?token=Q-11", 'refused', 'too_large', null],
            'a gzipped body'         => ["https://{$host}/gzip?token=Q-12", 'refused', 'not_an_image', null],
            'a server that never answers' => ["https://{$host}/slow?token=Q-13", 'retrying', 'timeout', null],
            'an untrusted certificate' => ['https://'.LogoStandInServer::UNTRUSTED_HOST.'/tls?token=Q-14', 'retrying', 'tls_failed', null],
            'a redirect to a private address' => ["https://{$host}/to-private?token=Q-15", 'refused', 'redirect_refused', null],
            'a name that does not resolve' => ['https://gone.stand-in.test/nowhere?token=Q-16', 'retrying', 'unreachable', null],
        ];
    }

    private function scriptModes(): void
    {
        $this->cdn->script('/nf', ['mode' => 'status', 'status' => 404]);
        $this->cdn->script('/gone', ['mode' => 'status', 'status' => 410]);
        $this->cdn->script('/rate', ['mode' => 'status', 'status' => 429]);
        $this->cdn->script('/boom', ['mode' => 'status', 'status' => 500]);
        $this->cdn->script('/forbidden', ['mode' => 'status', 'status' => 403]);
        $this->cdn->script('/svg', ['mode' => 'svg']);
        $this->cdn->script('/html', ['mode' => 'html']);
        $this->cdn->script('/bigdim', ['mode' => 'big_dimensions']);
        $this->cdn->script('/corrupt', ['mode' => 'corrupt']);
        $this->cdn->script('/oversize-len', ['mode' => 'oversized_with_length']);
        $this->cdn->script('/oversize-chunk', ['mode' => 'oversized_chunked']);
        $this->cdn->script('/gzip', ['mode' => 'gzip']);
        $this->cdn->script('/slow', ['mode' => 'sleep_past_timeout', 'seconds' => 8]);
        $this->cdn->script('/tls', ['mode' => 'png']);
        $this->cdn->script('/to-private', ['mode' => 'redirect', 'location' => 'https://private.stand-in.test/x.png']);
    }

    #[Test]
    public function every_failure_mode_is_remembered_as_a_short_catalogue_code_and_leaks_nothing(): void
    {
        $this->scriptModes();
        $logs = $this->captureLogs();
        $cases = $this->cases();
        $this->syncAddresses(array_column($cases, 0));

        $this->runLogoWork(count($cases) + 3);

        foreach ($cases as $label => [$url, $status, $failure, $http]) {
            $this->assertLogoOutcome($url, $status, $failure, attempts: 1, httpStatus: $http, message: $label);
        }

        // Premise: the failure path was real, the stand-in did answer with the secret and the query.
        $this->assertContains('Q-4', array_map(fn (array $r) => substr($r['query'], strlen('token=')), array_filter($this->cdn->requests(), fn (array $r) => $r['path'] === '/boom')), 'the 500 saw its query');

        $forbidden = [self::SECRET, 'stand-in.test', 'token=', 'Q-1', '/boom', '/nf', 'Denied'];
        $rows = DB::table('plaid_merchant_logos')->get();
        $this->assertCount(count($cases), $rows);
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(32, strlen((string) $row->failure), 'failure fits its column');
            foreach ((array) $row as $column => $value) {
                if ($column === 'url') {
                    continue;
                }
                foreach ($forbidden as $text) {
                    $this->assertStringNotContainsString($text, (string) $value, "column {$column} of {$row->url} carries remote or address text");
                }
            }
        }

        $logged = '';
        foreach ($logs->getRecords() as $record) {
            $logged .= $record->message.' '.json_encode($record->context)."\n";
        }
        foreach ([self::SECRET, 'stand-in.test', 'token=', 'Q-4'] as $text) {
            $this->assertStringNotContainsString($text, $logged, 'the log carries neither the address nor the echoed text');
        }

        $api = $this->actingAs($this->user, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent();
        foreach ([self::SECRET, 'stand-in.test', 'token=', 'unsupported_format', 'not_found'] as $text) {
            $this->assertStringNotContainsString($text, (string) $api, 'GET /transactions carries no fetch state or address');
        }

        $this->assertNoFailedJobs();
    }

    #[Test]
    public function a_polyglot_image_is_stored_as_a_clean_re_encoded_picture_not_a_failure(): void
    {
        $url = $this->cdn->url('/poly.png');
        $this->cdn->script('/poly.png', ['mode' => 'polyglot']);
        $this->syncAddresses([$url]);

        $this->runLogoWork(3);

        $this->assertLogoOutcome($url, 'stored', null, attempts: 1);
        $image = DB::table('plaid_logo_images')->sole();
        $this->assertStringNotContainsString('<html', (string) $image->data, 'the stored bytes are the re-encoded picture only');
        $this->assertSame('png', $image->format);
        $this->assertSame(strlen((string) $image->data), (int) $image->byte_size);
        $this->assertContains($image->format, ['png', 'jpeg', 'webp']);
        $this->assertNotContains($image->format, LogoFailure::codes());
    }
}
