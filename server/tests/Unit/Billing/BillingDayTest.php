<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use App\Support\Billing\BillingDay;
use App\Support\CarbonClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The billing day's rule (docs/design.md PAY-33, D78): the same day each month, the month's last day in a
 * month too short to have it, and the day itself again in the next month that has it. Every day here is
 * built from the first leap year after the clock's year and the common year after it, read from the
 * clock once for each test, so no case rests on which day the run falls on.
 */
final class BillingDayTest extends TestCase
{
    /** The first leap year after the clock's year. */
    private int $leapYear;

    /** The common year after it. */
    private int $commonYear;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $year = (int) (new CarbonClock)->now()->format('Y') + 1;
        while (! checkdate(2, 29, $year)) {
            $year++;
        }
        $this->leapYear = $year;
        $this->commonYear = $year + 1;
    }

    /**
     * Days of a month counted from, a month asked about, and the billing day in it, with `L` for the
     * leap year and `C` for the common year.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function months(): array
    {
        return [
            'the 31st in a month of 31 days' => ['C-01-31', 'C-03', 'C-03-31'],
            'the 31st in a month of 30 days' => ['C-01-31', 'C-04', 'C-04-30'],
            'the 31st through February of a common year' => ['C-01-31', 'C-02', 'C-02-28'],
            'the 31st through February of a leap year' => ['L-01-31', 'L-02', 'L-02-29'],
            'the 30th through February of a leap year' => ['L-01-30', 'L-02', 'L-02-29'],
            'the 30th through February of a common year' => ['C-01-30', 'C-02', 'C-02-28'],
            'the 29th through February of a common year' => ['C-01-29', 'C-02', 'C-02-28'],
            'the 29th through February of a leap year' => ['L-01-29', 'L-02', 'L-02-29'],
            'the 28th, which every month has' => ['C-01-28', 'C-02', 'C-02-28'],
            'the 28th in the February of a leap year' => ['L-01-28', 'L-02', 'L-02-28'],
            'the first' => ['C-01-01', 'C-02', 'C-02-01'],
            'a leap day in the February of a common year' => ['L-02-29', 'C-02', 'C-02-28'],
            'a leap day in the February of a leap year' => ['L-02-29', 'L-02', 'L-02-29'],
            'a leap day in March' => ['L-02-29', 'L-03', 'L-03-29'],
        ];
    }

    #[DataProvider('months')]
    public function test_the_billing_day_in_each_month(string $countedFrom, string $month, string $expected): void
    {
        [$year, $monthNumber] = array_map(intval(...), explode('-', $this->day($month.'-01')));

        $this->assertSame($this->day($expected), (new BillingDay($this->day($countedFrom)))->inMonth($year, $monthNumber));
    }

    public function test_after_the_last_day_of_a_short_month_the_billing_day_comes_back_to_itself(): void
    {
        $billingDay = new BillingDay($this->day('C-01-31'));

        $this->assertSame($this->day('C-03-31'), $billingDay->monthsAfter($this->day('C-02-28'), 1));
        $this->assertSame($this->day('C-02-28'), $billingDay->monthsAfter($this->day('C-01-31'), 1));
        $this->assertSame($this->day('C-12-31'), $billingDay->monthsAfter($this->day('C-01-31'), 11));
        $this->assertSame($this->day('C-03-29'), (new BillingDay($this->day('C-01-29')))->monthsAfter($this->day('C-02-28'), 1));
        $this->assertSame($this->day('C-03-30'), (new BillingDay($this->day('C-01-30')))->monthsAfter($this->day('C-02-28'), 1));
        $this->assertSame($this->day('L-03-31'), (new BillingDay($this->day('L-01-31')))->monthsAfter($this->day('L-02-29'), 1));
    }

    public function test_months_are_counted_across_years_both_ways(): void
    {
        $billingDay = new BillingDay($this->day('L-02-29'));

        $this->assertSame($this->day('C-02-28'), $billingDay->monthsAfter($this->day('L-02-29'), 12 * ($this->commonYear - $this->leapYear)));
        $this->assertSame(sprintf('%04d-12-29', $this->leapYear - 1), $billingDay->monthsAfter($this->day('L-01-29'), -1));
        $this->assertSame($this->day('L-02-29'), $billingDay->monthsAfter($this->day('L-03-29'), -1));
    }

    public function test_a_day_is_a_billing_day_only_where_the_rule_puts_it(): void
    {
        $billingDay = new BillingDay($this->day('L-01-31'));

        $this->assertTrue($billingDay->isOn($this->day('C-02-28')));
        $this->assertFalse($billingDay->isOn($this->day('L-02-28')), 'A leap year has the 29th.');
        $this->assertTrue($billingDay->isOn($this->day('L-02-29')));
        $this->assertFalse($billingDay->isOn($this->day('C-03-30')));
        $this->assertTrue($billingDay->isOn($this->day('C-03-31')));
    }

    public function test_the_billing_day_on_or_after_and_on_or_before_a_day(): void
    {
        $billingDay = new BillingDay($this->day('C-01-15'));

        $this->assertSame($this->day('C-03-15'), $billingDay->onOrAfter($this->day('C-03-15')), 'A billing day is its own.');
        $this->assertSame($this->day('C-03-15'), $billingDay->onOrBefore($this->day('C-03-15')));
        $this->assertSame($this->day('C-04-15'), $billingDay->onOrAfter($this->day('C-03-16')));
        $this->assertSame($this->day('C-03-15'), $billingDay->onOrBefore($this->day('C-04-14')));
        $this->assertSame(sprintf('%04d-01-15', $this->commonYear + 1), $billingDay->onOrAfter($this->day('C-12-16')));
        $this->assertSame(sprintf('%04d-12-15', $this->commonYear - 1), $billingDay->onOrBefore($this->day('C-01-14')));
    }

    public function test_the_day_after_a_short_months_last_day_looks_to_the_next_month(): void
    {
        $billingDay = new BillingDay($this->day('C-01-31'));

        $this->assertSame($this->day('C-03-31'), $billingDay->onOrAfter($this->day('C-03-01')));
        $this->assertSame($this->day('C-02-28'), $billingDay->onOrAfter($this->day('C-02-01')));
        $this->assertSame($this->day('C-02-28'), $billingDay->onOrBefore($this->day('C-03-30')));
    }

    public function test_a_day_not_written_as_a_day_is_refused(): void
    {
        $day = sprintf('%04d-01-31', $this->commonYear);
        foreach (['the first of March', sprintf('%04d-02-30', $this->commonYear), sprintf('%04d-2-1', $this->commonYear), '', "{$day}\n", "\n{$day}", "{$day} "] as $notADay) {
            try {
                new BillingDay($notADay);
                $this->fail("{$notADay} was taken for a day.");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_month_outside_the_year_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        (new BillingDay($this->day('C-01-01')))->inMonth($this->commonYear, 13);
    }

    /**
     * A day of the leap year (`L`) or the common year (`C`), written `L-02-29`.
     *
     * @param  string  $day  The day, with its year written as a letter.
     */
    private function day(string $day): string
    {
        return str_replace(['L-', 'C-'], [sprintf('%04d-', $this->leapYear), sprintf('%04d-', $this->commonYear)], $day);
    }
}
