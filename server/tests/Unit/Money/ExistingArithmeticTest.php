<?php

declare(strict_types=1);

namespace Tests\Unit\Money;

use App\Enums\Memberships\PlanTerm;
use App\Services\InstructorPay\EarningFigures;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Memberships\Money;
use App\Support\Money\Allocation;
use App\Support\Money\Rounding;
use App\Support\Pricing\AmountShares;
use App\Support\Pricing\Millionths;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The one rule for money gives what the arithmetic it replaces gives, to the unit, over cases drawn from a
 * fixed seed: an amount off across lines (each line's price its weight and its limit, the largest first,
 * then by the line's facts, then by position), a class's earnings among its instructors (their percents,
 * no limits, the lowest row key first), a rate in millionths (half up), and part of a term (charged down,
 * given back up, and a change of plan's difference down on either side of nothing). A difference names its
 * case.
 */
final class ExistingArithmeticTest extends TestCase
{
    /** The seed the cases are drawn from, fixed so that every run draws the same. */
    private const int SEED = 4217;

    /** How many cases are drawn for each comparison. */
    private const int CASES = 20000;

    /** The currency of every amount here. */
    private const string CURRENCY = 'USD';

    /** The days in the span term starts are drawn from, counted from the first day the clock counts from. */
    private const int DAYS_DRAWN_FROM = 40000;

    public function test_an_amount_off_is_shared_across_lines_as_before(): void
    {
        $randomizer = new Randomizer(new Mt19937(self::SEED));
        for ($drawn = 0; $drawn < self::CASES; $drawn++) {
            $count = $randomizer->getInt(1, 8);
            $dearest = [3, 100, 10_000, Money::LARGEST][$randomizer->getInt(0, 3)];
            $prices = [];
            $facts = [];
            for ($position = 0; $position < $count; $position++) {
                $prices[$position] = $randomizer->getInt(1, $dearest);
                $facts[$position] = ['', 'seat', 'materials', 'taxed'][$randomizer->getInt(0, 3)];
            }
            $amount = $randomizer->getInt(1, intdiv(array_sum($prices) * 6, 5) + 1);
            $order = array_keys($prices);
            usort($order, static fn (int $one, int $other): int => [$prices[$other], $facts[$one], $one] <=> [$prices[$one], $facts[$other], $other]);

            $before = AmountShares::of($amount, $prices, $facts);
            $now = $this->shares(Allocation::of(new Money($amount, self::CURRENCY), $prices, $order, $prices));

            $this->assertSame($before, $now, 'Case: '.json_encode(['amount' => $amount, 'prices' => $prices, 'facts' => $facts], JSON_THROW_ON_ERROR));
        }
    }

    public function test_a_class_earnings_are_divided_among_instructors_as_before(): void
    {
        $randomizer = new Randomizer(new Mt19937(self::SEED));
        for ($drawn = 0; $drawn < self::CASES; $drawn++) {
            $count = $randomizer->getInt(1, 6);
            $keys = [];
            while (count($keys) < $count) {
                $keys[$randomizer->getInt(1, 500)] = true;
            }
            $percents = [];
            $left = 100;
            foreach ($randomizer->shuffleArray(array_keys($keys)) as $index => $key) {
                $percents[$key] = $index === $count - 1 ? $left : $randomizer->getInt(0, $left);
                $left -= $percents[$key];
            }
            $whole = $randomizer->getInt(0, [7, 1000, 100_000, Money::LARGEST][$randomizer->getInt(0, 3)]);
            $order = array_keys($percents);
            sort($order);

            $before = EarningFigures::divided($whole, $percents);
            $now = $this->shares(Allocation::of(new Money($whole, self::CURRENCY), $percents, $order));

            $this->assertSame($before, $now, 'Case: '.json_encode(['whole' => $whole, 'percents' => $percents], JSON_THROW_ON_ERROR));
        }
    }

    public function test_a_rate_in_millionths_is_rounded_half_up_as_before(): void
    {
        $randomizer = new Randomizer(new Mt19937(self::SEED));
        $cases = [[0, 0], [1, 500_000], [-1, 500_000], [3, 500_000], [-3, 500_000], [Money::LARGEST, Millionths::WHOLE], [-Money::LARGEST, 1]];
        for ($drawn = 0; $drawn < self::CASES; $drawn++) {
            $largest = [10, 1000, Money::LARGEST][$randomizer->getInt(0, 2)];
            $rate = $randomizer->getInt(0, 1) === 0 ? $randomizer->getInt(0, 20) * 50_000 : $randomizer->getInt(0, Millionths::WHOLE);
            $cases[] = [$randomizer->getInt(-$largest, $largest), $rate];
        }

        foreach ($cases as [$amount, $rate]) {
            $this->assertSame(
                Millionths::shareOf($amount, $rate),
                (new Money($amount, self::CURRENCY))->fraction($rate, Millionths::WHOLE, Rounding::HalfUp)->amount,
                "Case: an amount of {$amount} at {$rate} millionths.",
            );
        }
    }

    public function test_part_of_a_term_is_charged_down_and_given_back_up_as_before(): void
    {
        $randomizer = new Randomizer(new Mt19937(self::SEED));
        $start = new \DateTimeImmutable('@0');
        for ($drawn = 0; $drawn < self::CASES; $drawn++) {
            $firstDay = $start->modify('+'.$randomizer->getInt(0, self::DAYS_DRAWN_FROM).' days')->format('Y-m-d');
            $length = $randomizer->getInt(0, 1) === 0 ? PlanTerm::Monthly : PlanTerm::Yearly;
            $term = new Term(new BillingDay($firstDay), $length, $firstDay);
            $fromDay = Term::addDays($term->firstDay, $randomizer->getInt(0, $term->days));
            $days = $term->daysLeftFrom($fromDay);
            $largest = [10, 10_000, Money::LARGEST][$randomizer->getInt(0, 2)];
            $old = new Money($randomizer->getInt(0, $largest), self::CURRENCY);
            $new = new Money($randomizer->getInt(0, $largest), self::CURRENCY);
            $named = "Case: a {$length->value} term from {$firstDay}, from {$fromDay}, {$old->amount} to {$new->amount}.";

            $this->assertSame(Proration::partTerm($term, $fromDay, $old)->amount->amount, $old->fraction($days, $term->days, Rounding::Floor)->amount, $named);
            $this->assertSame(Proration::unused($term, $fromDay, $old)->amount->amount, $old->fraction($days, $term->days, Rounding::Ceiling)->amount, $named);
            $this->assertSame(
                Proration::change($term, $fromDay, $old, $new, $length)->difference->amount,
                $new->minus($old)->fraction($days, $term->days, Rounding::Floor)->amount,
                $named,
            );
        }
    }

    /**
     * The parts' amounts by key.
     *
     * @param  array<array-key, Money>  $parts  The parts.
     * @return array<array-key, int>
     */
    private function shares(array $parts): array
    {
        return array_map(static fn (Money $part): int => $part->amount, $parts);
    }
}
