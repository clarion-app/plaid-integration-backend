<?php

namespace ClarionApp\PlaidIntegration\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use InvalidArgumentException;

/**
 * Reads a decimal(19,4) money column as the exact plain-decimal string at the
 * column's scale (research R7). Ported from llm-client's PlainDecimalCast and
 * its Support\Decimal (round half-up away from zero, pure bcmath).
 *
 * MariaDB returns DECIMAL as a string over PDO. SQLite (the fast suite) gives
 * decimal columns NUMERIC affinity and returns a PHP float, which renders in
 * scientific notation for small values and is a few ULPs off for most
 * fractions. Rendering the float at high fixed precision and rounding to the
 * column's scale restores the exact string that was written. A PHP float is
 * never returned.
 *
 * Use as PlainDecimalCast::class.':4'. Writes pass through unchanged, as in
 * llm-client; a written float is normalised to the scale on read.
 */
class PlainDecimalCast implements CastsAttributes
{
    /** Decimal places kept when rendering a float before rounding. */
    private const NORMALIZATION_PRECISION = 25;

    /** Extra working precision beyond the target scale for the intermediate add. */
    private const WORKING_SCALE_PADDING = 8;

    private readonly int $scale;

    public function __construct(int|string $scale = 4)
    {
        $this->scale = (int) $scale;
    }

    public function get($model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::round(self::fromNumeric($value), $this->scale);
    }

    public function set($model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }

    /**
     * The exact plain-decimal string at $scale for a numeric value (a string
     * as Plaid sent it, or what the database returned): the same value the
     * cast reads back. Used to compare a new value with a stored one without
     * float arithmetic, so an unchanged amount leaves the model clean.
     */
    public static function normalize(mixed $value, int $scale = 4): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::round(self::fromNumeric($value), $scale);
    }

    /** Renders a value without losing digits a float still holds. */
    private static function fromNumeric(mixed $value): string
    {
        if (is_float($value)) {
            return sprintf('%.'.self::NORMALIZATION_PRECISION.'F', $value);
        }

        return (string) $value;
    }

    private static function toPlainNotation(string $value): string
    {
        if (preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
            return $value;
        }

        // Exponent form ("1.5e-4", "4.215E+1"): JSON allows it for a money
        // number, and PlaidClient keeps it as the exact string. Expanded digit
        // for digit by moving the decimal point, never through a PHP float
        // (T081 (j), reconciliation defect D4).
        if (!preg_match('/^([+-]?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $value, $m)) {
            return $value;
        }

        [, $sign, $whole, $fraction, $exponent] = $m + [3 => '', 4 => '0'];
        $digits = $whole.$fraction;
        $point = strlen($whole) + (int) $exponent; // position of the point in $digits

        if ($point <= 0) {
            $plain = '0.'.str_repeat('0', -$point).$digits;
        } elseif ($point >= strlen($digits)) {
            $plain = $digits.str_repeat('0', $point - strlen($digits));
        } else {
            $plain = substr($digits, 0, $point).'.'.substr($digits, $point);
        }

        $plain = ltrim($plain, '0');
        if ($plain === '' || $plain[0] === '.') {
            $plain = '0'.$plain;
        }

        return ($sign === '-' ? '-' : '').$plain;
    }

    /** Round half-up away from zero to $scale places with bcmath. */
    private static function round(string $value, int $scale): string
    {
        $value = self::toPlainNotation(trim($value));

        if (!preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
            throw new InvalidArgumentException("Not a numeric string: '{$value}'");
        }

        $value = ltrim($value, '+');
        $workingScale = $scale + self::WORKING_SCALE_PADDING;

        $halfUlp = '0.'.str_repeat('0', $scale).'5';
        if (bccomp($value, '0', $workingScale) < 0) {
            $halfUlp = '-'.$halfUlp;
        }

        $rounded = bcadd(bcadd($value, $halfUlp, $workingScale), '0', $scale);

        $negativeZero = '-0.'.str_repeat('0', $scale);
        if ($rounded === $negativeZero) {
            $rounded = substr($rounded, 1);
        }

        return $rounded;
    }
}
