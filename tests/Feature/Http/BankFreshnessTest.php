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
 * What an owner reads about Plaid's own updates from the bank, next to the
 * time of Clarion's last download. Links are made through POST /items and the
 * queued download; the bank times a health check would have stored are then
 * set on the row, because this test is about reading them.
 */
class BankFreshnessTest extends TestCase
{
    use ChecksHealth;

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

    /** A downloaded link whose last download was $downloadedMinutesAgo minutes ago and whose bank times are as given. */
    private function link(string $key, ?Carbon $bankSuccess, ?Carbon $bankFailure, int $downloadedMinutesAgo = 10): string
    {
        $id = $this->linkPollable($this->owner, $this->plaid, $key);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update([
            'last_success_at' => Carbon::now()->subMinutes($downloadedMinutesAgo),
        ]);
        DB::table('plaid_items')->where('id', $id)->update([
            'bank_last_success_at' => $bankSuccess,
            'bank_last_failure_at' => $bankFailure,
            'health_checked_at'    => Carbon::now()->subHour(),
        ]);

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

    #[Test]
    public function a_bank_update_four_days_old_is_stale_while_clarions_own_download_is_ten_minutes_old(): void
    {
        $bank = Carbon::now()->subDays(4);
        $id = $this->link('old', $bank, null);
        $before = $this->item($id);

        $health = $before['connection_health'];
        $this->assertTrue($health['stale']);
        $this->assertFalse($health['bank_latest_failed']);
        $this->assertSame($bank->toDateTimeString(), substr(str_replace('T', ' ', $health['bank_last_success_at']), 0, 19));
        $this->assertNull($health['bank_last_failure_at']);
        $this->assertNotSame($before['last_success_at'], $health['bank_last_success_at'], 'the two times are distinct');
        $this->assertSame(
            Carbon::now()->subMinutes(10)->toDateTimeString(),
            substr(str_replace('T', ' ', $before['last_success_at']), 0, 19),
            'Clarion\'s own download time is unchanged'
        );
    }

    #[Test]
    public function a_failure_after_the_last_success_is_reported_and_is_stale_even_when_the_success_is_recent(): void
    {
        $failure = Carbon::now()->subHours(2);
        $id = $this->link('fail', Carbon::now()->subHours(5), $failure);

        $health = $this->item($id)['connection_health'];

        $this->assertTrue($health['bank_latest_failed']);
        $this->assertSame($failure->toDateTimeString(), substr(str_replace('T', ' ', $health['bank_last_failure_at']), 0, 19));
        $this->assertNotNull($health['bank_last_success_at']);
        $this->assertTrue($health['stale']);
    }

    #[Test]
    public function a_failure_older_than_the_last_success_is_not_the_latest_and_not_stale(): void
    {
        $id = $this->link('healed', Carbon::now()->subHour(), Carbon::now()->subDay());

        $health = $this->item($id)['connection_health'];

        $this->assertFalse($health['bank_latest_failed']);
        $this->assertNotNull($health['bank_last_failure_at'], 'the failure time is still returned');
        $this->assertFalse($health['stale']);
    }

    #[Test]
    public function a_success_an_hour_ago_with_no_failure_is_not_stale(): void
    {
        $id = $this->link('fresh', Carbon::now()->subHour(), null);

        $health = $this->item($id)['connection_health'];

        $this->assertFalse($health['stale']);
        $this->assertFalse($health['bank_latest_failed']);
        $this->assertNotNull($health['bank_last_success_at']);
        $this->assertNull($health['bank_last_failure_at']);
    }

    #[Test]
    public function a_link_whose_bank_times_were_never_reported_has_nulls_not_false(): void
    {
        $id = $this->link('never', null, null);

        $health = $this->item($id)['connection_health'];

        $this->assertNull($health['stale']);
        $this->assertNull($health['bank_latest_failed']);
        $this->assertNull($health['bank_last_success_at']);
        $this->assertNull($health['bank_last_failure_at']);
    }

    #[DataProvider('storedStatuses')]
    #[Test]
    public function staleness_never_changes_the_status_or_the_message(string $status, ?string $message): void
    {
        $id = $this->link('st'.$status, Carbon::now()->subDays(6), Carbon::now()->subDay());
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update(['status' => $status]);
        $stored = $this->item($id);
        $this->assertTrue($stored['connection_health']['stale'], 'premise: stale');

        DB::table('plaid_items')->where('id', $id)->update(['bank_last_success_at' => Carbon::now()->subHour(), 'bank_last_failure_at' => null]);
        $fresh = $this->item($id);
        $this->assertFalse($fresh['connection_health']['stale'], 'premise: not stale');

        $this->assertSame($fresh['status'], $stored['status']);
        $this->assertSame($fresh['message'], $stored['message']);
        $this->assertSame($fresh['attention_reason'], $stored['attention_reason']);
        $this->assertSame($status, DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status'), 'nothing was written');
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function storedStatuses(): array
    {
        return ['active' => ['active', null], 'failed' => ['failed', null], 'syncing_history' => ['syncing_history', null]];
    }

    #[DataProvider('endingStatuses')]
    #[Test]
    public function a_link_being_removed_or_disconnected_has_no_stale_and_no_latest_failure(string $status): void
    {
        $id = $this->link('end'.$status, Carbon::now()->subDays(6), Carbon::now()->subDay());
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update(['status' => $status]);

        $health = $this->item($id)['connection_health'];

        $this->assertNull($health['stale']);
        $this->assertNull($health['bank_latest_failed']);
        $this->assertNotNull($health['bank_last_success_at'], 'the stored times are still returned');
        $this->assertNotNull($health['bank_last_failure_at']);
    }

    /** @return array<string, array{0: string}> */
    public static function endingStatuses(): array
    {
        return ['removing' => ['removing'], 'disconnected' => ['disconnected']];
    }
}
