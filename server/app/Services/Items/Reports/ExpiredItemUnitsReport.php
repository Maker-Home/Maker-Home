<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\RecurringItemState;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The holdings of extra items that expired, or ended as asked, with their unit still occupied
 * (docs/design.md SVC-7, SVC-8, REP-1 to REP-3): every such holding on file on a day, with the first day
 * it stood so and how many days its unit has been occupied since, the longest first. A unit is occupied
 * until an admin confirms it found empty. It needs the permission that lists the holdings, and holds
 * personal data. A row tells that its holder holds an item, which is of the class `account` (SEC-10).
 */
final readonly class ExpiredItemUnitsReport implements ReportDefinition
{
    /**
     * @param  RecurringItemsAt  $holdings  The holdings as they were on file at a moment.
     */
    public function __construct(private RecurringItemsAt $holdings) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'expiredItemUnits';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Expired, unit still occupied';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every holding of an extra service that had expired, or ended as asked, on a day with its unit still occupied, the longest first, with how many days it has been so.';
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
            ...ItemReportWords::holdingNumbers(),
            new ReportNumber('Since', 'The first day the holding stood expired or ended with its unit still occupied: for one expired, the day after its grace ran out; for one whose ending was asked for, the later of the day after its last paid day and the day ending it was asked for.'),
            new ReportNumber('Days', 'How many days from that first day through the day of the report, both counted.'),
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
     * Its columns: those of every report of holdings, then the first day it stood so and the days since.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            ...ItemReportWords::holdingColumns(),
            new ReportColumn('since', 'Since', ReportColumnType::Date, VisibilityClass::Account),
            new ReportColumn('days', 'Days', ReportColumnType::Integer, VisibilityClass::Account),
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
     * The permission that lists the holdings.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersRecurringItemView];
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
     * A row tells that its holder holds an item.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Account;
    }

    /**
     * A past day tells when each holding was recorded, which is of the class its rows already ask.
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
     * The holdings on file at the query's moment that stood expired, or ended as asked, on its day with
     * their unit not found empty, the longest first. Such holdings are few, so every one is read before
     * they are put in order.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $found = [];
        foreach ($this->holdings->chunks($query->at, true) as $views) {
            foreach ($views as $view) {
                $state = $view->stateOn($query->to);
                if ($view->details->undone || $view->details->released || ! in_array($state, [RecurringItemState::Expired, RecurringItemState::Ended], true)) {
                    continue;
                }
                $since = $this->holdings->overSince($view);
                $found[] = [$since, $view->holding->id, ItemReportWords::holdingRow($view, $state, ['since' => $since, 'days' => ItemReportWords::daysThrough($since, $query->to)])];
            }
        }
        usort($found, static fn (array $one, array $other): int => [$one[0], $one[1]] <=> [$other[0], $other[1]]);

        return array_map(static fn (array $one): ReportRowValues => $one[2], array_slice($found, 0, $limit + 1));
    }
}
