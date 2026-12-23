<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One user's Plaid keys (data-model.md, research R1).
 *
 * NOT bridged: per-user access material must not leave the node
 * (constitution §III v1.5.0, FR-028). The client id and secret are encrypted
 * at rest, $hidden from toArray()/toJson(), and redacted from debug output.
 * API responses go through toPublicArray(), an allow-list.
 */
class PlaidCredential extends Model
{
    use HasOrderedUuids, SoftDeletes;

    public const ENVIRONMENTS = ['sandbox', 'production'];

    protected $table = 'plaid_credentials';

    protected $fillable = [
        'user_id',
        'environment',
        'client_id',
        'secret',
        'key_fingerprint',
        'redirect_uri',
        'secret_updated_at',
    ];

    protected $hidden = [
        'client_id',
        'secret',
    ];

    protected $casts = [
        'client_id'         => 'encrypted',
        'secret'            => 'encrypted',
        'secret_updated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function items()
    {
        return $this->hasMany(PlaidItem::class, 'user_id', 'user_id');
    }

    /**
     * The secret-free shape the API returns (contracts/api.md §GET
     * /credentials). An allow-list: a future column is excluded by default.
     */
    public function toPublicArray(): array
    {
        $clientId = (string) $this->client_id;

        return [
            'configured'        => true,
            'environment'       => $this->environment,
            'client_id_last4'   => $clientId === '' ? null : mb_substr($clientId, -4),
            'has_secret'        => $this->secret !== null && $this->secret !== '',
            'secret_updated_at' => $this->secret_updated_at?->toIso8601ZuluString(),
            'redirect_uri'      => $this->redirect_uri,
        ];
    }

    /** Redact the keys from var_dump()/print_r()/dd(). */
    public function __debugInfo(): array
    {
        return [
            'id'                => $this->getAttributeFromArray('id'),
            'user_id'           => $this->getAttributeFromArray('user_id'),
            'environment'       => $this->getAttributeFromArray('environment'),
            'key_fingerprint'   => $this->getAttributeFromArray('key_fingerprint'),
            'redirect_uri'      => $this->getAttributeFromArray('redirect_uri'),
            'client_id'         => '[redacted]',
            'secret'            => '[redacted]',
        ];
    }
}
