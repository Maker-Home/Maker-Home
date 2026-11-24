<?php

declare(strict_types=1);

namespace App\Services\Reports\Access;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The entries by day of the week and hour of the day, over a period (docs/design.md REP-4, ACC-13,
 * REP-9): for each day and hour with an entry, in the organization's time zone, how many entries there
 * were and how many people made them. An entry is what the card use report counts as one, an allowed
 * check at a tool or an area; a refused check, and a check made where the hardware was at no tool or
 * area, is not. It may be kept to one area, the areas inside it and their tools, as the tree stands now
 * ({@see AccessAreaFilter}). It is compared with the period before. A row is about an hour of the week
 * and names nobody, so it holds no personal data; it is read from the access record alone, in one
 * statement through the record's index on the moment of each check, and stores nothing.
 *
 * A steward may hold the record's permission for their own areas alone; a count over every area would
 * tell them what their permission does not, so the report is run only by a caller who holds it for every
 * record ({@see WholeReport}).
 */
final readonly class AccessEntriesByHourReport implements WholeReport
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The days of the week by their number, Monday first, as ISO numbers them. */
    private const array DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * The statement of the rows, after the areas inside the one asked where one is. Its bindings, in
     * order: the time zone twice, the period's first moment and its last, then the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT extract(isodow FROM access_records.checked_at AT TIME ZONE ?::text)::int AS weekday,
            extract(hour FROM access_records.checked_at AT TIME ZONE ?::text)::int AS hour,
            count(*) AS entries, count(DISTINCT access_records.person_id) AS people
        FROM access_records
        LEFT JOIN tools ON tools.id = access_records.tool_id
        WHERE access_records.allowed AND access_records.action = 'start' AND access_records.checked_at >= ? AND access_records.checked_at <= ?
            AND (access_records.tool_id IS NOT NULL OR access_records.area_id IS NOT NULL)
        SQL;

    /** The end of the statement. */
    private const string GROUPED = ' GROUP BY 1, 2 ORDER BY 1, 2 LIMIT ?';

    /**
     * @param  MembershipDays  $days  Where the period starts, and the time zone.
     * @param  ConnectionResolverInterface  $connections  Reads the rows. Its default connection is asked at each call.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'accessEntriesByHour';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Entries by day and hour';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each day of the week and hour of the day, how many entries there were in the period and how many people made them.';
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
            new ReportNumber('Day', 'The day of the week the entries fell on, in the organization\'s time zone, Monday first. A day and hour with no entry in the period has no row.'),
            new ReportNumber('Hour', 'The hour of the day the entries fell in, from 0 to 23, in the organization\'s time zone: 13 is from 1 PM to 2 PM.'),
            new ReportNumber('Entries', 'The checks in that hour of that day of the week, over the whole period, that were allowed at a tool or an area. A refused check is not an entry, and a check made where the reader was at no tool or area is not counted. Kept to an area, only the checks at it, at an area inside it, or at a tool of either, as the areas stand now.'),
            new ReportNumber('People', 'How many different people made those entries. A person who entered in two hours is counted in each, so the people are not totaled.'),
        ];
    }

    /**
     * It may be kept to one area.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [AccessAreaFilter::parameter()];
    }

    /**
     * Its columns: the entries are totaled, the people are not.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('day', 'Day', ReportColumnType::Text),
            new ReportColumn('hour', 'Hour', ReportColumnType::Integer),
            new ReportColumn('entries', 'Entries', ReportColumnType::Integer, totaled: true),
            new ReportColumn('people', 'People', ReportColumnType::Integer),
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
     * The permission that reads the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessRecordView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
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
     * A past day tells nothing of a person.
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
     * One row for each day of the week and hour with an entry in the period, Monday first, then by hour.
     *
     * @param  ReportQuery  $query  The days, the moment and the area.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $start = $this->days->startOf($query->from);
        $zone = $start->getTimezone()->getName();
        $areaId = $query->parameter(AccessAreaFilter::NAME);
        $bindings = [$zone, $zone, $start->format(self::MOMENT_FORMAT), $query->atText(), $limit + 1];
        $sql = self::ROWS.self::GROUPED;
        if ($areaId !== null) {
            $sql = AccessAreaFilter::inside().self::ROWS.AccessAreaFilter::within().self::GROUPED;
            array_unshift($bindings, $areaId);
        }
        $rows = [];
        foreach ($this->connections->connection()->select($sql, $bindings) as $row) {
            /** @var object{weekday: int|string, hour: int|string, entries: int|string, people: int|string} $row */
            $rows[] = new ReportRowValues(null, [
                'day' => self::DAYS[(int) $row->weekday] ?? throw new \LogicException('A day of the week is numbered from 1 to 7.'),
                'hour' => (int) $row->hour,
                'entries' => (int) $row->entries,
                'people' => (int) $row->people,
            ]);
        }

        return $rows;
    }
}
