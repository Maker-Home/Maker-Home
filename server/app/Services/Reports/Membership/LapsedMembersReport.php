<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipPlans;
use App\Services\Reports\Lists\MembershipListReport;
use App\Services\Reports\Lists\PeopleListReport;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The memberships that lapsed in a period (docs/design.md REP-4, REP-1, REP-2, MEM-6): a row for each day
 * of the period on which a membership's own standing became lapsed, the day after its grace ended unpaid.
 * The day is the one the clock gives `membership.lapsed` on, read from the memberships as they stand when the
 * report is run, by the same rule ({@see MembershipAnnouncements::transition()}), never a second way. It gives the holder's
 * name, the plan as it is now, the last day paid for before the lapse, the day it lapsed, and whether the
 * holder is a member again at the moment the run is for, by any membership, as the one place the reports
 * count members says ({@see MemberCounts::isMember()}). A merged record is in no row.
 *
 * It holds personal data. Its permission and the class a run for a day before today tells are the list of
 * people's, by that list's own code ({@see PeopleListReport}). A row tells a fact of its person's
 * membership, so the class it tells is the list of memberships' ({@see MembershipListReport}). A run reads
 * the same few statements however many memberships there are, and stores nothing.
 */
final readonly class LapsedMembersReport implements PeopleRows, ReportDefinition
{
    /**
     * @param  MembershipStatuses  $statuses  The facts of each membership, and where each holder stands.
     * @param  MembershipPlans  $plans  The plan each membership is on now.
     * @param  PeopleListReport  $people  The list of people, whose permission and past day's class it keeps.
     * @param  MembershipListReport  $memberships  The list of memberships, whose row class it keeps.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private MembershipPlans $plans,
        private PeopleListReport $people,
        private MembershipListReport $memberships,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'lapsedMembers';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Lapsed members';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The memberships that lapsed in the period, with the last day paid for and whether the person is a member again.';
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
            new ReportNumber('Display name', 'The person who holds a membership that lapsed on a day of the period: the day after its grace ended with nothing paid. A membership that lapsed twice in the period has a row for each.'),
            new ReportNumber('Plan', 'The membership\'s plan, named as it is now.'),
            new ReportNumber('Last day paid', 'The last day the membership was paid for before it lapsed.'),
            new ReportNumber('Lapsed on', 'The day it lapsed, read from the memberships as they stand when the report is run: a gap that was later paid for is no lapse.'),
            new ReportNumber('Back as a member', 'Whether the person is in good standing or in grace at the end of the period, or now where the period ends today, by any membership.'),
        ];
    }

    /**
     * It has no parameter of its own.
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
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text),
            new ReportColumn('plan', 'Plan', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('lastDayPaid', 'Last day paid', ReportColumnType::Date, VisibilityClass::Account),
            new ReportColumn('lapsedOn', 'Lapsed on', ReportColumnType::Date, VisibilityClass::Account),
            new ReportColumn('backAsMember', 'Back as a member', ReportColumnType::Boolean, VisibilityClass::Account),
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
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The list of people's permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->people->permissions();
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
     * It is light: a run reads the same few statements however many memberships there are.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * The class a row of the list of memberships tells: that its person holds a membership.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return $this->memberships->rowClass();
    }

    /**
     * The class a run of the list of people for a day before today tells.
     */
    #[\Override]
    public function pastDayClass(): VisibilityClass
    {
        return $this->people->pastDayClass();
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
     * A row for each lapse in the period, by the day it lapsed, then the holder's display name.
     *
     * @param  ReportQuery  $query  The period and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()
            ->whereIn('person_id', Person::query()->select('id')->whereNull('merged_into_person_id'))
            ->orderBy('id')->get()->all());
        $lapses = [];
        foreach ($this->statuses->getDetailsByMembership($memberships) as $membershipKey => $details) {
            foreach (self::lapsesIn($details, $query->from, $query->to) as $day) {
                $lapses[] = ['membership' => $membershipKey, 'day' => $day, 'lastPaid' => $details->lastPaidBy($day)];
            }
        }
        if ($lapses === []) {
            return [];
        }
        $byKey = [];
        foreach ($memberships as $membership) {
            $byKey[$membership->id] = $membership;
        }
        $lapsed = [];
        foreach ($lapses as $lapse) {
            $lapsed[$lapse['membership']] = $byKey[$lapse['membership']];
        }
        $lapsed = array_values($lapsed);
        /** @var array<int, Person> $holders */
        $holders = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->person_id, $lapsed))))->get()->keyBy('id')->all();
        $back = $this->statuses->getPersonStatusesAt(array_values($holders), $query->at);
        $plans = $this->plans->plansNow($lapsed);
        usort($lapses, static function (array $one, array $other) use ($byKey, $holders): int {
            $first = $holders[$byKey[$one['membership']]->person_id];
            $second = $holders[$byKey[$other['membership']]->person_id];

            return [$one['day'], $first->display_name, $first->id, $one['membership']] <=> [$other['day'], $second->display_name, $second->id, $other['membership']];
        });
        $rows = [];
        foreach ($lapses as $lapse) {
            $holder = $holders[$byKey[$lapse['membership']]->person_id];
            $rows[] = new ReportRowValues($holder->publicId(), [
                'displayName' => $holder->display_name,
                'plan' => ($plans[$lapse['membership']] ?? null)?->name,
                'lastDayPaid' => $lapse['lastPaid'],
                'lapsedOn' => $lapse['day'],
                'backAsMember' => MemberCounts::isMember($back[$holder->id] ?? null),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The days of a span on which a membership's own standing became lapsed, as the clock announces it.
     *
     * @param  MembershipDetails  $details  The membership's facts.
     * @param  string  $from  The span's first day, `Y-m-d`.
     * @param  string  $to  Its last day, `Y-m-d`.
     * @return list<string>
     */
    private static function lapsesIn(MembershipDetails $details, string $from, string $to): array
    {
        $days = [];
        foreach ($details->boundaryDays() as $day) {
            if ($day < $from || $day > $to) {
                continue;
            }
            if (MembershipAnnouncements::transition($details->getStatusOn(MembershipDetails::addDays($day, -1), false), $details->getStatusOn($day, false)) === HookName::MembershipLapsed) {
                $days[] = $day;
            }
        }

        return $days;
    }
}
