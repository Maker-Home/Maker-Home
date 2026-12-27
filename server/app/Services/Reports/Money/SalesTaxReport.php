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
use App\Models\Pricing\TaxClass;
use App\Services\Ledger\LedgerPeriods;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;

/**
 * Sales tax over a period (PAY-69, REP-4, REP-1), in the shape the return asks for: a row for each tax class the
 * lines keep, taxable and untaxed apart, with the sales received and the sales refunded; then a row for each tax
 * by name and rate, with the tax collected and the tax refunded. The figures are those of the ledger read over the
 * period ({@see LedgerPeriods::movements()}), the accounts of the lines' prices and of the taxes, so they are
 * income by type's to the minor unit. A line's class and rate are the ones it was priced with, never the table as
 * it stands. It needs the permission that reads the tax table, and its rows name nobody. The sales read in from a
 * register (PAY-61, PAY-69) are counted with the rest, in rows of their own: their price in the class row "Sales
 * at a register", taxable for a sale whose tax is above nothing and untaxed otherwise, their donation in its
 * untaxed row, since no tax is collected on a donation; and their tax in the tax row "Collected at a register",
 * with no rate, since the payment company reports a sum and neither a name nor a rate. The invoices paid elsewhere
 * (PAY-64) are counted so in rows of their own after the register's, "Invoices paid elsewhere" and "Collected on
 * invoices elsewhere". Each with what was given back of it. Such a row asks the permission that reads those sales
 * ({@see MoneyReportWords::shownWith()}).
 */
final readonly class SalesTaxReport implements ReportDefinition, RowPermissionReport
{
    /** The tax row of the sales read in from a register. */
    public const string OUTSIDE_TAX = 'Collected at a register';

    /** The tax row of the invoices paid elsewhere, read in. */
    public const string OUTSIDE_INVOICE_TAX = 'Collected on invoices elsewhere';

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
        return 'salesTax';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Sales tax';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The sales of a period by tax class, taxable and untaxed apart, and the tax collected under each tax and rate, each with what was refunded of it. Sales made elsewhere, at a register or on an invoice, are counted with the rest.';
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
            new ReportNumber('Tax class', 'The class a line was priced in, as the line keeps it, named as the tax table names it; "No class" for a line priced in none.'),
            new ReportNumber('Taxable', 'Whether the lines carry a tax. Gross sales are every class row; exempt sales are the untaxed ones.'),
            new ReportNumber('Sales', 'The price received for the lines of the class, without their tax, counted on the day the money was received. '.MoneyReportWords::RECEIVED),
            new ReportNumber('Sales refunded', 'What refunds gave back of the price of those lines, counted on the day it went back.'),
            new ReportNumber('Tax', 'A tax by its name and the rate the line carries, as it was priced: a new rate makes a row of its own.'),
            new ReportNumber('Tax collected', 'What was received of the tax, split from what was paid of a line as a refund splits it, counted as sales are.'),
            new ReportNumber('Tax refunded', 'What refunds gave back of the tax, as each refund split it, counted on the day it went back: the return\'s deduction.'),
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
            new ReportColumn('taxClass', 'Tax class', ReportColumnType::Text),
            new ReportColumn('taxable', 'Taxable', ReportColumnType::Boolean),
            new ReportColumn('sales', 'Sales', ReportColumnType::Money, totaled: true),
            new ReportColumn('salesRefunded', 'Sales refunded', ReportColumnType::Money, totaled: true),
            new ReportColumn('tax', 'Tax', ReportColumnType::Text),
            new ReportColumn('rate', 'Rate', ReportColumnType::Text),
            new ReportColumn('taxCollected', 'Tax collected', ReportColumnType::Money, totaled: true),
            new ReportColumn('taxRefunded', 'Tax refunded', ReportColumnType::Money, totaled: true),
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
     * The permission that reads the tax table.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyTaxTableView];
    }

    /**
     * The permission a row of the tax collected at a register asks ({@see MoneyReportWords::shownWith()}).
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
     * The sales, the sales refunded, the tax collected and the tax refunded over the period, in the
     * organization's currency; null for a column of none. A sale read in another currency is listed with its
     * own and added to no total.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, ?Money>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $amounts = ['sales' => [], 'salesRefunded' => [], 'taxCollected' => [], 'taxRefunded' => []];
        foreach ($this->groups($query) as $group) {
            foreach (array_keys($amounts) as $column) {
                if ($group[$column] !== null) {
                    $amounts[$column][] = $group[$column];
                }
            }
        }

        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);

        return array_map(static fn (array $ofColumn): ?Money => MoneyReportWords::addedIn($ofColumn, $currency), $amounts);
    }

    /**
     * The rows of the classes, in the order of their keys, the taxable before the untaxed and a line in no
     * class last; then the rows of the taxes, by name and rate.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $groups = $this->groups($query);
        $names = TaxClass::query()->pluck('name', 'key')->all();
        $rows = [];
        foreach ($groups as $group) {
            $rows[] = new ReportRowValues(null, [
                'taxClass' => $group['tax'] !== null ? null : ($group['outside'] ? ($group['invoice'] ? MoneyReportWords::OUTSIDE_INVOICE_SALES : MoneyReportWords::OUTSIDE_SALES) : ($group['class'] === null ? 'No class' : (string) ($names[$group['class']] ?? $group['class']))),
                'taxable' => $group['taxable'],
                'sales' => $group['sales'],
                'salesRefunded' => $group['salesRefunded'],
                'tax' => $group['tax'],
                'rate' => $group['rate'] === null ? null : MoneyReportWords::rate($group['rate']),
                'taxCollected' => $group['taxCollected'],
                'taxRefunded' => $group['taxRefunded'],
            ], shownWith: $group['outside'] ? Permission::MoneyExternalSaleView : null);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The movements of a period's lines grouped: their prices by currency, class and whether taxed, and
     * their taxes by currency, name and rate, in the order the rows are shown; the sales read in after the
     * ledger's in each, their prices and donations by whether the sale was taxed, their tax in one, those at
     * a register before the invoices paid elsewhere. Credit is no sale.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<array{outside: bool, invoice: bool, class: ?string, taxable: ?bool, tax: ?string, rate: ?int, sales: ?Money, salesRefunded: ?Money, taxCollected: ?Money, taxRefunded: ?Money}>
     */
    private function groups(ReportQuery $query): array
    {
        $groups = [];
        foreach ($this->periods->movements($query->from, $query->to) as $movement) {
            if ($movement->isCredit()) {
                continue;
            }
            $outside = $movement->isOutside();
            $invoice = $movement->isOutsideInvoice();
            $nothing = new Money(0, $movement->currency);
            if ($movement->isTax()) {
                $key = implode("\0", ['1', $movement->currency, $outside ? ($invoice ? '2' : '1') : '0', (string) $movement->taxName, sprintf('%010d', (int) $movement->rateMillionths)]);
                $groups[$key] ??= ['outside' => $outside, 'invoice' => $invoice, 'class' => null, 'taxable' => null, 'tax' => $outside ? ($invoice ? self::OUTSIDE_INVOICE_TAX : self::OUTSIDE_TAX) : $movement->taxName, 'rate' => $movement->rateMillionths, 'sales' => null, 'salesRefunded' => null, 'taxCollected' => $nothing, 'taxRefunded' => $nothing];
                $groups[$key]['taxCollected'] = ($groups[$key]['taxCollected'] ?? $nothing)->plus($movement->amountReceived());
                $groups[$key]['taxRefunded'] = ($groups[$key]['taxRefunded'] ?? $nothing)->plus($movement->amountGivenBack());

                continue;
            }
            $taxed = $movement->lineTaxed && ! ($outside && $movement->type !== null);
            $key = implode("\0", ['0', $movement->currency, $outside ? ($invoice ? '3' : '2') : ($movement->taxClassKey === null ? '1' : '0'), (string) $movement->taxClassKey, $taxed ? '0' : '1']);
            $groups[$key] ??= ['outside' => $outside, 'invoice' => $invoice, 'class' => $movement->taxClassKey, 'taxable' => $taxed, 'tax' => null, 'rate' => null, 'sales' => $nothing, 'salesRefunded' => $nothing, 'taxCollected' => null, 'taxRefunded' => null];
            $groups[$key]['sales'] = ($groups[$key]['sales'] ?? $nothing)->plus($movement->amountReceived());
            $groups[$key]['salesRefunded'] = ($groups[$key]['salesRefunded'] ?? $nothing)->plus($movement->amountGivenBack());
        }
        ksort($groups, SORT_STRING);

        return array_values($groups);
    }
}
