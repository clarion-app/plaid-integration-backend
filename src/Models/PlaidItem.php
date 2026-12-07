<?php

namespace ClarionApp\PlaidIntegration\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An institution link (data-model.md). Bridged (FR-032): it holds the link's
 * descriptive record only. The access token is in PlaidItemSecret and the
 * live state in PlaidItemSyncState, neither of which is bridged.
 */
class PlaidItem extends Model
{
    use EloquentMultiChainBridge, CutsPlaidText;

    protected $table = 'plaid_items';

    protected $stream = 'plaid_items';

    protected $fillable = [
        'user_id',
        'plaid_item_id',
        'institution_id',
        'institution_name',
        'key_fingerprint',
        'disconnected_at',
        'consent_expires_at',
        'bank_last_success_at',
        'bank_last_failure_at',
        'health_checked_at',
        'health_problem',
        'repaired_at',
        'recurring_received_at',
        'consented_products',
        'consented_products_at',
        'country_codes',
    ];

    protected $casts = [
        'disconnected_at'      => 'datetime',
        'consent_expires_at'   => 'datetime',
        'bank_last_success_at' => 'datetime',
        'bank_last_failure_at' => 'datetime',
        'health_checked_at'    => 'datetime',
        'repaired_at'          => 'datetime',
        'recurring_received_at' => 'datetime',
        'consented_products_at' => 'datetime',
    ];

    protected function textBounds(): array
    {
        return [
            'plaid_item_id'    => 64,
            'institution_id'   => 64,
            'institution_name' => 255,
            'health_problem'   => 255,
            'consented_products' => 255,
            'country_codes'    => 64,
        ];
    }

    /**
     * The products Plaid has been seen to hold for this link: a sorted list
     * of tokens. A link that has never been asked reads 'transactions'.
     *
     * @return list<string>
     */
    public function consentedProducts(): array
    {
        $raw = $this->getAttribute('consented_products');
        if (!is_string($raw) || $raw === '') {
            $raw = 'transactions';
        }

        $tokens = array_values(array_unique(array_filter(explode(',', $raw), fn (string $t) => $t !== '')));
        sort($tokens);

        return $tokens;
    }

    /** Whole-token match: 'liabilities_extra' never counts as 'liabilities'. */
    public function hasConsented(string $product): bool
    {
        return in_array($product, $this->consentedProducts(), true);
    }

    /**
     * The owner's institution details for this link: the loaded `institution`
     * relation when set, otherwise the row for this user and institution id.
     * Always scoped to the owner; null when the link has no institution id.
     */
    public function institutionRecord(): ?PlaidInstitution
    {
        if ($this->relationLoaded('institution')) {
            return $this->getRelation('institution');
        }

        if ($this->institution_id === null) {
            return null;
        }

        return PlaidInstitution::query()
            ->where('user_id', $this->user_id)
            ->where('institution_id', $this->institution_id)
            ->first();
    }

    /**
     * The owner's logo for this link's institution: the loaded `institutionLogo`
     * relation when set (a list preloads them in one query), otherwise the
     * non-deleted, non-empty row for this user and institution id.
     */
    public function institutionLogo(): ?PlaidInstitutionLogo
    {
        if ($this->relationLoaded('institutionLogo')) {
            return $this->getRelation('institutionLogo');
        }

        if ($this->institution_id === null) {
            return null;
        }

        return PlaidInstitutionLogo::query()
            ->where('user_id', $this->user_id)
            ->where('institution_id', $this->institution_id)
            ->where('byte_size', '>', 0)
            ->first();
    }

    public function secret(): HasOne
    {
        return $this->hasOne(PlaidItemSecret::class, 'plaid_item_id');
    }

    public function syncState(): HasOne
    {
        return $this->hasOne(PlaidItemSyncState::class, 'plaid_item_id');
    }

    public function bankFetch(): HasOne
    {
        return $this->hasOne(PlaidBankFetch::class, 'plaid_item_id');
    }

    public function actionMemos(): HasMany
    {
        return $this->hasMany(PlaidActionMemo::class, 'plaid_item_id');
    }

    /** Read-path only: load on instances that are never saved (a loaded relation reaches the published array). */
    public function recurringStreams(): HasMany
    {
        return $this->hasMany(PlaidRecurringStream::class, 'plaid_item_id');
    }

    public function recurringCheck(): HasOne
    {
        return $this->hasOne(PlaidRecurringCheck::class, 'plaid_item_id');
    }

    /** Read-path only: load on instances that are never saved. Not named `liabilities`, which is the resource's status field. */
    public function liabilityRows(): HasMany
    {
        return $this->hasMany(PlaidLiability::class, 'plaid_item_id');
    }

    public function liabilityCheck(): HasOne
    {
        return $this->hasOne(PlaidLiabilityCheck::class, 'plaid_item_id');
    }

    public function investmentCheck(): HasOne
    {
        return $this->hasOne(PlaidInvestmentCheck::class, 'plaid_item_id');
    }

    /** Read-path only: load on instances that are never saved. Not named `investments`, which is the resource's status field. */
    public function investmentAccountRows(): HasMany
    {
        return $this->hasMany(PlaidInvestmentAccount::class, 'plaid_item_id');
    }

    /** Read-path only: load on instances that are never saved. */
    public function investmentReceipts(): HasMany
    {
        return $this->hasMany(PlaidInvestmentReceipt::class, 'plaid_item_id');
    }

    public function statementCheck(): HasOne
    {
        return $this->hasOne(PlaidStatementCheck::class, 'plaid_item_id');
    }

    /** Read-path only: load on instances that are never saved. Not named `statementRows`, which would hide that it is the statements themselves. */
    public function statements(): HasMany
    {
        return $this->hasMany(PlaidStatement::class, 'plaid_item_id');
    }

    public function consentSteps(): HasMany
    {
        return $this->hasMany(PlaidConsentStep::class, 'plaid_item_id');
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(PlaidAccount::class, 'plaid_item_id');
    }

    public function transactions(): HasManyThrough
    {
        return $this->hasManyThrough(
            PlaidTransaction::class,
            PlaidAccount::class,
            'plaid_item_id',     // plaid_accounts.plaid_item_id → plaid_items.id
            'plaid_account_id',  // plaid_transactions.plaid_account_id → plaid_accounts.id
        );
    }

    /**
     * Whether the link's accounts and transactions are reported as
     * disconnected (contracts/api.md: Account `disconnected`, transaction
     * `account_disconnected`; FR-026): the link was removed with its data
     * kept (disconnected_at), or Plaid disconnected it
     * (INVALID_ACCESS_TOKEN / ITEM_NOT_FOUND), so it is never updated again.
     * Reads the syncState relation; eager-load it for lists.
     */
    public function isDisconnected(): bool
    {
        return $this->disconnected_at !== null
            || $this->syncState?->status === PlaidItemSyncState::STATUS_DISCONNECTED;
    }
}
