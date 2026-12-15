<?php

declare(strict_types=1);

namespace App\Support\Calendar;

/**
 * One month of the calendar, as whole weeks from Sunday to Saturday, with the days that fill its first
 * and last week from the months beside it. Which days have something on is given; this decides nothing
 * about sessions. Every day is a date in the organization's time zone, as `$today` carries it.
 */
final readonly class CalendarMonth
{
    /** How a month is written in an address: year and month, `Y-m`. */
    public const string ADDRESS = 'Y-m';

    /**
     * @param  \DateTimeImmutable  $first  The first day of the month, at midnight.
     * @param  list<list<CalendarDay>>  $weeks  The weeks, each of seven days from Sunday.
     */
    private function __construct(
        public \DateTimeImmutable $first,
        public array $weeks,
    ) {}

    /**
     * The month that holds a day.
     *
     * @param  \DateTimeImmutable  $day  Any day of the month, in the organization's time zone.
     * @param  \DateTimeImmutable  $today  Now, in the organization's time zone.
     * @param  list<string>  $daysOn  The days that have something on, each as `Y-m-d`.
     */
    public static function of(\DateTimeImmutable $day, \DateTimeImmutable $today, array $daysOn = []): self
    {
        $first = $day->setDate((int) $day->format('Y'), (int) $day->format('n'), 1)->setTime(0, 0);
        $start = $first->modify('-'.$first->format('w').' days');
        $last = $first->modify('last day of this month');
        $end = $last->modify('+'.(6 - (int) $last->format('w')).' days');
        $todayDate = $today->format('Y-m-d');
        $on = array_fill_keys($daysOn, true);

        $weeks = [];
        $week = [];
        for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) {
            $key = $date->format('Y-m-d');
            $week[] = new CalendarDay($date, $date->format('Y-m') === $first->format('Y-m'), $key === $todayDate, isset($on[$key]));
            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }
        }

        return new self($first, $weeks);
    }

    /**
     * The month an address names, or today's month where it names none or is not a month.
     *
     * @param  ?string  $address  The month as `Y-m`, from the page's address; null for none.
     * @param  \DateTimeImmutable  $today  Now, in the organization's time zone.
     * @param  list<string>  $daysOn  The days that have something on, each as `Y-m-d`.
     */
    public static function fromAddress(?string $address, \DateTimeImmutable $today, array $daysOn = []): self
    {
        $day = $address === null ? false : \DateTimeImmutable::createFromFormat('!'.self::ADDRESS, $address, $today->getTimezone());
        if ($day === false || $day->format(self::ADDRESS) !== $address) {
            $day = $today;
        }

        return self::of($day, $today, $daysOn);
    }

    /**
     * The month's name and year, as its heading shows it.
     */
    public function title(): string
    {
        return $this->first->format('F Y');
    }

    /**
     * The month as an address writes it.
     */
    public function address(): string
    {
        return $this->first->format(self::ADDRESS);
    }

    /**
     * The month before, as an address writes it.
     */
    public function previous(): string
    {
        return $this->first->modify('-1 month')->format(self::ADDRESS);
    }

    /**
     * The month before, by name and year, for the arrow's label.
     */
    public function previousTitle(): string
    {
        return $this->first->modify('-1 month')->format('F Y');
    }

    /**
     * The month after, as an address writes it.
     */
    public function next(): string
    {
        return $this->first->modify('+1 month')->format(self::ADDRESS);
    }

    /**
     * The month after, by name and year, for the arrow's label.
     */
    public function nextTitle(): string
    {
        return $this->first->modify('+1 month')->format('F Y');
    }

    /**
     * The week that holds today, or the month's first week when today is not in it.
     *
     * @return list<CalendarDay>
     */
    public function currentWeek(): array
    {
        foreach ($this->weeks as $week) {
            foreach ($week as $day) {
                if ($day->today) {
                    return $week;
                }
            }
        }

        return $this->weeks[0];
    }
}
