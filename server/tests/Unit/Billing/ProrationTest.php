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
 * Proration by the day (docs/design.md PAY-38, PAY-42, PAY-43): a change of plan on the first, a middle
 * and the last day of a term and on the next billing day, between monthly and yearly, with prices of one
 * minor unit, rounded once in the member's favor; the part of a term up to the next billing day; and the
 * part of a term not used. The sample term is a monthly one of 30 days from the 10th of April of a
 * common year after this one.
 */
final class ProrationTest extends TestCase
{
    /** The currency of every amount here. */
    private const string CURRENCY = 'USD';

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

    public function test_monthly_to_yearly_at_once_prices_the_new_plan_by_its_own_year(): void
    {
        $change = Proration::change($this->term(), $this->day('C-04-20'), $this->money(3000), $this->money(30000), PlanTerm::Yearly);

        $this->assertSame(20, $change->credit->days);
        $this->assertSame(2000, $change->credit->amount->amount);
        $this->assertSame(365, $change->charge->termDays, 'The year from the same billing day holds no leap day.');
        $this->assertSame(30000, $change->charge->termPrice->amount);
        // 30000 * 20 / 365 is 1643.84 and 2000 less that is 356.16 owed to the member, rounded in their favor to 357.
        $this->assertSame(-357, $change->difference->amount);
        $this->assertSame(1643, $change->charge->amount->amount);
        $this->assertTwoLinesAddUp($change);
    }

    public function test_monthly_to_yearly_on_the_next_billing_day_prorates_to_nothing(): void
    {
        $change = Proration::change($this->term(), $this->term()->nextBillingDay(), $this->money(3000), $this->money(30000), PlanTerm::Yearly);

        $this->assertSame([0, 0, 0], [$change->credit->amount->amount, $change->charge->amount->amount, $change->difference->amount]);
    }

    public function test_yearly_to_monthly_at_once_prices_the_new_plan_by_its_own_month(): void
    {
        $billingDay = new BillingDay($this->day('C-04-10'));
        $year = new Term($billingDay, PlanTerm::Yearly, $this->day('C-04-10'));

        $change = Proration::change($year, Term::addDays($year->firstDay, 335), $this->money(36500), $this->money(3000), PlanTerm::Monthly);

        $this->assertSame(30, $change->credit->days);
        $this->assertSame(3000, $change->credit->amount->amount, '36500 for 365 days is 100 a day.');
        $this->assertSame(30, $change->charge->termDays);
        $this->assertSame(3000, $change->charge->amount->amount);
        $this->assertSame(0, $change->difference->amount);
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
     * A day of the first common year after this one, written `C-04-10`.
     *
     * @param  string  $day  The day, with its year written as a letter.
     */
    private function day(string $day): string
    {
        $year = (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y') + 1;
        while (checkdate(2, 29, $year) || checkdate(2, 29, $year + 1)) {
            $year++;
        }

        return str_replace('C-', sprintf('%04d-', $year), $day);
    }
}
