<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Services\Memberships\ContinuousStanding;
use App\Services\Memberships\MembershipPlans;
use App\Support\Memberships\Money;
use App\Support\Memberships\PersonStanding;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;

/**
 * How long members stay, on a day (docs/design.md REP-4, REP-1, MEM-6): each member on the day, counted by
 * how long they have been a member without a break up to it, in six bands, by the plan of the membership
 * their standing comes from. A member is who the one place the reports count members says
 * ({@see MemberCounts}), in good standing or in grace, so the members of every band add up to the members
 * Joins and departures gives at the end of that day. Since when each has been a member is read from the
 * periods on record ({@see ContinuousStanding::memberSince()}): a day in grace keeps the run, so a payment
 * that failed and was recovered in grace costs nothing, and a lapse, an end or a suspension breaks it.
 * Every band is a row of each plan counted, even at none.
 *
 * A row names nobody, and yet tells of everyone's memberships, so it is given only to a caller who lists
 * every membership ({@see WholeReport}). It is heavy: it reads every person's standing and every member's history of periods.
 * It stores nothing.
 */
final readonly class MembershipLengthReport implements WholeReport
{
    /** The bands, each with the months a run must be shorter than to fall in it; null for the last. */
    private const array BANDS = [
        'Under 3 months' => 3,
        '3 to 6 months' => 6,
        '6 to 12 months' => 12,
        '1 to 2 years' => 24,
        '2 to 5 years' => 60,
        '5 years or more' => null,
    ];

    /**
     * @param  MemberCounts  $counts  Who is a member at the run's moment.
     * @param  ContinuousStanding  $standing  Since when each has been a member without a break.
     * @param  MembershipPlans  $plans  The plan each membership is on, on the day.
     */
    public function __construct(
        private MemberCounts $counts,
        private ContinuousStanding $standing,
        private MembershipPlans $plans,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'membershipLength';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'How long members stay';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The members on a day, in good standing or in grace, by how long they have been members without a break, and by plan.';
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
            new ReportNumber('Length', 'How long the person has been a member without a break up to the day, the day included: a day counts when a membership that covers them is in good standing or in grace and they are not suspended. A day in grace keeps the run, so a payment that failed and was paid in grace costs nothing; a lapse, an end or a suspension breaks it. The bands are under 3 months, 3 to 6 months, 6 to 12 months, 1 to 2 years, 2 to 5 years and 5 years or more; a run of exactly 3 months is in the second.'),
            new ReportNumber('Plan', 'The plan, on the day, of the membership the person\'s standing comes from, named as it is now. Every band is given for each plan, even with no members in it.'),
            new ReportNumber('Members', 'The people in good standing or in grace at the end of the day in that band and on that plan, as every report counts members: added up over the rows, they are the members at the end of that day in Joins and departures. A suspended person is not counted. Each person of a household is counted on their own. A merged record counts for nobody.'),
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
     * Its columns: the members are totaled; a run may be grouped by plan.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('length', 'Length', ReportColumnType::Text),
            new ReportColumn('plan', 'Plan', ReportColumnType::Text),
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
     * It is heavy: it reads every member's history of periods.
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
     * A row for each band and plan, by band, the shortest first, then by the plan's name; each band once
     * with no plan where nobody is counted.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $day = $query->to;
        $cutoffs = self::cutoffs($day);
        $counts = [];
        $planKeysOf = [];
        $this->counts->at([$query->at], function (array $members) use ($day, $query, $cutoffs, &$counts, &$planKeysOf): void {
            $atDay = array_filter($members[0], static fn (PersonStanding $standing): bool => $standing->membership !== null);
            if ($atDay === []) {
                return;
            }
            $since = $this->standing->memberSince(array_keys($atDay), $day);
            $planKeys = $this->plans->keysAt(array_values(array_map(static fn (PersonStanding $standing): Membership => $standing->membership ?? throw new \LogicException('A member\'s standing comes from a membership.'), $atDay)), $query->at);
            foreach ($atDay as $personKey => $standing) {
                $planKey = $standing->membership === null ? null : ($planKeys[$standing->membership->id] ?? null);
                if ($planKey === null) {
                    continue;
                }
                // Every member is counted, so the total is the members; one whose run the periods do not show starts on the day.
                $band = self::bandOf($since[$personKey] ?? $day, $cutoffs);
                $planKeysOf[$planKey] = $planKey;
                $counts[$planKey][$band] = ($counts[$planKey][$band] ?? 0) + 1;
            }
        });
        $names = $planKeysOf === [] ? [] : array_map(static fn (mixed $name): string => (string) $name, Plan::query()->whereKey(array_values($planKeysOf))->pluck('name', 'id')->all());
        $planKeys = array_keys($names);
        usort($planKeys, static fn (int $one, int $other): int => [$names[$one], $one] <=> [$names[$other], $other]);
        $rows = [];
        foreach (array_keys(self::BANDS) as $band) {
            foreach ($planKeys === [] ? [null] : $planKeys as $planKey) {
                $rows[] = new ReportRowValues(null, [
                    'length' => $band,
                    'plan' => $planKey === null ? null : $names[$planKey],
                    'members' => $planKey === null ? 0 : ($counts[$planKey][$band] ?? 0),
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * The day a run must start after to be shorter than each band's months, by band: a run that started
     * on it, the day included, is that many months long.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<string, ?string> By the bands' words; null for the last band.
     */
    private static function cutoffs(string $day): array
    {
        $on = CarbonImmutable::createFromFormat('!Y-m-d', $day) ?: throw new \LogicException("{$day} is not a day written Y-m-d.");
        $cutoffs = [];
        foreach (self::BANDS as $band => $months) {
            $cutoffs[$band] = $months === null ? null : $on->subMonthsNoOverflow($months)->addDay()->format('Y-m-d');
        }

        return $cutoffs;
    }

    /**
     * The band of a run that started on a day: the first whose months it is shorter than.
     *
     * @param  string  $since  The run's first day, `Y-m-d`.
     * @param  array<string, ?string>  $cutoffs  Each band's cutoff ({@see cutoffs()}).
     */
    private static function bandOf(string $since, array $cutoffs): string
    {
        foreach ($cutoffs as $band => $cutoff) {
            if ($cutoff === null || $since > $cutoff) {
                return $band;
            }
        }

        return array_key_last($cutoffs) ?? throw new \LogicException('The bands are never empty.');
    }
}
