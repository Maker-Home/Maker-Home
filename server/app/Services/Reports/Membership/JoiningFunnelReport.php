<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Models\People\HouseholdMember;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Access\AccessEntriesByHourReport;
use App\Services\Reports\Agreements\ReportAgreements;
use App\Support\Memberships\Money;
use App\Support\Memberships\PaidSpan;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The joining funnel, over a period (docs/design.md REP-4, MEM-5, MEM-22, MIG-24, REP-1, REP-9): of the
 * people first granted the tour's certification on a day of the period, how many had reached each step of
 * joining by the moment the run is for, whatever the order they reached it in. The steps are the tour; the
 * paperwork, a signature of every agreement a door at the top asks, those required for entering the building
 * and using tools and those the areas at the top list, each any version, as they stand when the report is run
 * ({@see ReportAgreements::askedAtTheTop()}); the payment,
 * a paid period begun of a membership that covers them, as holder or in a household, read from the
 * membership's facts ({@see MembershipStatuses::getDetailsByMembership()}); the orientation's certification granted; and
 * a first visit, an entry as Entries by day and hour counts one ({@see AccessEntriesByHourReport}). The
 * design names no record of which certification is the tour and which the orientation, so a run names
 * them, as the one-off grant of the starting certifications does; with no orientation named, its row's
 * cells are empty, and so are the paperwork's where a door at the top asks no agreement. It is compared with the period before.
 *
 * A row names nobody and yet tells of everyone's memberships, so it is given only to a caller who lists
 * every membership ({@see WholeReport}). The row of a first visit is read from the access record, so it asks
 * the permission that reads that record besides ({@see RowPermissionReport}), as the reports of entries do:
 * a reader who does not hold it for every record, a steward kept to some areas among them, is not given
 * that row. A run reads a fixed few statements, however many people it counts. It stores nothing.
 */
final readonly class JoiningFunnelReport implements RowPermissionReport, WholeReport
{
    /** The parameter that names the tour's certification. */
    public const string TOUR = 'tourCertificationId';

    /** The parameter that names the orientation's certification. */
    public const string ORIENTATION = 'orientationCertificationId';

    /** The step read from the access record. */
    public const string FIRST_VISIT = 'First visit';

    /**
     * The statement of each person counted, with the steps read from the record. Its bindings, in order:
     * the tour's certification, the moment and the period's first moment; the listed agreements'
     * documents, as one array, and the moment twice; the orientation's certification and the moment; the moment.
     */
    private const string TOURED = <<<'SQL'
        SELECT toured.person_id,
            NOT EXISTS (
                SELECT 1 FROM unnest(?::bigint[]) AS asked(document_id)
                WHERE NOT EXISTS (
                    SELECT 1 FROM agreement_signatures
                    JOIN document_versions ON document_versions.id = agreement_signatures.document_version_id
                    WHERE agreement_signatures.person_id = toured.person_id AND document_versions.document_id = asked.document_id
                        AND agreement_signatures.signed_at <= ?
                        AND NOT EXISTS (SELECT 1 FROM agreement_signature_voids
                            WHERE agreement_signature_voids.agreement_signature_id = agreement_signatures.id AND agreement_signature_voids.created_at <= ?)
                )
            ) AS signed,
            EXISTS (
                SELECT 1 FROM certification_grants
                JOIN certification_holdings ON certification_holdings.id = certification_grants.certification_holding_id
                WHERE certification_holdings.person_id = toured.person_id AND certification_holdings.certification_id = ?::bigint
                    AND certification_grants.granted_at <= ?
            ) AS oriented,
            EXISTS (
                SELECT 1 FROM access_records
                WHERE access_records.person_id = toured.person_id AND access_records.allowed AND access_records.action = 'start' AND access_records.checked_at <= ?
                    AND (access_records.tool_id IS NOT NULL OR access_records.area_id IS NOT NULL)
            ) AS visited
        FROM (
            SELECT certification_holdings.person_id
            FROM certification_grants
            JOIN certification_holdings ON certification_holdings.id = certification_grants.certification_holding_id
            JOIN people ON people.id = certification_holdings.person_id AND people.merged_into_person_id IS NULL
            WHERE certification_holdings.certification_id = ? AND certification_grants.granted_at <= ?
            GROUP BY certification_holdings.person_id
            HAVING min(certification_grants.granted_at) >= ?
        ) toured
        SQL;

    /**
     * @param  Certifications  $certifications  The two certifications, by their ids.
     * @param  ReportAgreements  $agreements  The agreements the areas at the top list.
     * @param  MembershipStatuses  $statuses  The facts of the memberships that cover each person.
     * @param  MembershipDays  $days  Where the period starts.
     * @param  ConnectionResolverInterface  $connections  Reads the steps. Its default connection is asked at each call.
     */
    public function __construct(
        private Certifications $certifications,
        private ReportAgreements $agreements,
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'joiningFunnel';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Joining funnel';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Of the people given the tour in the period, how many have signed every agreement the areas at the top list, paid, been through orientation and made a first visit, as things stand at the end of the period.';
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
            new ReportNumber('Tour', 'The people first granted the tour\'s certification on a day of the period. Each step counts those same people, each once, who had reached it by the end of the period, in whatever order. A merged record counts for nobody.'),
            new ReportNumber('Paperwork', 'Signed every agreement the areas at the top list, as the lists stand when the report is run, each any version, by the end of the period, by their own part or by a parent or guardian, a signature voided by then not counted. Empty where the areas at the top list no agreement.'),
            new ReportNumber('Payment', 'A membership that covers them, one they hold or one of a household their place in stood on the last day of the period, has a paid period that began by the last day of the period, as the membership\'s periods stand when the report is run.'),
            new ReportNumber('Orientation', 'Granted the orientation\'s certification by the end of the period. Empty where no orientation\'s certification is named.'),
            new ReportNumber('First visit', 'Made an entry by the end of the period: a check that was allowed at a tool or an area. Given only to a reader who reads the whole access record.'),
            new ReportNumber('Share', 'The people at the step as a whole percent of the people given the tour, rounded. Empty where nobody was given the tour.'),
        ];
    }

    /**
     * The two certifications.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter(self::TOUR, 'The certification granted at the tour, by its id.', required: true),
            new ReportParameter(self::ORIENTATION, 'The certification granted at orientation, by its id; left out, the orientation is not counted.'),
        ];
    }

    /**
     * Its columns: the people at each step are not totaled, since each step counts the same people.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('step', 'Step', ReportColumnType::Text),
            new ReportColumn('people', 'People', ReportColumnType::Integer),
            new ReportColumn('share', 'Share', ReportColumnType::Integer),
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
     * A past day tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The permission the row of a first visit asks: to read the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::AccessAccessRecordView];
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
     * A row for each step, in order. A tour's or an orientation's id that names no certification finds
     * no rows.
     *
     * @param  ReportQuery  $query  The period, the moment and the two certifications.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $tour = $this->certifications->record($query->parameter(self::TOUR) ?? '');
        $orientationId = $query->parameter(self::ORIENTATION);
        $orientation = $orientationId === null ? null : $this->certifications->record($orientationId);
        if (! $tour instanceof Certification || ($orientationId !== null && ! $orientation instanceof Certification)) {
            return [];
        }
        $listed = $this->agreements->askedAtTheTop();
        $at = $query->atText();
        $start = $this->days->startOf($query->from)->format('Y-m-d H:i:s.uP');
        $counts = ['tour' => 0, 'paperwork' => 0, 'payment' => 0, 'orientation' => 0, 'visit' => 0];
        $people = [];
        foreach ($this->connections->connection()->select(self::TOURED, ['{'.implode(',', array_map(static fn (Document $agreement): int => $agreement->id, $listed)).'}', $at, $at, $orientation?->id, $at, $at, $tour->id, $at, $start]) as $row) {
            /** @var object{person_id: int|string, signed: bool, oriented: bool, visited: bool} $row */
            $people[] = (int) $row->person_id;
            $counts['tour']++;
            $counts['paperwork'] += $row->signed ? 1 : 0;
            $counts['orientation'] += $row->oriented ? 1 : 0;
            $counts['visit'] += $row->visited ? 1 : 0;
        }
        $counts['payment'] = count($this->paidBy($people, $query));
        $steps = [
            ['Tour', $counts['tour']],
            ['Paperwork', $listed === [] ? null : $counts['paperwork']],
            ['Payment', $counts['payment']],
            ['Orientation', $orientation === null ? null : $counts['orientation']],
            [self::FIRST_VISIT, $counts['visit']],
        ];
        $rows = [];
        foreach ($steps as [$step, $reached]) {
            $rows[] = new ReportRowValues(null, [
                'step' => $step,
                'people' => $reached,
                'share' => $reached === null || $counts['tour'] === 0 ? null : (int) round($reached * 100 / $counts['tour']),
            ], shownWith: $step === self::FIRST_VISIT ? Permission::AccessAccessRecordView : null);
        }

        return array_slice($rows, 0, $limit + 1);
    }

    /**
     * Those of some people a membership covers, as holder or through a household whose place in it stood on
     * the period's last day, made by the moment, with a paid period that began by that day.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ReportQuery  $query  The period and the moment.
     * @return array<int, true> By the people's row keys.
     */
    private function paidBy(array $personKeys, ReportQuery $query): array
    {
        if ($personKeys === []) {
            return [];
        }
        $day = $query->to;
        $placed = [];
        foreach (HouseholdMember::query()->whereIn('person_id', $personKeys)->where('first_day', '<=', $day)->where(static fn (Builder $open): Builder => $open->whereNull('last_day')->orWhere('last_day', '>=', $day))->where('created_at', '<=', $query->atText())->get(['person_id', 'household_id']) as $place) {
            $placed[$place->household_id][] = $place->person_id;
        }
        $householdKeys = array_keys($placed);
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()
            ->where(static function (Builder $covering) use ($personKeys, $householdKeys): void {
                $covering->whereIn('person_id', $personKeys);
                if ($householdKeys !== []) {
                    $covering->orWhereIn('household_id', $householdKeys);
                }
            })
            ->where('created_at', '<=', $query->atText())
            ->get()->all());
        if ($memberships === []) {
            return [];
        }
        $byKey = [];
        foreach ($memberships as $membership) {
            $byKey[$membership->id] = $membership;
        }
        $counted = array_flip($personKeys);
        $paid = [];
        foreach ($this->statuses->getDetailsByMembership($memberships) as $membershipKey => $details) {
            $membership = $byKey[$membershipKey] ?? null;
            if ($membership === null || array_filter($details->spans, static fn (PaidSpan $span): bool => $span->startsOn <= $day) === []) {
                continue;
            }
            $covered = $membership->household_id === null ? [$membership->person_id] : [$membership->person_id, ...($placed[$membership->household_id] ?? [])];
            foreach ($covered as $personKey) {
                if (isset($counted[$personKey])) {
                    $paid[$personKey] = true;
                }
            }
        }

        return $paid;
    }
}
