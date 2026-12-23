<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's memo that an on-demand action is unavailable for a link
 * (spec 142). Never bridged, never soft-deleted (see PlaidBankFetch).
 */
class PlaidActionMemo extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_action_memos';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'action',
        'kind',
        'message',
        'answered_at',
        'retry_at',
        'last_error_code',
    ];

    protected $casts = [
        'answered_at' => 'datetime',
        'retry_at'    => 'datetime',
    ];

    protected function textBounds(): array
    {
        return ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64];
    }
}
