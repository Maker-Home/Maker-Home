<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\HoursPeriod;
use App\ApiClient\Weekday;
use App\Support\Admin\HoursWords;
use PHPUnit\Framework\TestCase;

/**
 * Opening hours in words: a period as its day and times, with midnight as the end of the day, and the short form
 * joining consecutive days with the same periods.
 */
final class HoursWordsTest extends TestCase
{
    public function test_a_period_is_its_day_and_its_times_with_the_end_of_the_day_as_midnight(): void
    {
        $this->assertSame('Monday 9:00 am – 9:00 pm', HoursWords::period(new HoursPeriod(Weekday::Monday, '09:00', '21:00')));
        $this->assertSame('Friday 6:00 pm – midnight', HoursWords::period(new HoursPeriod(Weekday::Friday, '18:00', '24:00')));
        $this->assertSame('Sunday 12:00 am – 12:30 pm', HoursWords::period(new HoursPeriod('sunday', '00:00', '12:30')));
        $this->assertSame('Someday 7:05 am – 9', HoursWords::period(new HoursPeriod('someday', '07:05', '9')), 'A value it does not know is read as it came.');
    }

    public function test_the_short_form_joins_consecutive_days_with_the_same_periods(): void
    {
        $weekdays = array_map(static fn (Weekday $day): HoursPeriod => new HoursPeriod($day, '09:00', '17:00'), [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday]);
        $this->assertSame('Monday to Friday 9:00 am – 5:00 pm', HoursWords::short($weekdays));

        $mixed = [
            new HoursPeriod(Weekday::Monday, '09:00', '12:00'), new HoursPeriod(Weekday::Monday, '13:00', '17:00'),
            new HoursPeriod(Weekday::Tuesday, '09:00', '12:00'), new HoursPeriod(Weekday::Tuesday, '13:00', '17:00'),
            new HoursPeriod(Weekday::Thursday, '09:00', '12:00'), new HoursPeriod(Weekday::Thursday, '13:00', '17:00'),
            new HoursPeriod(Weekday::Saturday, '10:00', '24:00'), new HoursPeriod(Weekday::Sunday, '10:00', '24:00'),
        ];
        $this->assertSame('Monday and Tuesday 9:00 am – 12:00 pm, 1:00 pm – 5:00 pm; Thursday 9:00 am – 12:00 pm, 1:00 pm – 5:00 pm; Saturday and Sunday 10:00 am – midnight', HoursWords::short($mixed),
            'A day with no hours breaks a run.');
        $this->assertSame('', HoursWords::short([]));
    }
}
