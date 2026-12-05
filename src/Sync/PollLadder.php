<?php

namespace ClarionApp\PlaidIntegration\Sync;

/** STUB (spec 142 T006-T013): shape only; behaviour comes in T017. */
class PollLadder
{
    /** @return list<int> */
    public static function minutes(string $key, array $default): array
    {
        return [];
    }

    /** @param list<int> $ladder */
    public static function offset(array $ladder, int $step): int
    {
        return 0;
    }

    /** @param list<int> $ladder */
    public static function total(array $ladder): int
    {
        return 0;
    }
}
