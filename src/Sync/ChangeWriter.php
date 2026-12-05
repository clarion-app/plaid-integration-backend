<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use Illuminate\Database\Eloquent\Model;

/**
 * Assigns only the values that actually changed, so re-applying an unchanged
 * page or account list leaves every model clean and publishes nothing to the
 * bridge (research R3, R5; SC-004).
 *
 * Money is compared as exact decimal strings at scale 4. SQLite hands back a
 * float and MariaDB a "42.1500" string, so the raw dirty check would call an
 * unchanged amount dirty.
 */
final class ChangeWriter
{
    /**
     * @param array<string, mixed> $values
     * @param list<string> $decimalKeys
     */
    public static function assign(Model $model, array $values, array $decimalKeys = []): void
    {
        foreach ($values as $key => $value) {
            if (in_array($key, $decimalKeys, true)) {
                $new = PlainDecimalCast::normalize($value);
                $current = $model->exists ? $model->getAttribute($key) : null;
                if (!$model->exists || $new !== $current) {
                    $model->setAttribute($key, $new);
                }
                continue;
            }

            $model->setAttribute($key, $value);
        }
    }

    /** @param list<string> $decimalKeys */
    public static function decimalsDiffer(Model $model, array $values, array $decimalKeys): bool
    {
        if (!$model->exists) {
            return true;
        }

        foreach ($decimalKeys as $key) {
            if (PlainDecimalCast::normalize($values[$key] ?? null) !== $model->getAttribute($key)) {
                return true;
            }
        }

        return false;
    }

    /** Save a new or dirty model; leave a clean one alone (no bridge publish). */
    public static function saveIfChanged(Model $model): bool
    {
        if ($model->exists && !$model->isDirty()) {
            return false;
        }

        return $model->save();
    }
}
