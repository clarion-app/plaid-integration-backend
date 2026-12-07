<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links made the way a user makes them under a chosen country setting, then
 * token and institution requests answered by the local stand-in through the
 * real Guzzle client. What a test reads is what the stand-in logged: the
 * bodies Plaid received.
 *
 * For a Tests\TestCase. It brings LinksInstitutions along.
 */
trait DrivesCountryTokens
{
    use LinksInstitutions;

    protected const TOKEN_PATH = '/link/token/create';
    protected const INSTITUTION_PATH = '/institutions/get_by_id';

    private ?PlaidStandInServer $tokenServer = null;
    private ?ScriptedPlaidTransport $linkPlaid = null;
    private int $linkCounter = 0;

    protected function server(): PlaidStandInServer
    {
        if ($this->tokenServer === null) {
            $this->tokenServer = $this->startPlaidStandIn();
            $this->tokenServer->bind($this->app);
        }

        return $this->tokenServer;
    }

    protected function ownerWithKeys(): User
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);

        return $user;
    }

    protected function okToken(string $token = 'link-sandbox-country-1'): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    /** The answers to the next token requests, then accepted spares so an extra call is counted, not starved. */
    protected function tokenAnswers(array ...$behaviours): void
    {
        $this->server()->scriptFor(self::TOKEN_PATH, ...$behaviours, ...[$this->okToken('link-sandbox-spare-1'), $this->okToken('link-sandbox-spare-2')]);
    }

    /** A Plaid refusal that names no field: the message is the stand-in's own echo of the request's keys. */
    protected function refusal(string $type, string $code, int $status = 400): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code];
    }

    /** @return list<array<string, mixed>> the bodies of every /link/token/create the stand-in saw, in order */
    protected function tokenBodies(): array
    {
        return $this->bodiesAt(self::TOKEN_PATH);
    }

    /** @return list<array<string, mixed>> */
    protected function institutionBodies(): array
    {
        return $this->bodiesAt(self::INSTITUTION_PATH);
    }

    /** @return list<array<string, mixed>> */
    protected function bodiesAt(string $path): array
    {
        return array_values(array_map(
            fn (array $request) => $request['body'],
            array_filter($this->server()->requests(), fn (array $request) => $request['path'] === $path),
        ));
    }

    /** @param array<string, mixed> $headers */
    protected function postToken(User $user, array $body = [], array $headers = []): TestResponse
    {
        return $this->actingAs($user, 'api')->withHeaders($headers)->postJson($this->api('/link-token'), $body);
    }

    /**
     * A link with a card, a brokerage account and a checking account, made
     * under $setting (POST /items stores the countries on offer, then the
     * queued first download runs). Afterwards the stand-in answers again.
     *
     * @param string|list<string>|null $setting
     */
    protected function linkUnder(User $user, string $key, string|array|null $setting, string $institutionId = 'ins_fixture_1'): string
    {
        config(['plaid-integration.country_codes' => $setting]);
        $plaid = $this->linkPlaid = $this->scriptPlaidRoutes();

        $n = ++$this->linkCounter;
        $kinds = [['card', 'credit', 'credit card'], ['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']];
        $specs = [];
        $list = [];
        foreach ($kinds as $k => [$suffix, $type, $subtype]) {
            $id = 'acc-'.$key.'-'.$suffix;
            $mask = sprintf('%04d', 1000 + $n * 3 + $k);
            $specs[] = ['id' => $id, 'mask' => $mask, 'type' => $type, 'subtype' => $subtype];
            $list[] = PlaidResponses::account($id, name: 'Fixture '.$suffix, mask: $mask, type: $type, subtype: $subtype);
        }

        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody($institutionId, 'Fixture Bank', $specs, 'public-sandbox-'.$key),
            'item-'.$key,
            self::SENTINEL_ACCESS_TOKEN.'-'.$key,
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key, $specs[0]['id'])],
                nextCursor: 'cursor-'.$key,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], $list);

        $this->server()->bind($this->app);

        return $itemId;
    }

    /** The column a link made before this feature has: no countries stored. */
    protected function makeLegacy(string $itemId): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('plaid_items', 'country_codes'), 'premise: the column exists');
        $this->assertSame(1, DB::table('plaid_items')->where('id', $itemId)->update(['country_codes' => null]), 'premise: the link row exists');
    }

    protected function storedCountriesOf(string $itemId): ?string
    {
        $row = DB::table('plaid_items')->where('id', $itemId)->first();
        $this->assertNotNull($row, 'premise: the link row exists');
        $this->assertTrue(property_exists($row, 'country_codes'), 'premise: the column exists');

        return $row->country_codes;
    }

    /** The institution signs the user out: the next download gets ITEM_LOGIN_REQUIRED, so the link needs a repair. */
    protected function breakTheLogin(string $itemId): void
    {
        $this->assertNotNull($this->linkPlaid, 'premise: a link was made first');
        $this->linkPlaid->bind($this->app);
        $this->requestSync($itemId);
        $this->linkPlaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->server()->bind($this->app);
    }

    /** Answer the health command's two calls healthily from the stand-in. */
    protected function scriptHealthy(string $institutionId = 'ins_fixture_1'): void
    {
        $this->server()->scriptFor('/item/get', ['mode' => 'ok_json', 'body' => PlaidResponses::itemGet(lastSuccess: '2026-12-06T08:00:00Z', institutionId: $institutionId)['body']]);
        $this->server()->scriptFor(self::INSTITUTION_PATH, ['mode' => 'ok_json', 'body' => PlaidResponses::institution($institutionId)['body']]);
    }

    /**
     * Run plaid:check-health once and return the institution lookups it made.
     *
     * @return list<array<string, mixed>>
     */
    protected function institutionLookupsOfOneRun(): array
    {
        $before = count($this->institutionBodies());
        $this->assertSame(0, $this->runHealthCheck());

        return array_slice($this->institutionBodies(), $before);
    }

    /** Keys of a token body up to and including `user`. */
    protected function leadingKeys(array $body): array
    {
        return array_slice(array_keys($body), 0, 6);
    }

    protected const LEADING_KEYS = ['client_id', 'secret', 'client_name', 'language', 'country_codes', 'user'];
}
