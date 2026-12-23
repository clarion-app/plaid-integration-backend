<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's investments-check state for one link. Never bridged. No soft
 * deletes: a soft-deleted row would keep its unique key and block every later
 * claim, so rows are never deleted. Only InvestmentStatus::view() reads it
 * for the API.
 */
class PlaidInvestmentCheck extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_investment_checks';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'state',
        'attempt_id',
        'requested_at',
        'progress_at',
        'recent_requests',
        'completed_at',
        'outcome',
        'holdings_outcome',
        'transactions_outcome',
        'failed_part',
        'message',
        'last_error_code',
        'complete_through',
        'window_start',
        'window_end',
        'window_full',
        'next_offset',
        'window_total',
        'seen_count',
        'incomplete_reads',
        'gap_noted_at',
        'first_complete_at',
        'last_full_read_at',
        'history_settled_at',
    ];

    protected $hidden = ['attempt_id', 'last_error_code'];

    protected $attributes = [
        'state'            => 'idle',
        'recent_requests'  => '',
        'window_full'      => false,
        'next_offset'      => 0,
        'seen_count'       => 0,
        'incomplete_reads' => 0,
    ];

    protected $casts = [
        'requested_at'       => 'datetime',
        'progress_at'        => 'datetime',
        'completed_at'       => 'datetime',
        'complete_through'   => 'date:Y-m-d',
        'window_start'       => 'date:Y-m-d',
        'window_end'         => 'date:Y-m-d',
        'gap_noted_at'       => 'datetime',
        'first_complete_at'  => 'datetime',
        'last_full_read_at'  => 'datetime',
        'history_settled_at' => 'datetime',
        'window_full'        => 'boolean',
        'next_offset'        => 'integer',
        'window_total'       => 'integer',
        'seen_count'         => 'integer',
        'incomplete_reads'   => 'integer',
    ];

    protected function textBounds(): array
    {
        return [
            'state'                => 16,
            'outcome'              => 24,
            'holdings_outcome'     => 16,
            'transactions_outcome' => 16,
            'failed_part'          => 16,
            'message'              => 255,
            'last_error_code'      => 64,
        ];
    }
}
