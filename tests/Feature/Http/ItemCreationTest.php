<?php

namespace Tests\Feature\Http;

use ClarionApp\PlaidIntegration\Jobs\SyncPlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * T029 — POST /items (contracts/api.md §POST /items; FR-002, FR-005, R4).
 * The exchange stores the link, its encrypted token and its sync state, and
 * queues exactly one SyncPlaidItemJob carrying the item id only. A duplicate
 * link is removed at Plaid and refused with 409.
 */
class ItemCreationTest extends TestCase
{
    use LinksInstitutions;

    #[Test]
    public function the_exchange_stores_the_item_its_encrypted_token_and_its_sync_state(): void
    {
        $user = $this->makeUser();
        $credential = $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $longName = str_repeat('First Platypus Bank of the Very Long Name ', 8); // 336 characters

        $response = $this->postItem($user, $plaid, $this->linkRequestBody(institutionName: $longName));

        $response->assertStatus(201);
        $this->assertSame(['/item/public_token/exchange'], $plaid->paths());
        $this->assertSame('public-sandbox-fixture-0001', $plaid->lastRequest()['body']['public_token']);

        $item = PlaidItem::where('user_id', $user->id)->sole();
        $this->assertSame('item-fixture-0001', $item->plaid_item_id);
        $this->assertSame('ins_fixture_1', $item->institution_id);
        $this->assertSame(mb_substr($longName, 0, 255), $item->institution_name, 'institution name cut to 255');
        $this->assertSame($credential->key_fingerprint, $item->key_fingerprint, "the link records the user's key fingerprint");

        $secret = PlaidItemSecret::where('plaid_item_id', $item->id)->sole();
        $this->assertSame($user->id, $secret->user_id);
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $secret->access_token);
        $this->assertNotSame(
            self::SENTINEL_ACCESS_TOKEN,
            DB::table('plaid_item_secrets')->where('id', $secret->id)->value('access_token'),
            'the access token is encrypted at rest'
        );

        $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->sole();
        $this->assertSame($user->id, $state->user_id);
        $this->assertSame('syncing_history', $state->status);
        $this->assertNull($state->cursor);
    }

    #[Test]
    public function it_returns_201_with_the_item_resource_and_no_token(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $response = $this->postItem($user, $plaid);

        $response->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();
        $response->assertJsonPath('data.id', $item->id);
        $response->assertJsonPath('data.institution_name', 'First Platypus Bank');
        $response->assertJsonPath('data.status', 'syncing_history');

        $body = $response->getContent();
        foreach ([self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'public-sandbox-fixture-0001', '"access_token"', '"cursor"', '"secret"'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body);
        }
    }

    #[Test]
    public function exactly_one_sync_job_is_queued_carrying_the_item_id_only(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $this->postItem($user, $plaid)->assertStatus(201);
        $item = PlaidItem::where('user_id', $user->id)->sole();

        $payloads = $this->queuedJobPayloads();
        $this->assertCount(1, $payloads, 'one SyncPlaidItemJob is queued');
        $this->assertSame(SyncPlaidItemJob::class, $payloads[0]['displayName']);

        $raw = DB::table('jobs')->value('payload');
        foreach ([self::SENTINEL_ACCESS_TOKEN, self::SENTINEL_SECRET, self::SENTINEL_CLIENT_ID, 'access_token'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $raw, 'the serialized job carries no secret');
        }

        $job = $this->queuedCommands()[0];
        $this->assertInstanceOf(SyncPlaidItemJob::class, $job);
        [$strings, $objects] = $this->ownPropertyValues($job);
        $this->assertSame([$item->id], $strings, "the job's only payload is the item id");
        $this->assertSame([], $objects, 'the job carries no model or other object');
    }

    #[Test]
    public function a_duplicate_link_is_removed_at_plaid_and_refused_with_409(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        // The existing link, built the way the user built it: exchange, then
        // its first download, which stores acc-1 (mask 0000, depository).
        $existingId = $this->linkAndSync($user, $plaid, [], [PlaidResponses::account('acc-1', mask: '0000', type: 'depository')]);

        $duplicateToken = self::SENTINEL_ACCESS_TOKEN.'-DUPLICATE';
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $before = $plaid->requestCount();

        $response = $this->postItem($user, $plaid, $this->linkRequestBody(accounts: [
            ['id' => 'acc-new-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking'],
        ]), plaidItemId: 'item-fixture-0002', accessToken: $duplicateToken);

        $response->assertStatus(409)->assertExactJson(['error' => 'already_linked', 'item_id' => $existingId]);
        $this->assertStringNotContainsString($duplicateToken, $response->getContent());

        $calls = array_slice($plaid->requests(), $before);
        $this->assertSame(['/item/public_token/exchange', '/item/remove'], array_column($calls, 'path'));
        $this->assertSame($duplicateToken, $calls[1]['body']['access_token'], 'the NEW item is removed at Plaid');

        $this->assertSame(1, PlaidItem::withTrashed()->count(), 'nothing is stored for the duplicate');
        $this->assertSame(1, PlaidItemSecret::withTrashed()->count());
        $this->assertSame(1, PlaidItemSyncState::withTrashed()->count());
        $this->assertSame(0, DB::table('jobs')->count(), 'no sync is queued for the duplicate');
    }

    #[Test]
    public function the_same_institution_with_different_accounts_is_allowed(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkAndSync($user, $plaid, [], [PlaidResponses::account('acc-1', mask: '0000', type: 'depository')]);

        // Same mask, different type: not the same account.
        $this->postItem($user, $plaid, $this->linkRequestBody(accounts: [
            ['id' => 'acc-card-1', 'mask' => '0000', 'type' => 'credit', 'subtype' => 'credit card'],
        ]), plaidItemId: 'item-fixture-0002')->assertStatus(201);

        // Different mask entirely.
        $this->postItem($user, $plaid, $this->linkRequestBody(accounts: [
            ['id' => 'acc-savings-9', 'mask' => '9999', 'type' => 'depository', 'subtype' => 'savings'],
        ]), plaidItemId: 'item-fixture-0003')->assertStatus(201);

        $this->assertNotContains('/item/remove', $plaid->paths());
        $this->assertSame(3, PlaidItem::where('user_id', $user->id)->count());
    }

    #[Test]
    public function another_users_link_to_the_same_institution_is_not_a_duplicate(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->sentinelCredentials($a);
        $this->sentinelCredentials($b);
        $plaid = $this->scriptPlaidRoutes();
        $this->linkAndSync($a, $plaid, [], [PlaidResponses::account('acc-1', mask: '0000', type: 'depository')]);

        $this->postItem($b, $plaid, plaidItemId: 'item-fixture-0002')->assertStatus(201);

        $this->assertNotContains('/item/remove', $plaid->paths());
        $this->assertSame(1, PlaidItem::where('user_id', $b->id)->count());
    }

    #[Test]
    public function unauthenticated_is_401(): void
    {
        $this->postJson($this->api('/items'), $this->linkRequestBody())->assertStatus(401);
        $this->assertSame(0, PlaidItem::withTrashed()->count());
    }

    /** @return array<string, array{0: string|array<int, string>, 1: string}> */
    public static function countrySettings(): array
    {
        return [
            'default'                    => [['US'], 'US'],
            'string with spaces'         => ['us, gb', 'US,GB'],
            'array, repeated, mixed case' => [['GB', 'US', 'gb'], 'GB,US'],
            'one invalid code'           => ['US,XX', 'US'],
        ];
    }

    /** The one link row of $user, read straight from the table. */
    private function storedCountries(string $userId): ?string
    {
        $rows = DB::table('plaid_items')->where('user_id', $userId)->get();
        $this->assertCount(1, $rows, 'premise: the link row exists');
        $this->assertObjectHasProperty('country_codes', $rows[0], 'the column exists');

        return $rows[0]->country_codes;
    }

    #[Test]
    public function a_new_link_stores_the_countries_its_token_was_offered_with_by_default(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $this->postItem($user, $plaid)->assertStatus(201);

        $this->assertSame('US', $this->storedCountries($user->id));
    }

    #[DataProvider('countrySettings')]
    #[Test]
    public function a_new_link_stores_the_normalised_valid_countries_of_the_setting(string|array $setting, string $expected): void
    {
        config(['plaid-integration.country_codes' => $setting]);
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $this->postItem($user, $plaid)->assertStatus(201);

        $stored = $this->storedCountries($user->id);
        $this->assertSame($expected, $stored);
        $this->assertStringNotContainsString('XX', (string) $stored, 'an invalid code is stored nowhere');
    }

    #[Test]
    public function an_already_linked_refusal_writes_no_row_and_changes_no_existing_countries(): void
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();
        $existingId = $this->linkAndSync($user, $plaid, [], [PlaidResponses::account('acc-1', mask: '0000', type: 'depository')]);
        $this->assertSame('US', $this->storedCountries($user->id), 'premise: the existing link has its countries');

        config(['plaid-integration.country_codes' => 'us, gb']);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->postItem($user, $plaid, $this->linkRequestBody(accounts: [
            ['id' => 'acc-new-1', 'mask' => '0000', 'type' => 'depository', 'subtype' => 'checking'],
        ]), plaidItemId: 'item-fixture-0002', accessToken: self::SENTINEL_ACCESS_TOKEN.'-DUPLICATE')
            ->assertStatus(409)->assertExactJson(['error' => 'already_linked', 'item_id' => $existingId]);

        $this->assertSame(1, PlaidItem::withTrashed()->count(), 'no row is written for the duplicate');
        $this->assertSame('US', $this->storedCountries($user->id), 'the existing link keeps its countries');
    }

    #[Test]
    public function the_response_and_the_item_listing_never_show_the_countries(): void
    {
        config(['plaid-integration.country_codes' => 'us, gb']);
        $user = $this->makeUser();
        $this->sentinelCredentials($user);
        $plaid = $this->scriptPlaidRoutes();

        $response = $this->postItem($user, $plaid);
        $response->assertStatus(201);

        $listing = $this->actingAs($user, 'api')->getJson($this->api('/items'))->assertOk();
        foreach ([$response, $listing] as $answer) {
            $this->assertStringNotContainsString('country_codes', $answer->getContent());
            $this->assertStringNotContainsString('countries', $answer->getContent());
        }
        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertArrayNotHasKey('country_codes', $data);
        $this->assertArrayHasKey('institution_name', $data, 'premise: the resource has its usual keys');
        $this->assertSame('US,GB', $this->storedCountries($user->id), 'premise: the countries are stored, only never shown');
    }

    /**
     * The values of the job's own properties (not those of Laravel's queue
     * traits), split into non-empty strings and objects.
     *
     * @return array{0: list<string>, 1: list<object>}
     */
    private function ownPropertyValues(object $job): array
    {
        $traitProperties = [];
        foreach (class_uses_recursive($job) as $trait) {
            foreach ((new ReflectionClass($trait))->getProperties() as $property) {
                $traitProperties[$property->getName()] = true;
            }
        }

        $strings = [];
        $objects = [];
        foreach ((new ReflectionClass($job))->getProperties() as $property) {
            /** @var ReflectionProperty $property */
            if (isset($traitProperties[$property->getName()]) || $property->isStatic() || !$property->isInitialized($job)) {
                continue;
            }
            $value = $property->getValue($job);
            if (is_string($value) && $value !== '') {
                $strings[] = $value;
            } elseif (is_object($value)) {
                $objects[] = $value;
            }
        }

        return [$strings, $objects];
    }
}
