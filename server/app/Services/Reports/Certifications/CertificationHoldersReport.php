<?php

declare(strict_types=1);

namespace App\Services\Reports\Certifications;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Certifications\Certification;
use App\Services\Certifications\CertificationStandings;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many holdings of each certification stand in each state on a day (docs/design.md REP-4, REP-2,
 * CERT-6): for every certification on file by the day's end and not deleted by then, how many are
 * current, due for renewal, expired, lapsed and revoked. Each holding on file by the moment stands as its
 * last grant made by then gives it, revoked where it was revoked by then, worked out by the one rule of
 * standing ({@see CertificationStandings::standing()}), so a past day reads what stood then. The holdings
 * are counted in one statement by certification, revocation and the first day of their period, and the
 * rule is asked once for each such group, never once for each holding.
 *
 * A row is about a certification and names nobody, so the report holds no personal data. An area's
 * steward or an instructor may hold the permission that views holdings for the certifications of their own
 * areas or courses alone, and a count of everyone's would tell them more than that; so the report is run
 * only by a caller who holds it for every record ({@see WholeReport}). It stores nothing.
 */
final readonly class CertificationHoldersReport implements WholeReport
{
    /**
     * The statement of the groups. Its bindings, in order: the moment three times.
     */
    private const string GROUPS = <<<'SQL'
        SELECT certification_holdings.certification_id,
            (certification_holdings.revoked_at IS NOT NULL AND certification_holdings.revoked_at <= ?) AS revoked,
            last_grant.period_starts_on,
            count(*) AS holdings
        FROM certification_holdings
        JOIN LATERAL (
            SELECT certification_grants.period_starts_on FROM certification_grants
            WHERE certification_grants.certification_holding_id = certification_holdings.id AND certification_grants.granted_at <= ?
            ORDER BY certification_grants.id DESC LIMIT 1
        ) last_grant ON true
        WHERE certification_holdings.created_at <= ?
        GROUP BY certification_holdings.certification_id, revoked, last_grant.period_starts_on
        SQL;

    /**
     * @param  CertificationStandings  $standings  The one rule of where a holding stands on a day.
     * @param  ConnectionResolverInterface  $connections  Reads the groups. Its default connection is asked at each call.
     */
    public function __construct(
        private CertificationStandings $standings,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'certificationHolders';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Holders by certification';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each certification, how many holdings are current, due for renewal, expired, lapsed and revoked on a day.';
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
            new ReportNumber('Certification', 'Each certification on file by the end of the day and not deleted by then, named as it is now.'),
            new ReportNumber('Holdings', 'Each holding of the certification on file by the end of the day, standing as its last grant made by then gives it on that day, in the organization\'s time zone. A person whose holding was revoked and who was granted it again has two holdings.'),
            new ReportNumber('Current', 'Inside its validity period, before renewal opens, or of a certification that never expires. It counts at a tool.'),
            new ReportNumber('Due for renewal', 'Inside the window before its validity period ends. It still counts at a tool.'),
            new ReportNumber('Expired', 'Past its validity period and still within the time it can be renewed in. It does not count.'),
            new ReportNumber('Lapsed', 'Expired for longer than it can be renewed. It is earned again from the start.'),
            new ReportNumber('Revoked', 'Revoked by an admin by the end of the day.'),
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
            new ReportColumn('certification', 'Certification', ReportColumnType::Text),
            new ReportColumn('current', 'Current', ReportColumnType::Integer, totaled: true),
            new ReportColumn('dueForRenewal', 'Due for renewal', ReportColumnType::Integer, totaled: true),
            new ReportColumn('expired', 'Expired', ReportColumnType::Integer, totaled: true),
            new ReportColumn('lapsed', 'Lapsed', ReportColumnType::Integer, totaled: true),
            new ReportColumn('revoked', 'Revoked', ReportColumnType::Integer, totaled: true),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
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
     * One row for each certification on file at the query's moment and not deleted by then, by name, each
     * with its holdings counted by state on the query's day.
     *
     * @param  ReportQuery  $query  The day and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $at = $query->atText();
        /** @var list<Certification> $certifications */
        $certifications = Certification::query()
            ->where('created_at', '<=', $at)
            ->where(static fn (Builder $open): Builder => $open->whereNull('retired_at')->orWhere('retired_at', '>', $at))
            ->orderBy('name')->orderBy('id')->limit($limit + 1)->get()->all();
        $counts = [];
        $byKey = [];
        foreach ($certifications as $certification) {
            $byKey[$certification->id] = $certification;
        }
        foreach ($this->connections->connection()->select(self::GROUPS, [$at, $at, $at]) as $group) {
            /** @var object{certification_id: int|string, revoked: bool, period_starts_on: string, holdings: int|string} $group */
            $certification = $byKey[(int) $group->certification_id] ?? null;
            if ($certification === null) {
                continue;
            }
            $state = $this->standings->standing($certification, $group->period_starts_on, $group->revoked, $query->to)->state;
            $counts[$certification->id][$state->value] = ($counts[$certification->id][$state->value] ?? 0) + (int) $group->holdings;
        }
        $rows = [];
        foreach ($certifications as $certification) {
            $counted = $counts[$certification->id] ?? [];
            $rows[] = new ReportRowValues(null, [
                'certification' => $certification->name,
                'current' => $counted['current'] ?? 0,
                'dueForRenewal' => $counted['dueForRenewal'] ?? 0,
                'expired' => $counted['expired'] ?? 0,
                'lapsed' => $counted['lapsed'] ?? 0,
                'revoked' => $counted['revoked'] ?? 0,
            ]);
        }

        return $rows;
    }
}
