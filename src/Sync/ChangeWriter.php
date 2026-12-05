<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use Illuminate\Database\Eloquent\Model;

/**
 * Assigns only the values that actually changed, so re-applying an unchanged
 * page or account list leaves every model clean and publishes nothing to the
 * bridge (research R3, R5; SC-004).
 *
 * Decimals are compared as exact strings. SQLite hands back a float and
 * MariaDB a "42.1500" string, so the raw dirty check would call an unchanged
 * value dirty. Decimal keys are given either as a list (each at scale 4, the
 * money scale) or as key => scale (coordinates are scale 6).
 */
final class ChangeWriter
{
    /**
     * @param array<string, mixed> $values
     * @param list<string>|array<string, int> $decimalKeys
     */
    public static function assign(Model $model, array $values, array $decimalKeys = []): void
    {
        $scales = self::scales($decimalKeys);

        foreach ($values as $key => $value) {
            if (isset($scales[$key])) {
                $new = PlainDecimalCast::normalize($value, $scales[$key]);
                $current = $model->exists ? $model->getAttribute($key) : null;
                if (!$model->exists || $new !== $current) {
                    $model->setAttribute($key, $new);
                }
                continue;
            }

            $model->setAttribute($key, $value);
        }
    }

    /** @param list<string>|array<string, int> $decimalKeys */
    public static function decimalsDiffer(Model $model, array $values, array $decimalKeys): bool
    {
        if (!$model->exists) {
            return true;
        }

        foreach (self::scales($decimalKeys) as $key => $scale) {
            if (PlainDecimalCast::normalize($values[$key] ?? null, $scale) !== $model->getAttribute($key)) {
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

    /**
     * @param list<string>|array<string, int> $decimalKeys
     * @return array<string, int> key => scale
     */
    private static function scales(array $decimalKeys): array
    {
        $scales = [];
        foreach ($decimalKeys as $key => $scale) {
            if (is_int($key)) {
                $scales[(string) $scale] = 4;
            } else {
                $scales[$key] = (int) $scale;
            }
        }

        return $scales;
    }
}
