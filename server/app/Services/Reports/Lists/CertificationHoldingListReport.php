<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Certifications\CertificationState;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Certifications\ListCertificationHoldingsRequest;
use App\Models\Certifications\CertificationHolding;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of certification holdings, declared as a report (docs/design.md REP-3, ADM-1, CERT-6,
 * CERT-13), so it can be saved as a view, exported and sent on a schedule: every holding on file by the
 * end of a day, revoked ones included, by the holder's name, under the filters of the list
 * `listCertificationHoldings` by the same names. It reads its rows through the list's own query
 * ({@see CertificationHoldings::listQuery()}), each value checked by the list's own rules, and each
 * holding stands on the run's day as the list works it out, from its last grant and its revocation as
 * they are on file now. It needs the permission that views holdings, and holds personal data: a row is
 * its holder's, and is kept only for a caller who may see the holder's name, as the list keeps it.
 *
 * An area's steward or an instructor may hold the permission for the certifications of their own areas or
 * courses alone, and the list gives them those holdings alone; the engine's check of each row asks of the
 * holder, not of the certification, so it would not keep them to those. A person who holds it for their own
 * holdings and their household's alone is refused the list. So the report is run only by a caller who holds
 * the permission for every record ({@see WholeReport}), and is never given a narrower list.
 */
final readonly class CertificationHoldingListReport implements ListReport, WholeReport
{
    /** How many holdings are read at once. */
    private const int BATCH = 500;

    /**
     * @param  CertificationHoldings  $holdings  The list's own query, each holding's last grant and where it stands.
     * @param  Certifications  $certifications  The certification a filter names.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     * @param  CertificationSources  $sources  Which certifications carry permissions.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private Certifications $certifications,
        private ListFilters $filters,
        private CertificationSources $sources,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'certificationHoldingList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Certification holdings';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every certification held by the end of a day: who holds it, where it stands, from when to when it is valid and when it was last granted.';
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
            new ReportNumber('State', 'Current, expired or revoked, as the list says it, on the day of the run.'),
        ];
    }

    /**
     * The filters of the list of holdings, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('certificationId', 'Only the holdings of this certification, by its id.'),
            new ReportParameter('state', 'Only the holdings that stand so on the day of the run, in the organization\'s time zone.', array_map(static fn (CertificationState $state): string => $state->value, CertificationState::cases())),
            new ReportParameter('carriesPermissions', 'Only the holdings of the certifications that carry any permission, with true; only those of the certifications that carry none, with false.', ['true', 'false'], asks: Permission::SystemRoleView),
        ];
    }

    /**
     * Its columns, each named as the list names its field.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('certification', 'Certification', ReportColumnType::Text),
            new ReportColumn('state', 'State', ReportColumnType::Text),
            new ReportColumn('validFrom', 'Valid from', ReportColumnType::Date),
            new ReportColumn('validUntil', 'Valid until', ReportColumnType::Date),
            new ReportColumn('lastGrantedAt', 'Last granted', ReportColumnType::Text),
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
     * The permission that views holdings.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView];
    }

    /**
     * It holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * Its list's operation asks nothing for everyone beside the report's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return [];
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
     * A row tells no more of its holder than their name, which the list asks alone.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells when each holding was first granted, which the list shows already.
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
     * The holdings on file at the query's moment that the list's filters keep, in the list's order, read a
     * batch at a time, each batch's holders, certifications and last grants read together. A filter the
     * list would refuse, or a certification not on file, finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListCertificationHoldingsRequest, $query->parameters)) {
            return [];
        }
        $certificationId = $query->parameter('certificationId');
        $certification = $certificationId === null ? null : $this->certifications->record($certificationId);
        if ($certificationId !== null && $certification === null) {
            return [];
        }
        $state = $query->parameter('state');
        $carrying = $query->parameter('carriesPermissions');
        $carries = $carrying === null ? null : ($carrying === 'true' ? '' : 'NOT ').$this->sources->carriesCondition();
        $holdings = $this->holdings->listQuery(null, $certification, $state === null ? null : CertificationState::from($state), $query->to, null, $carries)
            ->where('certification_holdings.created_at', '<=', $query->atText());
        $rows = [];
        foreach ($holdings->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<CertificationHolding> $batch */
            $batch = array_values($chunk->all());
            (new CertificationHolding)->newCollection($batch)->load(['person', 'certification']);
            $last = $this->holdings->lastGrants($batch);
            foreach ($batch as $holding) {
                $grant = $last[$holding->id] ?? throw new \LogicException('A holding has a grant.');
                $standing = $this->holdings->standingOf($holding, $holding->certification, $grant, $query->to);
                $rows[] = new ReportRowValues($holding->person->publicId(), [
                    'person' => $holding->person->display_name,
                    'certification' => $holding->certification->name,
                    'state' => $standing->state->value,
                    'validFrom' => $standing->validFrom,
                    'validUntil' => $standing->validUntil,
                    'lastGrantedAt' => self::moment($grant->granted_at),
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * A moment as a cell writes it, in UTC.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function moment(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
