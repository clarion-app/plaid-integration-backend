<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Feature\Concerns\ServesLogos;
use Tests\TestCase;

/**
 * FR-014, contracts/api.md §New (`GET /logos/{id}`), quickstart §5. The
 * headers are Clarion's own values; the type always comes from the stored
 * format, never from the remote server; ids are random, never derived.
 *
 * Red against the stub controller, which answers 404 to every id.
 */
class LogoServingTest extends TestCase
{
    use LogoJourneys, ServesLogos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function formats(): array
    {
        return [
            'png'  => ['png', 'image/png', 'logo.png'],
            'jpeg' => ['jpeg', 'image/jpeg', 'logo.jpg'],
            'webp' => ['webp', 'image/webp', 'logo.webp'],
        ];
    }

    #[DataProvider('formats')]
    #[Test]
    public function a_merchant_picture_is_served_with_exactly_the_contract_headers(string $format, string $type, string $filename): void
    {
        $bytes = $this->pictureBytes($format);
        $id = $this->pictureRow($bytes, $format);

        $response = $this->fetchLogo($this->user, $id);

        $response->assertOk();
        $this->assertSame($bytes, $response->getContent(), 'the body is the stored bytes');
        $this->assertSame($type, $response->headers->get('Content-Type'));
        $this->assertSame((string) strlen($bytes), $response->headers->get('Content-Length'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('inline; filename="'.$filename.'"', $response->headers->get('Content-Disposition'));
        $this->assertSame('"'.$id.'"', $response->headers->get('ETag'));
        $cache = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
        $this->assertEqualsCanonicalizing(['private', 'max-age=31536000', 'immutable'], $cache);
    }

    #[Test]
    public function an_institution_picture_is_served_from_its_served_id_decoded_from_base64(): void
    {
        $bytes = $this->pictureBytes('jpeg');
        $logo = $this->institutionPicture($this->user->id, 'ins_fixture_1', $bytes, 'jpeg');

        $response = $this->fetchLogo($this->user, $logo->served_id);

        $response->assertOk();
        $this->assertSame($bytes, $response->getContent(), 'the body is the decoded bytes, not base64 text');
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame((string) strlen($bytes), $response->headers->get('Content-Length'));
        $this->assertSame('inline; filename="logo.jpg"', $response->headers->get('Content-Disposition'));
        $this->assertSame('"'.$logo->served_id.'"', $response->headers->get('ETag'));

        $this->fetchLogo($this->user, $logo->id)->assertNotFound();
    }

    #[Test]
    public function a_deleted_or_emptied_institution_logo_is_not_served(): void
    {
        $bytes = $this->pictureBytes('png');
        $trashed = $this->institutionPicture($this->user->id, 'ins_trashed', $bytes);
        $trashed->delete();
        $emptied = $this->institutionPicture($this->user->id, 'ins_emptied', $bytes);
        $emptied->forceFill(['data' => '', 'byte_size' => 0])->save();

        $this->fetchLogo($this->user, $trashed->served_id)->assertNotFound();
        $this->fetchLogo($this->user, $emptied->served_id)->assertNotFound();
    }

    #[Test]
    public function if_none_match_with_the_current_etag_gives_304_and_no_body(): void
    {
        $id = $this->pictureRow($this->pictureBytes('png'));

        $response = $this->fetchLogo($this->user, $id, ['If-None-Match' => '"'.$id.'"']);

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent());

        $other = $this->fetchLogo($this->user, $id, ['If-None-Match' => '"'.Str::uuid().'"']);
        $other->assertOk();
    }

    #[Test]
    public function an_unknown_id_is_404_with_an_empty_json_body(): void
    {
        $response = $this->fetchLogo($this->user, (string) Str::uuid());

        $response->assertNotFound();
        $this->assertContains(trim((string) $response->getContent()), ['', '[]', '{}'], 'an empty JSON body');
        $this->assertStringContainsString('json', (string) $response->headers->get('Content-Type'));
    }

    #[Test]
    public function a_row_with_an_unknown_stored_format_is_404_and_logged_by_id_only(): void
    {
        $marker = 'PICTURE-BYTES-141';
        $id = $this->pictureRow($marker, 'svg');
        $logs = $this->captureLogs();

        $response = $this->fetchLogo($this->user, $id);

        $response->assertNotFound();
        $this->assertStringNotContainsString($marker, (string) $response->getContent());
        $lines = array_filter($logs->getRecords(), fn ($record) => str_contains((string) $record->message.json_encode($record->context), $id));
        $this->assertNotEmpty($lines, 'a log line names the id');
        foreach ($logs->getRecords() as $record) {
            $text = (string) $record->message.json_encode($record->context);
            $this->assertStringNotContainsString($marker, $text, 'the log never carries the bytes');
            $this->assertStringNotContainsString('svg', strtolower($text), 'the log says the id only, not what was stored');
        }
    }

    #[Test]
    public function polyglot_is_served_clean(): void
    {
        $url = $this->cdn->url('/poly.png');
        $this->cdn->script('/poly.png', ['mode' => 'polyglot', 'content_type' => 'text/html']);
        $itemId = $this->syncAddresses([$url]);
        $this->runLogoWork(3);

        $logoId = $this->logoIdOfFirstRow();
        $this->assertNotNull($logoId, 'the polyglot was stored (as a clean re-encoded image)');

        $response = $this->fetchLogo($this->user, $logoId)->assertOk();
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('alert(1)', $body);
        $this->assertSame("\x89PNG", substr($body, 0, 4), 'a PNG, re-encoded');
        $this->assertSame('image/png', $response->headers->get('Content-Type'), 'the stand-in claimed text/html; the stored format decides');
        $this->assertNotNull($itemId);
    }

    #[Test]
    public function served_id_is_not_derived_from_the_bytes_or_the_address_and_a_refetch_gets_a_new_one(): void
    {
        $url = $this->cdn->url('/derive.png');
        $this->syncAddresses([$url]);
        $this->runLogoWork(3);

        $first = $this->logoIdOfFirstRow();
        $this->assertNotNull($first, 'premise: the logo was fetched and stored');
        $image = DB::table('plaid_logo_images')->where('id', $first)->first();
        $this->assertNotNull($image, 'the served id of a merchant logo is its picture row id');
        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $first);
        $this->assertFalse($this->isDerivedFrom($first, $image->content_sha256), 'not formatted from content_sha256');
        $this->assertFalse($this->isDerivedFrom($first, hash('sha256', $url)), 'not formatted from sha256(url)');

        // The link's transactions go away; the next run deletes the row and the
        // picture; the address is referenced again and fetched again.
        DB::table('plaid_transactions')->update(['deleted_at' => now()->toDateTimeString()]);
        $this->runLogoWork(2);
        $this->assertSame(0, DB::table('plaid_logo_images')->count(), 'premise: cleanup deleted the picture');
        $this->peerTransaction($this->user->id, $url);
        $this->runLogoWork(3);

        $row = $this->rowOf($url);
        $this->assertSame('stored', $row->status, 'premise: fetched again');
        $second = (string) $row->image_id;
        $this->assertSame(2, $this->cdn->requestCount('/derive.png'), 'premise: the same bytes came from the stand-in twice');
        $this->assertSame($image->content_sha256, DB::table('plaid_logo_images')->where('id', $second)->value('content_sha256'), 'premise: the same bytes');
        $this->assertNotSame($first, $second, 'the same bytes stored again get a different id');
        $this->assertFalse($this->isDerivedFrom($second, $image->content_sha256));
        $this->assertFalse($this->isDerivedFrom($second, hash('sha256', $url)));

        $this->fetchLogo($this->user, $first)->assertNotFound();
        $this->fetchLogo($this->user, $second)->assertOk();
    }

    /** The logo id GET /transactions carries for the first synced address. */
    private function logoIdOfFirstRow(): ?string
    {
        $id = DeterministicId::transaction($this->user->id, 'tx-item-fixture-0001-0');
        foreach ($this->actingAs($this->user, 'api')->getJson($this->api('/transactions?per_page=100'))->assertOk()->json('data') as $row) {
            if ($row['id'] === $id) {
                return $row['logo_id'] ?? null;
            }
        }

        return null;
    }
}
