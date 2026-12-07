<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One account as the Statements list serves it, with its statements already
 * shaped by StatementResource. The account row may be missing (a peer that
 * has not received it yet): its fields are then null, never a crash.
 *
 * The resource wraps an array with the keys `id`, `item_id`, `account`
 * (a PlaidAccount or null) and `statements` (the shaped list).
 */
class StatementAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var array{id: string, item_id: ?string, account: ?PlaidAccount, statements: list<array>} $view */
        $view = $this->resource;
        $account = $view['account'];

        return [
            'account_id' => $view['id'],
            'item_id'    => $view['item_id'],
            'name'       => $account?->name,
            'mask'       => $account?->mask,
            'type'       => $account?->type,
            'subtype'    => $account?->subtype,
            'statements' => $view['statements'],
        ];
    }
}
