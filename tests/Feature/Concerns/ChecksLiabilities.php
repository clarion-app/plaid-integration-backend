<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;

/**
 * Links and scripted answers for the liability tests. Links are made the way
 * a user makes them (POST /items, then the queued download run by a real
 * worker); Plaid's answers to /liabilities/get, /item/get and
 * /institutions/get_by_id are scripted at the HTTP transport, and the command
 * under test is the real `plaid:check-liabilities`.
 *
 * For a Tests\TestCase. It brings ChecksHealth (and with it LinksInstitutions).
 */
trait ChecksLiabilities
{
    use ChecksHealth;

    protected const LIABILITIES_PATH = '/liabilities/get';

    /**
     * A link with a credit card, a student loan, a mortgage and a checking
     * account, made through POST /items and its queued first download with
     * the history complete. Returns the link's id.
     */
    protected function linkWithLiabilityAccounts(User $user, ScriptedPlaidTransport $plaid): string
    {
        $accounts = PlaidResponses::liabilityAccountList();

        return $this->linkAndSync(
            $user,
            $plaid,
            [PlaidResponses::transaction('tx-liab-1', 'acc-card')],
            $accounts,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', [
                ['id' => 'acc-card', 'mask' => '4444', 'type' => 'credit', 'subtype' => 'credit card'],
                ['id' => 'acc-student', 'mask' => '5555', 'type' => 'loan', 'subtype' => 'student'],
                ['id' => 'acc-mortgage', 'mask' => '6666', 'type' => 'loan', 'subtype' => 'mortgage'],
                ['id' => 'acc-checking', 'mask' => '7777', 'type' => 'depository', 'subtype' => 'checking'],
            ]),
        );
    }

    /**
     * Let a health check record that the link consented to $products: routes
     * /item/get with the consented products and /institutions/get_by_id with
     * the institution's products, runs `plaid:check-health` and, when the
     * poll is not yet due, moves time past its interval first.
     *
     * @param list<string> $products
     * @param list<string> $institutionProducts
     */
    protected function grantByHealthCheck(
        ScriptedPlaidTransport $plaid,
        array $products = ['liabilities', 'transactions'],
        array $institutionProducts = ['liabilities', 'transactions'],
    ): void {
        $plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: $products,
        ));
        $plaid->routeAlways('/institutions/get_by_id', fn () => PlaidResponses::institution(products: $institutionProducts));

        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }

        $this->runHealthCheck();
    }

    /** @var list<int> epoch seconds of each /liabilities/get answered by answerLiabilities() */
    protected array $liabilityRequestLog = [];

    /**
     * Answer every /liabilities/get with $body (a PlaidResponses::liabilitiesGet()
     * result or an error) and note the clock at each request.
     */
    protected function answerLiabilities(ScriptedPlaidTransport $plaid, array $body): void
    {
        $plaid->routeAlways(self::LIABILITIES_PATH, function () use ($body) {
            $this->liabilityRequestLog[] = Carbon::now()->getTimestamp();

            return $body;
        });
    }

    /**
     * The clock, in seconds since the epoch, at each /liabilities/get the
     * transport answered through answerLiabilities(), in order. The transport
     * keeps requests but not times, so the times are taken when it answers.
     *
     * @return list<int>
     */
    protected function liabilityRequestTimes(ScriptedPlaidTransport $plaid): array
    {
        $this->assertSame(
            count($this->liabilityRequestLog),
            count(array_filter($plaid->paths(), fn (string $path) => str_ends_with($path, self::LIABILITIES_PATH))),
            'premise: every /liabilities/get was answered through answerLiabilities()'
        );

        return $this->liabilityRequestLog;
    }

    /**
     * Everything that must not move when a link is only asked for liability
     * detail or consent: the sync-state row, the item row without its
     * consented-product columns and updated_at, every transaction's id,
     * amount, deleted_at and Plaid id, the cursor and the account rows.
     *
     * @return array<string, mixed>
     */
    protected function linkSnapshot(string $itemId): array
    {
        $item = (array) DB::table('plaid_items')->where('id', $itemId)->first();
        unset($item['consented_products'], $item['consented_products_at'], $item['updated_at']);

        $state = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->first();

        return [
            'sync_state'   => $state,
            'item'         => $item,
            'cursor'       => $state['cursor'] ?? null,
            'transactions' => DB::table('plaid_transactions')
                ->where('plaid_item_id', $itemId)
                ->orderBy('id')
                ->get(['id', 'amount', 'deleted_at', 'plaid_transaction_id'])
                ->map(fn ($row) => (array) $row)
                ->all(),
            'accounts'     => DB::table('plaid_accounts')
                ->where('plaid_item_id', $itemId)
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),
        ];
    }
}
