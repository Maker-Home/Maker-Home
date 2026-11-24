<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Board\BoardSummaryReport;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;

/**
 * The joins and the departures of each month of a period (docs/design.md REP-4, REP-1, REP-2, REP-9): a
 * row for each calendar month the period touches, in the organization's days, cut to the period at its two
 * ends, with the members at its start, the joins, the departures, the net change and the members at its
 * end. Each figure is counted in the one place the reports count members ({@see MemberCounts}), so a
 * period of one month gives the board summary's figures for it ({@see BoardSummaryReport}). It is
 * compared with the period before.
 *
 * A row names nobody, and yet tells of everyone's memberships, so it is given only to a caller who lists
 * every membership ({@see WholeReport}). It is heavy: it reads every person's standing at the end of each
 * month. It stores nothing.
 */
final readonly class JoinsAndDeparturesReport implements WholeReport
{
    /**
     * @param  MemberCounts  $counts  The members at each moment, and the joins and departures between.
     * @param  MembershipDays  $days  The moment each month ends at.
     */
    public function __construct(
        private MemberCounts $counts,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'joinsAndDepartures';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Joins and departures by month';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each month of the period, the members at its start, how many joined, how many departed, the net change and the members at its end.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Month', 'Each calendar month the period touches, in the organization\'s time zone. The first and the last month are cut to the period: a month counts from the period\'s first day, and to its last day.'),
            new ReportNumber('Members at start', 'The people in good standing or in grace at the start of the month\'s first day. A merged record counts for nobody.'),
            new ReportNumber('Joins', 'The people in neither good standing nor grace at the start of the month\'s first day who are in one of them at the end of its last day.'),
            new ReportNumber('Departures', 'The people in good standing or grace at the start of the month\'s first day who are in neither at the end of its last day. A person who joined and left inside the month is in neither count.'),
            new ReportNumber('Net change', 'Joins less departures.'),
            new ReportNumber('Members at end', 'The people in good standing or in grace at the end of the month\'s last day: the members at its start, with the joins and less the departures. The members are not totaled.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the joins, the departures and the net change are totaled, the members are not.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('month', 'Month', ReportColumnType::Text),
            new ReportColumn('membersAtStart', 'Members at start', ReportColumnType::Integer),
            new ReportColumn('joins', 'Joins', ReportColumnType::Integer, totaled: true),
            new ReportColumn('departures', 'Departures', ReportColumnType::Integer, totaled: true),
            new ReportColumn('netChange', 'Net change', ReportColumnType::Integer, totaled: true),
            new ReportColumn('membersAtEnd', 'Members at end', ReportColumnType::Integer),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It is compared with the period before.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that lists the memberships, held for every record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersMembershipView];
    }

    /**
     * It names nobody.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is heavy: it reads every person's standing at the end of each month.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past period tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * A row for each month the period touches, the first first.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $months = [];
        $moments = [$this->counts->startOf($query->from)];
        $month = CarbonImmutable::parse($query->from)->startOfMonth();
        while ($month->format('Y-m') <= substr($query->to, 0, 7) && count($months) <= $limit) {
            $last = $month->endOfMonth()->format('Y-m-d');
            $months[] = $month->format('Y-m');
            $moments[] = $last >= $query->to ? $query->at : $this->days->momentOf($last);
            $month = $month->addMonthNoOverflow();
        }
        $tally = $this->counts->at($moments);
        $rows = [];
        foreach ($months as $index => $name) {
            $joins = $tally->joins[$index];
            $departures = $tally->departures[$index];
            $rows[] = new ReportRowValues(null, [
                'month' => $name,
                'membersAtStart' => $tally->members[$index],
                'joins' => $joins,
                'departures' => $departures,
                'netChange' => $joins - $departures,
                'membersAtEnd' => $tally->members[$index + 1],
            ]);
        }

        return $rows;
    }
}
