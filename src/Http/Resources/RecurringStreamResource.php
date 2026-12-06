<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One RecurringStream of contracts/api.md. Read paths only: the controller
 * sets the `account` and `item` relations (soft-deleted ones included) and
 * the `served_logo_id` attribute on instances that are never saved.
 *
 * Money is a decimal string, a magnitude: Plaid's sign is stripped and the
 * direction comes from the array Plaid reported the stream in, so nothing is
 * ever combined or sign-coded. Never served: the Plaid stream id, the
 * transaction ids, the user, the deleted mark.
 *
 * @mixin PlaidRecurringStream
 */
class RecurringStreamResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var PlaidRecurringStream $stream */
        $stream = $this->resource;
        $account = $stream->relationLoaded('account') ? $stream->getRelation('account') : null;
        $item = $stream->relationLoaded('item') ? $stream->getRelation('item') : null;
        $ended = $stream->isEnded();

        return [
            'id'                           => $stream->id,
            'item_id'                      => $stream->plaid_item_id,
            'account_id'                   => $stream->plaid_account_id,
            'account_name'                 => $account?->name,
            'account_mask'                 => $account?->mask,
            'institution_name'             => $item?->institution_name,
            'direction'                    => $stream->direction === 'inflow' ? 'in' : 'out',
            'description'                  => (string) $stream->description,
            'merchant_name'                => $stream->merchant_name,
            'frequency'                    => strtolower((string) $stream->frequency),
            'category_primary'             => $stream->category_primary,
            'category_detailed'            => $stream->category_detailed,
            'average_amount'               => self::magnitude($stream->average_amount),
            'average_currency'             => $stream->average_currency_code,
            'average_currency_is_official' => (bool) $stream->average_currency_is_official,
            'last_amount'                  => self::magnitude($stream->last_amount),
            'last_currency'                => $stream->last_currency_code,
            'last_currency_is_official'    => (bool) $stream->last_currency_is_official,
            'first_date'                   => $stream->first_date,
            'last_date'                    => $stream->last_date,
            'predicted_next_date'          => $ended ? null : $stream->predicted_next_date,
            'state'                        => $ended ? 'ended' : 'active',
            'ended_at'                     => ItemResource::iso($stream->ended_at),
            'end_reason'                   => $stream->end_reason,
            'plaid_status'                 => strtolower((string) $stream->plaid_status),
            'logo_id'                      => $stream->getAttribute('served_logo_id'),
            'link_removed'                 => $item !== null && ($item->disconnected_at !== null || $item->trashed()),
        ];
    }

    /** The stored decimal without its sign (null stays null). */
    private static function magnitude(mixed $amount): ?string
    {
        if ($amount === null) {
            return null;
        }

        return ltrim((string) $amount, '-');
    }
}
