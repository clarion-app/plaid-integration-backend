<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * How an expiring or expired consent combines with the stored status and the
 * other overlays, as the owner reads it. Links are made through POST /items
 * and the queued download; the stored status and the expiry a health check
 * would have stored are then set on the rows, because this test is about
 * reading them, not about the check.
 */
class ConsentPrecedenceTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    /** The stored sentence of an ITEM_LOGIN_REQUIRED failure, as spec 137 stores it. */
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

    /** A link with the stored status and an expiry $days days from now (null for none). */
    private function link(string $key, string $status = 'active', ?float $days = null, array $state = []): string
    {
        $id = $this->linkPollable($this->owner, $this->plaid, $key);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update(['status' => $status] + $state);
        DB::table('plaid_items')->where('id', $id)->update([
            'consent_expires_at' => $days === null ? null : Carbon::now()->addSeconds((int) ($days * 86400)),
            'health_checked_at'  => Carbon::now()->subHour(),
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

    private function storedStatus(string $id): string
    {
        return (string) DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status');
    }

    private function repairToken(string $id)
    {
        return $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair']);
    }

    /** @return array<string, array{0: string}> */
    public static function syncableStatuses(): array
    {
        return ['active' => ['active'], 'failed' => ['failed'], 'syncing_history' => ['syncing_history']];
    }

    #[DataProvider('syncableStatuses')]
    #[Test]
    public function an_expired_consent_shows_as_needing_attention_without_changing_the_stored_status_or_gating_downloads(string $stored): void
    {
        $state = $stored === 'failed' ? ['last_error_code' => 'network', 'last_error_message' => 'Clarion could not reach Plaid. It will try again shortly.', 'next_retry_at' => Carbon::now()->addMinutes(5)] : [];
        $id = $this->link('x'.$stored, $stored, -2, $state);
        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate());

        $item = $this->item($id);

        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame('consent_expired', $item['attention_reason']);
        $this->assertSame(ErrorCatalog::CONSENT_EXPIRED_MESSAGE, $item['message']);
        $this->assertSame('expired', $item['connection_health']['consent_state']);
        $this->assertFalse($item['connection_health']['consent_warning'], 'the overlay is the one call to action, not a second warning');
        $this->assertSame($stored, $this->storedStatus($id), 'never stored');

        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202);

        if ($stored !== 'failed') {
            DB::table('jobs')->delete();
            $this->travelTo(Carbon::now()->addHours((int) config('plaid-integration.sync_interval_hours') + 1));
            $this->assertSame(0, Artisan::call('plaid:sync-items'));
            $this->assertSame(1, DB::table('jobs')->count(), 'the sweep still queues the due download');
        }

        $this->repairToken($id)->assertOk();
    }

    #[Test]
    public function an_expiring_consent_on_a_stored_status_that_needs_attention_keeps_its_own_reason_and_one_repair_path(): void
    {
        $id = $this->link('attn', 'needs_attention', 3, ['attention_reason' => 'ITEM_LOGIN_REQUIRED', 'last_error_message' => self::LOGIN_MESSAGE]);

        $item = $this->item($id);

        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame('ITEM_LOGIN_REQUIRED', $item['attention_reason']);
        $this->assertSame(self::LOGIN_MESSAGE, $item['message']);
        $this->assertFalse($item['connection_health']['consent_warning']);
        $this->assertSame('expiring_soon', $item['connection_health']['consent_state'], 'still reported as information');
        $this->assertNotNull($item['connection_health']['consent_expires_at']);

        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate());
        $this->repairToken($id)->assertOk();
    }

    #[Test]
    public function the_keys_changed_overlay_wins_over_an_expiring_consent_and_repair_is_refused(): void
    {
        $id = $this->link('keys', 'active', 3);
        $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => 'SENTINEL-CLIENT-ID-140-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();
        $before = $this->plaid->requestCount();

        $item = $this->item($id);

        $this->assertSame('needs_attention', $item['status']);
        $this->assertSame('keys_changed', $item['attention_reason']);
        $this->assertFalse($item['connection_health']['consent_warning']);
        $this->assertSame('expiring_soon', $item['connection_health']['consent_state'], 'reported as information');
        $this->repairToken($id)->assertStatus(409)->assertJson(['error' => 'keys_changed']);
        $this->assertSame($before, $this->plaid->requestCount(), 'no link token was asked for');
    }

    #[Test]
    public function the_keys_changed_overlay_wins_over_an_expired_consent(): void
    {
        $id = $this->link('keysexp', 'active', -1);
        $this->actingAs($this->owner, 'api')->deleteJson($this->api('/credentials'))->assertNoContent();

        $item = $this->item($id);

        $this->assertSame('keys_changed', $item['attention_reason']);
        $this->assertSame('expired', $item['connection_health']['consent_state']);
        $this->assertFalse($item['connection_health']['consent_warning']);
    }

    #[Test]
    public function transactions_unavailable_with_an_expiring_consent_is_refused_repair(): void
    {
        $id = $this->link('unavail', 'needs_attention', 3, [
            'attention_reason'   => ErrorCatalog::REASON_TRANSACTIONS_UNAVAILABLE,
            'last_error_message' => ErrorCatalog::TRANSACTIONS_UNAVAILABLE_MESSAGE,
        ]);

        $item = $this->item($id);

        $this->assertSame(ErrorCatalog::REASON_TRANSACTIONS_UNAVAILABLE, $item['attention_reason']);
        $this->assertFalse($item['connection_health']['consent_warning']);
        $this->repairToken($id)->assertStatus(409)->assertJson(['error' => 'transactions_unavailable']);
    }

    #[DataProvider('endingStatuses')]
    #[Test]
    public function a_link_being_removed_or_disconnected_reports_no_health_but_keeps_its_stored_dates(string $status): void
    {
        $id = $this->link('end'.$status, 'active', 3);
        DB::table('plaid_items')->where('id', $id)->update([
            'bank_last_success_at' => Carbon::now()->subDays(5),
            'bank_last_failure_at' => Carbon::now()->subDay(),
            'health_problem'       => 'Clarion could not check this connection with Plaid. It will check again later.',
        ]);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update(['status' => $status]);

        $health = $this->item($id)['connection_health'];

        $this->assertNull($health['consent_state']);
        // The bank keys arrive with the bank-times work; until then they are absent, and from then on null.
        $this->assertNull($health['stale'] ?? null);
        $this->assertNull($health['bank_latest_failed'] ?? null);
        $this->assertNull($health['problem']);
        $this->assertFalse($health['consent_warning']);
        $this->assertNotNull($health['consent_expires_at'], 'the stored dates are still returned');
        if (array_key_exists('bank_last_success_at', $health)) {
            $this->assertNotNull($health['bank_last_success_at']);
            $this->assertNotNull($health['bank_last_failure_at']);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function endingStatuses(): array
    {
        return ['removing' => ['removing'], 'disconnected' => ['disconnected']];
    }

    #[Test]
    public function an_expiring_active_link_may_be_repaired_and_one_with_a_distant_expiry_may_not(): void
    {
        $soon = $this->link('soon', 'active', 5);
        $far = $this->link('far', 'active', 20);
        $this->plaid->route('/link/token/create', PlaidResponses::linkTokenCreate());

        $item = $this->item($soon);
        $this->assertSame('active', $item['status']);
        $this->assertTrue($item['connection_health']['consent_warning']);
        $this->assertSame('expiring_soon', $item['connection_health']['consent_state']);
        $this->repairToken($soon)->assertOk();

        $this->assertFalse($this->item($far)['connection_health']['consent_warning']);
        $this->assertSame('ok', $this->item($far)['connection_health']['consent_state']);
        $before = $this->plaid->requestCount();
        $this->repairToken($far)->assertStatus(409)->assertJson(['error' => 'not_needs_attention']);
        $this->assertSame($before, $this->plaid->requestCount());
    }

    #[Test]
    public function a_link_with_no_health_yet_reports_nothing_but_no_warning_and_nothing_else_changes(): void
    {
        $id = $this->linkPollable($this->owner, $this->plaid, 'fresh');
        $this->predateHealth($id);

        $item = $this->item($id);

        $this->assertSame('active', $item['status']);
        $this->assertNull($item['attention_reason']);
        $this->assertNull($item['message']);
        $health = $item['connection_health'];
        $this->assertFalse($health['consent_warning']);
        foreach ($health as $key => $value) {
            if ($key !== 'consent_warning') {
                $this->assertNull($value, "{$key} is not known yet");
            }
        }
    }
}
