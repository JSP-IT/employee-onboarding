<?php

namespace Tests\Unit;

use App\Onboarding\WorkingDays;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WorkingDaysTest extends TestCase
{
    /** @return array<string, array{string, int, string}> */
    public static function cases(): array
    {
        return [
            'start day' => ['2026-12-07', 0, '2026-12-07'],
            'next working day' => ['2026-12-07', 1, '2026-12-08'],
            'fifth working day' => ['2026-12-07', 4, '2026-12-11'],
            'over a weekend' => ['2026-12-07', 5, '2026-12-14'],
            'from a Friday' => ['2026-12-11', 1, '2026-12-14'],
            'before the start' => ['2026-12-07', -1, '2026-12-04'],
            'two weeks before' => ['2026-12-07', -10, '2026-11-23'],
            'over the new year' => ['2026-12-30', 3, '2027-01-04'],
            'start on a Sunday' => ['2026-12-06', 1, '2026-12-07'],
            'before a Sunday start' => ['2026-12-06', -1, '2026-12-04'],
            'leap day' => ['2028-02-25', 2, '2028-02-29'],
        ];
    }

    #[DataProvider('cases')]
    public function test_deadlines_count_working_days(string $start, int $offset, string $expected): void
    {
        $this->assertSame($expected, WorkingDays::shift(CarbonImmutable::parse($start), $offset)->toDateString());
    }

    public function test_a_deadline_never_falls_on_a_weekend_unless_it_is_the_start_date(): void
    {
        $start = CarbonImmutable::parse('2026-12-07');
        for ($offset = WorkingDays::MIN_OFFSET; $offset <= 40; $offset++) {
            if ($offset !== 0) {
                $this->assertFalse(WorkingDays::shift($start, $offset)->isWeekend(), "offset {$offset}");
            }
        }
    }

    public function test_the_time_of_day_is_dropped(): void
    {
        $this->assertSame('2026-12-08 00:00:00', WorkingDays::shift(CarbonImmutable::parse('2026-12-07 15:30'), 1)->toDateTimeString());
    }
}
