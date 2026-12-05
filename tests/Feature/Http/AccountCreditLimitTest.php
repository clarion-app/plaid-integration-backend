<?php

namespace Tests\Feature\Http;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LinksInstitutions;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * The credit limit and utilisation on GET /items and GET /items/{id}. Every
 * account arrives through POST /items and the queued job with /accounts/get
 * fixtures whose `limit` is written as the exact JSON token Plaid would send.
 */
class AccountCreditLimitTest extends TestCase
{
    use LinksInstitutions;

    private User $user;
    private ScriptedPlaidTransport $plaid;
    private int $syncs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-04 10:00:00');
        $this->user = $this->makeUser();
        $this->sentinelCredentials($this->user);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function card(string $id = 'acc-1', float|int|null $current = 1700.0, string $type = 'credit', ?string $subtype = 'credit card'): array
    {
        return PlaidResponses::account($id, 'Fixture Card', '1111', $type, $subtype, $current, 3300.0);
    }

    private function pageAfterFirst(): array
    {
        return [PlaidResponses::syncPage(nextCursor: 'cursor-limit-'.(++$this->syncs), updateStatus: 'HISTORICAL_UPDATE_COMPLETE')];
    }

    /** Link an institution whose first download reports $account with $rawLimit as its limit token. */
    private function link(array $account, ?string $rawLimit, ?User $as = null): string
    {
        $user = $as ?? $this->user;
        $response = $this->postItem($user, $this->plaid)->assertStatus(201);
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGetWithRawLimits([$account], [$account['account_id'] => $rawLimit]));
        $this->runQueuedSync($this->plaid, $this->pageAfterFirst());

        return (string) $response->json('data.id');
    }

    private function resync(string $itemId, array $account, ?string $rawLimit): void
    {
        $this->plaid->route('/accounts/get', PlaidResponses::accountsGetWithRawLimits([$account], [$account['account_id'] => $rawLimit]));
        $this->requestSync($itemId);
        $this->runQueuedSync($this->plaid, $this->pageAfterFirst());
    }

    /** @return array the one account as GET /items serves it */
    private function listed(?User $as = null): array
    {
        $data = $this->actingAs($as ?? $this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $this->assertCount(1, $data);
        $this->assertCount(1, $data[0]['accounts']);

        return $data[0]['accounts'][0];
    }

    private function shown(string $itemId): array
    {
        $data = $this->actingAs($this->user, 'api')->getJson($this->api('/items/'.$itemId))->assertOk()->json('data');
        $this->assertCount(1, $data['accounts']);

        return $data['accounts'][0];
    }

    private function assertLimit(?string $limit, ?int $utilisation, array $account, string $why): void
    {
        $this->assertArrayHasKey('credit_limit', $account, $why);
        $this->assertArrayHasKey('credit_utilization', $account, $why);
        $this->assertSame($limit, $account['credit_limit'], "{$why}: credit_limit");
        $this->assertSame($utilisation, $account['credit_utilization'], "{$why}: credit_utilization");
    }

    #[Test]
    public function a_credit_card_with_a_limit_shows_the_limit_and_whole_percent_utilisation(): void
    {
        $itemId = $this->link($this->card(current: 1700.0), '5000.00');

        $this->assertLimit('5000.0000', 34, $this->listed(), 'GET /items');
        $this->assertLimit('5000.0000', 34, $this->shown($itemId), 'GET /items/{id}');
    }

    #[Test]
    public function a_line_of_credit_is_a_credit_account(): void
    {
        $this->link($this->card(current: 250.0, type: 'loan', subtype: 'line of credit'), '1000.00');

        $this->assertLimit('1000.0000', 25, $this->listed(), 'line of credit');
    }

    #[Test]
    public function a_checking_overdraft_limit_is_stored_but_never_shown(): void
    {
        $this->link($this->card(current: 40.0, type: 'depository', subtype: 'checking'), '500.00');

        $this->assertLimit(null, null, $this->listed(), 'checking with an overdraft limit');
        $this->assertSame('500.0000', PlaidAccount::where('plaid_account_id', 'acc-1')->value('credit_limit'), 'the limit is kept on the row');
    }

    #[Test]
    public function an_installment_loan_limit_is_stored_but_never_shown(): void
    {
        $this->link($this->card(current: 900.0, type: 'loan', subtype: 'mortgage'), '2000.00');

        $this->assertLimit(null, null, $this->listed(), 'a loan that is not a line of credit');
    }

    /** @return array<string, array{0: ?string, 1: ?string}> raw JSON token => expected stored limit */
    public static function limitTokens(): array
    {
        return [
            'absent'                    => [null, null],
            'JSON null'                 => ['null', null],
            'zero'                      => ['0', null],
            'zero with decimals'        => ['0.00', null],
            'negative'                  => ['-5000.00', null],
            'non-numeric string'        => ['"lots"', null],
            'numeric string with text'  => ['"5000 USD"', null],
            'exponent form'             => ['5e3', null],
            'capital exponent form'     => ['5.0E3', null],
            'sixteen integer digits'    => ['1234567890123456.00', null],
            'twenty digits'             => ['12345678901234567890', null],
            'JSON integer'              => ['5000', '5000.0000'],
            'JSON fraction'             => ['5000.5', '5000.5000'],
            'fifteen integer digits'    => ['123456789012345.1234', '123456789012345.1234'],
            // Kept at four decimals, rounded half up like every stored decimal.
            'five decimals'             => ['5000.12345', '5000.1235'],
            'widest that rounds within' => ['999999999999999.99994', '999999999999999.9999'],
            // Rounding to four decimals would carry into a sixteenth integer
            // digit, which the column cannot hold.
            'rounds up past fifteen integer digits' => ['999999999999999.99995', null],
        ];
    }

    #[Test]
    #[DataProvider('limitTokens')]
    public function a_limit_is_kept_only_when_it_is_a_plain_positive_decimal_and_the_sync_never_fails(?string $token, ?string $expected): void
    {
        // runQueuedSync() asserts that no queued job failed.
        $itemId = $this->link($this->card(current: 0.0), $token);

        $stored = PlaidAccount::where('plaid_account_id', 'acc-1')->value('credit_limit');
        $this->assertSame($expected, $stored, 'the stored column');
        $account = $this->listed();
        $this->assertArrayHasKey('credit_limit', $account);
        $this->assertArrayHasKey('credit_utilization', $account);
        $this->assertSame($expected, $account['credit_limit'], 'the served limit');
        $this->assertSame($expected === null ? null : 0, $account['credit_utilization'], 'utilisation needs a limit and a balance');
        $this->assertSame($account, $this->shown($itemId));
    }

    /** @return array<string, array{0: float|int, 1: string, 2: int}> balance, limit token, percent */
    public static function utilisations(): array
    {
        return [
            'over the limit is not capped' => [6000.0, '5000.00', 120],
            'a credit balance is zero'     => [-25.0, '5000.00', 0],
            'one third rounds down'        => [1.0, '3.00', 33],
            'one half rounds up'           => [1.0, '200.00', 1],
            'below a half rounds down'     => [0.4, '100.00', 0],
            'exactly the limit'            => [5000.0, '5000.00', 100],
            'two thirds rounds up'         => [2.0, '3.00', 67],
        ];
    }

    #[Test]
    #[DataProvider('utilisations')]
    public function utilisation_is_the_uncapped_half_up_whole_percent_of_the_balance_on_the_limit(float|int $balance, string $token, int $percent): void
    {
        $this->link($this->card(current: $balance), $token);

        $account = $this->listed();
        $this->assertArrayHasKey('credit_limit', $account);
        $this->assertNotNull($account['credit_limit']);
        $this->assertSame($percent, $account['credit_utilization']);
    }

    #[Test]
    public function without_a_current_balance_the_limit_shows_and_utilisation_is_null(): void
    {
        $this->link($this->card(current: null), '5000.00');

        $this->assertLimit('5000.0000', null, $this->listed(), 'current_balance null');
    }

    #[Test]
    public function a_removed_limit_clears_both_and_a_changed_limit_shows_the_new_value(): void
    {
        $itemId = $this->link($this->card(current: 1700.0), '5000.00');
        $this->assertLimit('5000.0000', 34, $this->listed(), 'before');

        $this->resync($itemId, $this->card(current: 1700.0), '8500.00');
        $this->assertLimit('8500.0000', 20, $this->listed(), 'changed limit');
        $this->assertSame('8500.0000', PlaidAccount::where('plaid_account_id', 'acc-1')->value('credit_limit'));

        $this->resync($itemId, $this->card(current: 1700.0), null);
        $this->assertLimit(null, null, $this->listed(), 'limit removed');
        $this->assertNull(PlaidAccount::where('plaid_account_id', 'acc-1')->value('credit_limit'));

        $this->resync($itemId, $this->card(current: 1700.0), 'null');
        $this->assertLimit(null, null, $this->listed(), 'limit reported as null');
    }

    #[Test]
    public function an_unchanged_limit_on_a_replay_publishes_nothing_for_the_account(): void
    {
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->link($this->card(current: 1700.0), '5000.00');
        $this->assertNotSame([], $bridge->payloadsFor('plaid_accounts'), 'premise: the first download published the account');
        $this->assertSame('5000.0000', $bridge->payloadsFor('plaid_accounts')[0]['tableData']['credit_limit'] ?? 'missing');

        $bridge->reset();
        $this->resync($itemId, $this->card(current: 1700.0), '5000.00');

        $this->assertSame([], $bridge->payloadsFor('plaid_accounts'), 'an unchanged limit publishes nothing');
    }

    #[Test]
    public function a_changed_limit_publishes_the_account_once(): void
    {
        $bridge = $this->enableRecordingBridge();
        $itemId = $this->link($this->card(current: 1700.0), '5000.00');

        $bridge->reset();
        $this->resync($itemId, $this->card(current: 1700.0), '6000.00');

        $published = $bridge->payloadsFor('plaid_accounts');
        $this->assertNotSame([], $published, 'a changed limit is published');
        $this->assertSame('6000.0000', end($published)['tableData']['credit_limit']);
    }

    #[Test]
    public function another_user_cannot_read_the_owners_accounts(): void
    {
        $itemId = $this->link($this->card(current: 1700.0), '5000.00');
        $other = $this->makeUser();

        $this->actingAs($other, 'api')->getJson($this->api('/items/'.$itemId))->assertNotFound();
        $this->assertSame([], $this->actingAs($other, 'api')->getJson($this->api('/items'))->assertOk()->json('data'));
        $this->assertStringNotContainsString('5000.0000', $this->actingAs($other, 'api')->getJson($this->api('/items'))->getContent());
    }

    #[Test]
    public function the_item_broadcast_payload_carries_no_accounts(): void
    {
        $bridge = $this->enableRecordingBridge();
        $this->link($this->card(current: 1700.0), '5000.00');

        $items = $bridge->payloadsFor('plaid_items');
        $this->assertNotSame([], $items, 'premise: the link was published');
        foreach ($items as $entry) {
            $this->assertArrayNotHasKey('accounts', $entry['tableData']);
            $this->assertArrayNotHasKey('credit_limit', $entry['tableData']);
        }
    }

    #[Test]
    public function the_limit_and_utilisation_survive_every_unhealthy_link_state_without_a_plaid_call(): void
    {
        $itemId = $this->link($this->card(current: 1700.0), '5000.00');
        $this->assertLimit('5000.0000', 34, $this->listed(), 'premise');
        $silent = $this->scriptPlaidRoutes();

        foreach ([
            PlaidItemSyncState::STATUS_FAILED,
            PlaidItemSyncState::STATUS_NEEDS_ATTENTION,
            PlaidItemSyncState::STATUS_DISCONNECTED,
        ] as $status) {
            PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['status' => $status]);

            $this->assertLimit('5000.0000', 34, $this->listed(), "GET /items while {$status}");
            $this->assertLimit('5000.0000', 34, $this->shown($itemId), "GET /items/{id} while {$status}");
        }

        $this->assertSame([], $silent->paths(), 'reading makes no Plaid call');
        $this->assertSame([], $silent->unscriptedCalls());
    }
}
