<?php

namespace Tests\Unit\Upgrade;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use ClarionApp\PlaidIntegration\Sync\ProductRefusals;
use ClarionApp\PlaidIntegration\Sync\RecurringCheckClaims;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UuidShape;
use Tests\TestCase;

/**
 * The ids the package draws or derives itself, which no framework line
 * changes: the DeterministicId values captured on Laravel 11, and the random
 * version 4 ids the bridge and the bookkeeping writers draw with Str::uuid(),
 * which carry no time prefix.
 */
class PackageDrawnIdsTest extends TestCase
{
    private const DRAWS = 200;

    /** @return array<string, array{string, list<string>, string}> */
    public static function deterministicValues(): array
    {
        $cases = [];
        foreach (UpgradeFixtures::load('deterministic-ids.json')['functions'] as $function => $captured) {
            $cases[$function] = [$function, $captured['inputs'], $captured['value']];
        }

        return $cases;
    }

    #[Test]
    public function every_deterministic_id_function_has_a_captured_value(): void
    {
        $functions = array_map(
            static fn (\ReflectionMethod $method) => $method->getName(),
            array_filter(
                (new \ReflectionClass(DeterministicId::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
                static fn (\ReflectionMethod $method) => $method->isStatic(),
            ),
        );
        sort($functions);
        $captured = array_keys(self::deterministicValues());
        sort($captured);

        $this->assertCount(11, $functions);
        $this->assertSame($functions, $captured);
    }

    /** @param list<string> $inputs */
    #[Test]
    #[DataProvider('deterministicValues')]
    public function a_deterministic_id_is_the_value_captured_on_laravel_11(string $function, array $inputs, string $value): void
    {
        $this->assertSame($value, DeterministicId::$function(...$inputs));
    }

    #[Test]
    public function the_bridge_gives_a_new_link_a_random_id_with_no_time_prefix(): void
    {
        $user = $this->makeUser();
        $ids = [];
        $before = microtime(true);
        for ($i = 0; $i < self::DRAWS; $i++) {
            $item = new PlaidItem();
            $item->user_id = $user->id;
            $item->plaid_item_id = 'item-drawn-'.$i;
            $item->institution_name = 'Drawn Bank';
            $item->key_fingerprint = str_repeat('a', 64);
            $item->save();
            $ids[] = (string) $item->id;
        }
        $after = microtime(true);

        $this->assertRandomIdsWithoutTimePrefix($ids, $before, $after, 'plaid_items');
    }

    #[Test]
    public function an_action_memo_gets_a_random_id_with_no_time_prefix(): void
    {
        $now = Carbon::now();
        $before = microtime(true);
        for ($i = 0; $i < self::DRAWS; $i++) {
            ActionMemos::remember(
                (string) Str::uuid(),
                (string) Str::uuid(),
                OnDemandCatalog::ACTION_RECURRING_STREAMS,
                ['reason' => 'plan', 'message' => 'Not available for this link.'],
                'PRODUCTS_NOT_SUPPORTED',
                $now,
            );
        }
        $after = microtime(true);

        $this->assertRandomIdsWithoutTimePrefix(
            DB::table('plaid_action_memos')->pluck('id')->map(fn ($id) => (string) $id)->all(),
            $before,
            $after,
            'plaid_action_memos',
        );
    }

    #[Test]
    public function a_product_refusal_gets_a_random_id_with_no_time_prefix(): void
    {
        $userId = (string) Str::uuid();
        $now = Carbon::now();
        $before = microtime(true);
        for ($i = 0; $i < self::DRAWS; $i++) {
            ProductRefusals::remember($userId, hash('sha256', 'fingerprint-'.$i), 'liabilities', 'PRODUCTS_NOT_SUPPORTED', $now);
        }
        $after = microtime(true);

        $this->assertRandomIdsWithoutTimePrefix(
            DB::table('plaid_product_refusals')->pluck('id')->map(fn ($id) => (string) $id)->all(),
            $before,
            $after,
            'plaid_product_refusals',
        );
    }

    #[Test]
    public function a_recurring_check_row_inserted_by_its_claim_gets_a_random_id_with_no_time_prefix(): void
    {
        $user = $this->makeUser();
        $credential = $this->sentinelCredentials($user);
        $itemIds = [];
        for ($i = 0; $i < self::DRAWS; $i++) {
            $item = new PlaidItem();
            $item->user_id = $user->id;
            $item->plaid_item_id = 'item-claimed-'.$i;
            $item->institution_name = 'Claimed Bank';
            $item->key_fingerprint = $credential->key_fingerprint;
            $item->save();

            $secret = new PlaidItemSecret();
            $secret->plaid_item_id = $item->id;
            $secret->user_id = $user->id;
            $secret->access_token = self::SENTINEL_ACCESS_TOKEN.'-'.$i;
            $secret->save();

            $state = new PlaidItemSyncState();
            $state->plaid_item_id = $item->id;
            $state->user_id = $user->id;
            $state->status = PlaidItemSyncState::STATUS_ACTIVE;
            $state->update_status = 'HISTORICAL_UPDATE_COMPLETE';
            $state->cursor = 'cursor-claimed-'.$i;
            $state->save();

            $itemIds[] = (string) $item->id;
        }

        $claims = new RecurringCheckClaims();
        $now = Carbon::now();
        $before = microtime(true);
        $claimed = 0;
        foreach ($itemIds as $itemId) {
            $claimed += $claims->claim($itemId, $now) === null ? 0 : 1;
        }
        $after = microtime(true);

        $this->assertSame(self::DRAWS, $claimed, 'premise: every link was claimed, so every claim inserted its check row');
        $this->assertRandomIdsWithoutTimePrefix(
            DB::table('plaid_recurring_checks')->pluck('id')->map(fn ($id) => (string) $id)->all(),
            $before,
            $after,
            'plaid_recurring_checks',
        );
    }

    /** @param list<string> $ids */
    private function assertRandomIdsWithoutTimePrefix(array $ids, float $before, float $after, string $table): void
    {
        $this->assertCount(self::DRAWS, $ids, "{$table} holds one row per draw");
        $this->assertCount(self::DRAWS, array_unique($ids), "{$table} ids are distinct");
        foreach ($ids as $id) {
            $this->assertSame(4, UuidShape::versionNibble($id), "{$table} id {$id} is version 4");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$table} id {$id} has the RFC 4122 variant");
            $this->assertFalse(
                UuidShape::combPrefixIsNear($id, $before, $after),
                "{$table} id {$id} starts with the time it was made, so it is not a plain random id",
            );
        }
    }
}
