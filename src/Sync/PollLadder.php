<?php

namespace ClarionApp\PlaidIntegration\Sync;

use InvalidArgumentException;

/**
 * The pure arithmetic of a minutes ladder (spec 142 research R4): the
 * readiness poll and the follow-up checks of a fetch from the bank read the
 * same functions.
 */
class PollLadder
{
    /**
     * The ladder stored under a plaid-integration config key, as a plain list
     * of integers; the default when the key is missing or null.
     *
     * @param  list<int>  $default
     * @return list<int>
     *
     * @throws InvalidArgumentException for an empty list or an entry below 1
     */
    public static function minutes(string $key, array $default): array
    {
        $value = config('plaid-integration.'.$key);
        $ladder = array_values(array_map('intval', (array) ($value ?? $default)));

        if ($ladder === []) {
            throw new InvalidArgumentException("plaid-integration.{$key} must list at least one number of minutes.");
        }

        foreach ($ladder as $minutes) {
            if ($minutes < 1) {
                throw new InvalidArgumentException("plaid-integration.{$key} entries must each be at least 1 minute.");
            }
        }

        return $ladder;
    }

    /**
     * Minutes from the start to the end of the first $step steps.
     *
     * @param list<int> $ladder
     */
    public static function offset(array $ladder, int $step): int
    {
        return (int) array_sum(array_slice($ladder, 0, max(0, $step)));
    }

    /** @param list<int> $ladder */
    public static function total(array $ladder): int
    {
        return (int) array_sum($ladder);
    }
}
