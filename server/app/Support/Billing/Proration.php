<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\Memberships\PlanTerm;
use App\Support\Memberships\Money;

/**
 * Proration, the one piece of arithmetic that turns part of a term into money (docs/design.md PAY-38,
 * PAY-42, PAY-43, PAY-44, D47, D306): a change of plan part way through a term, of the same term length or
 * between monthly and yearly; a service taken part way through, charged for the days up to the next billing
 * day (PAY-33); and a service ended part way through, the days not used.
 *
 * By the day: a price for a term times the share of the term's days in question. Amounts are whole
 * minor units of one currency, worked out exactly and rounded once, at the end, in the member's favor:
 * an amount the member pays down, an amount the member is given back up. A change of plan is two lines,
 * the old plan's credit and the new plan's charge, and the difference between them is what is rounded:
 * the credit is rounded up and the charge is the credit plus that difference, so the two lines add up to
 * the once-rounded difference exactly, and the charge line may read one minor unit above its own share.
 * A change of term length starts a whole new term on the day of the change, which becomes the billing day
 * (PAY-44): the charge is the new plan's price for that whole term. A day from which nothing is left of
 * the term, the next billing day, prorates to nothing; the first day of the term prorates to the whole
 * price.
 *
 * Pure: it reads no clock and keeps nothing. Every count is an integer and never a float, and a product
 * too large for one is refused rather than rounded.
 */
final readonly class Proration
{
    /**
     * A change of plan from a day of a term (PAY-38): the old plan's price for the term times the share
     * of its days from the change on, credited. Of the same term length, the new plan's price for a term
     * of that length times the same share is charged. Between monthly and yearly (PAY-44), the new plan's
     * price for a whole term of its own length from the day of the change is charged, since that day
     * starts the new term and becomes the billing day.
     *
     * The charge line is the credit plus the difference, which is what is rounded, so it carries the
     * credit's rounding: of the same term length it may read one minor unit above the new price times the
     * days over the term's days, and the two lines still add up to the once-rounded difference exactly.
     *
     * @param  Term  $term  The term the member has paid for, on the old plan.
     * @param  string  $changeDay  The first day on the new plan, `Y-m-d`: a day of the term, or the next
     *                             billing day.
     * @param  Money  $oldPrice  The old plan's price for a whole term.
     * @param  Money  $newPrice  The new plan's price for a whole term of its own length.
     * @param  PlanTerm  $newLength  The new plan's term length.
     *
     * @throws \LogicException When the day is outside the term and is not the next billing day, the
     *                         currencies differ, a price is below nothing, or a product is too large to
     *                         count: each a caller's mistake, never an answer.
     */
    public static function change(Term $term, string $changeDay, Money $oldPrice, Money $newPrice, PlanTerm $newLength): ProratedChange
    {
        self::sameCurrency($oldPrice, $newPrice);
        self::notBelowNothing($oldPrice);
        self::notBelowNothing($newPrice);
        $days = $term->daysLeftFrom($changeDay);
        $credit = self::line($term, $changeDay, $days, $oldPrice, true);
        if ($newLength !== $term->length) {
            $newTerm = new Term(new BillingDay($changeDay), $newLength, $changeDay);
            $charge = new ProratedLine($newPrice, $newPrice, $newTerm->days, $newTerm->days, $newTerm->firstDay, $newTerm->lastDay);

            return new ProratedChange($credit, $charge, new Money($newPrice->amount - $credit->amount->amount, $newPrice->currency));
        }
        // Both prices are for a term of the same days, so the exact difference is days * (new - old) / term days.
        $difference = self::divide(self::multiply($days, $newPrice->amount - $oldPrice->amount), $term->days, false);
        $charge = new ProratedLine(
            new Money($credit->amount->amount + $difference, $newPrice->currency),
            $newPrice,
            $term->days,
            $days,
            $credit->firstDay,
            $credit->lastDay,
        );

        return new ProratedChange($credit, $charge, new Money($difference, $newPrice->currency));
    }

    /**
     * The part of a term from a day to its end, charged (PAY-33): a service taken part way through, so
     * that it falls into step with the billing day. Rounded down.
     *
     * @param  Term  $term  The term, of the thing's own length.
     * @param  string  $fromDay  The first day charged for, `Y-m-d`: a day of the term, or the next billing day.
     * @param  Money  $price  The price of a whole term.
     *
     * @throws \LogicException When the day is outside the term, the price is below nothing, or a product
     *                         is too large to count.
     */
    public static function partTerm(Term $term, string $fromDay, Money $price): ProratedLine
    {
        return self::line($term, $fromDay, $term->daysLeftFrom($fromDay), $price, false);
    }

    /**
     * The part of a term from one day to another, charged (PAY-33, MEM-9): a term that its membership's
     * end falls inside, billed up to that end. Rounded down.
     *
     * @param  Term  $term  The term, of the thing's own length.
     * @param  string  $fromDay  The first day charged for, `Y-m-d`: a day of the term.
     * @param  string  $lastDay  The last day charged for, `Y-m-d`: a day of the term on or after the first.
     * @param  Money  $price  The price of a whole term.
     *
     * @throws \LogicException When a day is outside the term, the last is before the first, the price is
     *                         below nothing, or a product is too large to count.
     */
    public static function partTermThrough(Term $term, string $fromDay, string $lastDay, Money $price): ProratedLine
    {
        if ($lastDay < $fromDay || $lastDay > $term->lastDay) {
            throw new \LogicException("{$fromDay} to {$lastDay} is not a span of the term from {$term->firstDay} to {$term->lastDay}.");
        }
        self::notBelowNothing($price);
        $days = $term->daysLeftFrom($fromDay) - $term->daysLeftFrom(Term::addDays($lastDay, 1));

        return new ProratedLine(
            new Money(self::divide(self::multiply($price->amount, $days), $term->days, false), $price->currency),
            $price,
            $term->days,
            $days,
            $fromDay,
            $lastDay,
        );
    }

    /**
     * The part of a paid term from a day to its end, given back: a service ended part way through.
     * Rounded up.
     *
     * @param  Term  $term  The term paid for.
     * @param  string  $fromDay  The first day not used, `Y-m-d`: a day of the term, or the next billing day.
     * @param  Money  $price  The price paid for the whole term.
     *
     * @throws \LogicException When the day is outside the term, the price is below nothing, or a product
     *                         is too large to count.
     */
    public static function unused(Term $term, string $fromDay, Money $price): ProratedLine
    {
        return self::line($term, $fromDay, $term->daysLeftFrom($fromDay), $price, true);
    }

    /**
     * A price for some of a term's days, rounded once.
     *
     * @param  Term  $term  The term.
     * @param  string  $fromDay  The first of the days, `Y-m-d`.
     * @param  int  $days  How many days, from that day to the term's last.
     * @param  Money  $price  The price of the whole term.
     * @param  bool  $up  Whether to round up, for an amount given back; down for one paid.
     *
     * @throws \LogicException When the price is below nothing, or a product is too large to count.
     */
    private static function line(Term $term, string $fromDay, int $days, Money $price, bool $up): ProratedLine
    {
        self::notBelowNothing($price);

        return new ProratedLine(
            new Money(self::divide(self::multiply($price->amount, $days), $term->days, $up), $price->currency),
            $price,
            $term->days,
            $days,
            $days === 0 ? null : $fromDay,
            $days === 0 ? null : $term->lastDay,
        );
    }

    /**
     * Refuse a price below nothing.
     *
     * @param  Money  $price  The price.
     *
     * @throws \LogicException When it is below nothing.
     */
    private static function notBelowNothing(Money $price): void
    {
        if ($price->amount < 0) {
            throw new \LogicException('A price is never below nothing.');
        }
    }

    /**
     * Refuse two amounts of different currencies: one install bills in one.
     *
     * @param  Money  $first  One amount.
     * @param  Money  $second  The other.
     *
     * @throws \LogicException When the currencies differ.
     */
    private static function sameCurrency(Money $first, Money $second): void
    {
        if ($first->currency !== $second->currency) {
            throw new \LogicException("A proration is worked in one currency, and {$first->currency} is not {$second->currency}.");
        }
    }

    /**
     * Two integers multiplied, refused where the product does not fit in one.
     *
     * @param  int  $first  One factor.
     * @param  int  $second  The other.
     *
     * @throws \LogicException When the product is too large.
     */
    private static function multiply(int $first, int $second): int
    {
        if ($first !== 0 && abs($second) > intdiv(PHP_INT_MAX, abs($first))) {
            throw new \LogicException('An amount is too large to prorate.');
        }

        return $first * $second;
    }

    /**
     * An integer divided by a positive one, rounded up or down to a whole number, for a numerator of
     * either sign.
     *
     * @param  int  $numerator  What is divided.
     * @param  int  $denominator  What it is divided by, above nothing.
     * @param  bool  $up  Whether to round up; down otherwise.
     */
    private static function divide(int $numerator, int $denominator, bool $up): int
    {
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;
        if ($remainder === 0) {
            return $quotient;
        }
        // intdiv() rounds toward nothing, so a remainder means the exact value lies between this and the next whole number away from it.
        if ($up) {
            return $remainder > 0 ? $quotient + 1 : $quotient;
        }

        return $remainder < 0 ? $quotient - 1 : $quotient;
    }
}
