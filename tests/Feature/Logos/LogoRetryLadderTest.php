<?php

namespace Tests\Feature\Logos;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\TestCase;

/**
 * FR-010, SC-005: a temporary failure is attempted at most five times, at
 * least six hours apart, then given up; a permanent one is attempted once.
 */
class LogoRetryLadderTest extends TestCase
{
    use LogoJourneys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
    }

    #[Test]
    public function a_500_is_attempted_five_times_six_hours_apart_over_a_week_and_then_given_up(): void
    {
        $url = $this->cdn->url('/boom.png');
        $this->cdn->script('/boom.png', ['mode' => 'status', 'status' => 500]);
        $this->syncAddresses([$url]);

        /** @var list<Carbon> $attemptedAt */
        $attemptedAt = [];
        $seen = 0;
        for ($step = 0; $step < 7 * 24 * 6; $step++) { // ten-minute steps, seven days
            $this->runLogoWork(10, 10);
            if ($this->cdn->requestCount() > $seen) {
                $seen = $this->cdn->requestCount();
                $attemptedAt[] = Carbon::now();
            }
        }

        $this->assertCount(5, $attemptedAt, 'five attempts in seven days, not one more');
        for ($i = 1; $i < 5; $i++) {
            $gap = $attemptedAt[$i]->getTimestamp() - $attemptedAt[$i - 1]->getTimestamp();
            $this->assertGreaterThanOrEqual(6 * 3600, $gap, "attempt ".($i + 1).' came at least six hours after the one before');
        }
        $this->assertLogoOutcome($url, 'unavailable', 'http_error', attempts: 5, httpStatus: 500);
        $this->assertNoFailedJobs();
    }

    /** @return array<string, array{0: array, 1: string, 2: ?int}> behaviour, failure, http status */
    public static function permanentModes(): array
    {
        return [
            '404'                   => [['mode' => 'status', 'status' => 404], 'not_found', 404],
            '410'                   => [['mode' => 'status', 'status' => 410], 'not_found', 410],
            'another 4xx'           => [['mode' => 'status', 'status' => 403], 'http_error', 403],
            'an SVG'                => [['mode' => 'svg'], 'unsupported_format', null],
            'an HTML page'          => [['mode' => 'html'], 'unsupported_format', null],
            'oversized by length'   => [['mode' => 'oversized_with_length'], 'too_large', null],
            'a corrupt image'       => [['mode' => 'corrupt'], 'corrupt', null],
            'huge dimensions'       => [['mode' => 'big_dimensions'], 'too_large_dimensions', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('permanentModes')]
    #[Test]
    public function a_permanent_failure_is_attempted_once_and_never_again(array $behaviour, string $failure, ?int $httpStatus): void
    {
        $url = $this->cdn->url('/permanent');
        $this->cdn->script('/permanent', $behaviour);
        $this->syncAddresses([$url]);

        $this->runLogoWork(3);
        $this->runLogoWork(7 * 24 * 60, 360); // a week of later runs

        $this->assertSame(1, $this->cdn->requestCount('/permanent'), 'attempted exactly once');
        $this->assertLogoOutcome($url, 'refused', $failure, attempts: 1, httpStatus: $httpStatus);
        $this->assertNoFailedJobs();
    }
}
