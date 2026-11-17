<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use App\Enums\Memberships\PlanTerm;
use App\Support\Billing\BillingDay;
use App\Support\Billing\ProratedChange;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Proration by the day (docs/design.md PAY-38, PAY-42, PAY-43, PAY-44): a change of plan on the first, a
 * middle and the last day of a term and on the next billing day, between monthly and yearly on any day with
 * a whole new term from that day, with prices of one minor unit, rounded once in the member's favor; the
 * part of a term up to the next billing day; and the part of a term not used. The sample term is a monthly
 * one of 30 days from the 10th of April of a year that holds no leap day, nor does the next.
 */
final class ProrationTest extends TestCase
{
    /** The currency of every amount here. */
    private const string CURRENCY = 'USD';

    /** The sample year, which holds no leap day, nor does the year after it. */
    private const int COMMON_YEAR = 2029;

    /**
     * A change of plan within the sample term: the day of the change as days after the term's first,
     * the old and the new price, and the credit, the charge and the difference expected.
     *
     * @return array<string, array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int}>
     */
    public static function changes(): array
    {
        return [
            'on the first day, the whole term' => [0, 3000, 4500, 30, 3000, 4500, 1500],
            'part way, exactly' => [7, 3000, 4500, 23, 2300, 3450, 1150],
            'on the last day, one day' => [29, 3000, 4500, 1, 100, 150, 50],
            'on the next billing day, nothing' => [30, 3000, 4500, 0, 0, 0, 0],
            'up, rounded once in the member\'s favor' => [23, 1000, 2000, 7, 234, 467, 233],
            'down, rounded once in the member\'s favor' => [23, 1000, 500, 7, 234, 117, -117],
            'to the same price, nothing to pay' => [23, 1000, 1000, 7, 234, 234, 0],
            'a price of one minor unit' => [23, 1, 1, 7, 1, 1, 0],
            'from one minor unit to two' => [23, 1, 2, 7, 1, 1, 0],
            'from nothing' => [10, 0, 3000, 20, 0, 2000, 2000],
            'to nothing' => [10, 3000, 0, 20, 2000, 0, -2000],
        ];
    }

    #[DataProvider('changes')]
    public function test_a_change_of_plan_within_a_term(int $dayOfChange, int $oldPrice, int $newPrice, int $days, int $credit, int $charge, int $difference): void
    {
        $term = $this->term();

        $change = Proration::change($term, Term::addDays($term->firstDay, $dayOfChange), $this->money($oldPrice), $this->money($newPrice), PlanTerm::Monthly);

        $this->assertSame($days, $change->credit->days);
        $this->assertSame($days, $change->charge->days);
        $this->assertSame([$credit, $charge, $difference], [$change->credit->amount->amount, $change->charge->amount->amount, $change->difference->amount]);
        $this->assertTwoLinesAddUp($change);
        $this->assertSame([$oldPrice, 30], [$change->credit->termPrice->amount, $change->credit->termDays], 'The credit says the rate it was worked from.');
        $this->assertSame([$newPrice, 30], [$change->charge->termPrice->amount, $change->charge->termDays]);
    }

    public function test_the_difference_is_rounded_once_and_not_each_line_on_its_own(): void
    {
        $change = Proration::change($this->term(), $this->day('C-05-03'), $this->money(1000), $this->money(2000), PlanTerm::Monthly);

        // 2000 * 7 / 30 less 1000 * 7 / 30 is 233.33: rounded once it is 233; each line rounded apart, 466 less 234, it would be 232.
        $this->assertSame(233, $change->difference->amount);
    }

    public function test_the_lines_name_the_days_they_are_for(): void
    {
        $change = Proration::change($this->term(), $this->day('C-05-03'), $this->money(1000), $this->money(2000), PlanTerm::Monthly);

        $this->assertSame([$this->day('C-05-03'), $this->day('C-05-09')], [$change->credit->firstDay, $change->credit->lastDay]);
        $this->assertSame([$this->day('C-05-03'), $this->day('C-05-09')], [$change->charge->firstDay, $change->charge->lastDay]);
        $nothing = Proration::change($this->term(), $this->day('C-05-10'), $this->money(1000), $this->money(2000), PlanTerm::Monthly);
        $this->assertSame([null, null], [$nothing->credit->firstDay, $nothing->credit->lastDay], 'Proration to nothing names no days.');
    }

    public function test_monthly_to_yearly_part_way_through_a_term_credits_the_days_left_and_charges_a_whole_year_from_the_day(): void
    {
        $change = Proration::change($this->term(), $this->day('C-04-20'), $this->money(3000), $this->money(30000), PlanTerm::Yearly);

        $this->assertSame([20, 2000], [$change->credit->days, $change->credit->amount->amount], '3000 * 20 / 30, credited.');
        $this->assertSame([30000, 365, 365], [$change->charge->amount->amount, $change->charge->days, $change->charge->termDays], 'The whole year, at the yearly price.');
        $this->assertSame([$this->day('C-04-20'), sprintf('%04d-04-19', self::COMMON_YEAR + 1)], [$change->charge->firstDay, $change->charge->lastDay], 'The year starts on the day of the change.');
        $this->assertSame(28000, $change->difference->amount);
        $this->assertTwoLinesAddUp($change);
    }

    public function test_yearly_to_monthly_part_way_through_the_year_gives_back_the_unused_days_less_a_month_from_the_day(): void
    {
        // Yearly 36000 from the first of February, changed to monthly 3000 on the first of August: 184 of 365
        // days unused, 36000 * 184 / 365 = 18147.95, credited as 18148; a month from the first of August is charged.
        $year = new Term(new BillingDay($this->day('C-02-01')), PlanTerm::Yearly, $this->day('C-02-01'));

        $change = Proration::change($year, $this->day('C-08-01'), $this->money(36000), $this->money(3000), PlanTerm::Monthly);

        $this->assertSame([365, 184, 18148], [$year->days, $change->credit->days, $change->credit->amount->amount]);
        $this->assertSame(18148, Proration::unused($year, $this->day('C-08-01'), $this->money(36000))->amount->amount, 'The same credit as the days not used.');
        $this->assertSame([3000, 31, $this->day('C-08-01'), $this->day('C-08-31')], [$change->charge->amount->amount, $change->charge->termDays, $change->charge->firstDay, $change->charge->lastDay]);
        $this->assertSame(-15148, $change->difference->amount, 'Below nothing: the member is owed.');
        $this->assertTwoLinesAddUp($change);
    }

    public function test_a_day_outside_the_term_or_two_currencies_for_a_change_of_term_length_are_still_a_callers_mistake(): void
    {
        $faults = [
            'a day outside the term' => fn (): ProratedChange => Proration::change($this->term(), $this->day('C-06-01'), $this->money(3000), $this->money(30000), PlanTerm::Yearly),
            'two currencies' => fn (): ProratedChange => Proration::change($this->term(), $this->day('C-04-20'), $this->money(3000), new Money(30000, 'EUR'), PlanTerm::Yearly),
            'a price below nothing' => fn (): ProratedChange => Proration::change($this->term(), $this->day('C-04-20'), $this->money(3000), $this->money(-1), PlanTerm::Yearly),
        ];
        foreach ($faults as $name => $fault) {
            try {
                $fault();
                $this->fail("{$name} was answered.");
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_monthly_to_yearly_on_the_next_billing_day_credits_nothing_and_charges_the_year(): void
    {
        $change = Proration::change($this->term(), $this->term()->nextBillingDay(), $this->money(3000), $this->money(30000), PlanTerm::Yearly);

        $this->assertSame([0, 30000, 30000], [$change->credit->amount->amount, $change->charge->amount->amount, $change->difference->amount]);
        $this->assertSame([30000, 365], [$change->charge->termPrice->amount, $change->charge->termDays], 'The new line names the year it was worked from.');
        $this->assertSame($this->term()->nextBillingDay(), $change->charge->firstDay);
    }

    public function test_a_change_of_term_length_on_the_first_day_of_a_term_credits_the_whole_term(): void
    {
        $term = $this->term();

        $change = Proration::change($term, $term->firstDay, $this->money(3000), $this->money(30000), PlanTerm::Yearly);

        $this->assertSame([3000, 27000], [$change->credit->amount->amount, $change->difference->amount]);
    }

    public function test_the_charge_line_of_a_change_carries_the_credits_rounding(): void
    {
        $change = Proration::change($this->term(), $this->day('C-05-03'), $this->money(1000), $this->money(2000), PlanTerm::Monthly);

        // 2000 * 7 / 30 is 466.67, which alone would round down to 466; the line is the credit, 234, plus
        // the difference rounded once, 233, so it reads 467: the next unit up, as its header says.
        $this->assertSame([234, 467, 233], [$change->credit->amount->amount, $change->charge->amount->amount, $change->difference->amount]);
        $this->assertSame(intdiv(2000 * 7, 30) + 1, $change->charge->amount->amount);
    }

    public function test_the_part_of_a_term_up_to_the_next_billing_day_is_rounded_down(): void
    {
        $term = $this->term();

        $this->assertSame(3000, Proration::partTerm($term, $term->firstDay, $this->money(3000))->amount->amount, 'From the first day, the whole price.');
        $this->assertSame(0, Proration::partTerm($term, $term->nextBillingDay(), $this->money(3000))->amount->amount, 'From the next billing day, nothing.');
        $part = Proration::partTerm($term, $this->day('C-05-03'), $this->money(1000));
        $this->assertSame([233, 7, 30], [$part->amount->amount, $part->days, $part->termDays], '1000 * 7 / 30 is 233.33.');
        $this->assertSame(0, Proration::partTerm($term, $this->day('C-05-03'), $this->money(1))->amount->amount, 'A minor unit for a week of a month is nothing charged.');
        $this->assertSame(1, Proration::partTerm($term, $term->firstDay, $this->money(1))->amount->amount);
    }

    public function test_the_part_of_a_term_up_to_a_day_inside_it_is_charged_rounded_down(): void
    {
        $term = $this->term();

        $this->assertSame(3000, Proration::partTermThrough($term, $term->firstDay, $term->lastDay, $this->money(3000))->amount->amount, 'The whole term, the whole price.');
        $part = Proration::partTermThrough($term, $term->firstDay, Term::addDays($term->firstDay, 6), $this->money(1000));
        $this->assertSame([233, 7, 30, $term->firstDay, Term::addDays($term->firstDay, 6)], [$part->amount->amount, $part->days, $part->termDays, $part->firstDay, $part->lastDay], '1000 * 7 / 30 is 233.33.');
        $this->assertSame(1, Proration::partTermThrough($term, $term->firstDay, $term->firstDay, $this->money(30))->days, 'One day, its first and its last.');
        foreach ([[$term->lastDay, $term->firstDay], [$term->firstDay, $term->nextBillingDay()]] as [$first, $last]) {
            try {
                Proration::partTermThrough($term, $first, $last, $this->money(3000));
                $this->fail("{$first} to {$last} was priced.");
            } catch (\LogicException) {
            }
        }
    }

    public function test_the_part_of_a_term_not_used_is_rounded_up(): void
    {
        $term = $this->term();

        $unused = Proration::unused($term, $this->day('C-05-03'), $this->money(1000));
        $this->assertSame([234, 7], [$unused->amount->amount, $unused->days]);
        $this->assertSame(1, Proration::unused($term, $this->day('C-05-03'), $this->money(1))->amount->amount, 'A minor unit for a week of a month is one given back.');
        $this->assertSame(0, Proration::unused($term, $term->nextBillingDay(), $this->money(3000))->amount->amount);
        $this->assertSame(3000, Proration::unused($term, $term->firstDay, $this->money(3000))->amount->amount);
    }

    public function test_a_change_in_a_short_month_counts_its_own_days(): void
    {
        $billingDay = new BillingDay($this->day('C-01-31'));
        $february = new Term($billingDay, PlanTerm::Monthly, $this->day('C-02-28'));

        $change = Proration::change($february, $this->day('C-03-16'), $this->money(3100), $this->money(6200), PlanTerm::Monthly);

        $this->assertSame([31, 15], [$february->days, $change->credit->days]);
        $this->assertSame([1500, 3000, 1500], [$change->credit->amount->amount, $change->charge->amount->amount, $change->difference->amount]);
    }

    public function test_two_currencies_are_refused(): void
    {
        $this->expectException(\LogicException::class);

        Proration::change($this->term(), $this->day('C-04-20'), $this->money(3000), new Money(3000, 'EUR'), PlanTerm::Monthly);
    }

    public function test_a_price_below_nothing_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        Proration::partTerm($this->term(), $this->day('C-04-20'), $this->money(-1));
    }

    public function test_a_change_to_a_new_price_below_nothing_is_refused_before_any_arithmetic(): void
    {
        foreach ([[3000, -3000], [-3000, 3000], [0, -1]] as [$old, $new]) {
            try {
                Proration::change($this->term(), $this->day('C-04-20'), $this->money($old), $this->money($new), PlanTerm::Monthly);
                $this->fail("A change from {$old} to {$new} was priced.");
            } catch (\LogicException $refused) {
                $this->assertSame('A price is never below nothing.', $refused->getMessage());
            }
        }
    }

    public function test_an_amount_too_large_to_count_is_refused_rather_than_turned_into_a_float(): void
    {
        $this->expectException(\LogicException::class);

        Proration::change($this->term(), $this->day('C-04-20'), $this->money(PHP_INT_MAX), $this->money(PHP_INT_MAX), PlanTerm::Monthly);
    }

    public function test_a_day_outside_the_term_is_refused(): void
    {
        $this->expectException(\LogicException::class);

        Proration::partTerm($this->term(), $this->day('C-04-09'), $this->money(3000));
    }

    /**
     * Assert the charge less the credit is the difference, to the minor unit.
     *
     * @param  ProratedChange  $change  The change.
     */
    private function assertTwoLinesAddUp(ProratedChange $change): void
    {
        $this->assertSame($change->difference->amount, $change->charge->amount->amount - $change->credit->amount->amount);
        $this->assertGreaterThanOrEqual(0, $change->charge->amount->amount);
        $this->assertSame(self::CURRENCY, $change->difference->currency);
    }

    /**
     * The sample term: monthly, from the 10th of April, 30 days.
     */
    private function term(): Term
    {
        return new Term(new BillingDay($this->day('C-04-10')), PlanTerm::Monthly, $this->day('C-04-10'));
    }

    /**
     * An amount in the currency of every amount here.
     *
     * @param  int  $amount  The minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, self::CURRENCY);
    }

    /**
     * A day of the sample year, written `C-04-10`.
     *
     * @param  string  $day  The day, with its year written as a letter.
     */
    private function day(string $day): string
    {
        return str_replace('C-', sprintf('%04d-', self::COMMON_YEAR), $day);
    }
}
