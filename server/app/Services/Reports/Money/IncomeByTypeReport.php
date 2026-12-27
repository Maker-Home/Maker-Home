<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Ledger\LedgerPeriods;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;

/**
 * Income by type and month (REP-4, REP-1): for each month of a period and each account, a type of line, a tax by
 * name or Credit, what was received, what was refunded and the net, as the ledger read over the period gives them
 * ({@see LedgerPeriods::movements()}). Money counts on the day it arrives. A month's nets add up to its payments
 * less its refunds and payouts of credit. It needs the permission that lists the payments, compares periods, and
 * its rows name nobody. The sales read in from a register (PAY-61) are counted with the rest, each of their
 * accounts a row of its own beside the ledger's, its donation's too, and so a month's nets also add up its sales
 * less what was given back of them. Such a row asks the permission that reads those sales
 * ({@see MoneyReportWords::shownWith()}): a reader without it is given none, and no total over one.
 */
final readonly class IncomeByTypeReport implements ReportDefinition, RowPermissionReport
{
    /**
     * @param  LedgerPeriods  $periods  The ledger over a period.
     * @param  SettingsReader  $settings  The organization's currency, which the totals are in.
     */
    public function __construct(
        private LedgerPeriods $periods,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'incomeByType';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Income by type';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each month of a period, what was received and refunded of each type of line, of each tax and of credit, counted on the day the money moved. Sales made elsewhere, at a register or on an invoice, are counted with the rest.';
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
            new ReportNumber('Month', 'The month of the days the money moved on, in the organization\'s time zone, kept to the days of the period.'),
            new ReportNumber('Account', MoneyReportWords::ACCOUNT),
            new ReportNumber('Received', MoneyReportWords::RECEIVED),
            new ReportNumber('Refunded', MoneyReportWords::REFUNDED),
            new ReportNumber('Net', MoneyReportWords::NET),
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
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('month', 'Month', ReportColumnType::Text),
            new ReportColumn('account', 'Account', ReportColumnType::Text),
            new ReportColumn('received', 'Received', ReportColumnType::Money, totaled: true),
            new ReportColumn('refunded', 'Refunded', ReportColumnType::Money, totaled: true),
            new ReportColumn('net', 'Net', ReportColumnType::Money, totaled: true),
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
     * It sets the period before beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that lists the payments.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentView];
    }

    /**
     * The permission a row of the sales read in from a register asks ({@see MoneyReportWords::shownWith()}).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::MoneyExternalSaleView];
    }

    /**
     * Its rows name nobody.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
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
     * A row names nobody, so it tells nothing of a person.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells nothing more.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * What was received, refunded and the net over the whole period, in the organization's currency; null
     * for none. A sale read in another currency is listed with its own and added to no total.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, ?Money>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $amounts = ['received' => [], 'refunded' => [], 'net' => []];
        foreach ($this->periods->movements($query->from, $query->to) as $movement) {
            $amounts['received'][] = $movement->amountReceived();
            $amounts['refunded'][] = $movement->amountGivenBack();
            $amounts['net'][] = $movement->net();
        }

        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);

        return array_map(static fn (array $ofColumn): ?Money => MoneyReportWords::addedIn($ofColumn, $currency), $amounts);
    }

    /**
     * A row for each month, currency and account that money moved in, in the order of the months, then the
     * currencies, then the accounts: a sale read in another currency than the organization's is a row of its
     * own.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $groups = [];
        foreach ($this->periods->movements($query->from, $query->to) as $movement) {
            $month = substr($movement->day, 0, 7);
            $key = implode("\0", [$month, $movement->currency, ...MoneyReportWords::accountOrder($movement)]);
            $groups[$key] ??= ['month' => $month, 'account' => MoneyReportWords::account($movement), 'shownWith' => MoneyReportWords::shownWith($movement), 'received' => new Money(0, $movement->currency), 'refunded' => new Money(0, $movement->currency)];
            $groups[$key]['received'] = $groups[$key]['received']->plus($movement->amountReceived());
            $groups[$key]['refunded'] = $groups[$key]['refunded']->plus($movement->amountGivenBack());
        }
        ksort($groups, SORT_STRING);
        $rows = [];
        foreach ($groups as $group) {
            $rows[] = new ReportRowValues(null, [
                'month' => $group['month'],
                'account' => $group['account'],
                'received' => $group['received'],
                'refunded' => $group['refunded'],
                'net' => $group['received']->minus($group['refunded']),
            ], shownWith: $group['shownWith']);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }
}
