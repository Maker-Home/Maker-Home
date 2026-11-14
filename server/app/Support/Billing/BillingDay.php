<?php

declare(strict_types=1);

namespace App\Support\Billing;

/**
 * An account's billing day (docs/design.md PAY-33, D78): the day of the month it is charged on, counted
 * from one day, the anniversary of the day the member signed up. In a month too short to have that day
 * it falls on the month's last day, and in the next month that has it, it is that day again, so a day
 * counted from the 31st is the 28th or 29th of February and the 31st of March. A yearly term comes round
 * on the same date each year, which is the same rule twelve months on.
 *
 * Days are `Y-m-d` in the organization's time zone, and the rule is pure: it reads no clock and keeps
 * nothing.
 */
final readonly class BillingDay
{
    /** The day of the month it is counted from, 1 to 31. */
    public int $dayOfMonth;

    /**
     * @param  string  $countedFrom  The day it is counted from, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function __construct(public string $countedFrom)
    {
        [, , $day] = self::parts($countedFrom);
        $this->dayOfMonth = $day;
    }

    /**
     * The billing day in one month.
     *
     * @param  int  $year  The year.
     * @param  int  $month  The month, 1 to 12.
     * @return string The day, `Y-m-d`.
     *
     * @throws \LogicException When the month is not 1 to 12.
     */
    public function inMonth(int $year, int $month): string
    {
        if ($month < 1 || $month > 12) {
            throw new \LogicException("{$month} is not a month.");
        }

        return sprintf('%04d-%02d-%02d', $year, $month, min($this->dayOfMonth, self::daysInMonth($year, $month)));
    }

    /**
     * Whether a day is a billing day of this account.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function isOn(string $day): bool
    {
        [$year, $month] = self::parts($day);

        return $this->inMonth($year, $month) === $day;
    }

    /**
     * The first billing day on or after a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The billing day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function onOrAfter(string $day): string
    {
        [$year, $month] = self::parts($day);
        $inMonth = $this->inMonth($year, $month);

        return $inMonth >= $day ? $inMonth : $this->monthsAfter($inMonth, 1);
    }

    /**
     * The last billing day on or before a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The billing day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function onOrBefore(string $day): string
    {
        [$year, $month] = self::parts($day);
        $inMonth = $this->inMonth($year, $month);

        return $inMonth <= $day ? $inMonth : $this->monthsAfter($inMonth, -1);
    }

    /**
     * The billing day some whole months after the month of a day: twelve for the next yearly date. It is
     * counted by months from the day's month and never by days, so the 28th of February counted from the
     * 31st is followed by the 31st of March.
     *
     * @param  string  $day  A day in the month to count from, `Y-m-d`.
     * @param  int  $months  How many months on; a negative count goes back.
     * @return string The billing day, `Y-m-d`.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function monthsAfter(string $day, int $months): string
    {
        [$year, $month] = self::parts($day);
        $index = $year * 12 + ($month - 1) + $months;

        return $this->inMonth(intdiv($index, 12), $index % 12 + 1);
    }

    /**
     * The year, month and day of a day. The day is the whole text: nothing before it and nothing after
     * it, not even a line feed.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array{0: int, 1: int, 2: int}
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public static function parts(string $day): array
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $match) !== 1 || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return [(int) $match[1], (int) $match[2], (int) $match[3]];
    }

    /**
     * How many days a month has.
     *
     * @param  int  $year  The year.
     * @param  int  $month  The month, 1 to 12.
     */
    private static function daysInMonth(int $year, int $month): int
    {
        return (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new \DateTimeZone('UTC')))->format('t');
    }
}
