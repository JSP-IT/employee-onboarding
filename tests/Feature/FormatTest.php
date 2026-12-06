<?php

namespace Tests\Feature;

use App\Support\Format;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class FormatTest extends TestCase
{
    public function test_dates_follow_the_language(): void
    {
        $date = CarbonImmutable::parse('2026-03-09');

        app()->setLocale('fi');
        $this->assertSame('9.3.2026', Format::date($date));
        $this->assertSame('3 päivän päästä', Format::daysFrom(3));
        $this->assertSame('1 päivä sitten', Format::daysFrom(-1));

        app()->setLocale('en');
        $this->assertSame('9 Mar 2026', Format::date($date));
        $this->assertSame('in 1 day', Format::daysFrom(1));
        $this->assertSame('today', Format::daysFrom(0));
        $this->assertSame('–', Format::date(null));
    }

    public function test_times_are_shown_in_the_application_time_zone(): void
    {
        config(['app.timezone' => 'Europe/Helsinki']);
        app()->setLocale('fi');

        $this->assertSame('5.12.2026 09:02', Format::dateTime(CarbonImmutable::parse('2026-12-05 07:02:00', 'UTC')));
        $this->assertSame('–', Format::dateTime(null));
    }
}
