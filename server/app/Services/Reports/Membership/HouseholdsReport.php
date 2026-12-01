<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\ContinuousStanding;
use App\Services\Memberships\MembershipPlans;
use App\Services\Reports\Lists\MembershipListReport;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The households, on a day (docs/design.md MEM-2, AGE-9, PRM-15, REP-2): a row for each person with a
 * place in a household on the day, its payer among them, with the household, named by its payer, whether
 * the person is its payer, the plan of the membership that covers the household that day, and whether a
 * date of birth is on record for the person. Kept to the people with none on record, it is the list of
 * the people on a household's account with no date of birth on record: until one is recorded they are not
 * known to be adults, and see of the account what a person under 18 sees (PRM-15).
 *
 * The membership that covers a household on the day is, of the household's memberships made by the
 * run's moment, the best that stands good or in grace on that day by its own facts, the newest of equals,
 * as the voting roll reads who is covered ({@see ContinuousStanding::coveredOn()});
 * the plan it was on that day is named as it is now. Who pays a household is recorded as it is now, and so
 * is said as it is now.
 *
 * It holds personal data. Its permission and the class a row tells are the list of memberships', by that
 * list's own code ({@see MembershipListReport}): a person's household is a fact of their account. Whether a
 * date of birth is on record is of the class of a date of birth, so its cells are empty for a reader who
 * does not see that class, and the run kept to those with none is refused to a reader who does not see it
 * for everyone. A run reads a fixed few statements, however many households there are.
 */
final readonly class HouseholdsReport implements PeopleRows, ReportDefinition
{
    /** The parameter that keeps the people with no date of birth on record. */
    public const string WITHOUT_DATE_OF_BIRTH = 'withoutDateOfBirth';

    /**
     * The statement of the places on the day, recorded by the run's moment, of people on file and not
     * merged. Its bindings, in order: the day twice and the moment; then the most rows.
     */
    private const string PLACES = <<<'SQL'
        SELECT household_members.household_id, household_members.person_id, households.payer_person_id, payer.display_name AS payer_name
        FROM household_members
        JOIN people ON people.id = household_members.person_id AND people.merged_into_person_id IS NULL
        JOIN households ON households.id = household_members.household_id
        JOIN people payer ON payer.id = households.payer_person_id
        WHERE household_members.first_day <= ? AND (household_members.last_day IS NULL OR household_members.last_day >= ?)
            AND household_members.created_at <= ?
        SQL;

    /** The end of the statement: by the household, its payer first, then by name. */
    private const string ORDERED = ' ORDER BY payer.display_name, households.id, household_members.person_id = households.payer_person_id DESC, people.display_name, people.id LIMIT ?';

    /**
     * @param  ConnectionResolverInterface  $connections  Reads the places. Its default connection is asked at each call.
     * @param  MembershipStandings  $standings  The facts of the households' memberships.
     * @param  MembershipPlans  $plans  The plan each was on, on the day.
     * @param  MembershipListReport  $memberships  The list of memberships, whose permission and row class it keeps.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipStandings $standings,
        private MembershipPlans $plans,
        private MembershipListReport $memberships,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'households';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Households';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each person in a household on a day, with the household, whether they pay for it, its plan, and whether their date of birth is on record. Kept to those with none, it lists the people on a household\'s account with no date of birth on record.';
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
            new ReportNumber('Person', 'Each person with a place in a household on the day, its payer included, recorded by the end of the day. A person who moved between households that day has a row in each. A merged record is in no row.'),
            new ReportNumber('Household', 'The household, named by the display name of the person who pays for it now.'),
            new ReportNumber('Payer', 'Whether the person pays for the household now.'),
            new ReportNumber('Plan', 'The plan, on the day, of the membership that covers the household that day: of its memberships, the best that stands good or in grace on the day by its own standing, the newest of equals. Named as it is now. Empty where none covers it that day.'),
            new ReportNumber('Date of birth on record', 'Whether a date of birth is on record for the person when the report is run. Kept to those with none, it is the list of the people on a household\'s account with no date of birth on record: until one is recorded they are not known to be adults, and see what a person under 18 sees of the account.'),
        ];
    }

    /**
     * The parameter that keeps the people with no date of birth on record.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter(self::WITHOUT_DATE_OF_BIRTH, 'Only the people with no date of birth on record, with true.', ['true'], filters: VisibilityClass::Private),
        ];
    }

    /**
     * Its columns; a run may be grouped by the household.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('household', 'Household', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text),
            new ReportColumn('payer', 'Payer', ReportColumnType::Boolean, VisibilityClass::Account),
            new ReportColumn('plan', 'Plan', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('dateOfBirthOnRecord', 'Date of birth on record', ReportColumnType::Boolean, VisibilityClass::Private),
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
     * The list of memberships' permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->memberships->permissions();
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
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * The class a row of the list of memberships tells: a fact of the person's account.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return $this->memberships->rowClass();
    }

    /**
     * A past day tells who was in a household then, which is of the class its rows already ask.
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
     * A row for each place in a household on the day, by the household, its payer first, then by name.
     *
     * @param  ReportQuery  $query  The day, the moment and whether to keep those with no date of birth.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $day = $query->to;
        $sql = self::PLACES.($query->parameter(self::WITHOUT_DATE_OF_BIRTH) === 'true' ? ' AND people.date_of_birth IS NULL' : '').self::ORDERED;
        $places = [];
        foreach ($this->connections->connection()->select($sql, [$day, $day, $query->atText(), $limit + 1]) as $row) {
            /** @var object{household_id: int|string, person_id: int|string, payer_person_id: int|string, payer_name: string} $row */
            $places[] = ['household' => (int) $row->household_id, 'person' => (int) $row->person_id, 'payer' => (int) $row->payer_person_id, 'payerName' => $row->payer_name];
        }
        if ($places === []) {
            return [];
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_column($places, 'person'))))->get()->keyBy('id')->all();
        $plans = $this->plansOf(array_values(array_unique(array_column($places, 'household'))), $query);
        $rows = [];
        foreach ($places as $place) {
            $person = $people[$place['person']] ?? throw new \LogicException('A place is held by a person on file.');
            $rows[] = new ReportRowValues($person->publicId(), [
                'household' => $place['payerName'],
                'displayName' => $person->display_name,
                'payer' => $place['person'] === $place['payer'],
                'plan' => $plans[$place['household']] ?? null,
                'dateOfBirthOnRecord' => $person->date_of_birth !== null,
            ]);
        }

        return $rows;
    }

    /**
     * The name of the plan that covers each of some households on the day: of each household's
     * memberships made by the moment, the best that stands good or in grace on the day as a membership,
     * the newest of equals, on the plan it was on that day, named as it is now.
     *
     * @param  list<int>  $householdKeys  The households' row keys.
     * @param  ReportQuery  $query  The day and the moment.
     * @return array<int, string> By the households' row keys; a household none covers is left out.
     */
    private function plansOf(array $householdKeys, ReportQuery $query): array
    {
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->whereIn('household_id', $householdKeys)->where('created_at', '<=', $query->atText())->orderBy('id')->get()->all());
        if ($memberships === []) {
            return [];
        }
        $facts = $this->standings->factsOf($memberships);
        $chosen = [];
        foreach ($memberships as $membership) {
            $standing = $facts[$membership->id]->standingOn($query->to, false);
            $householdKey = $membership->household_id;
            if ($householdKey === null || ! $standing->isMember()) {
                continue;
            }
            $best = $chosen[$householdKey] ?? null;
            if ($best === null || $standing->rank() >= $best['rank']) {
                $chosen[$householdKey] = ['membership' => $membership, 'rank' => $standing->rank()];
            }
        }
        if ($chosen === []) {
            return [];
        }
        $plans = $this->plans->plansOn(array_values(array_map(static fn (array $best): Membership => $best['membership'], $chosen)), $query->to);
        $names = [];
        foreach ($chosen as $householdKey => $best) {
            if (isset($plans[$best['membership']->id])) {
                $names[$householdKey] = $plans[$best['membership']->id]->name;
            }
        }

        return $names;
    }
}
