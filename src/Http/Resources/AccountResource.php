<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Account resource (contracts/api.md §GET /items). Money is a decimal
 * string, never a JSON number.
 *
 * @mixin PlaidAccount
 */
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var PlaidAccount $account */
        $account = $this->resource;

        return [
            'id'                 => $account->id,
            'name'               => $account->name,
            'official_name'      => $account->official_name,
            'mask'               => $account->mask,
            'type'               => $account->type,
            'subtype'            => $account->subtype,
            'currency_code'      => $account->currency_code,
            'current_balance'    => $account->current_balance,
            'available_balance'  => $account->available_balance,
            'balance_updated_at' => ItemResource::iso($account->balance_updated_at),
            'closed'             => $account->closed_at !== null,
            'disconnected'       => $account->item?->disconnected_at !== null,
        ];
    }
}
