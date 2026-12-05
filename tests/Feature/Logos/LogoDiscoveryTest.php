<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\SeedsLogoRows;
use Tests\TestCase;

/**
 * Research R1, contracts/logo-pipeline.md §tend 3: discovery makes one
 * `pending` row per distinct, live, usable address, a bounded number per run,
 * only inside `plaid:tend-logos`, and treats a transaction another node's
 * bridge applied exactly like one this node downloaded.
 */
class LogoDiscoveryTest extends TestCase
{
    use SeedsLogoRows;

    private string $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-05 09:00:00');
        $this->userId = $this->makeUser()->id;
    }

    private function tend(): int
    {
        $this->travel(1)->minutes();

        return Artisan::call('plaid:tend-logos');
    }

    /** @return list<string> */
    private function discovered(): array
    {
        return DB::table('plaid_merchant_logos')->orderBy('url')->pluck('url')->all();
    }

    #[Test]
    public function one_pending_row_is_made_per_distinct_non_deleted_address(): void
    {
        foreach (['https://a.example/1.png', 'https://a.example/1.png', 'https://b.example/2.png'] as $url) {
            $this->peerTransaction($this->userId, $url);
        }
        $this->peerTransaction($this->userId, null);
        $this->peerTransaction($this->userId, 'https://deleted.example/3.png', deleted: true);

        $this->assertSame(0, $this->tend());

        $this->assertSame(['https://a.example/1.png', 'https://b.example/2.png'], $this->discovered(), 'distinct addresses of live transactions only');
        foreach (DB::table('plaid_merchant_logos')->get() as $row) {
            $this->assertSame('pending', $row->status);
            $this->assertSame(0, (int) $row->attempts);
            $this->assertNull($row->next_attempt_at, 'due now');
            $this->assertNull($row->claim_token);
        }

        $this->tend();
        $this->assertCount(2, $this->discovered(), 'a second run adds nothing');
    }

    #[Test]
    public function an_address_only_a_deleted_transaction_has_is_found_once_a_live_one_has_it_too(): void
    {
        $this->peerTransaction($this->userId, 'https://later.example/1.png', deleted: true);
        $this->tend();
        $this->assertSame([], $this->discovered());

        $this->peerTransaction($this->userId, 'https://later.example/1.png');
        $this->tend();
        $this->assertSame(['https://later.example/1.png'], $this->discovered());
    }

    #[Test]
    public function at_most_logo_discovery_batch_addresses_are_discovered_per_run(): void
    {
        config(['plaid-integration.logo_discovery_batch' => 3]);
        for ($i = 1; $i <= 8; $i++) {
            $this->peerTransaction($this->userId, "https://batch.example/{$i}.png");
        }

        $this->tend();
        $this->assertCount(3, $this->discovered(), 'the first run');
        $this->tend();
        $this->assertCount(6, $this->discovered(), 'the second run');
        $this->tend();
        $this->assertCount(8, $this->discovered(), 'the third run finishes, none twice');
    }

    #[Test]
    public function an_address_over_512_characters_or_with_invalid_utf8_is_skipped_without_error(): void
    {
        $long = 'https://long.example/'.str_repeat('a', 600);
        $invalid = "https://invalid.example/\xff\xfe.png";
        $this->peerTransaction($this->userId, $long);
        $this->peerTransaction($this->userId, $invalid);
        $this->peerTransaction($this->userId, 'https://fine.example/1.png');

        $this->assertSame(0, $this->tend(), 'no error');

        $this->assertSame(['https://fine.example/1.png'], $this->discovered(), 'only the usable address got a row');
    }

    #[Test]
    public function discovery_happens_in_the_tend_command_only(): void
    {
        $this->peerTransaction($this->userId, 'https://quiet.example/1.png');

        $this->travel(5)->minutes();
        $this->assertSame([], $this->discovered(), 'nothing runs by itself');

        $this->tend();
        $this->assertSame(['https://quiet.example/1.png'], $this->discovered());
    }

    #[Test]
    public function a_transaction_applied_from_the_bridge_is_discovered_like_a_downloaded_one(): void
    {
        $now = now()->toDateTimeString();
        $record = [
            'id'                   => (string) Str::uuid(),
            'user_id'              => $this->userId,
            'plaid_account_id'     => (string) Str::uuid(),
            'plaid_transaction_id' => 'from-the-other-node',
            'date'                 => '2026-12-01',
            'name'                 => 'Replicated purchase',
            'amount'               => '3.5000',
            'currency_is_official' => 1,
            'pending'              => 0,
            'logo_url'             => 'https://replicated.example/1.png',
            'created_at'           => $now,
            'updated_at'           => $now,
        ];
        $block = ['vout' => [['items' => [['data' => bin2hex(json_encode(['tableName' => 'plaid_transactions', 'tableData' => $record]))]]]]];

        // The bridge's own command writes the row with a plain INSERT, as it does for every peer block.
        Artisan::registerCommand($this->app->make(\ClarionApp\EloquentMultiChainBridge\Commands\NewBlock::class));
        $this->assertSame(0, Artisan::call('datastream:new-block', ['data' => json_encode($block)]));
        $this->assertSame(1, DB::table('plaid_transactions')->where('plaid_transaction_id', 'from-the-other-node')->count(), 'premise: the block was applied');

        $this->tend();

        $this->assertSame(['https://replicated.example/1.png'], $this->discovered());
    }
}
