<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of GET /transactions (contracts/api.md §Transactions). The amount
 * keeps Plaid's sign as a decimal string; `direction` is derived from it
 * with bcmath (positive = money out, research R4), never a float.
 *
 * @mixin PlaidTransaction
 */
class TransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var PlaidTransaction $tx */
        $tx = $this->resource;
        $account = $tx->account;

        return [
            'id'                   => $tx->id,
            'account_id'           => $tx->plaid_account_id,
            'account_name'         => $account?->name,
            'date'                 => $tx->date,
            'authorized_date'      => $tx->authorized_date,
            'name'                 => $tx->name,
            'merchant_name'        => $tx->merchant_name,
            'amount'               => $tx->amount,
            'direction'            => bccomp((string) $tx->amount, '0', 4) > 0 ? 'out' : 'in',
            'currency_code'        => $tx->currency_code,
            'category_primary'     => $tx->category_primary,
            'category_detailed'    => $tx->category_detailed,
            'pending'              => (bool) $tx->pending,
            'account_disconnected' => $account?->item?->disconnected_at !== null,
        ];
    }
}
