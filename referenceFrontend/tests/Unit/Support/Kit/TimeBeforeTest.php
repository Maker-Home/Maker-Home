<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\TimeBefore;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The kit's time with a unit (docs/design.md EVT-7, ADM-21): a time before a start drawn in days where the
 * hours are a whole number of days of one or more, else in hours, and read from the amount and the unit as
 * whole hours; a time kept in seconds drawn in the largest of days, hours and minutes that holds it whole, and
 * read as seconds.
 */
final class TimeBeforeTest extends TestCase
{
    public function test_whole_days_are_drawn_in_days_and_any_other_hours_in_hours(): void
    {
        $this->assertSame(['amount' => '2', 'unit' => 'days'], TimeBefore::drawn(48));
        $this->assertSame(['amount' => '1', 'unit' => 'days'], TimeBefore::drawn(24));
        $this->assertSame(['amount' => '5', 'unit' => 'hours'], TimeBefore::drawn(5));
        $this->assertSame(['amount' => '36', 'unit' => 'hours'], TimeBefore::drawn(36));
        $this->assertSame(['amount' => '0', 'unit' => 'hours'], TimeBefore::drawn(0));
        $this->assertSame(['amount' => '', 'unit' => 'hours'], TimeBefore::drawn(null));
    }

    public function test_the_amount_and_the_unit_are_sent_as_whole_hours_and_an_empty_amount_as_none(): void
    {
        $form = new Request([], [
            'days' => ['amount' => '3', 'unit' => 'days'], 'hours' => ['amount' => ' 5 ', 'unit' => 'hours'],
            'empty' => ['amount' => '', 'unit' => 'days'], 'typo' => ['amount' => '2.5', 'unit' => 'days'],
        ]);

        $this->assertSame(72, TimeBefore::hours($form, 'days'));
        $this->assertSame(5, TimeBefore::hours($form, 'hours'));
        $this->assertNull(TimeBefore::hours($form, 'empty'));
        $this->assertSame(TimeBefore::NOT_WHOLE, TimeBefore::hours($form, 'typo'));
        $this->assertFalse(TimeBefore::sent($form, 'missing'));
    }

    public function test_seconds_are_drawn_in_the_largest_unit_that_holds_them_whole(): void
    {
        $this->assertSame(['amount' => '10', 'unit' => 'minutes'], TimeBefore::drawnSeconds(600));
        $this->assertSame(['amount' => '1', 'unit' => 'days'], TimeBefore::drawnSeconds(86_400));
        $this->assertSame(['amount' => '2', 'unit' => 'hours'], TimeBefore::drawnSeconds(7_200));
        $this->assertSame(['amount' => '90', 'unit' => 'minutes'], TimeBefore::drawnSeconds(5_400));
        $this->assertSame(['amount' => '45', 'unit' => 'seconds'], TimeBefore::drawnSeconds(45));
        $this->assertSame(['amount' => '0', 'unit' => 'minutes'], TimeBefore::drawnSeconds(0));
        $this->assertSame(['amount' => '', 'unit' => 'minutes'], TimeBefore::drawnSeconds(null));
        $this->assertSame(['minutes', 'hours', 'days'], array_keys(TimeBefore::secondUnits('minutes')));
        $this->assertSame(['seconds', 'minutes', 'hours', 'days'], array_keys(TimeBefore::secondUnits('seconds')));
    }

    public function test_the_amount_and_the_unit_are_sent_as_seconds(): void
    {
        $form = new Request([], [
            'minutes' => ['amount' => '10', 'unit' => 'minutes'], 'hours' => ['amount' => '2', 'unit' => 'hours'], 'days' => ['amount' => '1', 'unit' => 'days'],
            'seconds' => ['amount' => '45', 'unit' => 'seconds'], 'empty' => ['amount' => '', 'unit' => 'hours'], 'typo' => ['amount' => '1.5', 'unit' => 'hours'],
        ]);

        $this->assertSame(600, TimeBefore::seconds($form, 'minutes'));
        $this->assertSame(7_200, TimeBefore::seconds($form, 'hours'));
        $this->assertSame(86_400, TimeBefore::seconds($form, 'days'));
        $this->assertSame(45, TimeBefore::seconds($form, 'seconds'));
        $this->assertNull(TimeBefore::seconds($form, 'empty'));
        $this->assertSame(TimeBefore::NOT_WHOLE, TimeBefore::seconds($form, 'typo'));
    }
}
