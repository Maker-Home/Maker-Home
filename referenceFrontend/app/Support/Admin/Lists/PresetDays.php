<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\DatePreset;

/**
 * A preset of a range of days ({@see ListFilter::withPreset()}) as the list's bar says it to a person: its
 * name, and the days it covers today, worked out by the rule the contract states for each value. The server
 * works the preset out itself when the list is read; these days are for the person's eye alone and are
 * never sent. A day is written as the bar writes days, "Oct 21", with its year where it is not this year's.
 */
final readonly class PresetDays
{
    /** A day as the bar writes it, in today's year. */
    private const string DAY = 'M j';

    /** A day as the bar writes it, in another year. */
    private const string DAY_AND_YEAR = 'M j, Y';

    /**
     * What a preset is called, in the bar's list of modes and on its pill.
     *
     * @param  DatePreset  $preset  The preset.
     */
    public static function label(DatePreset $preset): string
    {
        return match ($preset) {
            DatePreset::Today => 'Today',
            DatePreset::Yesterday => 'Yesterday',
            DatePreset::Last7Days => 'Last 7 days',
            DatePreset::Last30Days => 'Last 30 days',
            DatePreset::ThisMonth => 'This month',
            DatePreset::LastMonth => 'Last month',
        };
    }

    /**
     * The first and the last day a preset covers, both included, counted from today.
     *
     * @param  DatePreset  $preset  The preset.
     * @param  \DateTimeImmutable  $today  Today, at its start, in the organization's time zone.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public static function days(DatePreset $preset, \DateTimeImmutable $today): array
    {
        $first = $today->modify('first day of this month');

        return match ($preset) {
            DatePreset::Today => [$today, $today],
            DatePreset::Yesterday => [$today->modify('-1 day'), $today->modify('-1 day')],
            DatePreset::Last7Days => [$today->modify('-6 days'), $today],
            DatePreset::Last30Days => [$today->modify('-29 days'), $today],
            DatePreset::ThisMonth => [$first, $today->modify('last day of this month')],
            DatePreset::LastMonth => [$first->modify('-1 month'), $first->modify('-1 day')],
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
}
