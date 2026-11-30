<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Services\Reports\Access\AccessEntriesByHourReport;
use App\Services\Reports\Lists\MembershipListReport;
use App\Services\Reports\Lists\PeopleListReport;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The members not seen for a while, on a day (docs/design.md REP-4, ACC-13, REP-1, REP-2): a row for each
 * member at the end of the day whose last entry was more than the days asked before that end, or who has
 * none, with the plan as it is now, the day of the last entry and the days since it. A member is who the
 * one place the reports count members says ({@see MemberCounts}), in good standing or in grace. An entry
 * is what Entries by day and hour counts as one ({@see AccessEntriesByHourReport}): an allowed check at a
 * tool or an area. The last entries of every member are read in one statement, through the record's index
 * on the person.
 *
 * It reads the access record, so it needs the permission that reads it, held for every record
 * ({@see WholeReport}): a steward kept to some areas is refused it, since a person's last entry anywhere
 * would tell what their permission does not. It holds personal data. The class a row tells is the list of
 * memberships', and the class a run for a day before today tells is the list of people's, each by that
 * list's own code. It is heavy: it reads every person's standing. It stores nothing.
 */
final readonly class MembersNotSeenReport implements PeopleRows, WholeReport
{
    /** The days asked where none are given. */
    public const int DEFAULT_DAYS = 90;

    /** The fewest days that may be asked. */
    public const int FEWEST_DAYS = 14;

    /**
     * The statement of each person's last entry by the moment, of some people. Its bindings, in order: the
     * people's row keys as an array, and the moment.
     */
    private const string LAST_ENTRIES = <<<'SQL'
        SELECT access_records.person_id, max(access_records.checked_at) AS last_entry
        FROM access_records
        WHERE access_records.person_id = ANY(?::bigint[]) AND access_records.allowed AND access_records.action = 'start' AND access_records.checked_at <= ?
            AND (access_records.tool_id IS NOT NULL OR access_records.area_id IS NOT NULL)
        GROUP BY access_records.person_id
        SQL;

    /**
     * @param  MemberCounts  $counts  Who is a member at the run's moment.
     * @param  MembershipPlans  $plans  The plan each member's membership is on now.
     * @param  MembershipDays  $days  The day of each last entry.
     * @param  ConnectionResolverInterface  $connections  Reads the last entries. Its default connection is asked at each call.
     * @param  PeopleListReport  $people  The list of people, whose past day's class it keeps.
     * @param  MembershipListReport  $memberships  The list of memberships, whose row class it keeps.
     */
    public function __construct(
        private MemberCounts $counts,
        private MembershipPlans $plans,
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
        private PeopleListReport $people,
        private MembershipListReport $memberships,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'membersNotSeen';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Members not seen for a while';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The members on a day whose last entry at a door or a tool was more than some days before, or who have no entry in the access record, with the day of their last entry. The access record begins when the doors began to be read here, so a member brought by the import has no entry from before.';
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
            new ReportNumber('Person', 'Each person in good standing or in grace at the end of the day, as every report counts members, whose last entry by then was more than the days asked before it, or who has no entry in the access record. A merged record is in no row.'),
            new ReportNumber('Plan', 'The plan of the membership their standing comes from, named as it is now.'),
            new ReportNumber('Last entry', 'The day of their last entry by the end of the day: a check that was allowed at a tool or an area. A refused check is not an entry, and a check made where the reader was at no tool or area is not counted. Empty where the person has no entry in the access record, which begins when the doors began to be read here, so a member brought by the import has none from before.'),
            new ReportNumber('Days since', 'The whole days from the day of the last entry to the day the report is for. Empty where the person has no entry in the access record.'),
        ];
    }

    /**
     * The days that count as a while.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('days', 'How many days without an entry, a whole number of '.self::FEWEST_DAYS.' or more; '.self::DEFAULT_DAYS.' where none is given.'),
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
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text),
            new ReportColumn('plan', 'Plan', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('lastEntry', 'Last entry', ReportColumnType::Date),
            new ReportColumn('daysSince', 'Days since', ReportColumnType::Integer),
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
     * The permission that reads the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessRecordView];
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
     * It is heavy: it reads every person's standing.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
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
     * A row for each member not seen for the days, those never seen first, then by the last entry, the
     * oldest first, then by name. A number of days that is not a whole number of the fewest or more finds
     * none.
     *
     * @param  ReportQuery  $query  The day, the moment and the days.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $asked = $query->parameter('days') ?? (string) self::DEFAULT_DAYS;
        if (preg_match('/^[0-9]{1,5}$/', $asked) !== 1 || (int) $asked < self::FEWEST_DAYS) {
            return [];
        }
        $since = $query->at->modify('-'.(int) $asked.' days');
        /** @var array<int, array{person: Person, membership: Membership}> $members */
        $members = [];
        $this->counts->at([$query->at], function (array $standings, array $people) use (&$members): void {
            foreach ($standings[0] as $personKey => $standing) {
                $person = $people[$personKey] ?? throw new \LogicException('A member is one of the batch read.');
                $membership = $standing->membership ?? throw new \LogicException('A member\'s standing comes from a membership.');
                $members[$personKey] = ['person' => $person, 'membership' => $membership];
            }
        });
        if ($members === []) {
            return [];
        }
        $last = [];
        $keys = '{'.implode(',', array_keys($members)).'}';
        foreach ($this->connections->connection()->select(self::LAST_ENTRIES, [$keys, $query->atText()]) as $row) {
            /** @var object{person_id: int|string, last_entry: string} $row */
            $last[(int) $row->person_id] = new \DateTimeImmutable($row->last_entry);
        }
        $unseen = array_filter($members, static fn (array $member, int $personKey): bool => ! isset($last[$personKey]) || $last[$personKey] < $since, ARRAY_FILTER_USE_BOTH);
        if ($unseen === []) {
            return [];
        }
        $plans = $this->plans->plansNow(array_values(array_map(static fn (array $member): Membership => $member['membership'], $unseen)));
        $found = [];
        foreach ($unseen as $personKey => $member) {
            $found[] = [...$member, 'last' => isset($last[$personKey]) ? $this->days->dayOf($last[$personKey]) : null];
        }
        usort($found, static fn (array $one, array $other): int => [$one['last'] !== null, $one['last'] ?? '', $one['person']->display_name, $one['person']->id] <=> [$other['last'] !== null, $other['last'] ?? '', $other['person']->display_name, $other['person']->id]);
        $day = CarbonImmutable::parse($query->to);
        $rows = [];
        foreach ($found as $member) {
            $rows[] = new ReportRowValues($member['person']->publicId(), [
                'displayName' => $member['person']->display_name,
                'plan' => ($plans[$member['membership']->id] ?? null)?->name,
                'lastEntry' => $member['last'],
                'daysSince' => $member['last'] === null ? null : (int) CarbonImmutable::parse($member['last'])->diffInDays($day),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }
}
