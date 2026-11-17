<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Enums\Memberships\PlanChangeDirection;
use App\Enums\Memberships\PlanTerm;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;

/**
 * Which way a change of plan goes (docs/design.md MEM-7, D306): from the sign of the proration's difference,
 * the term lengths breaking a tie, so monthly to yearly is up and yearly to monthly down even where the
 * difference is nothing.
 */
final class PlanChangeDirectionTest extends TestCase
{
    /** The sample year, which holds no leap day, nor does the year after it. */
    private const int COMMON_YEAR = 2029;

    public function test_a_dearer_plan_is_up_a_cheaper_one_down_and_the_same_price_the_same(): void
    {
        $this->assertSame(PlanChangeDirection::Up, $this->of(3000, 4500, PlanTerm::Monthly, 7));
        $this->assertSame(PlanChangeDirection::Down, $this->of(3000, 1500, PlanTerm::Monthly, 7));
        $this->assertSame(PlanChangeDirection::Same, $this->of(3000, 3000, PlanTerm::Monthly, 7));
    }

    public function test_a_difference_that_rounds_to_nothing_is_the_same_for_one_term_length(): void
    {
        $this->assertSame(PlanChangeDirection::Same, $this->of(3000, 3001, PlanTerm::Monthly, 29), 'One minor unit for one day rounds to nothing.');
    }

    public function test_monthly_to_yearly_is_up_and_yearly_to_monthly_down_whatever_the_figures(): void
    {
        $this->assertSame(PlanChangeDirection::Up, $this->of(3000, 30000, PlanTerm::Yearly, 7));
        $year = new Term(new BillingDay($this->firstDay()), PlanTerm::Yearly, $this->firstDay());
        $down = Proration::change($year, Term::addDays($this->firstDay(), 30), new Money(36000, 'USD'), new Money(3000, 'USD'), PlanTerm::Monthly);
        $this->assertSame(PlanChangeDirection::Down, PlanChangeDirection::of($down, PlanTerm::Yearly, PlanTerm::Monthly));
        $tie = Proration::change($this->term(), $this->term()->nextBillingDay(), new Money(0, 'USD'), new Money(0, 'USD'), PlanTerm::Yearly);
        $this->assertSame(PlanChangeDirection::Up, PlanChangeDirection::of($tie, PlanTerm::Monthly, PlanTerm::Yearly), 'A tie of monthly to yearly is up.');
        $this->assertSame(PlanChangeDirection::Down, PlanChangeDirection::of($tie, PlanTerm::Yearly, PlanTerm::Monthly), 'A tie of yearly to monthly is down.');
    }

    /**
     * Which way a change from one price to another of the sample term goes, a number of days into it.
     *
     * @param  int  $old  The old plan's price.
     * @param  int  $new  The new plan's price.
     * @param  PlanTerm  $length  The new plan's term length.
     * @param  int  $daysIn  How many days after the term's first the change is made.
     */
    private function of(int $old, int $new, PlanTerm $length, int $daysIn): PlanChangeDirection
    {
        $change = Proration::change($this->term(), Term::addDays($this->firstDay(), $daysIn), new Money($old, 'USD'), new Money($new, 'USD'), $length);

        return PlanChangeDirection::of($change, PlanTerm::Monthly, $length);
    }

    /**
     * The first day of the sample monthly term, the 10th of April, of 30 days.
     */
    private function firstDay(): string
    {
        return sprintf('%04d-04-10', self::COMMON_YEAR);
    }

    /**
     * The sample monthly term.
     */
    private function term(): Term
    {
        return new Term(new BillingDay($this->firstDay()), PlanTerm::Monthly, $this->firstDay());
    }
}
