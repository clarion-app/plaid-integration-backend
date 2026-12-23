<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An institution's logo, as base64 of the re-encoded picture. Bridged. One
 * row per user and institution; its id is
 * DeterministicId::institutionLogo(user_id, institution_id). `served_id` is
 * the random id given to the browser (data-model §3).
 */
class PlaidInstitutionLogo extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText, HasOrderedUuids, SoftDeletes;

    protected $table = 'plaid_institution_logos';

    protected $stream = 'plaid_institution_logos';

    protected $fillable = [
        'id',
        'user_id',
        'institution_id',
        'served_id',
        'content_sha256',
        'format',
        'width',
        'height',
        'byte_size',
        'data',
    ];

    protected $casts = [
        'width'     => 'integer',
        'height'    => 'integer',
        'byte_size' => 'integer',
    ];

    protected function textBounds(): array
    {
        return [
            'institution_id' => 64,
            'content_sha256' => 64,
            'format'         => 8,
        ];
    }
}
