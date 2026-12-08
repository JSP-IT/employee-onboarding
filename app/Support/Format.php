<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** Locale-aware formatting of dates and day counts for the user interface and the reports. */
final class Format
{
    /** The date in the language $locale, by default the current language. */
    public static function date(?CarbonInterface $date, ?string $locale = null): string
    {
        if ($date === null) {
            return '–';
        }

        return ($locale ?? app()->getLocale()) === 'fi' ? $date->format('j.n.Y') : $date->format('j M Y');
    }

    /** Date and time (24-hour clock) in the application's time zone. */
    public static function dateTime(?CarbonInterface $time): string
    {
        if ($time === null) {
            return '–';
        }
        $local = $time->copy()->setTimezone(config('app.timezone'));

        return self::date($local).' '.$local->format('H:i');
    }

    /** Machine-readable date for <time datetime> and CSV files. */
    public static function iso(?CarbonInterface $date): string
    {
        return $date?->toDateString() ?? '';
    }

    /** "in 5 days", "today", "3 days ago". */
    public static function daysFrom(int $days): string
    {
        return match (true) {
            $days === 0 => __('app.days.today'),
            $days > 0 => trans_choice('app.days.in', $days, ['count' => $days]),
            default => trans_choice('app.days.ago', -$days, ['count' => -$days]),
        };
    }

    public static function intlLocale(): string
    {
        return app()->getLocale() === 'fi' ? 'fi_FI' : 'en_GB';
    }
}
