<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Models\PlaidSecurity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One investment transaction as the API serves it: an allow-list. Never the
 * Plaid transaction id, the owner or the delete time.
 *
 * The resource wraps an array with the keys `row` (the stored transaction)
 * and `securities` (a collection of the page's securities keyed by id; a
 * security that is not there gives a null `security`, never a crash).
 */
class InvestmentTransactionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var array{row: PlaidInvestmentTransaction, securities: Collection<string, PlaidSecurity>} $view */
        $view = $this->resource;
        $row = $view['row'];
        $security = $row->security_id === null ? null : $view['securities']->get($row->security_id);

        return [
            'id'                   => $row->id,
            'account_id'           => $row->plaid_account_id,
            'item_id'              => $row->plaid_item_id,
            'date'                 => substr((string) $row->date, 0, 10),
            'type'                 => $row->type,
            'subtype'              => $row->subtype,
            'security'             => $security === null ? null : (new SecurityResource($security))->resolve($request),
            'description'          => $row->name,
            'quantity'             => $row->quantity,
            'price'                => $row->price,
            'amount'               => $row->amount,
            'fees'                 => $row->fees,
            'currency_code'        => $row->currency_code,
            'currency_is_official' => (bool) $row->currency_is_official,
        ];
    }
}
