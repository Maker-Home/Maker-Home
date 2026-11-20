<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reports;

use App\ApiClient\Area;
use App\ApiClient\Report;
use App\ApiClient\ReportCell;
use App\ApiClient\ReportColumnType;
use App\ApiClient\ReportPeriodType;
use App\ApiClient\ReportRun;
use App\ApiClient\ReportScheduleFrequency;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Words;

/**
 * The words the Reports screens show for what the report operations answer (docs/design.md REP-1 to
 * REP-9): a cell as its column's type writes it, the area a report stands under, how often a schedule
 * sends, and what a run was asked for. Nothing here is written for one report: every report of the
 * catalogue is shown by what it says of itself.
 */
final class ReportWords
{
    /** What an empty cell shows: nothing, or a person's field the caller does not see. */
    public const string EMPTY = '—';

    /**
     * A cell's value as its column's type writes it: a count with its thousands marked, an amount in its
     * currency, Yes or No, a day as the API writes it, and text as written.
     *
     * @param  ReportColumnType|string  $type  The column's type, as the client knows it or as the API sent it.
     * @param  string|int|float|bool|null  $value  The cell's value.
     * @param  ?string  $currency  A money cell's currency.
     */
    public static function cell(ReportColumnType|string $type, string|int|float|bool|null $value, ?string $currency): string
    {
        if ($value === null) {
            return self::EMPTY;
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return match ($type) {
            ReportColumnType::Money => is_int($value) && $currency !== null ? MoneyAmount::shown($value, $currency) : (string) $value,
            ReportColumnType::Integer => is_int($value) ? number_format($value) : (string) $value,
            default => (string) $value,
        };
    }

    /**
     * Each column's total, by its key: a money column's totals, one for each currency, side by side.
     *
     * @param  list<ReportCell>  $totals  The totals as a result gives them.
     * @param  array<string, ReportColumnType|string>  $types  Each column's type, by its key.
     * @return array<string, string>
     */
    public static function totals(array $totals, array $types): array
    {
        $shown = [];
        foreach ($totals as $total) {
            $text = self::cell($types[$total->column] ?? ReportColumnType::Text, $total->value, $total->currency);
            $shown[$total->column] = isset($shown[$total->column]) ? $shown[$total->column].', '.$text : $text;
        }

        return $shown;
    }

    /**
     * The area a report stands under in the catalogue: the area of its own permission.
     *
     * @param  string  $permission  The report's own permission key.
     */
    public static function area(string $permission): ?Area
    {
        return Area::tryFrom(explode('.', $permission, 2)[0]);
    }

    /**
     * An area's heading in the catalogue; Other for a permission of no known area.
     *
     * @param  ?Area  $area  The area.
     */
    public static function areaHeading(?Area $area): string
    {
        return $area === null ? 'Other' : Words::of($area);
    }

    /**
     * How often a schedule sends, in words.
     *
     * @param  ReportScheduleFrequency|string  $frequency  The frequency.
     */
    public static function frequency(ReportScheduleFrequency|string $frequency): string
    {
        return match ($frequency) {
            ReportScheduleFrequency::Daily => 'Daily',
            ReportScheduleFrequency::Weekly => 'Weekly',
            ReportScheduleFrequency::Monthly => 'Monthly',
            default => Words::of($frequency),
        };
    }

    /**
     * Whether a report is run for one day, and not over a period.
     *
     * @param  Report  $report  The report.
     */
    public static function forADay(Report $report): bool
    {
        return $report->period === ReportPeriodType::Day;
    }

    /**
     * Whether a report shows the state as it stands when it is run, and takes no day.
     *
     * @param  Report  $report  The report.
     */
    public static function readsNow(Report $report): bool
    {
        return $report->period === ReportPeriodType::Now;
    }

    /**
     * What a run was asked for: its day, its period, or the moment it was run.
     *
     * @param  Report  $report  The report.
     * @param  ReportRun  $run  The run.
     */
    public static function runFor(Report $report, ReportRun $run): string
    {
        return match (true) {
            self::readsNow($report) => 'As of when it was run',
            self::forADay($report) => 'On '.$run->from,
            default => 'From '.$run->from.' to '.$run->to,
        };
    }
}
