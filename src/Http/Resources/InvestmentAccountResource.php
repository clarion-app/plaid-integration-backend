<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentReceipt;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidSecurity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One investment account as the Investments list serves it: an allow-list over the rows the
 * controller read together. Any of the account, the link, the holdings row,
 * the receipt row or a security may be missing (a peer, a closed account): a
 * missing one gives null fields, never a crash. No total is ever computed.
 *
 * The resource wraps an array with the keys `id`, `item_id`, `account`,
 * `item`, `holdings` (the stored set's row), `receipt` and `securities`
 * (a collection keyed by security id).
 */
class InvestmentAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var array{id: string, item_id: ?string, account: ?PlaidAccount, item: ?PlaidItem, holdings: ?PlaidInvestmentAccount, receipt: ?PlaidInvestmentReceipt, securities: Collection<string, PlaidSecurity>} $view */
        $view = $this->resource;
        $account = $view['account'];
        $row = $view['holdings'];
        $receipt = $view['receipt'];
        $item = $view['item'];

        $holdings = [];
        if ($row !== null) {
            foreach ($row->holdingList() as $holding) {
                $security = $holding['security_id'] === null ? null : $view['securities']->get($holding['security_id']);
                $holdings[] = [
                    'security'             => $security === null ? null : (new SecurityResource($security))->resolve($request),
                    'quantity'             => $holding['quantity'],
                    'price'                => $holding['price'],
                    'price_as_of'          => $holding['price_as_of'],
                    'value'                => $holding['value'],
                    'cost_basis'           => $holding['cost_basis'],
                    'currency_code'        => $holding['currency_code'],
                    'currency_is_official' => $holding['currency_is_official'],
                ];
            }
        }

        return [
            'id'                       => $view['id'],
            'item_id'                  => $view['item_id'],
            'name'                     => $account?->name,
            'mask'                     => $account?->mask,
            'type'                     => $account?->type,
            'subtype'                  => $account?->subtype,
            'current_balance'          => $account?->current_balance,
            'available_balance'        => $account?->available_balance,
            'currency_code'            => $account?->currency_code,
            'currency_is_official'     => $account === null ? null : (bool) $account->currency_is_official,
            'holdings_received_at'     => ItemResource::iso($receipt?->holdings_received_at),
            'transactions_received_at' => ItemResource::iso($receipt?->transactions_received_at),
            'holdings_truncated'       => (bool) ($row?->holdings_truncated ?? false),
            'holdings'                 => $holdings,
            'link_removed'             => $item !== null && $item->disconnected_at !== null,
        ];
    }
}
