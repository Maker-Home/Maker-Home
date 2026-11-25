<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * A preset of a range of days ({@see ListFilter::withPreset()}) as the list's bar says it to a person: the
 * days it covers today, worked out by the table the contract states for each value, and the calendar
 * quarters the bar offers by name. The server works the preset out itself when the list is read; these
 * days are for the person's eye alone and are never sent. A week runs Sunday to Saturday, a quarter is a
 * calendar quarter, and both days are included. A day is written as the bar writes days, "Oct 21", with
 * its year where it is not this year's.
 */
final readonly class PresetDays
{
    /** A day as the bar writes it, in today's year. */
    private const string DAY = 'M j';

    /** A day as the bar writes it, in another year. */
    private const string DAY_AND_YEAR = 'M j, Y';

    /**
     * The first and the last day a preset covers, both included, counted from today.
     *
     * @param  DatePreset  $preset  The preset.
     * @param  \DateTimeImmutable  $today  Today, at its start, in the organization's time zone.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public static function days(DatePreset $preset, \DateTimeImmutable $today): array
    {
        $start = self::startOf($today, $preset->unit);
        $before = self::startOf($start->modify('-1 day'), $preset->unit);

        return match ($preset->type) {
            DatePresetType::Today => [$today, $today],
            DatePresetType::Yesterday => [$today->modify('-1 day'), $today->modify('-1 day')],
            DatePresetType::Count => [self::countedFrom($preset, $today), $today],
            DatePresetType::ToDate => [$start, $today],
            DatePresetType::This => [$start, self::endOf($start, $preset->unit)],
            DatePresetType::Previous => [$before, self::endOf($before, $preset->unit)],
        };
    }

    /**
     * The days a preset covers today, as the bar says them: "Nov 19" for one day, "Oct 21 – Nov 19" for more.
     *
     * @param  DatePreset  $preset  The preset.
     * @param  \DateTimeImmutable  $today  Today, at its start, in the organization's time zone.
     */
    public static function words(DatePreset $preset, \DateTimeImmutable $today): string
    {
        [$from, $until] = self::days($preset, $today);

        return self::range($from, $until, $today);
    }

    /**
     * The last four whole calendar quarters before today's, the latest first, each with its name, "Q3 2026".
     *
     * @param  \DateTimeImmutable  $today  Today, at its start, in the organization's time zone.
     * @return list<array{0: string, 1: \DateTimeImmutable, 2: \DateTimeImmutable}> Each quarter's name, first day and last day.
     */
    public static function quarters(\DateTimeImmutable $today): array
    {
        $quarters = [];
        $start = self::startOf($today, 'Quarter');
        for ($one = 0; $one < 4; $one++) {
            $start = $start->modify('-3 months');
            $quarters[] = [self::quarterName($start), $start, self::endOf($start, 'Quarter')];
        }

        return $quarters;
    }

    /**
     * A quarter's name, "Q3 2026", where a range of days is exactly one calendar quarter; null otherwise.
     *
     * @param  \DateTimeImmutable  $from  The first day.
     * @param  \DateTimeImmutable  $until  The last day, included.
     */
    public static function quarterOf(\DateTimeImmutable $from, \DateTimeImmutable $until): ?string
    {
        $start = self::startOf($from, 'Quarter');
        $whole = $start->format('Y-m-d') === $from->format('Y-m-d') && self::endOf($start, 'Quarter')->format('Y-m-d') === $until->format('Y-m-d');

        return $whole ? self::quarterName($start) : null;
    }

    /**
     * A range of days as the bar says it: "Oct 1 – Oct 15", or one day alone where both are the same;
     * "from Oct 1" or "until Oct 15" where one bound alone is set.
     *
     * @param  ?\DateTimeImmutable  $from  The first day; null for none.
     * @param  ?\DateTimeImmutable  $until  The last day included; null for none.
     * @param  \DateTimeImmutable  $today  Today, whose year a day is written without.
     */
    public static function range(?\DateTimeImmutable $from, ?\DateTimeImmutable $until, \DateTimeImmutable $today): string
    {
        return match (true) {
            $from !== null && $until !== null && $from->format('Y-m-d') === $until->format('Y-m-d') => self::day($from, $today),
            $from !== null && $until !== null => self::day($from, $today).' – '.self::day($until, $today),
            $from !== null => 'from '.self::day($from, $today),
            $until !== null => 'until '.self::day($until, $today),
            default => '',
        };
    }

    /**
     * One day as the bar writes it.
     *
     * @param  \DateTimeImmutable  $day  The day.
     * @param  \DateTimeImmutable  $today  Today, whose year the day is written without.
     */
    private static function day(\DateTimeImmutable $day, \DateTimeImmutable $today): string
    {
        return $day->format($day->format('Y') === $today->format('Y') ? self::DAY : self::DAY_AND_YEAR);
    }

    /**
     * The first day of a count: N days or weeks back, today counted as the first of them; or the day after
     * the day N months or years before, that month's last day taken where it lacks today's day.
     *
     * @param  DatePreset  $preset  The count.
     * @param  \DateTimeImmutable  $today  Today.
     */
    private static function countedFrom(DatePreset $preset, \DateTimeImmutable $today): \DateTimeImmutable
    {
        if ($preset->unit === 'Days' || $preset->unit === 'Weeks') {
            $days = ($preset->unit === 'Days' ? 1 : 7) * $preset->count - 1;

            return $today->modify("-{$days} days");
        }
        $index = (int) $today->format('Y') * 12 + (int) $today->format('n') - 1 - ($preset->unit === 'Months' ? 1 : 12) * $preset->count;
        $year = intdiv($index, 12);
        $month = $index % 12 + 1;
        $length = (int) $today->setDate($year, $month, 1)->format('t');

        return $today->setDate($year, $month, min((int) $today->format('j'), $length))->modify('+1 day');
    }

    /**
     * The first day of the week (from Sunday), month, quarter or year a day is in; the day itself for any
     * other unit.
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
            'Year' => $day->setDate($year, 1, 1),
            default => $day,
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

    /**
     * A quarter's name, "Q3 2026".
     *
     * @param  \DateTimeImmutable  $start  The quarter's first day.
     */
    private static function quarterName(\DateTimeImmutable $start): string
    {
        return 'Q'.(intdiv((int) $start->format('n') - 1, 3) + 1).' '.$start->format('Y');
    }
}
