<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\DownloadableReport;
use App\Contracts\Reports\PeopleRows;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Services\Memberships\ContinuousStanding;
use App\Services\Memberships\MembershipPlans;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;

/**
 * The voting roll, declared as a report (docs/design.md MEM-17, VOT-2, REP-1): each person a membership
 * covers on a day, whether they may vote and whether they may stand for the board, worked out from the
 * standing on record ({@see ContinuousStanding}). Each member of a household is a row of their own. How
 * many months of unbroken good standing standing for the board asks is a parameter, six where it is left
 * out. It needs the permission that lists memberships, and holds personal data. A row tells that its
 * person is covered by a membership, which is of the class `account`, so a row is kept only for a caller
 * who sees that class on its person (SEC-10). A done run is given as a file, which the vote's outside tool
 * reads.
 */
final readonly class VotingRollReport implements DownloadableReport, PeopleRows
{
    /** The months of unbroken good standing that standing for the board asks where the run does not say. */
    public const int MONTHS = 6;

    /** The most months a run may ask. */
    public const int MOST_MONTHS = 24;

    /**
     * @param  ContinuousStanding  $standing  Who is covered on a day, and since when each has been in good standing.
     * @param  MembershipPlans  $plans  The plan each membership is on, on the day.
     */
    public function __construct(private ContinuousStanding $standing, private MembershipPlans $plans) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'votingRoll';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Voting roll';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each person a membership covers on a day, whether they may vote and whether they may stand for the board.';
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
            new ReportNumber('Good standing', 'A day counts when a paid or assigned period covers it as recorded now and the person is not suspended. A renewal paid late, inside grace, leaves no gap; a day in grace does not count.'),
            new ReportNumber('May vote', 'In good standing on the day.'),
            new ReportNumber('May stand', 'In good standing on every day of the months before it.'),
            new ReportNumber('In good standing since', 'The first day of the unbroken run of days in good standing that reaches the day.'),
        ];
    }

    /**
     * How many months standing for the board asks.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('months', 'How many months of good standing standing for the board asks; '.self::MONTHS.' where it is left out.', array_map(strval(...), range(1, self::MOST_MONTHS)))];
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
            new ReportColumn('plan', 'Plan', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('mayVote', 'May vote', ReportColumnType::Boolean, VisibilityClass::Account),
            new ReportColumn('mayStand', 'May stand', ReportColumnType::Boolean, VisibilityClass::Account),
            new ReportColumn('inGoodStandingSince', 'In good standing since', ReportColumnType::Date, VisibilityClass::Account),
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
     * The permission that lists memberships.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersMembershipView];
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
     * A row tells that its person is covered by a membership.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Account;
    }

    /**
     * A past day tells where each person stood then, which is of the class its rows already ask.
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
     * The people a membership covers on the query's day, by name.
     *
     * @param  ReportQuery  $query  The day, and the months standing for the board asks.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $day = $query->to;
        $months = (int) ($query->parameter('months') ?? self::MONTHS);
        $covered = $this->standing->coveredOn($day);
        if ($covered === []) {
            return [];
        }
        $plans = $this->plans->plansOn(array_values($covered), $day);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $day)?->subMonthsNoOverflow($months)->format('Y-m-d')
            ?? throw new \LogicException("{$day} is not a day written Y-m-d.");
        $dayBefore = MembershipFacts::addDays($day, -1);
        $rows = [];
        foreach (Person::query()->whereIn('id', array_keys($covered))->whereNull('merged_into_person_id')->orderBy('display_name')->orderBy('id')->lazy(500)->chunk(500) as $chunk) {
            /** @var list<Person> $people */
            $people = array_values($chunk->all());
            $keys = array_map(static fn (Person $person): int => $person->id, $people);
            $since = $this->standing->goodSince($keys, $day);
            $sinceBefore = $this->standing->goodSince($keys, $dayBefore);
            foreach ($people as $person) {
                $before = $sinceBefore[$person->id] ?? null;
                $rows[] = new ReportRowValues($person->publicId(), [
                    'name' => $person->display_name,
                    'plan' => ($plans[$covered[$person->id]->id] ?? null)?->name,
                    'mayVote' => ($since[$person->id] ?? null) !== null,
                    'mayStand' => $before !== null && $before <= $from,
                    'inGoodStandingSince' => $since[$person->id] ?? null,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }
}
