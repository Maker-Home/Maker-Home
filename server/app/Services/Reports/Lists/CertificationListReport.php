<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Certifications\ListCertificationsRequest;
use App\Http\Requests\RetiredFilter;
use App\Http\Resources\Requirements\Requirement;
use App\Models\Certifications\Certification;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Requirements\RequirementWords;

/**
 * The list of certifications, declared as a report (docs/design.md REP-3, ADM-1, CERT-1), so it can be
 * saved as a view, exported and sent on a schedule: every certification on file by the end of a day,
 * those not deleted or the deleted ones alone, by name, under the filters of the list `listCertifications` by the same names. It
 * reads its rows through the list's own query ({@see Certifications::listQuery()}), each value checked by
 * the list's own rules, and each row as the list answers it ({@see CertificationAnswers::rows()}). Whether
 * one is required to enter, and whether it carries any permission, are read by the same conditions the
 * list's filters keep to, so a cell and its filter never differ. It needs the permission that views
 * certifications, and holds no personal data: a row is about a certification and names nobody.
 *
 * An area's steward may hold the permission for their own areas alone, and the list gives them those
 * certifications alone; a report is kept, shared and sent, so it is never given a narrower list, and is
 * run only by a caller who holds the permission for every record ({@see WholeReport}).
 */
final readonly class CertificationListReport implements ListReport, WholeReport
{
    /** How many certifications are read at once. */
    private const int BATCH = 500;

    /**
     * @param  Certifications  $certifications  The list's own query, and which are required to enter.
     * @param  CertificationSources  $sources  The condition of a certification that carries any permission.
     * @param  CertificationAnswers  $answers  Each row, as the list answers it.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationSources $sources,
        private CertificationAnswers $answers,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'certificationList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Certifications';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every certification on file by the end of a day, with the area it is managed from and how long it is valid for. The deleted ones are shown only where asked.';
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
            new ReportNumber('Managed from', 'The area the certification is managed from; empty for one managed for the whole organization.'),
            new ReportNumber('Valid for', 'How many days a grant of it is valid for; empty for one that does not expire.'),
            new ReportNumber('Required to enter', 'Marked as required by an area with no area above it.'),
            new ReportNumber('Carries permissions', 'It gives its holders any permission.'),
        ];
    }

    /**
     * The filters of the list of certifications, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('search', 'Only the certifications whose name holds every word, case ignored.'),
            new ReportParameter('requiredToEnter', 'Only the certifications required to enter, with true; only those that are not, with false.', ['true', 'false'], asks: Permission::CertificationsCertificationView),
            new ReportParameter(RetiredFilter::FIELD, 'Only the certifications deleted, with true; only those not deleted, with false or left out.', ['true', 'false']),
            new ReportParameter('carriesPermissions', 'Only the certifications that carry any permission, with true; only those that carry none, with false.', ['true', 'false']),
        ];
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
            new ReportColumn('name', 'Name', ReportColumnType::Text),
            new ReportColumn('managedFrom', 'Managed from', ReportColumnType::Text),
            new ReportColumn('validityDays', 'Valid for', ReportColumnType::Integer),
            new ReportColumn('grantedByHand', 'Granted by hand', ReportColumnType::Boolean),
            new ReportColumn('requiredToEnter', 'Required to enter', ReportColumnType::Boolean),
            new ReportColumn('carriesPermissions', 'Carries permissions', ReportColumnType::Boolean),
            new ReportColumn('requirements', 'Requirements', ReportColumnType::Text),
            new ReportColumn('retiredAt', 'Deleted', ReportColumnType::Text),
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
     * The permission that views certifications.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationView];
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
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past day tells when each certification was made, which the list shows already.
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
     * The certifications on file at the query's moment that the list's filters keep, in the list's order,
     * read a batch at a time, each batch answered as the list answers it, with which of it are required to
     * enter and which carry any permission read in one statement each. A filter the list would refuse
     * finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListCertificationsRequest, $query->parameters)) {
            return [];
        }
        $search = $query->parameter('search');
        $words = $search === null ? [] : preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $carrying = $query->parameter('carriesPermissions');
        $carries = $carrying === null ? null : ($carrying === 'true' ? '' : 'NOT ').$this->sources->carriesCondition();
        $certifications = $this->certifications->listQuery(
            null,
            self::flag($query->parameter('requiredToEnter')),
            $words === false ? [] : $words,
            $carries,
            $query->parameter(RetiredFilter::FIELD) === 'true',
        )->where('certifications.created_at', '<=', $query->atText());
        $rows = [];
        foreach ($certifications->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Certification> $batch */
            $batch = array_values($chunk->all());
            $keys = array_map(static fn (Certification $certification): int => $certification->id, $batch);
            $required = array_map(intval(...), Certifications::requiredToEnter()->whereIn('area_certifications.certification_id', $keys)->pluck('area_certifications.certification_id')->all());
            $carrier = array_map(intval(...), Certification::query()->whereIn('certifications.id', $keys)->whereRaw($this->sources->carriesCondition())->pluck('certifications.id')->all());
            foreach ($this->answers->rows($batch) as $index => $certification) {
                $key = $keys[$index];
                $rows[] = new ReportRowValues(null, [
                    'name' => $certification->name,
                    'managedFrom' => $certification->area?->name,
                    'validityDays' => $certification->validityDays,
                    'grantedByHand' => $certification->grantedByHand,
                    'requiredToEnter' => in_array($key, $required, true),
                    'carriesPermissions' => in_array($key, $carrier, true),
                    'requirements' => self::requirements($certification->requirements),
                    'retiredAt' => self::moment($certification->retiredAt),
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * A certification's own requirements in words, in its order, joined with semicolons; empty for none.
     *
     * @param  list<Requirement>  $requirements  Its requirements, as its answer gives them.
     */
    private static function requirements(array $requirements): string
    {
        return implode('; ', array_map(static fn (Requirement $requirement): string => RequirementWords::of($requirement->type, $requirement->document?->title, $requirement->accepts), $requirements));
    }

    /**
     * A filter of true or false, already accepted; null where it was left out.
     *
     * @param  ?string  $value  The value.
     */
    private static function flag(?string $value): ?bool
    {
        return $value === null ? null : $value === 'true';
    }

    /**
     * A moment as a cell writes it, in UTC; null for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment.
     */
    private static function moment(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
