<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\Concerns\HasOrderedUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A link's live state and sync bookkeeping (data-model.md, research R5).
 *
 * NOT bridged: it changes on every run (constitution §III). The cursor is
 * $hidden; no API response carries it.
 */
class PlaidItemSyncState extends Model
{
    use HasOrderedUuids, SoftDeletes, CutsPlaidText;

    public const STATUS_SYNCING_HISTORY = 'syncing_history';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_FAILED = 'failed';
    public const STATUS_NEEDS_ATTENTION = 'needs_attention';
    public const STATUS_REMOVING = 'removing';
    public const STATUS_DISCONNECTED = 'disconnected';

    protected $table = 'plaid_item_sync_states';

    protected $fillable = [
        'plaid_item_id',
        'user_id',
        'status',
        'attention_reason',
        'cursor',
        'update_status',
        'last_success_at',
        'last_attempt_at',
        'last_error_code',
        'last_error_message',
        'retry_count',
        'next_retry_at',
        'readiness_deadline',
        'sync_requested_at',
        'sync_started_at',
        'sync_heartbeat_at',
        'sync_finished_at',
        'removal_requested_at',
        'removal_keep_data',
        'revoke_unconfirmed',
        'detail_backfill',
        'detail_backfill_started_at',
        'transactions_changed_at',
        'transactions_change_seq',
    ];

    protected $attributes = [
        'retry_count'        => 0,
        'transactions_change_seq' => 0,
        'revoke_unconfirmed' => false,
        'detail_backfill'    => 'done',
    ];

    protected $hidden = [
        'cursor',
        'detail_backfill',
        'detail_backfill_started_at',
        'transactions_changed_at',
        'transactions_change_seq',
    ];

    protected $casts = [
        'retry_count'          => 'integer',
        'transactions_change_seq' => 'integer',
        'last_success_at'      => 'datetime',
        'last_attempt_at'      => 'datetime',
        'next_retry_at'        => 'datetime',
        'readiness_deadline'   => 'datetime',
        'sync_requested_at'    => 'datetime',
        'sync_started_at'      => 'datetime',
        'sync_heartbeat_at'    => 'datetime',
        'sync_finished_at'     => 'datetime',
        'removal_requested_at' => 'datetime',
        'removal_keep_data'    => 'boolean',
        'revoke_unconfirmed'   => 'boolean',
        'detail_backfill_started_at' => 'datetime',
        'transactions_changed_at'    => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'attention_reason'   => 48,
            'update_status'      => 48,
            'last_error_code'    => 64,
            'last_error_message' => 255,
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PlaidItem::class, 'plaid_item_id');
    }
}
