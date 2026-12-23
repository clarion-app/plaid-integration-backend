<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What the owner sees about an institution: name, website, whether it signs
 * in through OAuth and its reported health. Bridged. One row per user and
 * institution; its id is DeterministicId::institution(user_id, institution_id),
 * so two nodes writing the same institution produce the same row.
 */
class PlaidInstitution extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    protected $table = 'plaid_institutions';

    protected $stream = 'plaid_institutions';

    protected $fillable = [
        'id',
        'user_id',
        'institution_id',
        'name',
        'website',
        'oauth',
        'health',
        'health_checked_at',
        'supports_liabilities',
        'supports_investments',
        'supports_statements',
    ];

    protected $casts = [
        'oauth'             => 'boolean',
        'supports_liabilities' => 'boolean',
        'supports_investments' => 'boolean',
        'supports_statements'  => 'boolean',
        'health_checked_at' => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'institution_id' => 64,
            'name'           => 255,
            'website'        => 512,
            'health'         => 16,
        ];
    }
}
