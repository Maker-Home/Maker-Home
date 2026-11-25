<?php

declare(strict_types=1);

namespace App\Services\Lists;

use App\Contracts\Reports\ReportDefinition;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\DayRange;
use App\Support\Lists\DatePreset;

/**
 * A list's range of days asked for by a preset, turned into the list's own bounds (docs/design.md ADM-1,
 * REP-3, REP-5, P6): the days of {@see DatePreset} counted from today in the organization's time zone
 * when a list is read, or from the day a report's run is for. A range of days is its first and last day;
 * a range of moments is the first moment of its first day and the first moment of the day after its last,
 * each set on its own day, so a day of a clock change is as long as it is there. Nothing of it is
 * stored: a saved view or a schedule keeps the preset, and a run keeps the bounds it covered.
 */
final readonly class DayRanges
{
    /** The words of a preset refused beside a bound. */
    public const string BOTH = 'Send a preset or the days, not both.';

    /** The words of a preset that is not one. */
    public const string UNKNOWN = 'A preset is today, yesterday, a period such as thisMonth, lastQuarter or yearToDate, or a count such as last14Days or last6Months.';

    /** How a moment of a report's parameters is written: ISO 8601 with the organization's offset. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:sP';

    /**
     * @param  MembershipDays  $days  Today, and where each day starts, in the organization's time zone.
     */
    public function __construct(private MembershipDays $days) {}

    /**
     * The first and last day a preset covers, both included.
     *
     * @param  DatePreset  $preset  The preset.
     * @param  ?string  $today  The day it is counted from, `Y-m-d`; null for today.
     * @return array{0: string, 1: string} `Y-m-d` each.
     */
    public function days(DatePreset $preset, ?string $today = null): array
    {
        return $preset->days($today ?? $this->days->today());
    }

    /**
     * The moments a preset covers: the first moment of its first day, which is in, and the first moment of
     * the day after its last, which is out, each in the organization's time zone.
     *
     * @param  DatePreset  $preset  The preset.
     * @param  ?string  $today  The day it is counted from, `Y-m-d`; null for today.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    public function moments(DatePreset $preset, ?string $today = null): array
    {
        [$first, $last] = $this->days($preset, $today);
        $after = (new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');

        return [$this->days->startOf($first), $this->days->startOf($after)];
    }

    /**
     * A report's parameters with each preset given turned into the bounds of its range, counted from the
     * day the run is for, written as its list takes them. A value that is no preset is left as given, for
     * the checks of the parameters to refuse.
     *
     * @param  ReportDefinition  $definition  The report, whose parameters say which is a preset.
     * @param  array<string, string>  $parameters  The parameters, by name.
     * @param  string  $day  The day the run is for, `Y-m-d`.
     * @return array<string, string>
     */
    public function parameters(ReportDefinition $definition, array $parameters, string $day): array
    {
        foreach ($definition->parameters() as $parameter) {
            $range = $parameter->range;
            $preset = $range === null || ! isset($parameters[$parameter->name]) ? null : DatePreset::tryParse($parameters[$parameter->name]);
            if ($range === null || $preset === null) {
                continue;
            }
            unset($parameters[$parameter->name]);
            [$from, $to] = $this->bounds($range, $preset, $day);
            $parameters[$range->from] = $from;
            $parameters[$range->to] = $to;
        }

        return $parameters;
    }

    /**
     * The two bounds of a range a preset names, as text its list takes.
     *
     * @param  DayRange  $range  The range.
     * @param  DatePreset  $preset  The preset.
     * @param  string  $day  The day it is counted from.
     * @return array{0: string, 1: string}
     */
    private function bounds(DayRange $range, DatePreset $preset, string $day): array
    {
        if (! $range->moments) {
            return $this->days($preset, $day);
        }
        [$from, $to] = $this->moments($preset, $day);

        return [$from->format(self::MOMENT_FORMAT), $to->format(self::MOMENT_FORMAT)];
    }
}
