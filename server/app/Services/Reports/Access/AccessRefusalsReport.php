<?php

declare(strict_types=1);

namespace App\Services\Reports\Access;

use App\Contracts\Reports\WholeReport;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Support\Access\AccessWords;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The access checks refused, by reason, over a period (docs/design.md REP-4, ACC-3, ACC-13, REP-9): for
 * each reason a check was refused for in the period, how many were, the most first. A reason is named by
 * the words a reader shows for it ({@see AccessWords}), and where the reader words one reason more than
 * one way by what else the check found, by each of those ways. It may be kept to one area, the areas
 * inside it and their tools, as the tree stands now ({@see AccessAreaFilter}); not kept to one, it counts
 * every refused check, a check made where the reader was at no tool or area among them. It is compared
 * with the period before. A row is about a reason and names nobody, so it holds no personal data, and no
 * row holds what was scanned, which the record does not keep. A scan that ended a session at a tool is
 * recorded not allowed, but refuses nobody, and is not counted. It is read from the access record alone,
 * in one statement through the record's index on the moment of each check, and stores nothing.
 *
 * A steward may hold the record's permission for their own areas alone; a count over every area would
 * tell them what their permission does not, so the report is run only by a caller who holds it for every
 * record ({@see WholeReport}).
 */
final readonly class AccessRefusalsReport implements WholeReport
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The words joining the ways a reader words one reason. */
    private const string OR = ' or ';

    /**
     * The statement of the rows, after the areas inside the one asked where one is. Its bindings, in
     * order: the period's first moment and its last, then the most rows. A scan off, recorded not allowed
     * with reason `sessionEnded` ({@see AccessReason::SessionEnded}), refuses nobody and is left out, and so
     * is an ask, which acted on nothing.
     */
    private const string ROWS = <<<'SQL'
        SELECT access_records.reason, count(*) AS refusals
        FROM access_records
        LEFT JOIN tools ON tools.id = access_records.tool_id
        WHERE NOT access_records.allowed AND access_records.action = 'start' AND access_records.reason <> 'sessionEnded'
            AND access_records.checked_at >= ? AND access_records.checked_at <= ?
        SQL;

    /** The end of the statement. */
    private const string GROUPED = ' GROUP BY access_records.reason ORDER BY refusals DESC, access_records.reason LIMIT ?';

    /**
     * @param  MembershipDays  $days  Where the period starts.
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
        return 'accessRefusals';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Refusals by reason';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each reason an access check was refused in the period, how many were, the most first.';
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
            new ReportNumber('Reason', 'Why the check was refused, in the words a reader shows for it now, whatever it showed then. Where a reader words one reason in more than one way, by what else the check found, each way is given. A reason no check was refused for in the period has no row.'),
            new ReportNumber('Refusals', 'The checks in the period that were refused for that reason. Kept to an area, only the checks at it, at an area inside it, or at a tool of either, as the areas stand now; otherwise every refused check, one made where the reader was at no tool or area included. A scan that ended a session at a tool refuses nobody and is not counted.'),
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
     * Its columns: the refusals are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('reason', 'Reason', ReportColumnType::Text),
            new ReportColumn('refusals', 'Refusals', ReportColumnType::Integer, totaled: true),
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
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::AccessRecordView;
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
     * One row for each reason a check was refused for in the period, the most refusals first.
     *
     * @param  ReportQuery  $query  The days, the moment and the area.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $areaId = $query->parameter(AccessAreaFilter::NAME);
        $bindings = [$this->days->startOf($query->from)->format(self::MOMENT_FORMAT), $query->atText(), $limit + 1];
        $sql = self::ROWS.self::GROUPED;
        if ($areaId !== null) {
            $sql = AccessAreaFilter::inside().self::ROWS.AccessAreaFilter::within().self::GROUPED;
            array_unshift($bindings, $areaId);
        }
        $rows = [];
        foreach ($this->connections->connection()->select($sql, $bindings) as $row) {
            /** @var object{reason: string, refusals: int|string} $row */
            $rows[] = new ReportRowValues(null, [
                'reason' => self::words(AccessReason::from($row->reason), $query->at),
                'refusals' => (int) $row->refusals,
            ]);
        }

        return $rows;
    }

    /**
     * The words a reader shows first for a reason, each way it words it.
     *
     * @param  AccessReason  $reason  A reason a check was refused for.
     * @param  \DateTimeImmutable  $at  Any moment, for the words of a pass shown before its window, whose
     *                                  first line does not tell the moment.
     */
    private static function words(AccessReason $reason, \DateTimeImmutable $at): string
    {
        $ways = [
            AccessWords::refusal($reason, opensAt: $at, now: $at)->line1,
            AccessWords::refusal($reason)->line1,
            AccessWords::refusal($reason, waiverNotSetUp: true)->line1,
            AccessWords::refusal($reason, birthDateMissing: true)->line1,
        ];

        return implode(self::OR, array_values(array_unique($ways)));
    }
}
