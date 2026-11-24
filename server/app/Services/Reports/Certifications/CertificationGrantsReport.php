<?php

declare(strict_types=1);

namespace App\Services\Reports\Certifications;

use App\Contracts\Reports\WholeReport;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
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
 * How many grants of certifications were made in a period (docs/design.md REP-4, REP-9, CERT-3, CERT-4,
 * CERT-13): a row for each month, certification, method and granter, with how many grants were made then,
 * first grants and renewals alike, and the period before set beside it. A month is the month of the day a
 * grant was made, in the organization's time zone. The granter is the person who granted it by hand or
 * who marked the class that granted it complete; a grant brought in by the import, or made by the system,
 * names nobody. It is read in one statement, and the granters together in one more.
 *
 * A row that names a granter is that person's, and the engine gives it only to a caller who may see their
 * name; a row that names nobody is given to everyone who may run the report. The report needs the
 * permission that views holdings, held for every record ({@see WholeReport}), since a steward or an
 * instructor who holds it for their own areas or courses alone would be told of every other grant. It
 * stores nothing.
 */
final readonly class CertificationGrantsReport implements WholeReport
{
    /**
     * The statement of the rows. Its bindings, in order: the organization's time zone, the period's first
     * moment, the moment it is read at, then the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT counted.month, counted.method, counted.granter_id, certifications.name AS certification, counted.grants
        FROM (
            SELECT to_char(certification_grants.granted_at AT TIME ZONE ?, 'YYYY-MM') AS month,
                certification_holdings.certification_id,
                certification_grants.method,
                CASE WHEN certification_grants.method = 'import' THEN NULL ELSE certification_grants.granted_by_person_id END AS granter_id,
                count(*) AS grants
            FROM certification_grants
            JOIN certification_holdings ON certification_holdings.id = certification_grants.certification_holding_id
            WHERE certification_grants.granted_at >= ? AND certification_grants.granted_at <= ?
            GROUP BY month, certification_holdings.certification_id, certification_grants.method, granter_id
        ) counted
        JOIN certifications ON certifications.id = counted.certification_id
        LEFT JOIN people ON people.id = counted.granter_id
        ORDER BY counted.month, certifications.name, certifications.id, counted.method, people.display_name NULLS FIRST, counted.granter_id NULLS FIRST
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
        return 'certificationGrants';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Certification grants';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each month of a period, how many grants of each certification were made, by how they were made and by who granted them.';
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
            new ReportNumber('Month', 'The month of the day a grant was made, in the organization\'s time zone, kept to the days of the period.'),
            new ReportNumber('Method', 'How it was granted: by completing a class (class), by hand after a one-to-one check (hand), or brought in from the system the records came from (import).'),
            new ReportNumber('Granted by', 'The person who granted it by hand, or who marked the class that granted it complete. Empty for an import, or for a grant the system made.'),
            new ReportNumber('Grants', 'How many grants were made: a first grant and each renewal count one.'),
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
            new ReportColumn('certification', 'Certification', ReportColumnType::Text),
            new ReportColumn('method', 'Method', ReportColumnType::Text),
            new ReportColumn('grantedBy', 'Granted by', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('grants', 'Grants', ReportColumnType::Integer, totaled: true),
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
     * It sets the period before beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that views holdings, held for every record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView];
    }

    /**
     * It holds personal data: a row names its granter.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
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
     * A row tells no more of its granter than their name.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A grant's month is in its row, so a past period tells nothing more.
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
     * One row for each month, certification, method and granter that grants were made in, from the
     * period's first moment to the query's moment, by month, then by the certification's name, the method
     * and the granter's name, a row that names nobody first.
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
            $this->days->startOf($query->from)->format(self::MOMENT_FORMAT),
            $query->atText(),
            $limit + 1,
        ]);
        /** @var list<object{month: string, method: string, granter_id: int|string|null, certification: string, grants: int|string}> $found */
        $keys = array_values(array_unique(array_filter(array_map(static fn (object $row): ?int => $row->granter_id === null ? null : (int) $row->granter_id, $found), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, Person> $granters */
        $granters = $keys === [] ? [] : Person::query()->whereKey($keys)->get()->keyBy('id')->all();
        $rows = [];
        foreach ($found as $row) {
            $granter = $row->granter_id === null ? null : $granters[(int) $row->granter_id] ?? null;
            $rows[] = new ReportRowValues($granter?->publicId(), [
                'month' => $row->month,
                'certification' => $row->certification,
                'method' => GrantMethod::from($row->method)->value,
                'grantedBy' => $granter?->display_name,
                'grants' => (int) $row->grants,
            ]);
        }

        return $rows;
    }
}
