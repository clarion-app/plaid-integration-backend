<?php

namespace Tests\Support;

use InvalidArgumentException;

/**
 * Reads the parts of a UUID that tell its generator apart. Pure: nothing here
 * reads a clock. The framework's ordered generator (COMB) and the version 7
 * generator both read microtime(), not Carbon's test clock, so an id is
 * classified by its own 48-bit prefix and the caller's microtime() readings.
 *
 * COMB layout (Str::orderedUuid()): the first 48 bits are the Unix time in
 * units of 10 µs, the version nibble says 4, the variant is RFC 4122, and the
 * remaining 74 bits are random.
 */
final class UuidShape
{
    /** The 32 hex digits, lower case, without dashes. */
    public static function hex(string $uuid): string
    {
        $hex = strtolower(str_replace('-', '', $uuid));
        if (strlen($hex) !== 32 || !ctype_xdigit($hex)) {
            throw new InvalidArgumentException("Not a UUID: {$uuid}");
        }

        return $hex;
    }

    /** The version nibble (the 13th hex digit), as an integer. */
    public static function versionNibble(string $uuid): int
    {
        return hexdec(self::hex($uuid)[12]);
    }

    /** Whether the variant bits (the top two of the 17th hex digit) are 10. */
    public static function hasRfc4122Variant(string $uuid): bool
    {
        return (hexdec(self::hex($uuid)[16]) & 0b1100) === 0b1000;
    }

    /** The first 48 bits as an integer. */
    public static function combPrefix(string $uuid): int
    {
        return hexdec(substr(self::hex($uuid), 0, 12));
    }

    /**
     * Whether the first 48 bits, read as a COMB time (units of 10 µs), fall
     * within $slackSeconds of the window [$microtimeBefore, $microtimeAfter]
     * taken with microtime(true) around the id's making.
     */
    public static function combPrefixIsNear(string $uuid, float $microtimeBefore, float $microtimeAfter, float $slackSeconds = 2.0): bool
    {
        $seconds = self::combPrefix($uuid) / 100000;

        return $seconds >= $microtimeBefore - $slackSeconds
            && $seconds <= $microtimeAfter + $slackSeconds;
    }

    /**
     * The 74 bits after the 48-bit prefix with the 4 version bits and the 2
     * variant bits removed, as a string of 0s and 1s. Two results compare
     * with strcmp() in the order of the bits they hold.
     */
    public static function randomBits(string $uuid): string
    {
        $hex = self::hex($uuid);

        $bits = '';
        foreach (str_split(substr($hex, 12), 1) as $digit) {
            $bits .= str_pad(decbin(hexdec($digit)), 4, '0', STR_PAD_LEFT);
        }

        // $bits holds hex digits 13–32 (80 bits): the version is its first
        // 4 bits, the variant the 2 bits at offset 16.
        return substr($bits, 4, 12).substr($bits, 18);
    }
}
