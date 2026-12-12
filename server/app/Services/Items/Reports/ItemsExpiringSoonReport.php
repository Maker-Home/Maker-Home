<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\RecurringItemState;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The holdings of extra items expiring soon (docs/design.md SVC-7, REP-1 to REP-3): every holding on
 * file on a day that was active or in grace at that day's end and whose last paid day falls before a
 * number of days on, as the list of holdings keeps to `expiringBefore`, the soonest first. It needs the
 * permission that lists the holdings, and holds personal data. A row tells that its holder holds a
 * item, which is of the class `account` (SEC-10). Its one parameter, the number of days, filters on
 * nothing of a person.
 */
final readonly class ItemsExpiringSoonReport implements ReportDefinition
{
    /** The days ahead it looks where a run does not say. */
    private const string DEFAULT_DAYS = '30';

    /** The days ahead a run may look. */
    private const array DAYS = ['7', '14', '30', '60', '90'];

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
        return 'itemsExpiringSoon';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Services expiring soon';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every holding of an extra service, active or in grace on a day, whose last paid day falls within the days ahead, the soonest first.';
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
            new ReportNumber('Expiring soon', 'Active or in grace at the end of the day, with its last paid day before the day that many days after it: 30 days unless the run says otherwise. A holding that renews is in it until its next payment is recorded.'),
        ];
    }

    /**
     * It may look a number of days ahead.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('days', 'How many days ahead to look: 30 unless given.', self::DAYS)];
    }

    /**
     * Its columns: those of every report of holdings.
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
     * The holdings on file at the query's moment, active or in grace on its day, whose last paid day is
     * before the day the given number of days on, the soonest first. Such holdings are a part of those on
     * file, so every one is read before they are put in order.
     *
     * @param  ReportQuery  $query  The day, and how many days ahead.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $before = MembershipDetails::addDays($query->to, (int) ($query->parameter('days') ?? self::DEFAULT_DAYS));
        $found = [];
        foreach ($this->holdings->chunks($query->at, false) as $views) {
            foreach ($views as $view) {
                $state = $view->stateOn($query->to);
                $paidThrough = $view->details->paidThrough;
                if ($paidThrough === null || $paidThrough >= $before || ! in_array($state, [RecurringItemState::Active, RecurringItemState::Grace], true)) {
                    continue;
                }
                $found[] = [$paidThrough, $view->holding->id, ItemReportWords::holdingRow($view, $state)];
            }
        }
        usort($found, static fn (array $one, array $other): int => [$one[0], $one[1]] <=> [$other[0], $other[1]]);

        return array_map(static fn (array $one): ReportRowValues => $one[2], array_slice($found, 0, $limit + 1));
    }
}
