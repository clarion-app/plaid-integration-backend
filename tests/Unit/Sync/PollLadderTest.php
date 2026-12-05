<?php

namespace Tests\Unit\Sync;

use ClarionApp\PlaidIntegration\Sync\PollLadder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The pure arithmetic of a minutes ladder (research R4): the readiness poll
 * and the follow-up checks of a fetch from the bank read the same functions.
 * A refused ladder throws InvalidArgumentException.
 */
class PollLadderTest extends TestCase
{
    #[Test]
    public function minutes_reads_the_list_from_the_config_key(): void
    {
        config(['plaid-integration.bank_fetch_check_minutes' => [2, 4, 6]]);

        $this->assertSame([2, 4, 6], PollLadder::minutes('bank_fetch_check_minutes', [1, 2, 3, 4, 5]));
    }

    #[Test]
    public function minutes_reads_the_readiness_ladder_the_package_ships_with(): void
    {
        $this->assertSame([1, 1, 2, 2, 2, 2], PollLadder::minutes('readiness_poll_minutes', [1]));
    }

    #[Test]
    public function minutes_falls_back_to_the_default_when_the_key_is_missing_or_null(): void
    {
        config(['plaid-integration.not_a_real_ladder' => null]);
        $this->assertSame([3, 5], PollLadder::minutes('not_a_real_ladder', [3, 5]), 'a null key');

        $this->assertNull(config('plaid-integration.never_set_ladder'), 'premise: the key is not set at all');
        $this->assertSame([7], PollLadder::minutes('never_set_ladder', [7]), 'a missing key');
    }

    #[Test]
    public function minutes_returns_a_plain_list_of_integers(): void
    {
        config(['plaid-integration.bank_fetch_check_minutes' => ['a' => 1, 'b' => '2']]);

        $this->assertSame([1, 2], PollLadder::minutes('bank_fetch_check_minutes', [1]));
    }

    /** @return array<string, array{0: mixed}> */
    public static function refusedLadders(): array
    {
        return [
            'an empty list'     => [[]],
            'an entry of zero'  => [[1, 0, 2]],
            'a negative entry'  => [[1, -3]],
            'only a zero'       => [[0]],
        ];
    }

    #[DataProvider('refusedLadders')]
    #[Test]
    public function minutes_refuses_an_empty_list_or_an_entry_below_one(array $ladder): void
    {
        config(['plaid-integration.bank_fetch_check_minutes' => $ladder]);

        $this->expectException(InvalidArgumentException::class);

        PollLadder::minutes('bank_fetch_check_minutes', [1, 2, 3, 4, 5]);
    }

    #[Test]
    public function offset_is_the_cumulative_minutes_of_the_first_k_steps(): void
    {
        $ladder = [1, 2, 3, 4, 5];

        $this->assertSame(1, PollLadder::offset($ladder, 1));
        $this->assertSame(3, PollLadder::offset($ladder, 2));
        $this->assertSame(6, PollLadder::offset($ladder, 3));
        $this->assertSame(10, PollLadder::offset($ladder, 4));
        $this->assertSame(15, PollLadder::offset($ladder, 5));
    }

    #[Test]
    public function total_is_the_sum_of_the_ladder(): void
    {
        $this->assertSame(15, PollLadder::total([1, 2, 3, 4, 5]));
        $this->assertSame(30, PollLadder::total([10, 20]));
        $this->assertSame(1, PollLadder::total([1]));
    }

    #[Test]
    public function the_readiness_ladder_gives_the_offsets_and_total_the_readiness_poll_uses_today(): void
    {
        $ladder = [1, 1, 2, 2, 2, 2];

        $this->assertSame([1, 2, 4, 6, 8, 10], array_map(fn (int $k) => PollLadder::offset($ladder, $k), [1, 2, 3, 4, 5, 6]));
        $this->assertSame(10, PollLadder::total($ladder), 'the readiness deadline is the ladder total');
        $this->assertSame(array_sum($ladder), PollLadder::total($ladder));
    }
}
