<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's statements-check state for one link, including the link-level
 * download bookkeeping. Never bridged. No soft deletes: a soft-deleted row
 * would keep its unique key and block every later claim, so rows are never
 * deleted.
 */
class PlaidStatementCheck extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_statement_checks';

    protected $fillable = [
        'plaid_item_id',
        'state',
        'attempt_id',
        'requested_at',
        'progress_at',
        'completed_at',
        'first_listed_at',
        'outcome',
        'message',
        'recent_requests',
        'refreshed_at',
        'refresh_outcome',
        'refresh_unavailable_until',
        'download_attempt_id',
        'download_statement_id',
        'download_started_at',
        'download_queued_at',
        'storage_full_at',
    ];

    protected $hidden = ['attempt_id', 'download_attempt_id'];

    protected $attributes = [
        'state' => 'idle',
    ];

    protected $casts = [
        'requested_at'              => 'datetime',
        'progress_at'               => 'datetime',
        'completed_at'              => 'datetime',
        'first_listed_at'           => 'datetime',
        'refreshed_at'              => 'datetime',
        'refresh_unavailable_until' => 'datetime',
        'download_started_at'       => 'datetime',
        'download_queued_at'        => 'datetime',
        'storage_full_at'           => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'state'           => 16,
            'outcome'         => 16,
            'message'         => 255,
            'recent_requests' => 255,
            'refresh_outcome' => 16,
        ];
    }
}
