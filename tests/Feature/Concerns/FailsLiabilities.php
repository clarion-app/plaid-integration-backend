<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\ApiManager;
use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LiabilityCases;
use Tests\Support\PlaidStandInServer;
use Tests\Support\RecordingBroadcaster;
use Tests\Support\RecordingMultiChain;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Helpers for the liability failure and secrets tests. Every Plaid answer to
 * /liabilities/get, and every later download of the link, is produced by the
 * package's real Guzzle client talking to the local Plaid stand-in
 * (tests/Support/bin/plaid-stand-in.php); the link itself is made through
 * POST /items against the scripted transport before the stand-in is bound.
 *
 * For a Tests\TestCase. It brings ChecksLiabilities along. The link is made by
 * setUpLiabilityLink(): a card, a student loan, a mortgage and a checking
 * account, history complete, consent recorded, never asked.
 */
trait FailsLiabilities
{
    use ChecksLiabilities, GeneratesApiDescription;

    protected const T0 = '2026-12-06 09:00:00';

    /** Text that must appear nowhere the owner, a peer, a log or the bridge could read it. */
    protected const FORBIDDEN_TEXT = [
        self::SENTINEL_SECRET,
        self::SENTINEL_ACCESS_TOKEN,
        self::SENTINEL_CLIENT_ID,
        'Plaid stand-in rejected',
        'The login details of this item have changed',
        LiabilityCases::DISPLAY,
        '<html',
        'Bad Gateway',
        '<h1>',
    ];

    /** Values of the stand-in's success body that are never stored or served (FR-029). */
    protected const SENSITIVE_VALUES = [
        'SENTINEL-STUDENT-ACCOUNT-NUMBER',
        'SENTINEL-MORTGAGE-ACCOUNT-NUMBER',
        'SENTINEL-PAYMENT-REFERENCE',
        'SENTINEL-SEQUENCE',
        'SENTINEL-GUARANTOR',
        'SENTINEL-SERVICER',
        'SENTINEL-PROPERTY',
    ];

    protected User $owner;
    protected ScriptedPlaidTransport $plaid;
    protected ?PlaidStandInServer $server = null;
    protected ?RecordingBroadcaster $recorder = null;
    protected ?RecordingMultiChain $bridge = null;
    protected string $itemId = '';
    protected Carbon $t0;

    /** @var list<string> */
    protected array $logged = [];

    protected function setUpLiabilityLink(): void
    {
        $this->t0 = Carbon::parse(self::T0);
        $this->travelTo($this->t0);
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        config([
            'plaid-integration.liabilities_http_timeout_seconds'         => 1,
            'plaid-integration.liabilities_http_connect_timeout_seconds' => 1,
        ]);
        $this->itemId = $this->linkWithLiabilityAccounts($this->owner, $this->plaid);
        $this->recordConsent([$this->itemId]);
        $this->server = $this->startPlaidStandIn();
    }

    // ------------------------------------------------------------ stand-in

    /** Bind the real Guzzle client aimed at the stand-in. */
    protected function bindStandIn(float $timeoutSeconds = 1.0): void
    {
        $this->server->bind($this->app, $timeoutSeconds);
    }

    /** The stand-in answers the liability request with its Plaid-shaped success (a card, a student loan, a mortgage). */
    protected function standInSuccess(array $options = []): void
    {
        $this->server->scriptFor(self::LIABILITIES_PATH, ['mode' => 'liabilities'] + $options);
        $this->bindStandIn();
    }

    /** Bind the stand-in answering the liability request as a case says (a refused port when the case has no behaviour). */
    protected function bindFailure(array $case): void
    {
        if ($case['behaviour'] === null) {
            PlaidStandInServer::bindRefused($this->app);

            return;
        }
        $this->server->scriptFor(self::LIABILITIES_PATH, $case['behaviour']);
        $this->bindStandIn((float) ($case['timeout'] ?? 1.0));
    }

    /** @return list<array> the requests the stand-in has seen for /liabilities/get */
    protected function standInLiabilityRequests(): array
    {
        return $this->standInRequestsFor(self::LIABILITIES_PATH);
    }

    /** @return list<array> */
    protected function standInRequestsFor(string $path): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === $path));
    }

    /** The stand-in's own answer carried the text the test looks for (the echo of the request's secret). */
    protected function assertStandInAnswerCarriedTheText(array $case): void
    {
        $mode = $case['behaviour']['mode'] ?? '';
        if (!in_array($mode, ['plaid_error', 'rate_limited', 'html_502'], true)) {
            return;
        }
        $this->assertStringContainsString(self::SENTINEL_SECRET, (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried the secret the test looks for');
        if ($mode === 'plaid_error') {
            $this->assertStringContainsString(trim(LiabilityCases::DISPLAY), (string) $this->server->lastResponseBody(), 'premise: Plaid\'s own answer carried its display message');
        }
    }

    /**
     * A download of $itemId that brings $added, through the production enqueue
     * path and a real worker, against the stand-in.
     *
     * @param list<array> $added
     */
    protected function downloadViaStandIn(string $itemId, array $added, string $cursor): void
    {
        $this->server->scriptFor('/transactions/sync', ['mode' => 'ok_json', 'body' => PlaidResponses::syncPage(added: $added, nextCursor: $cursor, updateStatus: 'HISTORICAL_UPDATE_COMPLETE')['body']]);
        $this->server->scriptFor('/accounts/get', ['mode' => 'ok_json', 'body' => PlaidResponses::accountsGet(PlaidResponses::liabilityAccountList())['body']]);
        $this->bindStandIn();
        $this->requestSync($itemId);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
    }

    protected function changedRow(int $n): array
    {
        return PlaidResponses::transaction('txn-new-'.$n, 'acc-card', amount: 3, date: '2026-12-01', name: 'NEW '.$n);
    }

    // ------------------------------------------------------------- observe

    /** Observers for what could leak: broadcasts, the bridge and every log line. */
    protected function observe(): void
    {
        $this->recorder = $this->recordBroadcasts();
        $this->bridge = $this->enableRecordingBridge();
        $this->logged = [];
        Log::listen(function (MessageLogged $event) {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }

    /** @return list<array> the payloads broadcast as $event, optionally only those naming $itemId */
    protected function broadcastsOf(string $event, ?string $itemId = null): array
    {
        $payloads = $this->recorder->payloadsFor($event);

        return array_values(array_filter($payloads, function (array $payload) use ($itemId) {
            if ($itemId === null) {
                return true;
            }
            $this->assertTrue(array_key_exists('item_id', $payload) || array_key_exists('id', $payload), 'a payload names its link');

            return ($payload['item_id'] ?? $payload['id']) === $itemId;
        }));
    }

    // ----------------------------------------------------------- snapshots

    /** @return list<array> every row of $table as stored, ordered by id, for byte-identical comparisons */
    protected function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    protected function checkRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_liability_checks')->where('plaid_item_id', $itemId ?? $this->itemId)->first();
    }

    protected function memoRow(?string $itemId = null): ?object
    {
        return DB::table('plaid_action_memos')->where('plaid_item_id', $itemId ?? $this->itemId)->where('action', 'liabilities')->first();
    }

    /** The record of the link as stored: [consented_products, consented_products_at]. */
    protected function recordOf(string $itemId): array
    {
        $row = DB::table('plaid_items')->where('id', $itemId)->first(['consented_products', 'consented_products_at']);

        return [$row->consented_products, $row->consented_products_at];
    }

    protected function secretCount(?string $itemId = null): int
    {
        return PlaidItemSecret::withTrashed()->where('plaid_item_id', $itemId ?? $this->itemId)->count();
    }

    /** The `liabilities` object GET /items shows for a link, with exactly the keys of the contract. */
    protected function liabilityView(?string $itemId = null): array
    {
        $item = $this->listedItem($this->owner, $itemId ?? $this->itemId);
        $this->assertArrayHasKey('liabilities', $item, 'the link carries a liabilities object');
        $view = $item['liabilities'];
        $this->assertSame(
            ['state', 'reason', 'message', 'received_at', 'checked_at', 'next_check_at', 'consent_offered'],
            array_keys($view),
            'exactly the keys of API\'s LiabilityStatus'
        );

        return $view;
    }

    protected static function zulu(Carbon $at): string
    {
        return $at->copy()->toIso8601ZuluString();
    }

    /** GET /items as the owner: the whole body, for byte-identical comparisons. */
    protected function itemsBody(): string
    {
        return (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items'))->assertOk()->getContent();
    }

    protected function transactionsBody(): string
    {
        return (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/transactions'))->assertOk()->getContent();
    }

    // --------------------------------------------------------------- leaks

    /** What the assistant reads: the operation's own path. */
    protected function assistantAnswer(string $operation, ?string $itemId = null): string
    {
        $details = (array) ApiManager::getOperationDetails($operation);
        $this->assertNotEmpty($details, "the assistant has {$operation}");
        $path = (string) $details['path'];
        if ($itemId !== null) {
            $path = (string) preg_replace('/\{[^}]+\}/', $itemId, $path);
        }

        return (string) $this->actingAs($this->owner, 'api')->getJson('/api'.$path)->assertOk()->getContent();
    }

    /**
     * Every surface a secret, a piece of Plaid's own text or a field that is
     * never kept could reach, as (surface name => text).
     *
     * @param array<string, string> $extra more named texts (response bodies)
     * @return array<string, string>
     */
    protected function liabilitySurfaces(array $extra = []): array
    {
        $surfaces = [];
        foreach (['plaid_credentials', 'plaid_items', 'plaid_item_secrets', 'plaid_item_sync_states', 'plaid_accounts', 'plaid_transactions',
            'plaid_liabilities', 'plaid_liability_checks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals',
            'jobs', 'failed_jobs', 'cache'] as $table) {
            $surfaces["table {$table}"] = (string) json_encode(DB::table($table)->get());
        }
        $surfaces['GET /items'] = $this->itemsBody();
        $surfaces['GET /items/{id}'] = (string) $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$this->itemId))->assertOk()->getContent();
        $surfaces['GET /transactions'] = $this->transactionsBody();
        $surfaces['assistant links.list'] = $this->assistantAnswer('plaidIntegration.links.list');
        $surfaces['assistant links.show'] = $this->assistantAnswer('plaidIntegration.links.show', $this->itemId);
        if ($this->recorder !== null) {
            $surfaces['broadcasts'] = (string) json_encode($this->recorder->broadcasts);
        }
        if ($this->bridge !== null) {
            $surfaces['bridge'] = $this->bridge->allPayloadText();
        }
        $surfaces['log'] = implode("\n", $this->logged);

        return $extra + $surfaces;
    }

    protected function assertNothingForbidden(array $surfaces): void
    {
        foreach ($surfaces as $where => $text) {
            foreach (array_merge(self::FORBIDDEN_TEXT, self::SENSITIVE_VALUES) as $needle) {
                $this->assertStringNotContainsString($needle, $text, "{$where} carries: {$needle}");
            }
        }
    }

    /** Every stored text column of the liability rows within its bound (data-model.md). */
    protected function assertLiabilityColumnsWithinBounds(): void
    {
        $bounds = [
            'plaid_liability_checks' => ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64, 'recent_requests' => 64],
            'plaid_action_memos'     => ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64],
            'plaid_item_sync_states' => ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255],
            'plaid_consent_steps'    => ['product' => 32, 'state' => 16, 'outcome' => 24, 'last_error_code' => 64],
            'plaid_product_refusals' => ['key_fingerprint' => 64, 'product' => 32, 'last_error_code' => 64],
            'plaid_items'            => ['consented_products' => 255],
            'plaid_liabilities'      => [
                'kind' => 16, 'interest_rate_type' => 16, 'loan_name' => 255, 'loan_status_type' => 32, 'repayment_plan_type' => 48,
                'repayment_plan_description' => 255, 'loan_type_description' => 255, 'loan_term' => 64,
            ],
        ];
        foreach ($bounds as $table => $columns) {
            foreach (DB::table($table)->get() as $row) {
                foreach ($columns as $column => $max) {
                    $this->assertTrue(property_exists($row, $column), "{$table}.{$column} exists");
                    $value = $row->{$column};
                    if ($value !== null) {
                        $this->assertLessThanOrEqual($max, mb_strlen((string) $value), "{$table}.{$column} fits its column ({$max})");
                    }
                }
            }
        }
    }
}
