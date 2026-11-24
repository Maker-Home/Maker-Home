<?php

declare(strict_types=1);

namespace App\Services\Reports\Access;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Access\ToolSession;
use App\Services\Memberships\MembershipDays;
use App\Support\Access\ToolSessionState;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * How much each tool was used over a period (docs/design.md REP-4, ACC-9, REP-9): for each tool with a
 * session that started in the period, the tool and its area as they are now, its sessions, the people who
 * used it, each once, and the time it was used. A session's length is the one its state gives at the moment
 * the run is for ({@see ToolSessionState}), so the report and every session's answer never differ: a
 * session counts whole in the period it started in, to the end it reported even where that end came after
 * the period's last day; one still open when the report is run counts its length so far; and one no end
 * was heard for counts to its limit. The time is given in
 * hours to a tenth and in whole minutes, the minutes totaled. It may be kept to one area, the areas inside it
 * and their tools, as the tree stands now ({@see AccessAreaFilter}). It is compared with the period before.
 *
 * A row is about a tool and names nobody, so it holds no personal data; the sessions of the period are
 * read in one statement however many there are, and their tools in one more, and nothing is stored. A
 * steward may hold the access record's permission for their own areas alone, and a count over every area
 * would tell them what their permission does not, so the report is run only by a caller who holds it for
 * every record ({@see WholeReport}).
 */
final readonly class ToolHoursReport implements WholeReport
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The seconds of a minute. */
    private const int MINUTE = 60;

    /** The seconds of an hour. */
    private const int HOUR = 3600;

    /**
     * @param  MembershipDays  $days  Where the period starts.
     * @param  ConnectionResolverInterface  $connections  Reads the tools. Its default connection is asked at each call.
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
        return 'toolHours';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Tool hours';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each tool used in the period, how many sessions it had, how many people used it, and for how long.';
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
            new ReportNumber('Tool', 'Each tool with a session that started in the period, named as it is now. A tool with none has no row.'),
            new ReportNumber('Area', 'The area the tool is in now; empty for a tool in none.'),
            new ReportNumber('Sessions', 'The sessions at the tool that started in the period. Kept to an area, only the tools of that area or of an area inside it, as the areas stand now.'),
            new ReportNumber('People', 'How many different people those sessions were for. A person who used two tools is counted at each, so the people are not totaled.'),
            new ReportNumber('Hours used', 'How long those sessions ran, in hours rounded to a tenth. A session counts whole in the period it started in: from its start to the end it reported, even where it ended after the period\'s last day. One still open when the report is run counts its time so far, and one that reported no end counts to the time limit it was opened with.'),
            new ReportNumber('Minutes used', 'The same time in whole minutes, the seconds left over dropped, totaled over the tools.'),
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
        return [AccessAreaFilter::toolParameter()];
    }

    /**
     * Its columns: the sessions and the minutes are totaled, the people are not.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('tool', 'Tool', ReportColumnType::Text),
            new ReportColumn('area', 'Area', ReportColumnType::Text),
            new ReportColumn('sessions', 'Sessions', ReportColumnType::Integer, totaled: true),
            new ReportColumn('people', 'People', ReportColumnType::Integer),
            new ReportColumn('hoursUsed', 'Hours used', ReportColumnType::Text),
            new ReportColumn('minutesUsed', 'Minutes used', ReportColumnType::Integer, totaled: true),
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
     * The permission that reads the access record, which a session is read through.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessToolSessionView];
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
     * One row for each tool with a session that started in the period, by the tool's name.
     *
     * @param  ReportQuery  $query  The days, the moment and the area.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $sessions = ToolSession::query()
            ->where('started_at', '>=', $this->days->startOf($query->from)->format(self::MOMENT_FORMAT))
            ->where('started_at', '<=', $query->atText());
        $areaId = $query->parameter(AccessAreaFilter::NAME);
        if ($areaId !== null) {
            $sessions->whereRaw('tool_sessions.tool_id IN (SELECT tools.id FROM tools WHERE '.AccessAreaFilter::toolsWithin().')', [$areaId]);
        }
        $used = [];
        foreach ($sessions->get()->all() as $session) {
            /** @var ToolSession $session */
            $use = $used[$session->tool_id] ?? ['sessions' => 0, 'people' => [], 'seconds' => 0];
            $use['sessions']++;
            $use['people'][$session->person_id] = true;
            $use['seconds'] += ToolSessionState::of($session, $query->at)->seconds;
            $used[$session->tool_id] = $use;
        }
        if ($used === []) {
            return [];
        }
        $tools = $this->connections->connection()->table('tools')->leftJoin('areas', 'areas.id', '=', 'tools.area_id')
            ->whereIn('tools.id', array_keys($used))->orderBy('tools.name')->orderBy('tools.id')
            ->limit($limit + 1)->get(['tools.id', 'tools.name', 'areas.name as area_name'])->all();
        $rows = [];
        foreach ($tools as $tool) {
            /** @var object{id: int|string, name: string, area_name: ?string} $tool */
            $use = $used[(int) $tool->id];
            $rows[] = new ReportRowValues(null, [
                'tool' => $tool->name,
                'area' => $tool->area_name,
                'sessions' => $use['sessions'],
                'people' => count($use['people']),
                'hoursUsed' => number_format($use['seconds'] / self::HOUR, 1, '.', ''),
                'minutesUsed' => intdiv($use['seconds'], self::MINUTE),
            ]);
        }

        return $rows;
    }
}
