<?php

declare(strict_types=1);

namespace App\Services\Reports\Access;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Audit\AuditReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The time each tool was out of service, over a period (docs/design.md REP-4, ACC-12): for each tool not
 * retired by the period's end, the hours in the period during which it, its area or an area above it was
 * marked out of service, and how many of those marks began in the period. A tool is out of service while
 * a mark stands on it or on any area up its tree, so marks that overlap are counted once.
 *
 * When a mark began and ended is read from the audit trail, the one record of each change of when a tool
 * or an area was marked ({@see AuditReader::changesWithLastBefore()}): a mark made before the period and
 * still standing at its start counts from the start, and a mark still standing at the period's end, or at
 * the run's moment where the period ends today, counts to it. The tools' areas and the tree above them
 * are read as they stand now, so a tool moved, or an area moved, is counted under where it is now. A row
 * is about a tool and names nobody, so it holds no personal data. A run costs four statements however
 * many tools there are: the tools, the areas, and the changes of each type of record. It stores nothing.
 *
 * A steward may hold the permission that views tools for their own areas alone; a row of another area
 * would tell them what their permission does not, so the report is run only by a caller who holds it for
 * every record ({@see WholeReport}), as the tools' list as a report is.
 */
final readonly class ToolTimeOutOfServiceReport implements WholeReport
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The field, as the trail names it, that holds when a mark was made. */
    private const string MARK_FIELD = 'outOfServiceSince';

    /** The seconds in an hour. */
    private const int HOUR = 3600;

    /**
     * The tools on file and not retired by a moment, with their area's name now. Its bindings, in order:
     * the moment twice, then the most rows.
     */
    private const string TOOLS = <<<'SQL'
        SELECT tools.public_id, tools.name, tools.area_id, areas.name AS area_name
        FROM tools
        LEFT JOIN areas ON areas.id = tools.area_id
        WHERE tools.created_at <= ? AND (tools.retired_at IS NULL OR tools.retired_at > ?)
        ORDER BY tools.name, tools.id
        LIMIT ?
        SQL;

    /** Every area, with the one it is inside, as the tree stands now. */
    private const string AREAS = 'SELECT id, public_id, parent_id FROM areas';

    /**
     * @param  MembershipDays  $days  Where the period starts.
     * @param  ConnectionResolverInterface  $connections  Reads the tools and the areas. Its default connection is asked at each call.
     * @param  AuditReader  $audit  When each mark began and ended.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private AuditReader $audit,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'toolTimeOutOfService';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Time out of service per tool';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each tool, how many hours of the period it was out of service, by a mark on it or on an area it is in, and how many of those marks began in the period.';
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
            new ReportNumber('Tool', 'Each tool on file and not retired by the period\'s end, named as it is now.'),
            new ReportNumber('Area', 'The area the tool is in now; empty for a tool in none.'),
            new ReportNumber('Hours out of service', 'The hours of the period during which a mark stood on the tool, on its area or on an area above it, rounded to a tenth. Marks that overlap are counted once. A mark made before the period counts from its start, and one still standing counts to the period\'s end, or to the run where the period ends today. The tool\'s area and the areas above it are as they stand now.'),
            new ReportNumber('Marks begun', 'How many of the marks counted in its hours were made in the period: on the tool, on its area or on an area above it.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the marks begun are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('tool', 'Tool', ReportColumnType::Text),
            new ReportColumn('area', 'Area', ReportColumnType::Text),
            new ReportColumn('hoursOutOfService', 'Hours out of service', ReportColumnType::Text),
            new ReportColumn('marksBegun', 'Marks begun', ReportColumnType::Integer, totaled: true),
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
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that views tools.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessToolView];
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
     * One row for each tool not retired by the period's end, by name.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $start = CarbonImmutable::instance($this->days->startOf($query->from))->utc();
        $end = CarbonImmutable::instance($query->at)->utc();
        $connection = $this->connections->connection();
        $tools = $connection->select(self::TOOLS, [$end->format(self::MOMENT_FORMAT), $end->format(self::MOMENT_FORMAT), $limit + 1]);
        if ($tools === []) {
            return [];
        }
        $parents = [];
        $areaIds = [];
        foreach ($connection->select(self::AREAS) as $area) {
            /** @var object{id: int|string, public_id: string, parent_id: int|string|null} $area */
            $parents[(int) $area->id] = $area->parent_id === null ? null : (int) $area->parent_id;
            $areaIds[(int) $area->id] = $area->public_id;
        }
        $toolMarks = self::marks($this->audit->changesWithLastBefore((new Tool)->auditRecordType(), self::MARK_FIELD, $start, $end), $start, $end);
        $areaMarks = self::marks($this->audit->changesWithLastBefore((new Area)->auditRecordType(), self::MARK_FIELD, $start, $end), $start, $end);
        $rows = [];
        foreach ($tools as $tool) {
            /** @var object{public_id: string, name: string, area_id: int|string|null, area_name: ?string} $tool */
            $marks = $toolMarks[$tool->public_id] ?? [];
            $seen = [];
            for ($area = $tool->area_id === null ? null : (int) $tool->area_id; $area !== null && ! isset($seen[$area]); $area = $parents[$area] ?? null) {
                $seen[$area] = true;
                $marks = [...$marks, ...($areaMarks[$areaIds[$area] ?? ''] ?? [])];
            }
            $rows[] = new ReportRowValues(null, [
                'tool' => $tool->name,
                'area' => $tool->area_name,
                'hoursOutOfService' => number_format(self::covered($marks) / self::HOUR, 1, '.', ''),
                'marksBegun' => count(array_filter($marks, static fn (array $mark): bool => $mark['begun'])),
            ]);
        }

        return $rows;
    }

    /**
     * Each record's marks in the period, from the changes of when it was marked: a change to a moment
     * begins a mark where none stands, and a change to none ends the one that stands. A mark is cut to the
     * period.
     *
     * @param  list<array{recordId: string, at: CarbonImmutable, after: ?string}>  $changes  The changes, by
     *                                                                                       record, in the
     *                                                                                       trail's order,
     *                                                                                       each record's
     *                                                                                       last before the
     *                                                                                       period first.
     * @param  CarbonImmutable  $start  The period's first moment.
     * @param  CarbonImmutable  $end  Its last.
     * @return array<string, list<array{from: float, to: float, begun: bool}>> Each mark's first and last
     *                                                                         moment as seconds, and
     *                                                                         whether it began in the
     *                                                                         period, by the record's
     *                                                                         public id.
     */
    private static function marks(array $changes, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $marks = [];
        $open = [];
        foreach ($changes as $change) {
            $id = $change['recordId'];
            $before = $change['at'] < $start;
            if ($change['after'] !== null && ! isset($open[$id])) {
                $open[$id] = ['from' => $before ? $start : $change['at'], 'begun' => ! $before];
            } elseif ($change['after'] === null && isset($open[$id])) {
                $marks[$id][] = self::span($open[$id]['from'], $change['at'], $open[$id]['begun']);
                unset($open[$id]);
            }
        }
        foreach ($open as $id => $mark) {
            $marks[$id][] = self::span($mark['from'], $end, $mark['begun']);
        }

        return $marks;
    }

    /**
     * A mark as seconds.
     *
     * @param  CarbonImmutable  $from  When it began, or the period's start.
     * @param  CarbonImmutable  $to  When it ended, or the period's end.
     * @param  bool  $begun  Whether it began in the period.
     * @return array{from: float, to: float, begun: bool}
     */
    private static function span(CarbonImmutable $from, CarbonImmutable $to, bool $begun): array
    {
        return ['from' => (float) $from->format('U.u'), 'to' => (float) $to->format('U.u'), 'begun' => $begun];
    }

    /**
     * The seconds some marks cover, those that overlap counted once.
     *
     * @param  list<array{from: float, to: float, begun: bool}>  $marks  The marks.
     */
    private static function covered(array $marks): float
    {
        usort($marks, static fn (array $one, array $other): int => $one['from'] <=> $other['from']);
        $seconds = 0.0;
        $reached = null;
        foreach ($marks as $mark) {
            $from = $reached === null ? $mark['from'] : max($mark['from'], $reached);
            if ($mark['to'] > $from) {
                $seconds += $mark['to'] - $from;
            }
            $reached = $reached === null ? $mark['to'] : max($reached, $mark['to']);
        }

        return $seconds;
    }
}
