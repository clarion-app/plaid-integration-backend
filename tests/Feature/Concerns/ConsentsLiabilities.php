<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * The consent step as an owner does it. Links are made through POST /items
 * and their queued downloads with Plaid scripted at the HTTP transport; the
 * two calls the step itself makes (/link/token/create and /item/get) are
 * answered by the local stand-in through the real Guzzle client, so every
 * failure is a real one. The test class binds whichever of the two it needs
 * with useScript() and useStandIn().
 *
 * For a Tests\TestCase. It brings ChecksLiabilities along.
 */
trait ConsentsLiabilities
{
    use ChecksLiabilities;

    protected const T0 = '2026-12-06 09:00:00';
    protected const TOKEN_PATH = '/link/token/create';
    protected const ITEM_PATH = '/item/get';

    protected User $owner;
    protected ScriptedPlaidTransport $plaid;
    protected PlaidStandInServer $server;

    protected function setUpConsent(): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->server = $this->startPlaidStandIn();
        $this->useStandIn();
    }

    protected function useStandIn(): void
    {
        $this->server->bind($this->app);
    }

    protected function useScript(): void
    {
        $this->plaid->bind($this->app);
    }

    // ---- links ---------------------------------------------------------

    /**
     * A link of $user's own made the way a user makes one: POST /items, then
     * two queued downloads. The first adds three transactions (two on the
     * card, one on checking); the second modifies one, removes one and adds
     * one. Accounts are "acc-{$key}-card", "-student", "-mortgage" and
     * "-checking"; transactions "tx-{$key}-1" to "-4".
     */
    protected function linkWithTransactions(User $user, ScriptedPlaidTransport $plaid, string $key, bool $historyComplete = true): string
    {
        $specs = [];
        foreach ($this->accountKinds as [$suffix, $type, $subtype]) {
            $specs[] = ['id' => 'acc-'.$key.'-'.$suffix, 'mask' => $this->maskFor($key.'-'.$suffix), 'type' => $type, 'subtype' => $subtype];
        }
        $list = $this->accountList($key);

        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', $specs, 'public-sandbox-'.$key),
            'item-'.$key,
            $this->accessTokenFor($key),
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [
                    PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-card', 10.00),
                    PlaidResponses::transaction('tx-'.$key.'-2', 'acc-'.$key.'-checking', 20.00),
                    PlaidResponses::transaction('tx-'.$key.'-3', 'acc-'.$key.'-card', 30.00),
                ],
                nextCursor: 'cursor-'.$key.'-1',
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], $list);

        $this->syncAgain($itemId, $plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key.'-4', 'acc-'.$key.'-checking', 40.00)],
                modified: [PlaidResponses::transaction('tx-'.$key.'-1', 'acc-'.$key.'-card', 11.50)],
                removed: ['tx-'.$key.'-3'],
                nextCursor: 'cursor-'.$key.'-2',
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], $list);

        return $itemId;
    }

    /** @var list<array{0: string, 1: string, 2: string}> */
    protected array $accountKinds = [['card', 'credit', 'credit card'], ['student', 'loan', 'student'], ['mortgage', 'loan', 'mortgage'], ['checking', 'depository', 'checking']];

    /** The /accounts/get accounts of a link made by linkWithTransactions(). */
    protected function accountList(string $key): array
    {
        $list = [];
        foreach ($this->accountKinds as [$suffix, $type, $subtype]) {
            $list[] = PlaidResponses::account('acc-'.$key.'-'.$suffix, name: 'Fixture '.$suffix, mask: $this->maskFor($key.'-'.$suffix), type: $type, subtype: $subtype);
        }

        return $list;
    }

    /** A link as above, in the state a link made before this feature is in. */
    protected function preFeatureLink(string $key = 'main', ?User $user = null): string
    {
        $this->useScript();
        $id = $this->linkWithTransactions($user ?? $this->owner, $this->plaid, $key);
        $this->predateLiabilities($id);

        return $id;
    }

    // ---- what the stand-in is told to answer ----------------------------

    protected function tokenAnswers(array ...$behaviours): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$behaviours);
    }

    protected function tokenOk(string $token = 'link-sandbox-consent-1'): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    protected function itemAnswers(array ...$behaviours): void
    {
        $this->server->scriptFor(self::ITEM_PATH, ...$behaviours);
    }

    /** /item/get reporting these consented products. */
    protected function itemReports(array $products = ['liabilities', 'transactions']): array
    {
        return ['mode' => 'item_get', 'consented_products' => $products];
    }

    /** A failure of the real client's real failure path: the stand-in's 500 with a Plaid error body. */
    protected function plaidFails(string $code = 'INTERNAL_SERVER_ERROR', int $status = 500): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => 'API_ERROR', 'error_code' => $code];
    }

    /** @return list<array> every request the stand-in saw for $path, in order */
    protected function standInCalls(string $path): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === $path));
    }

    // ---- the step ------------------------------------------------------

    protected function startConsent(string $itemId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'liabilities']);
    }

    protected function finishConsent(string $itemId, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')
            ->postJson($this->api('/items/'.$itemId.'/repaired'), ['mode' => 'consent', 'product' => 'liabilities']);
    }

    /** The link's consent step row for liabilities, or null. */
    protected function stepOf(string $itemId): ?array
    {
        $row = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', 'liabilities')->first();

        return $row === null ? null : (array) $row;
    }

    /** The record of the link as stored: [consented_products, consented_products_at]. */
    protected function recordOf(string $itemId): array
    {
        $row = DB::table('plaid_items')->where('id', $itemId)->first(['consented_products', 'consented_products_at']);

        return [$row->consented_products, $row->consented_products_at];
    }

    /** Every sentence of the consent catalogue. */
    protected function catalogue(): array
    {
        return [
            ConsentCatalog::GRANTED,
            ConsentCatalog::NOT_GRANTED,
            ConsentCatalog::UNCONFIRMED,
            ConsentCatalog::START_FAILED,
            ConsentCatalog::NEEDS_REPAIR,
        ];
    }

    /** The answer of a completion: 200 with the item and one `consent` object whose message is a catalogue sentence or null. */
    protected function assertConsentAnswer(TestResponse $response, string $outcome, ?string $message): void
    {
        $response->assertOk();
        $json = $response->json();
        $this->assertArrayHasKey('consent', $json, 'the answer carries the consent object');
        $this->assertArrayHasKey('data', $json, 'the answer carries the item');
        $this->assertSame(['product', 'outcome', 'message'], array_keys($json['consent']));
        $this->assertSame('liabilities', $json['consent']['product']);
        $this->assertSame($outcome, $json['consent']['outcome']);
        $this->assertSame($message, $json['consent']['message']);
        $this->assertTrue(
            $json['consent']['message'] === null || in_array($json['consent']['message'], $this->catalogue(), true),
            'the message is a catalogue sentence or null'
        );
    }

    /** A completion that made no call: 200, this outcome, and a message that is a catalogue sentence or null. */
    protected function assertConsentOutcome(TestResponse $response, string $outcome): void
    {
        $response->assertOk();
        $this->assertArrayHasKey('consent', $response->json());
        $this->assertSame($outcome, $response->json('consent.outcome'));
        $this->assertSame('liabilities', $response->json('consent.product'));
        $message = $response->json('consent.message');
        $this->assertTrue($message === null || in_array($message, $this->catalogue(), true), 'the message is a catalogue sentence or null');
    }

    /** Put a live memo of kind `consent` on the link, as a refused liability request leaves it, through the production writer. */
    protected function rememberConsentMemo(string $itemId): void
    {
        $answer = PlaidResponses::error('INVALID_REQUEST', 'ADDITIONAL_CONSENT_REQUIRED', 'a display message');
        $error = PlaidError::fromResponse(new Response($answer['status'], ['Content-Type' => 'application/json'], json_encode($answer['body'])));
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_LIABILITIES);
        $this->assertSame(OnDemandCatalog::REASON_CONSENT, $class['reason'] ?? null, 'premise: Plaid\'s own refusal classifies as consent');

        ActionMemos::remember($itemId, (string) $this->owner->id, OnDemandCatalog::ACTION_LIABILITIES, $class, $error->errorCode, Carbon::now());
    }
}
