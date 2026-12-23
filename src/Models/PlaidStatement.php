<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One statement Plaid lists for an account: its period, the date it was
 * posted and whether this owner's document has been stored. Bridged. Its id is
 * DeterministicId::statement(user_id, plaid_statement_id), assigned by the
 * writer. The Plaid statement id is validated before it gets here, never cut.
 * No $with, no $appends and no array cast, so a saved instance never carries a
 * relation to the bridge.
 */
class PlaidStatement extends Model
{
    use EloquentMultiChainBridge, HasOrderedUuids, SoftDeletes;

    public const DOCUMENT_STATES = ['waiting', 'stored', 'refused_too_large', 'refused_not_pdf'];

    protected $table = 'plaid_statements';

    protected $stream = 'plaid_statements';

    protected $fillable = [
        'id',
        'user_id',
        'plaid_item_id',
        'plaid_account_id',
        'plaid_statement_id',
        'period_year',
        'period_month',
        'posted_on',
        'document_state',
        'document_bytes',
        'stored_at',
    ];

    protected $hidden = [];

    protected $attributes = [
        'document_state' => 'waiting',
    ];

    protected $casts = [
        'period_year'    => 'integer',
        'period_month'   => 'integer',
        'document_bytes' => 'integer',
        'stored_at'      => 'datetime',
    ];
}
