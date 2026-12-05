<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * A failed download names an institution outage when Plaid's own fresh report
 * says the institution has problems; the status never changes because of it.
 * Links are made through POST /items and the queued download; the stored
 * status and the institution row a health check would have stored are then set
 * on the rows, because this test is about reading them.
 */
class OutageMessageTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    /** A stored failure sentence,. */
    private const FAILURE = 'Clarion could not reach Plaid. It will try again shortly.';

    private const LOGIN_MESSAGE = 'Your institution needs you to sign in again. Use Repair to reconnect this link.';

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

    /** A linked institution with the stored status, its stored message and the institution row. */
    private function link(string $status, ?string $message, ?string $health, ?float $checkedHoursAgo, ?string $institutionName = 'Platypus Bank'): string
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'out', 'ins_out');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update([
            'status'             => $status,
            'last_error_message' => $message,
            'last_error_code'    => $message === null ? null : 'network',
            'attention_reason'   => $status === 'needs_attention' ? 'ITEM_LOGIN_REQUIRED' : null,
        ]);
        if ($health !== null || $institutionName !== null) {
            $this->storeInstitution($this->owner->id, 'ins_out', [
                'name'              => $institutionName,
                'health'            => $health,
                'health_checked_at' => $checkedHoursAgo === null ? null : Carbon::now()->subSeconds((int) ($checkedHoursAgo * 3600)),
            ]);
        }

        return $id;
    }

    private function item(string $id): array
    {
        foreach ($this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->json('data') as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail("item {$id} is not listed");
    }

    /** @return array<string, array{0: string, 1: float}> */
    public static function problemsWithinFreshness(): array
    {
        return [
            'degraded, checked 2 hours ago'  => ['degraded', 2],
            'degraded, checked 25 hours ago' => ['degraded', 25],
            'down, checked 2 hours ago'      => ['down', 2],
            'down, checked 25 hours ago'     => ['down', 25],
        ];
    }

    #[DataProvider('problemsWithinFreshness')]
    #[Test]
    public function a_failed_download_at_an_institution_reported_to_have_problems_is_prefixed_and_the_stored_sentence_kept_whole(string $health, float $hoursAgo): void
    {
        $id = $this->link('failed', self::FAILURE, $health, $hoursAgo);

        $item = $this->item($id);

        $this->assertSame('Plaid reports that Platypus Bank is having problems right now. '.self::FAILURE, $item['message']);
        $this->assertSame('failed', $item['status'], 'the report never changes the status');
        $this->assertTrue($item['institution']['problem_reported']);
        $this->assertSame($health, $item['institution']['health']);
        $this->assertSame(self::FAILURE, DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('last_error_message'), 'the prefix is never stored');
    }

    #[Test]
    public function the_name_falls_back_to_the_links_own_institution_name_when_the_institution_has_none(): void
    {
        $id = $this->link('failed', self::FAILURE, 'degraded', 2, null);

        $item = $this->item($id);

        $this->assertSame('Plaid reports that Fixture Bank out is having problems right now. '.self::FAILURE, $item['message']);
        $this->assertNull($item['institution']['name']);
    }

    /** @return array<string, array{0: ?string, 1: ?float}> */
    public static function reportsThatAreNotProblems(): array
    {
        return [
            'healthy'                     => ['healthy', 2],
            'health not known'            => [null, null],
            'degraded, checked 27 hours ago' => ['degraded', 27],
            'down, checked 27 hours ago'  => ['down', 27],
        ];
    }

    #[DataProvider('reportsThatAreNotProblems')]
    #[Test]
    public function a_healthy_unknown_or_stale_report_leaves_the_message_unchanged(?string $health, ?float $hoursAgo): void
    {
        $id = $this->link('failed', self::FAILURE, $health, $hoursAgo);

        $item = $this->item($id);

        $this->assertSame(self::FAILURE, $item['message']);
        $this->assertIsArray($item['institution'], 'the institution row exists, so it is shown');
        $this->assertFalse($item['institution']['problem_reported']);
        $this->assertSame($health, $item['institution']['health']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function otherStatuses(): array
    {
        return [
            'needs_attention' => ['needs_attention', self::LOGIN_MESSAGE],
            'disconnected'    => ['disconnected', 'Plaid has disconnected this link. Remove it and link the institution again.'],
        ];
    }

    #[DataProvider('otherStatuses')]
    #[Test]
    public function needs_attention_and_disconnected_messages_are_never_prefixed(string $status, string $message): void
    {
        $id = $this->link($status, $message, 'degraded', 2);

        $item = $this->item($id);

        $this->assertSame($message, $item['message']);
        $this->assertSame($status, $item['status']);
        $this->assertTrue($item['institution']['problem_reported'], 'the information is still reported');
    }

    #[Test]
    public function a_degraded_institution_with_a_healthy_active_link_reports_the_problem_without_a_status_or_message(): void
    {
        $id = $this->link('active', null, 'degraded', 2);

        $item = $this->item($id);

        $this->assertTrue($item['institution']['problem_reported']);
        $this->assertSame('active', $item['status']);
        $this->assertNull($item['message']);
        $this->assertNull($item['attention_reason']);
    }
}
