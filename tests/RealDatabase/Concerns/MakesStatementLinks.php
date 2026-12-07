<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Statement links and answers for the real-engine statements tests. Builds on
 * MakesHealthLinks and ConsentsOnMariaDb.
 *
 * For a RealDatabaseTestCase that also uses both.
 */
trait MakesStatementLinks
{
    /** The tables every statements test truncates besides the six package tables. */
    protected static function statementTables(): array
    {
        return [
            'plaid_statements', 'plaid_statement_checks', 'plaid_statement_downloads', 'plaid_statement_store_locks',
            'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
            'jobs', 'failed_jobs',
        ];
    }

    /**
     * A link with a checking account ("acc-{$key}-checking") and, by default,
     * a brokerage account, its history complete, consented to $consented and
     * never asked. $accounts is a list of [suffix, type, subtype, mask].
     *
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $accounts
     */
    protected function statementLinkOnMariaDb(string $key, string $consented = 'statements,transactions', ?array $accounts = null): string
    {
        $itemId = $this->makeLink($key, 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'cursor' => null]);

        foreach ($accounts ?? [['checking', 'depository', 'checking', '0000'], ['brokerage', 'investment', 'brokerage', '8801']] as [$suffix, $type, $subtype, $mask]) {
            $account = new PlaidAccount();
            $account->forceFill([
                'id'                   => DeterministicId::account($this->userId, 'acc-'.$key.'-'.$suffix),
                'user_id'              => $this->userId,
                'plaid_item_id'        => $itemId,
                'plaid_account_id'     => 'acc-'.$key.'-'.$suffix,
                'name'                 => 'Fixture '.$suffix,
                'mask'                 => $mask,
                'type'                 => $type,
                'subtype'              => $subtype,
                'currency_code'        => 'USD',
                'currency_is_official' => true,
            ])->save();
        }
        DB::table('plaid_items')->where('id', $itemId)->update(['consented_products' => $consented, 'consented_products_at' => Carbon::now()]);

        return $itemId;
    }

    /** /statements/list for $key's checking account: one statement, "stmt-{$key}-1". */
    protected function statementsBodyFor(string $key): array
    {
        return PlaidResponses::statementsList([
            PlaidResponses::statementAccount('acc-'.$key.'-checking', [
                PlaidResponses::statement('stmt-'.$key.'-1', 3, 2026, '2026-04-01'),
            ]),
        ]);
    }

    /** @return list<int> the epoch seconds a statement check row's recent_requests names */
    protected static function statementClaimTimesOf(?string $stored): array
    {
        $decoded = json_decode((string) $stored, true);

        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
    }

    protected function startStatementConsentOf(string $itemId): \Illuminate\Testing\TestResponse
    {
        return $this->consentPost('/link-token', ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'statements']);
    }

    protected function finishStatementConsentOf(string $itemId): \Illuminate\Testing\TestResponse
    {
        return $this->consentPost('/items/'.$itemId.'/repaired', ['mode' => 'consent', 'product' => 'statements']);
    }
}
