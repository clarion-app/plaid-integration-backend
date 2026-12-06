<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and scripted answers for the recurring-streams tests (spec 143).
 * Links are made the way a user makes them (POST /items, then the queued
 * download run by a real worker); Plaid's answers to
 * /transactions/recurring/get are scripted at the HTTP transport, and the
 * command under test is the real `plaid:check-recurring`.
 *
 * For a Tests\TestCase. It brings ChecksHealth (and with it LinksInstitutions).
 */
trait ChecksRecurring
{
    use ChecksHealth;

    protected const STREAMS_PATH = '/transactions/recurring/get';

    /** Exactly the keys of API's RecurringStream. */
    protected const STREAM_KEYS = [
        'id', 'item_id', 'account_id', 'account_name', 'account_mask', 'institution_name', 'direction',
        'description', 'merchant_name', 'frequency', 'category_primary', 'category_detailed',
        'average_amount', 'average_currency', 'average_currency_is_official',
        'last_amount', 'last_currency', 'last_currency_is_official',
        'first_date', 'last_date', 'predicted_next_date', 'state', 'ended_at', 'end_reason',
        'plaid_status', 'logo_id', 'link_removed',
    ];

    /** Exactly the keys of API's RecurringLink. */
    protected const LINK_KEYS = [
        'item_id', 'institution_name', 'state', 'reason', 'message', 'received_at', 'next_check_at',
    ];

    /** The keys of one GET /transactions row (the existing contract). */
    protected const TRANSACTION_KEYS = [
        'id', 'account_id', 'account_name', 'date', 'authorized_date', 'name', 'merchant_name',
        'amount', 'direction', 'currency_code', 'category_primary', 'category_detailed', 'pending',
        'account_disconnected',
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'location', 'payment_meta', 'counterparties',
        'logo_id',
    ];

    /** The fixed sentences of contracts/api.md, copied literally so a changed constant is caught. */
    protected const NOT_YET_SENTENCE = "Recurring payments are not available yet. They will appear after this link's transactions have downloaded.";
    protected const PAUSED_LINK_SENTENCE = 'Recurring payments are not updated while this link cannot download. They will be checked again after it is repaired.';
    protected const PAUSED_KEYS_SENTENCE = 'Recurring payments are not updated while your Plaid keys are missing or differ from the ones this link was made with. They will be checked again once the original Plaid keys are restored in Plaid settings.';
    protected const REMOVED_SENTENCE = 'These recurring payments are no longer updated because the link was removed.';
    protected const OTHER_NODE_SENTENCE = 'Recurring payments are checked on the node where this link was made.';
    protected const INSTITUTION_DOWN_SENTENCE = 'Your institution did not respond, so recurring payments could not be updated. Clarion will try again later.';

    /** @var array<string, string> link key => Plaid item id, for links made by linkForRecurring() */
    protected array $recurringLinks = [];

    /**
     * A link with two accounts made through POST /items and its queued first
     * download. With $historyComplete false the download ends at
     * INITIAL_UPDATE_COMPLETE (history still downloading).
     *
     * @param list<array> $transactions PlaidResponses::transaction() results
     */
    protected function linkTwoAccounts(User $user, ScriptedPlaidTransport $plaid, array $transactions, bool $historyComplete = true): string
    {
        $response = $this->postItem($user, $plaid, $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [
            ['id' => 'acc-1', 'mask' => '1111', 'type' => 'depository', 'subtype' => 'checking'],
            ['id' => 'acc-2', 'mask' => '2222', 'type' => 'depository', 'subtype' => 'savings'],
        ]));
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: $transactions,
                nextCursor: 'cursor-two-1',
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], $this->twoAccounts());

        return $itemId;
    }

    /** @return list<array> */
    protected function twoAccounts(): array
    {
        return [
            PlaidResponses::account('acc-1', name: 'Fixture Checking', mask: '1111'),
            PlaidResponses::account('acc-2', name: 'Fixture Savings', mask: '2222', subtype: 'savings'),
        ];
    }

    /**
     * A later download of a two-account link, through the production enqueue
     * path and a real worker (a minute later).
     *
     * @param list<array> $added
     */
    protected function downloadAgain(string $itemId, ScriptedPlaidTransport $plaid, array $added = [], bool $historyComplete = true, string $cursor = 'cursor-two-2'): void
    {
        $this->syncAgain($itemId, $plaid, [
            PlaidResponses::syncPage(
                added: $added,
                nextCursor: $cursor,
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], $this->twoAccounts());
    }

    /**
     * A one-account link of its own (own institution, access token and
     * account) with its first history download complete or not.
     */
    protected function linkForRecurring(User $user, ScriptedPlaidTransport $plaid, string $key, bool $historyComplete = true): string
    {
        $institutionId = 'ins_'.$key;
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
                updateStatus: $historyComplete ? 'HISTORICAL_UPDATE_COMPLETE' : 'INITIAL_UPDATE_COMPLETE',
            ),
        ], [PlaidResponses::account('acc-'.$key, mask: $mask)]);

        return $this->recurringLinks[$key] = $itemId;
    }

    /** Answer every /transactions/recurring/get with one scripted answer. */
    protected function answerStreams(ScriptedPlaidTransport $plaid, array $inflow = [], array $outflow = []): void
    {
        $answer = PlaidResponses::recurringGet($inflow, $outflow);
        $plaid->routeAlways(self::STREAMS_PATH, fn () => $answer);
    }

    /**
     * Answer every /transactions/recurring/get from a callable
     * (array $requestBody): array|Throwable.
     */
    protected function answerStreamsWith(ScriptedPlaidTransport $plaid, callable $answer): void
    {
        $plaid->routeAlways(self::STREAMS_PATH, function ($request) use ($answer) {
            return $answer(json_decode((string) $request->getBody(), true) ?? []);
        });
    }

    /** @return list<array> the bodies of every /transactions/recurring/get sent so far */
    protected function streamRequests(ScriptedPlaidTransport $plaid): array
    {
        return $plaid->bodiesFor(self::STREAMS_PATH);
    }

    /** @return list<string> the access tokens the streams requests carried, in order */
    protected function streamRequestTokens(ScriptedPlaidTransport $plaid): array
    {
        return array_map(fn (array $body) => (string) ($body['access_token'] ?? ''), $this->streamRequests($plaid));
    }

    protected function recurringList(User $user, array $query = []): TestResponse
    {
        $url = $this->api('/recurring').($query === [] ? '' : '?'.http_build_query($query));

        return $this->actingAs($user, 'api')->getJson($url);
    }

    protected function recurringDetail(User $user, string $id): TestResponse
    {
        return $this->actingAs($user, 'api')->getJson($this->api('/recurring/'.$id));
    }

    /** The id the package gives a stream Plaid calls $plaidStreamId. */
    protected function streamUuid(User|string $user, string $plaidStreamId): string
    {
        return DeterministicId::recurringStream($user instanceof User ? (string) $user->id : $user, $plaidStreamId);
    }

    /** @return array<string, array> the streams of a GET /recurring answer keyed by their Plaid stream id */
    protected function streamsByPlaidId(User $user, array $data): array
    {
        $byId = [];
        foreach ($data as $row) {
            $byId[$row['id']] = $row;
        }

        return $byId;
    }

    /**
     * The SQL statements run while $work executes (the cache lock table's
     * lottery statements and schema probes left out).
     *
     * @return list<string>
     */
    protected function statementsDuring(callable $work): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $sql = (string) $query->sql;
            if (str_contains($sql, 'cache_locks') || str_contains($sql, '"cache"') || str_contains($sql, 'sqlite_master')) {
                return;
            }
            $statements[] = $sql;
        });
        $work();

        return $statements;
    }

    /**
     * How many of the statements read $table (a select naming it).
     *
     * @param list<string> $statements
     */
    protected function readsOf(array $statements, string $table): int
    {
        return count(array_filter($statements, fn (string $sql) => str_starts_with(ltrim(strtolower($sql)), 'select') && str_contains($sql, '"'.$table.'"')));
    }
}
