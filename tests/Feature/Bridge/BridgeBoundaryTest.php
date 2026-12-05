<?php

namespace Tests\Feature\Bridge;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T033 — what the first download publishes to the multichain bridge
 * (constitution §III, research R3, FR-028, FR-032, SC-004, SC-007), driven
 * through POST /items and the queued job with a recording bridge.
 */
class BridgeBoundaryTest extends TestCase
{
    use LinksInstitutions;

    private const BRIDGED = ['plaid_items', 'plaid_accounts', 'plaid_transactions'];
    private const UNBRIDGED = ['plaid_credentials', 'plaid_item_secrets', 'plaid_item_sync_states'];

    private function transactions(): array
    {
        return [
            PlaidResponses::transaction('tx-1', 'acc-1', amount: 42.15),
            PlaidResponses::transaction('tx-2', 'acc-1', amount: -10.0, name: 'Fixture Refund'),
        ];
    }

    private function accounts(): array
    {
        return [PlaidResponses::account('acc-1'), PlaidResponses::account('acc-2', mask: '4444')];
    }

    #[Test]
    public function the_first_sync_publishes_items_accounts_and_transactions_and_nothing_secret(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();

        $this->linkAndSync($user, $plaid, $this->transactions(), $this->accounts());

        $streams = array_unique($bridge->streams());
        foreach (self::BRIDGED as $stream) {
            $this->assertContains($stream, $streams, "{$stream} is published");
        }
        $publishedIds = fn (string $stream) => array_values(array_unique(array_column(array_column($bridge->payloadsFor($stream), 'tableData'), 'id')));
        $this->assertCount(2, $publishedIds('plaid_transactions'), 'both transactions are published');
        $this->assertCount(2, $publishedIds('plaid_accounts'), 'both accounts are published');

        $tables = array_unique(array_map(fn (array $p) => $p['entry']['tableName'] ?? null, $bridge->published));
        foreach (self::UNBRIDGED as $table) {
            $this->assertNotContains($table, $tables, "{$table} is never published");
            $this->assertNotContains($table, $streams, "{$table} is never published");
        }
        $this->assertSame([], array_values(array_diff($tables, self::BRIDGED)), 'only the three bridged tables publish');

        $text = $bridge->allPayloadText();
        foreach ([self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_CLIENT_ID, 'cursor', 'access_token'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text, "no bridge payload carries {$forbidden}");
        }
    }

    #[Test]
    public function a_second_unchanged_sync_publishes_nothing(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $bridge = $this->enableRecordingBridge();
        $this->linkAndSync($user, $plaid, $this->transactions(), $this->accounts());
        $this->assertNotSame([], $bridge->published, 'premise: the first sync published');

        // The next interval-based run replays the same transactions and
        // reports the same accounts and balances.
        $this->travel(config('plaid-integration.sync_interval_hours') * 60 + 1)->minutes();
        $this->assertSame(0, Artisan::call('plaid:sync-items'));
        $bridge->reset();
        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(modified: $this->transactions(), nextCursor: 'cursor-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE'),
        ], $this->accounts());

        $this->assertSame([], $bridge->streams(), 'an unchanged sync publishes nothing (SC-004)');
    }
}
