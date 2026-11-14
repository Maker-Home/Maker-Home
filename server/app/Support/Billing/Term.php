<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\Memberships\PlanTerm;

/**
 * One term of something billed (docs/design.md PAY-33, PAY-44): its first day, which is a billing day
 * of the account, and its last, the day before the billing day one month or twelve months on. So a term
 * never moves the billing day, whatever its length: a change between monthly and yearly starts the new
 * length on a billing day and runs from there. Days are `Y-m-d` in the organization's time zone, both
 * ends included.
 */
final readonly class Term
{
    /** The last day it covers, `Y-m-d`. */
    public string $lastDay;

    /** How many days it covers, both ends included. */
    public int $days;

    /**
     * @param  BillingDay  $billingDay  The account's billing day.
     * @param  PlanTerm  $length  Monthly or yearly.
     * @param  string  $firstDay  Its first day, `Y-m-d`: a billing day of the account.
     *
     * @throws \LogicException When the first day is not a billing day of the account.
     */
    public function __construct(
        public BillingDay $billingDay,
        public PlanTerm $length,
        public string $firstDay,
    ) {
        if (! $billingDay->isOn($firstDay)) {
            throw new \LogicException("A term starts on a billing day, and {$firstDay} is not one of the day counted from {$billingDay->countedFrom}.");
        }
        $this->lastDay = self::addDays($billingDay->monthsAfter($firstDay, self::months($length)), -1);
        $this->days = self::daysFrom($firstDay, $this->lastDay);
    }

    /**
     * The term that holds a day, for a term length counted from a term that began on or before it: the
     * term of a monthly plan that holds a day is found from any billing day before it, a yearly one from
     * the day its yearly terms began.
     *
     * @param  BillingDay  $billingDay  The account's billing day.
     * @param  PlanTerm  $length  Monthly or yearly.
     * @param  string  $startedOn  The first day of a term of this length on or before the day, `Y-m-d`.
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is before the term given, or a day is not `Y-m-d`.
     */
    public static function holding(BillingDay $billingDay, PlanTerm $length, string $startedOn, string $day): self
    {
        BillingDay::parts($startedOn);
        BillingDay::parts($day);
        if ($day < $startedOn) {
            throw new \LogicException("{$day} is before the term counted from {$startedOn}.");
        }
        $term = new self($billingDay, $length, $startedOn);
        while (! $term->covers($day)) {
            $term = $term->following();
        }

        return $term;
    }

    /**
     * The term after this one, of the same length.
     */
    public function following(): self
    {
        return new self($this->billingDay, $this->length, $this->nextBillingDay());
    }

    /**
     * The billing day the next term begins on, the day after the last.
     */
    public function nextBillingDay(): string
    {
        return self::addDays($this->lastDay, 1);
    }

    /**
     * Whether the term covers a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function covers(string $day): bool
    {
        BillingDay::parts($day);

        return $day >= $this->firstDay && $day <= $this->lastDay;
    }

    /**
     * How many of the term's days are on or after a day: all of them from its first day, none from the
     * next billing day.
     *
     * @param  string  $day  The day, `Y-m-d`: a day of the term, or the next billing day.
     *
     * @throws \LogicException When the day is not `Y-m-d`, or is before the term or after the next billing day.
     */
    public function daysLeftFrom(string $day): int
    {
        BillingDay::parts($day);
        if ($day < $this->firstDay || $day > $this->nextBillingDay()) {
            throw new \LogicException("{$day} is not a day of the term from {$this->firstDay} to {$this->lastDay}, nor the day after it.");
        }

        return $day === $this->nextBillingDay() ? 0 : self::daysFrom($day, $this->lastDay);
    }

    /**
     * A day some whole days after another; a negative count goes back.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public static function addDays(string $day, int $days): string
    {
        return self::moment($day)->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * How many days run from one day through another, both included.
     *
     * @param  string  $first  The first day, `Y-m-d`.
     * @param  string  $last  The last day, `Y-m-d`, on or after the first.
     */
    private static function daysFrom(string $first, string $last): int
    {
        return (int) self::moment($first)->diff(self::moment($last))->days + 1;
    }

    /**
     * How many months a term of a length runs.
     *
     * @param  PlanTerm  $length  Monthly or yearly.
     */
    private static function months(PlanTerm $length): int
    {
        return match ($length) {
            PlanTerm::Monthly => 1,
            PlanTerm::Yearly => 12,
        };
    }

    /**
     * A day's midnight in UTC, which counts whole days with no clock change between them.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function moment(string $day): \DateTimeImmutable
    {
        BillingDay::parts($day);
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($moment === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $moment;
    }
}
