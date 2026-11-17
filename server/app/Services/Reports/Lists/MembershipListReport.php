<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Memberships\MembershipPlans;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of memberships, declared as a report (docs/design.md REP-3, ADM-1): every membership on
 * file on a day, with its holder, its plan and where it stood at that day's end. It needs the
 * permission that lists memberships, and holds personal data. A row tells that its holder holds a
 * membership, which is of the class `account`, so a row is kept only for a caller who sees that class on
 * its holder, and a run kept to one standing filters on a field of that class (SEC-10).
 */
final readonly class MembershipListReport implements ReportDefinition
{
    /**
     * @param  MembershipStandings  $standings  Where a membership stood at a moment.
     * @param  MembershipPlans  $plans  The plan a membership was on at a moment.
     */
    public function __construct(private MembershipStandings $standings, private MembershipPlans $plans) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'membershipList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Memberships';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every membership on file on a day, with its holder, its plan and where it stood at the end of it.';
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
            new ReportNumber('On file', 'A membership is on file from the moment it was recorded, whether or not its cover had begun.'),
            new ReportNumber('Standing', 'Where the membership itself stood at the end of the day, or now for today, its holder\'s suspension left out: pending before its cover began, good while paid for, grace in the days after, lapsed, or ended.'),
        ];
    }

    /**
     * It may be kept to one standing.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('standing', 'Only the memberships that stood so.', array_map(static fn (Standing $standing): string => $standing->value, Standing::cases()), filters: VisibilityClass::Account)];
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
            new ReportColumn('holder', 'Holder', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('plan', 'Plan', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('standing', 'Standing', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('endsOn', 'Ends on', ReportColumnType::Date, VisibilityClass::Account),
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
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MembersMembershipList;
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
     * A row tells that its holder holds a membership.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Account;
    }

    /**
     * A past day tells when each membership was recorded, which is of the class its rows already ask.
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
     * The memberships on file at the query's moment, the oldest first.
     *
     * @param  ReportQuery  $query  The day, and the standing to keep to.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $only = $query->parameter('standing');
        $plans = [];
        foreach (Plan::query()->get() as $plan) {
            $plans[$plan->id] = $plan->name;
        }
        $rows = [];
        foreach (Membership::query()->where('created_at', '<=', $query->atText())->orderBy('id')->lazy(500)->chunk(500) as $chunk) {
            /** @var list<Membership> $memberships */
            $memberships = array_values($chunk->all());
            $standings = $this->standings->ownStandingsAt($memberships, $query->at);
            $planKeys = $this->plans->keysAt($memberships, $query->at);
            $holders = [];
            foreach (Person::query()->whereIn('id', array_map(static fn (Membership $membership): int => $membership->person_id, $memberships))->get() as $holder) {
                $holders[$holder->id] = $holder;
            }
            foreach ($memberships as $membership) {
                $standing = $standings[$membership->id] ?? null;
                $holder = $holders[$membership->person_id] ?? null;
                if ($holder === null || ($only !== null && $standing?->value !== $only)) {
                    continue;
                }
                $rows[] = new ReportRowValues($holder->publicId(), [
                    'holder' => $holder->name,
                    'plan' => $plans[$planKeys[$membership->id]] ?? null,
                    'standing' => $standing?->value,
                    'endsOn' => $membership->ends_on,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }
}
