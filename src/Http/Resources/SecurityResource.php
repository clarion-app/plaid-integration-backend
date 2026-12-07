<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidSecurity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A security as the investment answers serve it: an allow-list. Never the Plaid security
 * id, the owner, the description time or the soft-delete time.
 *
 * @mixin PlaidSecurity
 */
class SecurityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var PlaidSecurity $security */
        $security = $this->resource;

        return [
            'id'                   => $security->id,
            'name'                 => $security->name,
            'ticker_symbol'        => $security->ticker_symbol,
            'type'                 => $security->type,
            'currency_code'        => $security->currency_code,
            'currency_is_official' => (bool) $security->currency_is_official,
        ];
    }
}
