<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Sync\BankFetchState;
use ClarionApp\PlaidIntegration\Sync\ConnectionHealth;
use ClarionApp\PlaidIntegration\Plaid\ConsentProducts;
use ClarionApp\PlaidIntegration\Sync\InvestmentAccounts;
use ClarionApp\PlaidIntegration\Sync\InvestmentStatus;
use ClarionApp\PlaidIntegration\Sync\LiabilityAccounts;
use ClarionApp\PlaidIntegration\Sync\LiabilityStatus;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\StatementAccounts;
use ClarionApp\PlaidIntegration\Sync\StatementStatus;
use ClarionApp\PlaidIntegration\Sync\SyncStamps;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * The Item resource (contracts/api.md §GET /items). An allow-list: no
 * cursor, token, secret or raw Plaid error text. The broadcast payload is
 * this resource without accounts (withoutAccounts()).
 *
 * @mixin PlaidItem
 */
class ItemResource extends JsonResource
{
    public const HISTORY_COMPLETE = 'HISTORICAL_UPDATE_COMPLETE';

    private const FINGERPRINT_RELATION = 'keyFingerprint';

    private const KEYS_REFUSAL_RELATION = 'keysRefusal';

    private const STATEMENTS_STORED_RELATION = 'statementsLastStored';

    private bool $withAccounts = true;

    public function withoutAccounts(): static
    {
        $this->withAccounts = false;

        return $this;
    }

    public function toArray(Request $request): array
    {
        /** @var PlaidItem $item */
        $item = $this->resource;
        /** @var PlaidItemSyncState|null $state */
        $state = $item->syncState;

        $status = $state?->status ?? PlaidItemSyncState::STATUS_SYNCING_HISTORY;
        // disconnected: the catalogue sentence of a Plaid disconnect (FR-022);
        // a finished removal clears it, so a removed link shows none (D6).
        $showsMessage = in_array($status, [PlaidItemSyncState::STATUS_FAILED, PlaidItemSyncState::STATUS_NEEDS_ATTENTION, PlaidItemSyncState::STATUS_DISCONNECTED], true);
        $attentionReason = $status === PlaidItemSyncState::STATUS_NEEDS_ATTENTION ? $state?->attention_reason : null;
        $message = $showsMessage ? $state?->last_error_message : null;

        // The keys_changed overlay (R1, data-model.md): computed here, never
        // stored. A link being removed or already disconnected keeps its own
        // status: removal works without matching keys.
        $keysChanged = self::keysChanged($item);
        $overlaid = !in_array($status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true)
            && $keysChanged;
        if ($overlaid) {
            $status = PlaidItemSyncState::STATUS_NEEDS_ATTENTION;
            $attentionReason = LinkAvailability::REASON_KEYS_CHANGED;
            $message = LinkAvailability::KEYS_CHANGED_MESSAGE;
        }

        // Connection health: computed on read from stored facts and this
        // node's clock, never stored. Consent is information only under the
        // keys_changed overlay and for a stored needs_attention link.
        $ending = in_array($state?->status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true);
        $now = Carbon::now();
        $consentState = ConnectionHealth::consentState($item, $now);
        $renewable = in_array($state?->status, [
            PlaidItemSyncState::STATUS_SYNCING_HISTORY,
            PlaidItemSyncState::STATUS_ACTIVE,
            PlaidItemSyncState::STATUS_FAILED,
        ], true) && !$overlaid;

        if ($renewable && $consentState === ConnectionHealth::CONSENT_EXPIRED) {
            $status = PlaidItemSyncState::STATUS_NEEDS_ATTENTION;
            $attentionReason = ErrorCatalog::REASON_CONSENT_EXPIRED;
            $message = ErrorCatalog::CONSENT_EXPIRED_MESSAGE;
        }

        $institution = $item->institutionRecord();
        if ($message !== null
            && $state?->status === PlaidItemSyncState::STATUS_FAILED
            && !$overlaid
            && ConnectionHealth::outageApplies($item, $institution, $now)
        ) {
            $message = ErrorCatalog::outageMessage($institution->name ?? $item->institution_name, $message);
        }

        $data = [
            'id'                       => $item->id,
            'institution_name'         => $item->institution_name,
            'status'                   => $status,
            'syncing'                  => $state !== null && SyncStamps::isSyncing($state),
            'attention_reason'         => $attentionReason,
            'message'                  => $message,
            'no_transactions_reported' => $state?->update_status === self::HISTORY_COMPLETE && !$item->transactions()->exists(),
            'revoke_unconfirmed'       => (bool) ($state?->revoke_unconfirmed ?? false),
            'last_success_at'          => self::iso($state?->last_success_at),
            'last_attempt_at'          => self::iso($state?->last_attempt_at),
            'connection_health'        => [
                'consent_expires_at' => self::iso($item->consent_expires_at),
                'consent_state'      => $consentState,
                'consent_warning'    => $renewable && $consentState === ConnectionHealth::CONSENT_EXPIRING_SOON,
                'bank_last_success_at' => self::iso($item->bank_last_success_at),
                'bank_last_failure_at' => self::iso($item->bank_last_failure_at),
                'bank_latest_failed' => $ending ? null : ConnectionHealth::bankLatestFailed($item),
                'stale'              => $ending ? null : ConnectionHealth::isStale($item, $now),
                'checked_at'         => self::iso($item->health_checked_at),
                'problem'            => $ending ? null : $item->health_problem,
            ],
            'institution'              => $institution === null ? null : [
                'name'              => $institution->name,
                'website'           => $institution->website,
                'oauth'             => $institution->oauth === null ? null : (bool) $institution->oauth,
                'health'            => $institution->health,
                'health_checked_at' => self::iso($institution->health_checked_at),
                'problem_reported'  => $this->problemReported($institution, $now),
                'logo_id'           => $item->institutionLogo()?->served_id,
            ],
            'bank_fetch'               => BankFetchState::view(
                $item->bankFetch,
                $state,
                $item,
                $item->actionMemos->firstWhere('action', BankFetchState::ACTION),
                self::hasSecret($item),
                $keysChanged,
                $now,
            ),
            'consented_products'       => $item->consentedProducts(),
            'consented_products_at'    => self::iso($item->consented_products_at),
        ];

        $accounts = $item->relationLoaded('accounts') ? $item->accounts : $item->accounts()->get();
        $data['liabilities'] = $this->liabilityStatus($item, $state, $accounts, $institution, $keysChanged, $now);
        $data['investments'] = self::investmentView($item, $accounts, $now);
        $data['statements'] = self::statementView($item, $accounts, $now);

        if ($this->withAccounts) {
            // One read of the link's liability rows serves every account row.
            $byAccount = $item->relationLoaded('liabilityRows') ? $item->liabilityRows->keyBy('plaid_account_id') : null;
            $accounts->each(function ($account) use ($item, $byAccount) {
                $account->setRelation('item', $item);
                if ($byAccount !== null) {
                    $account->setRelation('liability', $byAccount->get($account->id));
                }
            });

            $data['accounts'] = AccountResource::collection($accounts->sortBy('name')->values())->resolve($request);
        }

        return $data;
    }

    /**
     * The link's liability status. Every row it needs is read from a loaded
     * relation when a list loaded it, otherwise by a query that loads no
     * relation on the (possibly saved) model.
     */
    private function liabilityStatus(PlaidItem $item, ?PlaidItemSyncState $state, iterable $accounts, ?PlaidInstitution $institution, bool $keysChanged, Carbon $now): array
    {
        $check = $item->relationLoaded('liabilityCheck') ? $item->liabilityCheck : $item->liabilityCheck()->first();
        $memos = $item->relationLoaded('actionMemos') ? $item->actionMemos : $item->actionMemos()->get();
        $steps = $item->relationLoaded('consentSteps') ? $item->consentSteps : $item->consentSteps()->get();
        $rows = $item->relationLoaded('liabilityRows') ? $item->liabilityRows : $item->liabilityRows()->get();

        $step = $steps->where('product', 'liabilities')->first();
        $received = $rows->map(fn ($row) => $row->received_at)->filter()->sortByDesc(fn ($at) => $at->getTimestamp())->first();

        return LiabilityStatus::view(
            $item,
            $state,
            $check,
            $memos->firstWhere('action', OnDemandCatalog::ACTION_LIABILITIES),
            $step,
            self::hasSecret($item),
            $keysChanged,
            LiabilityAccounts::hasAny($accounts),
            self::keysRefusal($item),
            $institution,
            $received,
            $now,
        );
    }

    /**
     * The link's investments status block, the one call the Item and the
     * Investments list both make. Every row it needs comes from a loaded
     * relation when a list loaded it, otherwise from a query that loads no
     * relation on the (possibly saved) model. The times are the newest of
     * the link's receipt rows.
     *
     * @param iterable<\ClarionApp\PlaidIntegration\Models\PlaidAccount>|null $accounts
     *
     * @return array<string, mixed>
     */
    public static function investmentView(PlaidItem $item, ?iterable $accounts = null, ?Carbon $now = null): array
    {
        $state = $item->relationLoaded('syncState') ? $item->syncState : $item->syncState()->first();
        $accounts ??= $item->relationLoaded('accounts') ? $item->accounts : $item->accounts()->get();
        $check = $item->relationLoaded('investmentCheck') ? $item->investmentCheck : $item->investmentCheck()->first();
        $memos = $item->relationLoaded('actionMemos') ? $item->actionMemos : $item->actionMemos()->get();
        $steps = $item->relationLoaded('consentSteps') ? $item->consentSteps : $item->consentSteps()->get();
        $receipts = $item->relationLoaded('investmentReceipts') ? $item->investmentReceipts : $item->investmentReceipts()->get();

        $newest = fn (string $column) => $receipts->map(fn ($row) => $row->{$column})->filter()->sortByDesc(fn ($at) => $at->getTimestamp())->first();

        return InvestmentStatus::view(
            $item,
            $state,
            $check,
            $memos->firstWhere('action', OnDemandCatalog::ACTION_INVESTMENTS),
            $steps->where('product', 'investments')->first(),
            self::hasSecret($item),
            self::keysChanged($item),
            InvestmentAccounts::hasAny($accounts),
            self::keysRefusal($item, 'investments'),
            $item->institutionRecord(),
            $newest('holdings_received_at'),
            $newest('transactions_received_at'),
            $now ?? Carbon::now(),
        );
    }

    /**
     * The link's statements status block, the one call the Item and the
     * Statements list both make. Every row it needs comes from a loaded
     * relation when a list loaded it, otherwise from a query that loads no
     * relation on the (possibly saved) model. `last_stored_at` is read once
     * per list (shareStatementsStored()), never per link.
     *
     * @param iterable<\ClarionApp\PlaidIntegration\Models\PlaidAccount>|null $accounts
     *
     * @return array<string, mixed>
     */
    public static function statementView(PlaidItem $item, ?iterable $accounts = null, ?Carbon $now = null): array
    {
        $state = $item->relationLoaded('syncState') ? $item->syncState : $item->syncState()->first();
        $accounts ??= $item->relationLoaded('accounts') ? $item->accounts : $item->accounts()->get();
        $check = $item->relationLoaded('statementCheck') ? $item->statementCheck : $item->statementCheck()->first();
        $memos = $item->relationLoaded('actionMemos') ? $item->actionMemos : $item->actionMemos()->get();
        $steps = $item->relationLoaded('consentSteps') ? $item->consentSteps : $item->consentSteps()->get();

        if ($item->relationLoaded(self::STATEMENTS_STORED_RELATION)) {
            $lastStored = $item->getRelation(self::STATEMENTS_STORED_RELATION);
        } else {
            $newest = PlaidStatement::where('plaid_item_id', (string) $item->id)->max('stored_at');
            $lastStored = $newest === null ? null : Carbon::parse($newest);
        }

        return StatementStatus::view(
            $item,
            $state,
            $check,
            $memos->firstWhere('action', OnDemandCatalog::ACTION_STATEMENTS),
            $steps->where('product', 'statements')->first(),
            self::hasSecret($item),
            self::keysChanged($item),
            StatementAccounts::hasAny($accounts),
            StatementAccounts::hasAnyOpen($accounts),
            self::keysRefusal($item, 'statements'),
            $item->institutionRecord(),
            $lastStored,
            $now ?? Carbon::now(),
        );
    }

    /**
     * Set, on every item of a list, the newest time a statement document of
     * the link was stored: one grouped query for the whole owner.
     *
     * @param iterable<PlaidItem> $items
     */
    public static function shareStatementsStored(iterable $items, string $userId): void
    {
        $newest = PlaidStatement::where('user_id', $userId)
            ->whereNotNull('stored_at')
            ->groupBy('plaid_item_id')
            ->selectRaw('plaid_item_id, MAX(stored_at) as newest')
            ->pluck('newest', 'plaid_item_id');

        foreach ($items as $item) {
            $value = $newest->get((string) $item->id);
            $item->setRelation(self::STATEMENTS_STORED_RELATION, $value === null ? null : Carbon::parse($value));
        }
    }

    /** The owner's live-or-not refusal of `liabilities` under the current keys: a list reads it once. */
    private static function keysRefusal(PlaidItem $item, string $product = 'liabilities'): ?PlaidProductRefusal
    {
        if ($item->relationLoaded(self::KEYS_REFUSAL_RELATION)) {
            return $item->getRelation(self::KEYS_REFUSAL_RELATION)[$product] ?? null;
        }

        return self::readKeysRefusals((string) $item->user_id, LinkAvailability::fingerprintOf(PlaidCredential::where('user_id', (string) $item->user_id)->first()))[$product] ?? null;
    }

    /**
     * The owner's refusal row of every consentable product under these keys,
     * in one query, by product.
     *
     * @return array<string, PlaidProductRefusal>
     */
    private static function readKeysRefusals(string $userId, ?string $fingerprint): array
    {
        if ($fingerprint === null) {
            return [];
        }

        return PlaidProductRefusal::where('user_id', $userId)
            ->where('key_fingerprint', $fingerprint)
            ->whereIn('product', ConsentProducts::CONSENTABLE)
            ->get()
            ->keyBy('product')
            ->all();
    }

    /** Set the owner's keys refusals (one per consentable product) on every item of a list, read once. */
    public static function shareKeysRefusal(iterable $items, string $userId, ?string $fingerprint): void
    {
        $refusals = self::readKeysRefusals($userId, $fingerprint);
        foreach ($items as $item) {
            $item->setRelation(self::KEYS_REFUSAL_RELATION, $refusals);
        }
    }

    /**
     * Whether the owner's keys no longer match the ones this link was made
     * with. A list sets the owner's fingerprint once as the `keyFingerprint`
     * relation (so no per-item query); a single link reads it itself.
     */
    public static function keysChanged(PlaidItem $item): bool
    {
        if ($item->relationLoaded(self::FINGERPRINT_RELATION)) {
            return LinkAvailability::keysChangedAgainst($item, $item->getRelation(self::FINGERPRINT_RELATION)['fingerprint']);
        }

        return LinkAvailability::keysChanged($item);
    }

    /** Whether this node holds the link's token: `withExists('secret')` on a list, a query otherwise. */
    public static function hasSecret(PlaidItem $item): bool
    {
        $loaded = $item->getAttribute('secret_exists');

        return $loaded !== null ? (bool) $loaded : $item->secret()->exists();
    }

    /** Set the owner's current key fingerprint on every item of a list, read once. */
    public static function shareKeyFingerprint(iterable $items, ?string $fingerprint): void
    {
        foreach ($items as $item) {
            $item->setRelation(self::FINGERPRINT_RELATION, ['fingerprint' => $fingerprint]);
        }
    }

    private function problemReported(PlaidInstitution $institution, Carbon $now): bool
    {
        if (!in_array($institution->health, ['degraded', 'down'], true) || $institution->health_checked_at === null) {
            return false;
        }

        $fresh = (int) config('plaid-integration.institution_health_fresh_hours', 26);

        return $institution->health_checked_at->greaterThanOrEqualTo($now->copy()->subHours($fresh));
    }

    public static function iso(?DateTimeInterface $at): ?string
    {
        return $at === null ? null : \Illuminate\Support\Carbon::instance($at)->toIso8601ZuluString();
    }
}
