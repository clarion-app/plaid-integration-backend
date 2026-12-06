<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidSecurity;
use Illuminate\Support\Carbon;

/**
 * Writes an owner's securities, only from inside a record transaction that
 * already holds the owner lock. One plain read of the owner's rows by id
 * (trashed ones included, since the unique key covers them), then a save
 * through the model only when something changed: a new row, a changed
 * description (which also moves described_at), or a soft-deleted row that a
 * holding or transaction being written refers to (restored, even when the
 * answer does not describe it). A security nobody refers to is never created
 * from a bare reference.
 */
final class SecurityWrites
{
    private const DESCRIPTION = ['name', 'ticker_symbol', 'type', 'currency_code', 'currency_is_official'];

    /**
     * @param array<string, ?array<string, mixed>> $items owner's security id => the answer's description, or null when it only needs to exist again
     *
     * @return int the bridged saves made
     */
    public function apply(string $userId, array $items, Carbon $now): int
    {
        if ($items === []) {
            return 0;
        }

        $rows = PlaidSecurity::withTrashed()
            ->where('user_id', $userId)
            ->whereIn('id', array_keys($items))
            ->get()
            ->keyBy('id');

        $saves = 0;
        foreach ($items as $id => $data) {
            $row = $rows->get($id);

            if ($row === null) {
                if ($data === null) {
                    continue;
                }
                $row = new PlaidSecurity();
                $row->id = $id;
                $row->user_id = $userId;
                $row->plaid_security_id = $data['plaid_security_id'];
                $this->describe($row, $data, $now);
            } else {
                if ($data !== null && $this->differs($row, $data)) {
                    $this->describe($row, $data, $now);
                }
                if ($row->trashed()) {
                    $row->deleted_at = null;
                }
            }

            if (ChangeWriter::saveIfChanged($row)) {
                $saves++;
            }
        }

        return $saves;
    }

    /** @param array<string, mixed> $data */
    private function describe(PlaidSecurity $row, array $data, Carbon $now): void
    {
        foreach (self::DESCRIPTION as $key) {
            $row->setAttribute($key, $data[$key] ?? null);
        }
        $row->described_at = $now;
    }

    /** @param array<string, mixed> $data */
    private function differs(PlaidSecurity $row, array $data): bool
    {
        foreach (self::DESCRIPTION as $key) {
            $new = $data[$key] ?? null;
            $current = $row->getAttribute($key);
            if ($key === 'currency_is_official') {
                $new = (bool) $new;
                $current = (bool) $current;
            }
            if ($new !== $current) {
                return true;
            }
        }

        return false;
    }
}
