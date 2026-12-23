<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * This node's health-check bookkeeping for one user's institution. Never
 * bridged. No soft deletes, for the same reason as PlaidItemHealthPoll.
 */
class PlaidInstitutionPoll extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_institution_polls';

    protected $fillable = [
        'user_id',
        'institution_id',
        'next_check_at',
        'last_attempt_at',
        'last_error_code',
        'consecutive_failures',
    ];

    protected $casts = [
        'next_check_at'        => 'datetime',
        'last_attempt_at'      => 'datetime',
        'consecutive_failures' => 'integer',
    ];

    protected function textBounds(): array
    {
        return [
            'institution_id'  => 64,
            'last_error_code' => 64,
        ];
    }
}
