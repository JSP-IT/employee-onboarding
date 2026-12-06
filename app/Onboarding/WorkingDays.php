<?php

namespace App\Onboarding;

use Carbon\CarbonImmutable;

/**
 * Deadlines in templates are working days (Monday to Friday) relative to the start date: 0 is the first working
 * day, 2 the third working day, and -3 three working days before the start. Public holidays are not skipped.
 */
final class WorkingDays
{
    public const MIN_OFFSET = -60;

    public const MAX_OFFSET = 260;

    public static function shift(CarbonImmutable $start, int $offset): CarbonImmutable
    {
        $date = $start->startOfDay();
        $step = $offset < 0 ? -1 : 1;
        for ($remaining = abs($offset); $remaining > 0;) {
            $date = $date->addDays($step);
            if (! $date->isWeekend()) {
                $remaining--;
            }
        }

        return $date;
    }

    /** "Day 1", "3 working days before start" and so on, for showing a template offset. */
    public static function describe(int $offset): string
    {
        return match (true) {
            $offset === 0 => __('templates.offset.start'),
            $offset > 0 => __('templates.offset.after', ['day' => $offset + 1]),
            default => trans_choice('templates.offset.before', -$offset, ['count' => -$offset]),
        };
    }
}
