<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Carbon\CarbonInterface;
use ClarionApp\PlaidIntegration\Logos\InstitutionLogoWriter;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\HealthCheckCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stores what a health call learned. It writes health columns only: never a
 * status, a sync-state column, a secret, `disconnected_at`, the key
 * fingerprint, the institution name, accounts or transactions, and never a
 * poll row (the command owns those).
 *
 * Lock order is sync-state row, then item row, as in the removal and the
 * download, and the item is re-read under the lock, so a removal that
 * committed first is never overwritten and the published row carries its
 * `disconnected_at`. Broadcasts go out after commit, each wrapped by
 * ItemStatusBroadcast, so they cannot change a write's result.
 */
class HealthWriter
{
    /**
     * A successful /item/get asked for at $askedAt (default now). Saves every
     * time, because `health_checked_at` (set to $askedAt) moves, so every
     * successful check publishes the row and broadcasts once. An answer asked
     * for before the one already stored is older news and writes nothing.
     */
    public function item(PlaidItem $item, array $response, ?CarbonInterface $askedAt = null): bool
    {
        $askedAt ??= Carbon::now();

        $saved = $this->locked($item, function (PlaidItem $row) use ($response, $askedAt): bool {
            if (self::newerStored($row, $askedAt)) {
                return false;
            }

            $values = HealthValues::fromItemGet($response);

            foreach (['consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at'] as $column) {
                if (array_key_exists($column, $values)) {
                    $row->{$column} = $values[$column];
                }
            }
            if ($row->institution_id === null && isset($values['institution_id'])) {
                $row->institution_id = $values['institution_id'];
            }

            if ($row->consented_products_at === null || !$row->consented_products_at->greaterThan($askedAt)) {
                if (array_key_exists('consented_products', $values)) {
                    $row->consented_products = $values['consented_products'];
                }
                $row->consented_products_at = $askedAt;
            }

            $row->health_checked_at = $askedAt;
            $row->health_problem = null;
            $row->save();

            return true;
        });

        return $this->announce($saved);
    }

    /**
     * The consent step's confirmation: a successful /item/get asked for at
     * $askedAt, stored as the consented-products record and nothing else.
     * No health column is assigned (the expiry, the bank times, the check
     * time, the problem sentence, the repair stamp and the institution all
     * stay as they are), so a confirmation never changes what the health
     * checks show. An answer asked for before the stored record's time is
     * older news and writes nothing.
     */
    public function consentedProducts(PlaidItem $item, array $response, CarbonInterface $askedAt): bool
    {
        $saved = $this->locked($item, function (PlaidItem $row) use ($response, $askedAt): bool {
            if ($row->consented_products_at !== null && $row->consented_products_at->greaterThan($askedAt)) {
                return false;
            }

            $list = ConsentedProducts::parse($response);
            if ($list !== null) {
                $row->consented_products = $list;
            }
            $row->consented_products_at = $askedAt;
            $row->save();

            return true;
        });

        return $this->announce($saved);
    }

    /**
     * A failed /item/get asked for at $askedAt (default now): the catalogue
     * sentence, and nothing else. Saves only when the sentence changes, and
     * never over a success asked for later.
     */
    public function itemFailed(PlaidItem $item, PlaidError $error, ?CarbonInterface $askedAt = null): bool
    {
        $message = HealthCheckCatalog::message($error);
        $askedAt ??= Carbon::now();

        $saved = $this->locked($item, function (PlaidItem $row) use ($message, $askedAt): bool {
            if (self::newerStored($row, $askedAt) || $row->health_problem === $message) {
                return false;
            }
            $row->health_problem = $message;
            $row->save();

            return true;
        });

        return $this->announce($saved);
    }

    /**
     * A successful /institutions/get_by_id, once per owner and institution.
     * Always saves, then broadcasts each of the owner's pollable links to it.
     */
    public function institution(string $userId, string $institutionId, array $response): void
    {
        $values = HealthValues::fromInstitution($response);

        DB::transaction(function () use ($userId, $institutionId, $values) {
            $id = DeterministicId::institution($userId, $institutionId);
            $row = PlaidInstitution::withTrashed()->find($id) ?? new PlaidInstitution();

            if (!$row->exists) {
                $row->id = $id;
                $row->user_id = $userId;
                $row->institution_id = $institutionId;
                // Unknown until Plaid lists the institution's products; the key is still published.
                $row->supports_statements = null;
            } elseif ($row->trashed()) {
                $row->restore();
            }

            foreach (['name', 'website', 'oauth', 'health', 'supports_liabilities', 'supports_investments', 'supports_statements'] as $column) {
                if (array_key_exists($column, $values)) {
                    $row->{$column} = $values[$column];
                }
            }
            $row->health_checked_at = Carbon::now();
            $row->save();
        });

        // Never throws: a logo problem cannot fail the health write (R11).
        (new InstitutionLogoWriter())->keep($userId, $institutionId, $response);

        $fingerprint = LinkAvailability::fingerprintOf(PlaidCredential::where('user_id', $userId)->first());
        $links = PollableLinks::query()
            ->where('user_id', $userId)
            ->where('institution_id', $institutionId)
            ->with(['syncState', 'secret'])
            ->get();

        foreach ($links as $link) {
            if (PollableLinks::isPollable($link, $fingerprint)) {
                ItemStatusBroadcast::send($link);
            }
        }
    }

    /**
     * Run $write on the link's fresh row under the removal's lock order, or
     * return null when the link is removing, disconnected, deleted or gone.
     *
     * @param callable(PlaidItem): bool $write returns whether it saved
     */
    private function locked(PlaidItem $item, callable $write): ?PlaidItem
    {
        return DB::transaction(function () use ($item, $write) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            if ($state === null || in_array($state->status, [PlaidItemSyncState::STATUS_REMOVING, PlaidItemSyncState::STATUS_DISCONNECTED], true)) {
                return null;
            }

            $row = PlaidItem::query()->whereKey($item->id)->lockForUpdate()->first();
            if ($row === null || $row->disconnected_at !== null) {
                return null;
            }

            return $write($row) ? $row : null;
        });
    }

    /** A successful check asked for after $askedAt is already stored. */
    private static function newerStored(PlaidItem $row, CarbonInterface $askedAt): bool
    {
        return $row->health_checked_at !== null && $row->health_checked_at->greaterThan($askedAt);
    }

    private function announce(?PlaidItem $saved): bool
    {
        if ($saved === null) {
            return false;
        }

        ItemStatusBroadcast::send($saved);

        return true;
    }
}
