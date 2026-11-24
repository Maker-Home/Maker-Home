<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\People\PersonAges;
use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\Money;
use App\Support\People\AgeBand;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Members by age band, on a day (docs/design.md AGE-9, AGE-1, AGE-2, REP-1, REP-2): the members at the end
 * of the day in each age band, as the bands are set when it is run, and those with no date of birth on
 * record. A member is who the one place the reports count members says ({@see MemberCounts}), in good
 * standing or in grace, so the rows add up to the members Joins and departures gives at the end of that
 * day. The band each is in on the day is asked of the ages' one place ({@see PersonAges::bandOn()}),
 * from the date of birth, and is worked out nowhere else. Every band is a row, even at none.
 *
 * A row names nobody and yet tells of everyone's memberships and ages, so it is given only to a caller who
 * lists every membership ({@see WholeReport}). A band of one member is that person's age, so every row asks
 * the permission to see a person's age besides ({@see RowPermissionReport}): a reader who does not hold it
 * for every record, a person or an integration key, is given no band's count at all, never a zero in its
 * place (REP-7, SEC-6). It is heavy: it reads every person's standing. It stores nothing.
 */
final readonly class MembersByAgeBandReport implements RowPermissionReport, WholeReport
{
    /** The words of the row of members with no date of birth on record. */
    public const string NO_DATE_OF_BIRTH = 'No date of birth on record';

    /**
     * @param  MemberCounts  $counts  Who is a member at the run's moment.
     * @param  PersonAges  $ages  The bands, and the band each member is in on the day.
     */
    public function __construct(
        private MemberCounts $counts,
        private PersonAges $ages,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'membersByAgeBand';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Members by age band';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The members on a day, in good standing or in grace, in each age band, and those with no date of birth on record. Given only to a reader who sees people\'s ages.';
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
            new ReportNumber('Age band', 'Each age band, named by the ages it holds, as the bands are set when the report is run, the youngest first, and then the members with no date of birth on record. A member\'s band is worked out from their date of birth on the day, so a birthday moves them with nothing edited. An age the person stated, or a band a plan added them as, is no date of birth: they are counted in the last row.'),
            new ReportNumber('Members', 'The people in good standing or in grace at the end of the day in that band, as every report counts members: added up over the rows, they are the members at the end of that day in Joins and departures. A suspended person is not counted. Each person of a household is counted on their own. A merged record counts for nobody.'),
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
     * Its columns: the members are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('ageBand', 'Age band', ReportColumnType::Text),
            new ReportColumn('members', 'Members', ReportColumnType::Integer, totaled: true),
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
     * It is heavy: it reads every person's standing.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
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
     * The permission each row asks: to see a person's age.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::MembersDateOfBirthView];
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
     * A row for each band, the youngest first, then the row of no date of birth on record, each asking the
     * permission to see a person's age.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $bands = $this->ages->bands();
        $counts = array_fill(0, count($bands), 0);
        $unknown = 0;
        $this->counts->at([$query->at], function (array $members, array $people) use ($query, $bands, &$counts, &$unknown): void {
            foreach (array_keys($members[0]) as $personKey) {
                $person = $people[$personKey] ?? throw new \LogicException('A member is one of the batch read.');
                $index = self::indexOf($this->ages->bandOn($person, $query->at), $bands);
                if ($index === null) {
                    $unknown++;
                } else {
                    $counts[$index]++;
                }
            }
        });
        $rows = [];
        foreach ($bands as $index => $band) {
            $rows[] = new ReportRowValues(null, ['ageBand' => AgeBandWords::of($band), 'members' => $counts[$index]], shownWith: Permission::MembersDateOfBirthView);
        }
        $rows[] = new ReportRowValues(null, ['ageBand' => self::NO_DATE_OF_BIRTH, 'members' => $unknown], shownWith: Permission::MembersDateOfBirthView);

        return array_slice($rows, 0, $limit + 1);
    }

    /**
     * Where a band stands among the bands; null for none.
     *
     * @param  ?AgeBand  $band  The band; null for none.
     * @param  list<AgeBand>  $bands  The bands.
     */
    private static function indexOf(?AgeBand $band, array $bands): ?int
    {
        if ($band === null) {
            return null;
        }
        foreach ($bands as $index => $each) {
            if ($each->from === $band->from && $each->until === $band->until) {
                return $index;
            }
        }

        return null;
    }
}
