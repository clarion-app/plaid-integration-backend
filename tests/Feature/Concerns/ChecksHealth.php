<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and scripted answers for the connection health tests. Links are made
 * the way a user makes them (POST /items, then the queued download), each with
 * its own access token, so a test can count Plaid calls per link and per
 * institution.
 *
 * For a Tests\TestCase. It brings LinksInstitutions along.
 */
trait ChecksHealth
{
    use LinksInstitutions;

    /** @var array<string, string> access token => institution id of the link made with it */
    private array $healthInstitutions = [];

    /** @var array<string, string> */
    private array $masks = [];

    /** @var list<array{path: string, key: string, at: Carbon}> every scripted health call, in order */
    protected array $healthCallLog = [];

    protected function accessTokenFor(string $key): string
    {
        return self::SENTINEL_ACCESS_TOKEN.'-'.$key;
    }

    /** A four-digit account mask that differs per key, so two links to one institution are not duplicates. */
    protected function maskFor(string $key): string
    {
        $this->masks[$key] ??= sprintf('%04d', count($this->masks) + 1);

        return $this->masks[$key];
    }

    /**
     * Link $user to an institution through POST /items and complete the first
     * download. Returns the link's id.
     */
    protected function linkPollable(User $user, ScriptedPlaidTransport $plaid, string $key, ?string $institutionId = null): string
    {
        $institutionId ??= 'ins_'.$key;
        $token = $this->accessTokenFor($key);
        $this->healthInstitutions[$token] = $institutionId;
        $mask = $this->maskFor($key);

        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody($institutionId, 'Fixture Bank '.$key, [
                ['id' => 'acc-'.$key, 'mask' => $mask, 'type' => 'depository', 'subtype' => 'checking'],
            ], 'public-sandbox-'.$key),
            'item-'.$key,
            $token,
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key, 'acc-'.$key)],
                nextCursor: 'cursor-'.$key,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], [PlaidResponses::account('acc-'.$key, mask: $mask)]);

        return $itemId;
    }

    /**
     * Answer every /item/get and /institutions/get_by_id with $item and
     * $institution (each a callable(array $requestBody): array|Throwable, or
     * null for a healthy answer built from the link's own institution), and
     * log each call with the time it was made.
     */
    protected function scriptHealth(ScriptedPlaidTransport $plaid, ?callable $item = null, ?callable $institution = null): void
    {
        $plaid->routeAlways('/item/get', function (RequestInterface $request) use ($item) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $this->healthCallLog[] = ['path' => '/item/get', 'key' => (string) ($body['access_token'] ?? ''), 'at' => Carbon::now()];

            return $item !== null ? $item($body) : $this->healthyItemAnswer($body);
        });
        $plaid->routeAlways('/institutions/get_by_id', function (RequestInterface $request) use ($institution) {
            $body = json_decode((string) $request->getBody(), true) ?? [];
            $this->healthCallLog[] = ['path' => '/institutions/get_by_id', 'key' => (string) ($body['institution_id'] ?? ''), 'at' => Carbon::now()];

            return $institution !== null ? $institution($body) : PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'));
        });
    }

    protected function healthyItemAnswer(array $requestBody): array
    {
        $token = (string) ($requestBody['access_token'] ?? '');

        return PlaidResponses::itemGet(
            consentExpiresAt: null,
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            lastFailure: null,
            institutionId: $this->healthInstitutions[$token] ?? 'ins_fixture_1',
        );
    }

    /** @return int number of /item/get calls made with the access token of link $key */
    protected function itemCallCount(string $key): int
    {
        return count(array_filter(
            $this->healthCallLog,
            fn (array $c) => $c['path'] === '/item/get' && $c['key'] === $this->accessTokenFor($key)
        ));
    }

    /** @return int number of /institutions/get_by_id calls made for $institutionId */
    protected function institutionCallCount(string $institutionId): int
    {
        return count(array_filter(
            $this->healthCallLog,
            fn (array $c) => $c['path'] === '/institutions/get_by_id' && $c['key'] === $institutionId
        ));
    }

    /** @return list<Carbon> when the calls for $key (access token key, or an institution id) were made */
    protected function callTimes(string $path, string $key): array
    {
        $match = $path === '/item/get' ? $this->accessTokenFor($key) : $key;

        return array_values(array_map(
            fn (array $c) => $c['at'],
            array_filter($this->healthCallLog, fn (array $c) => $c['path'] === $path && $c['key'] === $match)
        ));
    }

    /**
     * Store the owner's institution row the way a health check would have
     * (the deterministic id, so a peer's copy of it is the same row).
     */
    protected function storeInstitution(string $userId, string $institutionId, array $attributes = []): void
    {
        \Illuminate\Support\Facades\DB::table('plaid_institutions')->insert($attributes + [
            'id'                => \ClarionApp\PlaidIntegration\Support\DeterministicId::institution($userId, $institutionId),
            'user_id'           => $userId,
            'institution_id'    => $institutionId,
            'name'              => 'Platypus Bank',
            'website'           => 'https://www.platypus.example',
            'oauth'             => false,
            'health'            => 'healthy',
            'health_checked_at' => Carbon::now()->subHour(),
            'created_at'        => Carbon::now(),
            'updated_at'        => Carbon::now(),
        ]);
    }

    protected function itemRow(string $itemId): PlaidItem
    {
        return PlaidItem::withTrashed()->findOrFail($itemId);
    }

    protected function pollRow(string $itemId): ?PlaidItemHealthPoll
    {
        return PlaidItemHealthPoll::where('plaid_item_id', $itemId)->first();
    }

    /** Every column of a link's row, for before/after comparisons. */
    protected function rowOf(string $table, string $column, string $value): ?array
    {
        $row = \Illuminate\Support\Facades\DB::table($table)->where($column, $value)->first();

        return $row === null ? null : (array) $row;
    }

    /** Run the command every five minutes for $minutes minutes, starting at the current time. */
    protected function runHealthEveryFiveMinutes(int $minutes): void
    {
        $start = Carbon::now();
        for ($elapsed = 0; $elapsed < $minutes; $elapsed += 5) {
            $this->travelTo($start->copy()->addMinutes($elapsed));
            $this->runHealthCheck();
        }
    }
}
