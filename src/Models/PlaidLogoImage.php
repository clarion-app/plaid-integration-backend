<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored merchant picture, deduplicated by content. Unbridged and never
 * soft-deleted; its id is the served logo id (data-model §2).
 */
class PlaidLogoImage extends Model
{
    use CutsPlaidText, HasOrderedUuids;

    protected $table = 'plaid_logo_images';

    protected $fillable = [
        'id',
        'content_sha256',
        'format',
        'width',
        'height',
        'byte_size',
        'data',
    ];

    protected $hidden = ['data'];

    protected $casts = [
        'width'     => 'integer',
        'height'    => 'integer',
        'byte_size' => 'integer',
    ];

    protected function textBounds(): array
    {
        return [
            'content_sha256' => 64,
            'format'         => 8,
        ];
    }
}
