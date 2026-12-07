<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * One owner with one link made the way a user makes it (POST /items and its
 * queued first download): a card, a student loan, a mortgage and a checking
 * account, three transactions and two recurring streams. Only helpers that
 * exist without the liability feature are used, so the same scenario runs on
 * code that predates it and its four answers can be compared.
 *
 * For a Tests\TestCase that uses ChecksRecurring.
 */
trait BuildsRolloutLinks
{
    protected User $rolloutOwner;
    protected ScriptedPlaidTransport $rolloutPlaid;
    protected string $rolloutItemId;

    /** @return list<array> */
    protected function rolloutAccounts(): array
    {
        return [
            PlaidResponses::account('acc-card', name: 'Fixture card', mask: '4444', type: 'credit', subtype: 'credit card'),
            PlaidResponses::account('acc-student', name: 'Fixture student', mask: '5555', type: 'loan', subtype: 'student'),
            PlaidResponses::account('acc-mortgage', name: 'Fixture mortgage', mask: '6666', type: 'loan', subtype: 'mortgage'),
            PlaidResponses::account('acc-checking', name: 'Fixture checking', mask: '7777', type: 'depository', subtype: 'checking'),
        ];
    }

    /** The link, its first download and one recurring check, at a fixed time. */
    protected function buildRolloutLink(): void
    {
        $this->travelTo(Carbon::parse('2026-12-06 09:00:00'));
        $this->rolloutOwner = $this->makeUser();
        $this->sentinelCredentials($this->rolloutOwner);
        $this->rolloutPlaid = $this->scriptPlaidRoutes();

        $response = $this->postItem($this->rolloutOwner, $this->rolloutPlaid, $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [
            ['id' => 'acc-card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card'],
            ['id' => 'acc-student', 'mask' => '5555', 'type' => 'loan', 'subtype' => 'student'],
            ['id' => 'acc-mortgage', 'mask' => '6666', 'type' => 'loan', 'subtype' => 'mortgage'],
            ['id' => 'acc-checking', 'mask' => '7777', 'type' => 'depository', 'subtype' => 'checking'],
        ]));
        $response->assertStatus(201);
        $this->rolloutItemId = (string) $response->json('data.id');

        $this->runQueuedSync($this->rolloutPlaid, [
            PlaidResponses::syncPage(
                added: [
                    PlaidResponses::transaction('tx-1', 'acc-card', 12.50, date: '2026-12-01'),
                    PlaidResponses::transaction('tx-2', 'acc-checking', 20.00, date: '2026-12-02'),
                    PlaidResponses::transaction('tx-3', 'acc-card', 30.00, date: '2026-12-03'),
                ],
                nextCursor: 'cursor-rollout-1',
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], $this->rolloutAccounts());

        $this->answerStreams(
            $this->rolloutPlaid,
            [PlaidResponses::stream(['stream_id' => 'RO-IN', 'account_id' => 'acc-checking', 'description' => 'ROLLOUT PAY', 'transaction_ids' => ['tx-2']])],
            [PlaidResponses::stream(['stream_id' => 'RO-OUT', 'account_id' => 'acc-card', 'description' => 'ROLLOUT BILL', 'transaction_ids' => ['tx-1', 'tx-3']])],
        );
        $this->assertSame(0, Artisan::call('plaid:check-recurring'));
    }

    /**
     * The four answers, decoded, in a fixed order.
     *
     * @return array{items: array, show: array, transactions: array, recurring: array}
     */
    protected function rolloutAnswers(): array
    {
        $as = fn () => $this->actingAs($this->rolloutOwner, 'api');

        return [
            'items'        => $as()->getJson($this->api('/items'))->assertOk()->json(),
            'show'         => $as()->getJson($this->api('/items/'.$this->rolloutItemId))->assertOk()->json(),
            'transactions' => $as()->getJson($this->api('/transactions'))->assertOk()->json(),
            'recurring'    => $as()->getJson($this->api('/recurring'))->assertOk()->json(),
        ];
    }

    /**
     * Drop the keys the liability feature adds (the three item keys and each
     * account's `liability`) and replace every uuid by a number in order of
     * first appearance, so two runs with different random ids compare equal.
     * Returns the JSON text.
     */
    protected function normalizedRolloutJson(array $answers): string
    {
        $strip = function (array $item) {
            unset($item['consented_products'], $item['consented_products_at'], $item['liabilities'], $item['investments'], $item['statements']);
            foreach ($item['accounts'] ?? [] as $i => $account) {
                unset($item['accounts'][$i]['liability']);
            }

            return $item;
        };
        $answers['items']['data'] = array_map($strip, $answers['items']['data']);
        $answers['show']['data'] = $strip($answers['show']['data']);

        $text = json_encode($answers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $seen = [];

        return (string) preg_replace_callback(
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/',
            function (array $m) use (&$seen) {
                $seen[$m[0]] ??= 'uuid-'.(count($seen) + 1);

                return $seen[$m[0]];
            },
            $text,
        );
    }
}
