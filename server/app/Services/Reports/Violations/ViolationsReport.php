<?php

declare(strict_types=1);

namespace App\Services\Reports\Violations;

use App\Contracts\Reports\WholeReport;
use App\Contracts\SettingsReader;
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
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * How many violations happened in a period (docs/design.md VIO-10, REP-4, REP-7): a row for each month and
 * violation type, with how many happened then and, of those, how many count now, how many no longer count and
 * how many were withdrawn. A month is the month of the moment a violation happened, in the organization's time
 * zone. It names no person, and is read in one statement. It needs the permission that reads violations, held
 * for every record ({@see WholeReport}), since a steward who holds it for their own area alone would be told of
 * every other area's. A download of it is an export (REP-7). It stores nothing.
 */
final readonly class ViolationsReport implements WholeReport
{
    /**
     * The statement of the rows. Its bindings, in order: the organization's time zone, the moment it is
     * read at twice, the period's first moment, the moment it is read at again, then the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT counted.month, violation_types.name AS violation_type, counted.recorded, counted.counting, counted.expired, counted.withdrawn
        FROM (
            SELECT to_char(violations.occurred_at AT TIME ZONE ?, 'YYYY-MM') AS month,
                violations.violation_type_id,
                count(*) AS recorded,
                count(*) FILTER (WHERE violations.withdrawn_at IS NULL AND violations.occurred_at + make_interval(days => violations.counts_for_days) > ?::timestamptz) AS counting,
                count(*) FILTER (WHERE violations.withdrawn_at IS NULL AND violations.occurred_at + make_interval(days => violations.counts_for_days) <= ?::timestamptz) AS expired,
                count(*) FILTER (WHERE violations.withdrawn_at IS NOT NULL) AS withdrawn
            FROM violations
            WHERE violations.occurred_at >= ?::timestamptz AND violations.occurred_at <= ?::timestamptz
            GROUP BY month, violations.violation_type_id
        ) counted
        JOIN violation_types ON violation_types.id = counted.violation_type_id
        ORDER BY counted.month, violation_types.name, violation_types.id
        LIMIT ?
        SQL;

    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  MembershipDays  $days  The first moment of the period's first day.
     * @param  SettingsReader  $settings  The organization's time zone, that a month is counted in.
     * @param  ConnectionResolverInterface  $connections  Reads the rows. Its default connection is asked at each call.
     */
    public function __construct(
        private MembershipDays $days,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'violations';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Violations';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each month of a period, how many violations of each type happened, and of those how many count now, no longer count, or were withdrawn.';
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
            new ReportNumber('Month', 'The month a violation happened in, in the organization\'s time zone, kept to the days of the period.'),
            new ReportNumber('Recorded', 'How many violations of the type happened that month.'),
            new ReportNumber('Counting', 'Of those, how many count now: not withdrawn, and their days have not run.'),
            new ReportNumber('No longer counts', 'Of those, how many are not withdrawn and their days have run.'),
            new ReportNumber('Withdrawn', 'Of those, how many were withdrawn.'),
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
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('month', 'Month', ReportColumnType::Text),
            new ReportColumn('violationType', 'Type', ReportColumnType::Text),
            new ReportColumn('recorded', 'Recorded', ReportColumnType::Integer, totaled: true),
            new ReportColumn('counting', 'Counting', ReportColumnType::Integer, totaled: true),
            new ReportColumn('expired', 'No longer counts', ReportColumnType::Integer, totaled: true),
            new ReportColumn('withdrawn', 'Withdrawn', ReportColumnType::Integer, totaled: true),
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
     * It sets no period beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads violations, held for every record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersViolationView];
    }

    /**
     * It holds no personal data: a row names no person.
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
     * A row names no person.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A row's month is in it, so a past period tells nothing more.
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
     * One row for each month and type that violations happened in, from the period's first moment to the
     * query's moment, by month, then by the type's name.
     *
     * @param  ReportQuery  $query  The period and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $found = $this->connections->connection()->select(self::ROWS, [
            $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE),
            $query->atText(),
            $query->atText(),
            $this->days->startOf($query->from)->format(self::MOMENT_FORMAT),
            $query->atText(),
            $limit + 1,
        ]);
        /** @var list<object{month: string, violation_type: string, recorded: int|string, counting: int|string, expired: int|string, withdrawn: int|string}> $found */
        $rows = [];
        foreach ($found as $row) {
            $rows[] = new ReportRowValues(null, [
                'month' => $row->month,
                'violationType' => $row->violation_type,
                'recorded' => (int) $row->recorded,
                'counting' => (int) $row->counting,
                'expired' => (int) $row->expired,
                'withdrawn' => (int) $row->withdrawn,
            ]);
        }

        return $rows;
    }
}
