<?php

namespace Tests\RealDatabase\Concerns;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Investment links and answers for the real-engine investment tests. Builds
 * on MakesHealthLinks and ConsentsOnMariaDb.
 *
 * For a RealDatabaseTestCase that also uses both.
 */
trait MakesInvestmentLinks
{
    /** The tables every investment test truncates besides the six package tables. */
    protected static function investmentTables(): array
    {
        return [
            'plaid_securities', 'plaid_investment_accounts', 'plaid_investment_receipts', 'plaid_investment_transactions',
            'plaid_investment_checks', 'plaid_investment_owner_locks',
            'plaid_consent_steps', 'plaid_product_refusals', 'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institutions',
            'jobs', 'failed_jobs',
        ];
    }

    /**
     * A link with a brokerage and a checking account, history complete,
     * consented to investments and transactions, never asked. The brokerage
     * is "acc-{$key}-brokerage".
     */
    protected function investmentLinkOnMariaDb(string $key, string $consented = 'investments,transactions'): string
    {
        $itemId = $this->makeLink($key, 'ins_a');
        PlaidItemSyncState::where('plaid_item_id', $itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE', 'cursor' => null]);

        foreach ([['brokerage', 'investment', 'brokerage', '8801'], ['checking', 'depository', 'checking', '0000']] as [$suffix, $type, $subtype, $mask]) {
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

    /**
     * /investments/holdings/get for $key's brokerage: $count holdings
     * numbered from $first (quantities $first, $first + 1, ...) of securities
     * "sec-{$prefix}{n}", so two answers with different counts or prefixes
     * share no entry. Securities are $shared when given (one id for all).
     */
    protected function holdingsBodyFor(string $key, int $count, int $first = 1, string $prefix = 'a', ?string $shared = null): array
    {
        $account = 'acc-'.$key.'-brokerage';
        $holdings = [];
        $securities = [];
        for ($i = 0; $i < $count; $i++) {
            $n = $first + $i;
            $securityId = $shared ?? 'sec-'.$prefix.$n;
            $holdings[] = PlaidResponses::investmentHolding($account, $securityId, ['quantity' => (float) $n, 'institution_price' => 10.0, 'institution_value' => $n * 10.0, 'cost_basis' => $n * 8.0]);
            $securities[$securityId] = PlaidResponses::investmentSecurity($securityId, ['name' => 'Security '.$securityId, 'ticker_symbol' => 'T'.$n]);
        }

        return PlaidResponses::investmentHoldings(
            [PlaidResponses::account($account, name: 'Fixture brokerage', mask: '8801', type: 'investment', subtype: 'brokerage', current: 1000.0, available: null)],
            $holdings,
            array_values($securities),
        );
    }

    /** @return list<int> the epoch seconds a check row's recent_requests names */
    protected static function claimTimesOf(string $stored): array
    {
        return array_values(array_map('intval', array_filter(explode(',', $stored), fn (string $part) => $part !== '' && ctype_digit($part))));
    }

    protected function startInvestmentConsentOf(string $itemId): \Illuminate\Testing\TestResponse
    {
        return $this->consentPost('/link-token', ['item_id' => $itemId, 'mode' => 'consent', 'product' => 'investments']);
    }

    protected function finishInvestmentConsentOf(string $itemId): \Illuminate\Testing\TestResponse
    {
        return $this->consentPost('/items/'.$itemId.'/repaired', ['mode' => 'consent', 'product' => 'investments']);
    }
}
