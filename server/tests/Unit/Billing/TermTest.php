<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use App\Enums\Memberships\PlanTerm;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\CarbonClock;
use PHPUnit\Framework\TestCase;

/**
 * A term from a billing day (docs/design.md PAY-33, PAY-44): its first day is a billing day, its last the
 * day before the billing day one or twelve months on, through short months, leap days and a clock change.
 * Days are built from the first leap year after the clock's year and the common year after it, read from
 * the clock once for each test.
 */
final class TermTest extends TestCase
{
    /** The first leap year after the clock's year. */
    private int $leapYear;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $year = (int) (new CarbonClock)->now()->format('Y') + 1;
        while (! checkdate(2, 29, $year)) {
            $year++;
        }
        $this->leapYear = $year;
    }

    public function test_a_monthly_term_from_the_31st_runs_through_february_and_back_to_the_31st(): void
    {
        $term = new Term(new BillingDay($this->day('C-01-31')), PlanTerm::Monthly, $this->day('C-01-31'));

        $this->assertSame($this->day('C-02-27'), $term->lastDay);
        $this->assertSame(28, $term->days);
        $this->assertSame($this->day('C-02-28'), $term->nextBillingDay());
        $following = $term->following();
        $this->assertSame($this->day('C-02-28'), $following->firstDay);
        $this->assertSame($this->day('C-03-30'), $following->lastDay);
        $this->assertSame(31, $following->days);
        $this->assertSame($this->day('C-03-31'), $following->following()->firstDay);
    }

    public function test_a_monthly_term_in_a_leap_february(): void
    {
        $term = new Term(new BillingDay($this->day('L-01-31')), PlanTerm::Monthly, $this->day('L-02-29'));

        $this->assertSame($this->day('L-03-30'), $term->lastDay);
        $this->assertSame(31, $term->days);
        $this->assertSame(29, (new Term(new BillingDay($this->day('L-01-31')), PlanTerm::Monthly, $this->day('L-01-31')))->days);
    }

    public function test_a_yearly_term_from_a_leap_day_ends_before_the_28th_and_comes_back_to_the_29th(): void
    {
        $billingDay = new BillingDay($this->day('L-02-29'));
        $term = new Term($billingDay, PlanTerm::Yearly, $this->day('L-02-29'));

        $this->assertSame($this->day('C-02-27'), $term->lastDay);
        $this->assertSame(365, $term->days);
        $this->assertSame($this->day('C-02-28'), $term->nextBillingDay());
        $nextLeapYear = $this->leapYear + 1;
        while (! checkdate(2, 29, $nextLeapYear)) {
            $nextLeapYear++;
        }
        for ($year = $this->leapYear + 1; $year < $nextLeapYear; $year++) {
            $this->assertSame(sprintf('%04d-02-28', $year), $term->nextBillingDay(), 'A common year has no 29th.');
            $term = $term->following();
        }
        $this->assertSame(sprintf('%04d-02-29', $nextLeapYear), $term->nextBillingDay(), 'The next leap year has it again.');
    }

    public function test_a_yearly_term_runs_twelve_months_from_any_billing_day(): void
    {
        $term = new Term(new BillingDay($this->day('L-01-15')), PlanTerm::Yearly, $this->day('L-06-15'));

        $this->assertSame($this->day('C-06-14'), $term->lastDay);
        $this->assertSame(365, $term->days);
        $this->assertSame(366, (new Term(new BillingDay($this->day('L-01-15')), PlanTerm::Yearly, $this->day('L-01-15')))->days, 'A year holding a leap day has 366.');
    }

    public function test_a_term_that_starts_on_the_day_itself_covers_that_day(): void
    {
        $term = new Term(new BillingDay($this->day('C-03-10')), PlanTerm::Monthly, $this->day('C-03-10'));

        $this->assertTrue($term->covers($this->day('C-03-10')));
        $this->assertTrue($term->covers($this->day('C-04-09')));
        $this->assertFalse($term->covers($this->day('C-04-10')), 'The next billing day starts the next term.');
        $this->assertFalse($term->covers($this->day('C-03-09')));
        $this->assertSame(31, $term->daysLeftFrom($this->day('C-03-10')));
        $this->assertSame(1, $term->daysLeftFrom($this->day('C-04-09')));
        $this->assertSame(0, $term->daysLeftFrom($this->day('C-04-10')));
    }

    public function test_a_term_cannot_start_on_a_day_that_is_not_a_billing_day(): void
    {
        $this->expectException(\LogicException::class);

        new Term(new BillingDay($this->day('C-01-31')), PlanTerm::Monthly, $this->day('C-02-27'));
    }

    public function test_days_left_are_asked_only_of_the_term_and_its_next_billing_day(): void
    {
        $term = new Term(new BillingDay($this->day('C-03-10')), PlanTerm::Monthly, $this->day('C-03-10'));

        foreach ([$this->day('C-03-09'), $this->day('C-04-11')] as $outside) {
            try {
                $term->daysLeftFrom($outside);
                $this->fail("{$outside} was counted in the term.");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_term_holding_a_day_is_found_from_an_earlier_term(): void
    {
        $billingDay = new BillingDay($this->day('C-01-31'));

        $monthly = Term::holding($billingDay, PlanTerm::Monthly, $this->day('C-01-31'), $this->day('C-04-15'));
        $this->assertSame($this->day('C-03-31'), $monthly->firstDay);
        $this->assertSame($this->day('C-04-29'), $monthly->lastDay);
        $this->assertSame($this->day('C-04-30'), Term::holding($billingDay, PlanTerm::Monthly, $this->day('C-01-31'), $this->day('C-04-30'))->firstDay);
        $yearly = Term::holding(new BillingDay($this->day('L-02-29')), PlanTerm::Yearly, $this->day('L-02-29'), $this->day('C-03-01'));
        $this->assertSame($this->day('C-02-28'), $yearly->firstDay);
    }

    public function test_a_term_holding_a_day_before_the_one_counted_from_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        Term::holding(new BillingDay($this->day('C-01-31')), PlanTerm::Monthly, $this->day('C-03-31'), $this->day('C-03-30'));
    }

    public function test_days_are_added_across_months_years_and_leap_days(): void
    {
        $this->assertSame($this->day('L-02-29'), Term::addDays($this->day('L-02-28'), 1));
        $this->assertSame($this->day('C-03-01'), Term::addDays($this->day('C-02-28'), 1));
        $this->assertSame($this->day('C-01-01'), Term::addDays($this->day('L-12-31'), 1));
        $this->assertSame($this->day('L-12-31'), Term::addDays($this->day('C-01-01'), -1));
    }

    public function test_a_day_not_written_as_a_day_is_refused_before_it_is_compared(): void
    {
        $billingDay = new BillingDay($this->day('C-01-31'));
        $term = new Term($billingDay, PlanTerm::Monthly, $this->day('C-03-31'));
        // Compared as text, '2-1' after the year sorts after every day written with two digits, and a
        // time after the day sorts after the day itself.
        $asks = [
            'covers, with a time after the day' => fn (): bool => $term->covers($this->day('C-04-29').' 00:00:00'),
            'days left, with a line feed after the day' => fn (): int => $term->daysLeftFrom($this->day('C-04-29')."\n"),
            'holding, a month of one digit' => fn (): Term => Term::holding($billingDay, PlanTerm::Monthly, $this->day('C-01-31'), sprintf('%04d-4-15', $this->leapYear + 1)),
            'holding, from a day with a line feed' => fn (): Term => Term::holding($billingDay, PlanTerm::Monthly, $this->day('C-01-31')."\n", $this->day('C-04-15')),
        ];
        foreach ($asks as $name => $asked) {
            try {
                $asked();
                $this->fail("{$name}: a day not written Y-m-d was taken for one.");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('is not a day written Y-m-d', $refused->getMessage());
            }
        }
    }

    public function test_a_term_across_a_clock_change_counts_whole_days(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $spring = new Term(new BillingDay($this->day('C-03-01')), PlanTerm::Monthly, $this->day('C-03-01'));
            $autumn = new Term(new BillingDay($this->day('C-10-15')), PlanTerm::Monthly, $this->day('C-10-15'));

            $this->assertSame([$this->day('C-03-31'), 31], [$spring->lastDay, $spring->days], 'The night the clocks go forward is still a day.');
            $this->assertSame([$this->day('C-11-14'), 31], [$autumn->lastDay, $autumn->days], 'The night the clocks go back is one day, not two.');
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_a_terms_first_and_last_day_are_its_ends(): void
    {
        $term = new Term(new BillingDay($this->day('L-01-31')), PlanTerm::Monthly, $this->day('L-01-31'));

        $this->assertSame([$this->day('L-01-31'), $this->day('L-02-28')], [$term->firstDay, $term->lastDay]);
        $this->assertSame($term->days, $term->daysLeftFrom($term->firstDay), 'From its first day, every day is left.');
        $this->assertSame(1, $term->daysLeftFrom($term->lastDay), 'From its last day, one.');
        $this->assertSame($this->day('L-02-29'), $term->nextBillingDay());
    }

    /**
     * A day of the leap year (`L`) or the common year after it (`C`), written `L-02-29`.
     *
     * @param  string  $day  The day, with its year written as a letter.
     */
    private function day(string $day): string
    {
        return str_replace(['L-', 'C-'], [sprintf('%04d-', $this->leapYear), sprintf('%04d-', $this->leapYear + 1)], $day);
    }
}
