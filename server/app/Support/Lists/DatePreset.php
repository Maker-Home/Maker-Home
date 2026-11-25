<?php

declare(strict_types=1);

namespace App\Support\Lists;

/**
 * A range of whole days asked for by name, in place of its first and last day (docs/design.md ADM-1,
 * REP-3, REP-5): counted from today in the organization's time zone when a list is read, or from the day a
 * report is run for, so a saved view or a schedule of "this month" covers the month it is read in. It is
 * one string of {@see self::PATTERN}: `today` or `yesterday`; `last<N>Days`, `last<N>Weeks`,
 * `last<N>Months` or `last<N>Years`, N from 1 to 999, the unit always plural; a period to date,
 * `weekToDate` to `yearToDate`; the whole period, `thisWeek` to `thisYear`; or the whole one before it,
 * `lastWeek` to `lastYear`. A week runs Sunday to Saturday and a quarter is a calendar quarter. Both of
 * its days are included.
 */
final readonly class DatePreset
{
    /** Every value taken, as the contract states it. */
    public const string PATTERN = '^(today|yesterday|(this|last)(Week|Month|Quarter|Year)|(week|month|quarter|year)ToDate|last[1-9][0-9]{0,2}(Days|Weeks|Months|Years))$';

    /**
     * @param  string  $value  The preset as sent and kept.
     * @param  string  $period  `today`, `yesterday`, `count`, `toDate`, `this` or `last`.
     * @param  string  $unit  `Day`, `Week`, `Month`, `Quarter` or `Year`; `Day` for today and yesterday.
     * @param  int  $count  How many units a count covers; 1 for every other value.
     */
    private function __construct(
        public string $value,
        private string $period,
        private string $unit,
        private int $count,
    ) {}

    /**
     * The preset a value names; null where it names none.
     *
     * @param  string  $value  The value as sent.
     */
    public static function tryParse(string $value): ?self
    {
        if (preg_match('/'.self::PATTERN.'/', $value) !== 1) {
            return null;
        }
        if ($value === 'today' || $value === 'yesterday') {
            return new self($value, $value, 'Day', 1);
        }
        if (preg_match('/^last([0-9]+)(Day|Week|Month|Year)s$/', $value, $match) === 1) {
            return new self($value, 'count', $match[2], (int) $match[1]);
        }
        if (preg_match('/^(week|month|quarter|year)ToDate$/', $value, $match) === 1) {
            return new self($value, 'toDate', ucfirst($match[1]), 1);
        }
        $period = str_starts_with($value, 'this') ? 'this' : 'last';

        return new self($value, $period, substr($value, 4), 1);
    }

    /**
     * The first and the last day it covers, both included, for a day taken as today: found by calendar
     * arithmetic alone, so no clock and no time zone enters.
     *
     * @param  string  $today  The day taken as today, `Y-m-d`.
     * @return array{0: string, 1: string} The first day and the last, `Y-m-d`.
     *
     * @throws \InvalidArgumentException When the day is not `Y-m-d`.
     */
    public function days(string $today): array
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $today, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $today) {
            throw new \InvalidArgumentException("{$today} is not a day written Y-m-d.");
        }
        $start = self::startOf($day, $this->unit);
        $before = self::startOf($start->modify('-1 day'), $this->unit);
        [$from, $until] = match ($this->period) {
            'today' => [$day, $day],
            'yesterday' => [$day->modify('-1 day'), $day->modify('-1 day')],
            'count' => [$this->countedFrom($day), $day],
            'toDate' => [$start, $day],
            'this' => [$start, self::endOf($start, $this->unit)],
            default => [$before, self::endOf($before, $this->unit)],
        };

        return [$from->format('Y-m-d'), $until->format('Y-m-d')];
    }

    /**
     * The first day of a count: N days or weeks back, today counted as the first of them; or the day after
     * the day N months or years before, that month's last day taken where it lacks today's day.
     *
     * @param  \DateTimeImmutable  $day  Today.
     */
    private function countedFrom(\DateTimeImmutable $day): \DateTimeImmutable
    {
        if ($this->unit === 'Day' || $this->unit === 'Week') {
            $days = ($this->unit === 'Day' ? 1 : 7) * $this->count - 1;

            return $day->modify("-{$days} days");
        }
        $months = ($this->unit === 'Month' ? 1 : 12) * $this->count;
        $index = (int) $day->format('Y') * 12 + (int) $day->format('n') - 1 - $months;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $length = (int) $day->setDate($year, $month, 1)->format('t');

        return $day->setDate($year, $month, min((int) $day->format('j'), $length))->modify('+1 day');
    }

    /**
     * The first day of the week (from Sunday), month, quarter or year a day is in.
     *
     * @param  \DateTimeImmutable  $day  The day.
     * @param  string  $unit  `Week`, `Month`, `Quarter` or `Year`.
     */
    private static function startOf(\DateTimeImmutable $day, string $unit): \DateTimeImmutable
    {
        $year = (int) $day->format('Y');
        $month = (int) $day->format('n');

        return match ($unit) {
            'Week' => $day->modify('-'.$day->format('w').' days'),
            'Month' => $day->setDate($year, $month, 1),
            'Quarter' => $day->setDate($year, intdiv($month - 1, 3) * 3 + 1, 1),
            default => $day->setDate($year, 1, 1),
        };
    }

    /**
     * The last day of the period that starts on a day.
     *
     * @param  \DateTimeImmutable  $start  The period's first day.
     * @param  string  $unit  `Week`, `Month`, `Quarter` or `Year`.
     */
    private static function endOf(\DateTimeImmutable $start, string $unit): \DateTimeImmutable
    {
        return match ($unit) {
            'Week' => $start->modify('+6 days'),
            'Month' => $start->modify('+1 month -1 day'),
            'Quarter' => $start->modify('+3 months -1 day'),
            default => $start->modify('+1 year -1 day'),
        };
    }
}
