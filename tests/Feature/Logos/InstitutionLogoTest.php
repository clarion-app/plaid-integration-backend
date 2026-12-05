<?php

namespace Tests\Feature\Logos;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Feature\Concerns\ServesLogos;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * FR-008, research R11, quickstart §9. The institution's logo arrives in the
 * answer of the daily /institutions/get_by_id call that spec 140's
 * `plaid:check-health` already makes, and is kept from there: through the real
 * command, with Plaid's answers scripted, never by calling the writer.
 */
class InstitutionLogoTest extends TestCase
{
    use ChecksHealth, ServesLogos;

    private const T0 = '2026-12-05 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    /** What the next institution answer carries as `logo` (an array means "answer as built"). */
    private mixed $answer = null;
    private bool $logoKeyMissing = false;
    private bool $institutionFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($this->plaid, null, function (array $body) {
            if ($this->institutionFails) {
                return new ConnectException('cURL error 28: timed out', new Request('POST', 'https://sandbox.plaid.com/institutions/get_by_id'));
            }
            $id = (string) $body['institution_id'];
            if ($this->logoKeyMissing) {
                return PlaidResponses::institution($id, omit: ['institution.logo']);
            }
            if ($this->answer !== null && !is_string($this->answer)) {
                return PlaidResponses::institution($id, overrides: ['institution' => ['logo' => $this->answer]]);
            }

            return PlaidResponses::institution($id, logo: $this->answer);
        });
    }

    private function png(int $red = 200): string
    {
        return base64_encode($this->pictureBytes('png', $red));
    }

    /** Move a day on and run the command, so every institution is due again. */
    private function nextDay(): void
    {
        $this->travelTo(Carbon::now()->addHours(25));
        $this->assertSame(0, $this->runHealthCheck());
    }

    private function logoRows(): array
    {
        return DB::table('plaid_institution_logos')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function listedLogoIds(): array
    {
        $items = $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data');

        return array_map(fn (array $i) => $i['institution']['logo_id'] ?? null, $items);
    }

    private function captureLogs(): TestHandler
    {
        config([
            'logging.default'               => 'institution-logo-capture',
            'logging.channels.institution-logo-capture' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);

        return $this->app->make('log')->channel('institution-logo-capture')->getLogger()->getHandlers()[0];
    }

    #[Test]
    public function a_base64_png_gives_both_links_to_the_institution_one_served_logo_and_keeps_one_row(): void
    {
        $this->answer = $this->png();
        $this->linkPollable($this->owner, $this->plaid, 'one', 'ins_x');
        $this->linkPollable($this->owner, $this->plaid, 'two', 'ins_x');

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertCount(1, $this->logoRows(), 'one row for the owner and institution');
        $served = (string) $this->logoRows()[0]['served_id'];
        $this->assertSame([$served, $served], $this->listedLogoIds(), 'both links show it');
        $response = $this->fetchLogo($this->owner, $served)->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertNotSame('', (string) $response->getContent());
    }

    /** @return array<string, array{0: string}> */
    public static function unusableAnswers(): array
    {
        return [
            'null'               => ['null'],
            'a missing key'      => ['missing'],
            'invalid base64'     => ['invalid'],
            'svg bytes'          => ['svg'],
            'oversized'          => ['oversized'],
            'a failed check'     => ['failed'],
            'a 65-char id'       => ['long_id'],
        ];
    }

    #[DataProvider('unusableAnswers')]
    #[Test]
    public function an_unusable_answer_keeps_the_earlier_logo_and_the_institution_write_still_succeeds(string $case): void
    {
        $institutionId = $case === 'long_id' ? str_repeat('i', 65) : 'ins_keep';
        $this->linkPollable($this->owner, $this->plaid, 'keep', 'ins_keep');
        if ($case === 'long_id') {
            // Only a row written outside the model can hold 65 characters; the check then asks Plaid for it.
            DB::table('plaid_items')->update(['institution_id' => $institutionId]);
        } else {
            // The earlier logo, as an earlier good check left it.
            $this->institutionPicture($this->owner->id, $institutionId, $this->pictureBytes('png', 90));
            if ($case === 'failed') {
                // That earlier good check also left its institution row, which the list needs to show the logo
                // (contracts/api.md §GET /items: no `PlaidInstitution` row, no logo either). The other cases
                // get theirs from the check under test, so they are not seeded (they assert on its write).
                $institution = new PlaidInstitution();
                $institution->forceFill([
                    'id'                => DeterministicId::institution($this->owner->id, $institutionId),
                    'user_id'           => $this->owner->id,
                    'institution_id'    => $institutionId,
                    'name'              => 'Earlier Bank',
                    'health_checked_at' => Carbon::now()->subDay(),
                ])->save();
            }
        }
        $before = $this->logoRows();

        match ($case) {
            'null'      => $this->answer = null,
            'missing'   => $this->logoKeyMissing = true,
            'invalid'   => $this->answer = '!!!not-base64!!!',
            'svg'       => $this->answer = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"><rect width="4" height="4"/></svg>'),
            'oversized' => $this->answer = str_repeat('A', 349532),
            'failed'    => $this->institutionFails = true,
            'long_id'   => $this->answer = $this->png(),
        };
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame(1, $this->institutionCallCount($institutionId), 'premise: the institution was asked');
        if ($case === 'long_id') {
            $this->assertSame([], $this->logoRows(), 'a 65-character id keeps no logo');
        } else {
            $this->assertEquals($before, $this->logoRows(), 'the earlier logo is untouched');
            $this->assertSame($before[0]['served_id'], $this->listedLogoIds()[0], 'and still shown');
        }
        if ($case !== 'failed') {
            $this->assertSame(1, DB::table('plaid_institutions')->count(), 'the institution write succeeded');
            $this->assertNotNull(DB::table('plaid_institutions')->value('health_checked_at'));
            $text = '';
            foreach ($logs->getRecords() as $record) {
                $text .= $record->message.' '.json_encode($record->context)."\n";
            }
            $this->assertStringNotContainsString($this->png(), $text, 'the log carries a code, never the picture');
        }
    }

    #[Test]
    public function same_bytes_publish_nothing(): void
    {
        $this->answer = $this->png(150);
        $this->linkPollable($this->owner, $this->plaid, 'same', 'ins_same');
        $bridge = $this->enableRecordingBridge();
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertCount(1, $bridge->payloadsFor('plaid_institution_logos'), 'premise: the first answer published the logo once');
        $this->assertCount(1, $this->logoRows(), 'premise: and stored it');
        $before = $this->logoRows();
        $bridge->reset();

        $this->nextDay();

        $this->assertGreaterThan(1, $this->institutionCallCount('ins_same'), 'premise: asked again with the same picture');
        $this->assertEquals($before, $this->logoRows(), 'no write: not even updated_at moved');
        $this->assertSame([], $bridge->payloadsFor('plaid_institution_logos'), 'no publish');
        $this->assertNotSame([], $bridge->payloadsFor('plaid_institutions'), 'the institution itself still publishes');
        $this->assertStringNotContainsString(
            (string) $before[0]['data'],
            json_encode($bridge->payloadsFor('plaid_institutions'), JSON_UNESCAPED_SLASHES),
            'the picture never rides along on the published institution'
        );
    }

    #[Test]
    public function new_bytes_give_a_new_served_id_and_exactly_one_publish(): void
    {
        $this->answer = $this->png(150);
        $this->linkPollable($this->owner, $this->plaid, 'new', 'ins_new');
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertCount(1, $this->logoRows(), 'premise: the first answer was kept');
        $first = $this->logoRows()[0];
        $bridge = $this->enableRecordingBridge();

        $this->answer = $this->png(30);
        $this->nextDay();

        $rows = $this->logoRows();
        $this->assertCount(1, $rows, 'the same row is replaced');
        $this->assertSame($first['id'], $rows[0]['id']);
        $this->assertNotSame($first['served_id'], $rows[0]['served_id']);
        $this->assertNotSame($first['content_sha256'], $rows[0]['content_sha256']);
        $this->assertMatchesRegularExpression(self::UUID_PATTERN, $rows[0]['served_id']);
        $this->assertCount(1, $bridge->payloadsFor('plaid_institution_logos'), 'exactly one publish');
        $this->fetchLogo($this->owner, $first['served_id'])->assertNotFound();
        $this->fetchLogo($this->owner, $rows[0]['served_id'])->assertOk();
    }

    #[Test]
    public function a_full_institution_reserve_writes_nothing_and_logs_storage_full(): void
    {
        config(['plaid-integration.logo_institution_reserve_bytes' => 10]);
        $this->answer = $this->png();
        $this->linkPollable($this->owner, $this->plaid, 'full', 'ins_full');
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->runHealthCheck());

        $this->assertSame([], $this->logoRows(), 'nothing is written');
        $this->assertSame(1, DB::table('plaid_institutions')->count(), 'the institution write still succeeds');
        $text = '';
        foreach ($logs->getRecords() as $record) {
            $text .= $record->message.' '.json_encode($record->context)."\n";
        }
        $this->assertStringContainsString('storage_full', $text);
    }

    #[Test]
    public function the_logo_adds_no_plaid_call_to_spec_140s_budget(): void
    {
        $this->answer = $this->png();
        $this->linkPollable($this->owner, $this->plaid, 'budget', 'ins_budget');

        $this->assertSame(0, $this->runHealthCheck());
        $this->nextDay();

        $this->assertSame(2, $this->institutionCallCount('ins_budget'), 'one institution call per day, as without a logo');
        $this->assertSame([], $this->plaid->unscriptedCalls());
        $paths = array_unique(array_column($this->healthCallLog, 'path'));
        sort($paths);
        $this->assertSame(['/institutions/get_by_id', '/item/get'], $paths, 'no other Plaid path is asked');
        $this->assertCount(1, $this->logoRows());
    }
}
