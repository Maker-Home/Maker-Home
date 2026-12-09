<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\TimeBefore;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * The kit's time before a start (docs/design.md EVT-7): drawn in days where the hours are a whole number of
 * days of one or more, else in hours, and read from the amount and the unit as whole hours.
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
}
