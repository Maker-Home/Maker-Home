<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\RecurringItemState;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The holdings of extra items by state (docs/design.md SVC-7, REP-1 to REP-3): every holding on file on
 * a day, with its holder, its item, its unit and where it stood at that day's end. A run grouped by the
 * state, or by the item, counts them. It needs the permission that lists the holdings, and holds
 * personal data. A row tells that its holder holds an item, which is of the class `account`, so a row is
 * kept only for a caller who sees that class on its holder, and a run kept to one state filters on a field
 * of that class (SEC-10).
 */
final readonly class RecurringItemsByStateReport implements ReportDefinition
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
        return 'recurringItemsByState';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Services by state';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every holding of an extra service on file on a day, with its holder, its unit and its state at the end of it. Group it by state or by service to count them.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return ItemReportWords::holdingNumbers();
    }

    /**
     * It may be kept to one state.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('state', 'Only the holdings in this state.', array_map(static fn (RecurringItemState $state): string => $state->value, RecurringItemState::cases()), filters: VisibilityClass::Account)];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return ItemReportWords::holdingColumns();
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
     * The holdings on file at the query's moment, the oldest first.
     *
     * @param  ReportQuery  $query  The day, and the state to keep to.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $only = $query->parameter('state');
        $rows = [];
        foreach ($this->holdings->chunks($query->at, false) as $views) {
            foreach ($views as $view) {
                $state = $view->stateOn($query->to);
                if ($only !== null && $state->value !== $only) {
                    continue;
                }
                $rows[] = ItemReportWords::holdingRow($view, $state);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }
}
