<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's download record for one statement document, keyed by the
 * statement's id. Never bridged, never soft-deleted. The file name and the
 * attempt id are hidden: neither leaves the node.
 */
class PlaidStatementDownload extends Model
{
    use CutsPlaidText;

    protected $table = 'plaid_statement_downloads';

    protected $primaryKey = 'statement_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'statement_id',
        'plaid_item_id',
        'attempt_id',
        'attempts',
        'first_attempt_at',
        'last_attempt_at',
        'next_attempt_at',
        'outcome',
        'message',
        'file_name',
        'file_bytes',
        'stored_at',
    ];

    protected $hidden = ['attempt_id', 'file_name'];

    protected $attributes = [
        'attempts' => 0,
    ];

    protected $casts = [
        'attempts'         => 'integer',
        'file_bytes'       => 'integer',
        'first_attempt_at' => 'datetime',
        'last_attempt_at'  => 'datetime',
        'next_attempt_at'  => 'datetime',
        'stored_at'        => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'outcome'   => 16,
            'message'   => 255,
            'file_name' => 41,
        ];
    }
}
