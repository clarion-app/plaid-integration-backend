<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A link's Plaid access token (data-model.md).
 *
 * NOT bridged: it stays on the node that obtained it (constitution §III
 * v1.5.0). Encrypted at rest, $hidden, and redacted from debug output. The
 * row is force-deleted once the revoke is done (FR-025).
 */
class PlaidItemSecret extends Model
{
    use HasOrderedUuids, SoftDeletes;

    protected $table = 'plaid_item_secrets';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'access_token',
    ];

    protected $hidden = [
        'access_token',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(PlaidItem::class, 'plaid_item_id');
    }

    /** Redact the access token from var_dump()/print_r()/dd(). */
    public function __debugInfo(): array
    {
        return [
            'id'            => $this->getAttributeFromArray('id'),
            'plaid_item_id' => $this->getAttributeFromArray('plaid_item_id'),
            'user_id'       => $this->getAttributeFromArray('user_id'),
            'access_token'  => '[redacted]',
        ];
    }
}
