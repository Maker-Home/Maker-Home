<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\Money;
use App\Support\ReadIn\ReconciledPayout;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;

/**
 * The reconciliation of payouts, declared as a report (PAY-14, REP-1, REP-3): each payout
 * a payment company paid out in a period, with what it paid set beside what the ledger has for the
 * charges it carried. One plugin's, or every one's. It names nobody, and is worked out from the payouts
 * read and the ledger each time it is run ({@see Reconciliation}); nothing of it is stored.
 */
final readonly class PayoutReconciliationReport implements ReportDefinition
{
    /** The columns of money, each totaled. */
    private const array MONEY_COLUMNS = ['gross', 'onLedger', 'difference', 'returned', 'fees', 'adjustments', 'net'];

    /**
     * @param  Reconciliation  $reconciliation  Sets the payouts beside the ledger.
     * @param  SettingsReader  $settings  The organization's currency, which the totals are in.
     */
    public function __construct(
        private Reconciliation $reconciliation,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'payoutReconciliation';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Payout reconciliation';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each payout a payment company paid out in a period, with what its charges came to beside what the ledger has for them.';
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
            new ReportNumber('Payout', 'Money a payment company paid out to the organization\'s bank account, as the company reported it and the system read it. A payout is in the period when it was paid out on one of its days. A run for a past period shows only the payouts read by its end.'),
            new ReportNumber('Charges', 'How many charges the payout carried.'),
            new ReportNumber('Gross', 'What the charges the payout carried came to, as the company reported it.'),
            new ReportNumber('On the ledger', 'What the payments on the ledger for those charges came to. A charge is a payment here when the company\'s ID for it is that of a charge taken here through the same payment company, or the ID given for an imported payment. A payment in another currency than the payout\'s is not counted.'),
            new ReportNumber('Difference', 'Gross less On the ledger. Each difference is named in the report of reconciliation differences.'),
            new ReportNumber('Returned', 'What the payout took back of earlier charges, as refunds or lost disputes. A payout does not name the refunds it took back, so no refund is matched to a payout.'),
            new ReportNumber('Fees', 'What the company kept.'),
            new ReportNumber('Adjustments', 'Any other change the company made to the payout, above or below nothing.'),
            new ReportNumber('Net', 'What the payout paid out: Gross less Returned and Fees, with Adjustments.'),
        ];
    }

    /**
     * It may be kept to one plugin.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('pluginId', 'Only the payouts of the payment plugin of this ID.')];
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
            new ReportColumn('day', 'Date', ReportColumnType::Date),
            new ReportColumn('company', 'Payment company', ReportColumnType::Text),
            new ReportColumn('providerReference', 'Payout ID', ReportColumnType::Text),
            new ReportColumn('charges', 'Charges', ReportColumnType::Integer, totaled: true),
            new ReportColumn('gross', 'Gross', ReportColumnType::Money, totaled: true),
            new ReportColumn('onLedger', 'On the ledger', ReportColumnType::Money, totaled: true),
            new ReportColumn('difference', 'Difference', ReportColumnType::Money, totaled: true),
            new ReportColumn('returned', 'Returned', ReportColumnType::Money, totaled: true),
            new ReportColumn('fees', 'Fees', ReportColumnType::Money, totaled: true),
            new ReportColumn('adjustments', 'Adjustments', ReportColumnType::Money, totaled: true),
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
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that views the reconciliation.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyReconciliationView];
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
     * It is light: a period's payouts are few.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class of money is the one its figures are of.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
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
     * The totals of its columns of money over every payout the query finds, in the organization's
     * currency; null for a column of none. A payout read in another currency is listed with its own and
     * is added to no total.
     *
     * @param  ReportQuery  $query  The period, and the plugin to keep to.
     * @return array<string, ?Money>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $sums = array_fill_keys(self::MONEY_COLUMNS, null);
        foreach ($this->reconciliation->payouts($query) as $reconciled) {
            if ($reconciled->payout->currency !== $currency) {
                continue;
            }
            foreach (self::amounts($reconciled) as $key => $amount) {
                $sums[$key] = ($sums[$key] ?? 0) + $amount;
            }
        }

        return array_map(static fn (?int $amount): ?Money => $amount === null ? null : new Money($amount, $currency), $sums);
    }

    /**
     * The payouts of the period, the earliest first.
     *
     * @param  ReportQuery  $query  The period, and the plugin to keep to.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ($this->reconciliation->payouts($query, $limit + 1) as $reconciled) {
            $cells = [
                'day' => $reconciled->day,
                'company' => $reconciled->pluginName,
                'providerReference' => $reconciled->payout->provider_reference,
                'charges' => $reconciled->charges,
            ];
            foreach (self::amounts($reconciled) as $key => $amount) {
                $cells[$key] = $reconciled->money($amount);
            }
            $rows[] = new ReportRowValues(null, $cells);
        }

        return $rows;
    }

    /**
     * The amounts of a payout's row, by column, in minor units of its currency.
     *
     * @param  ReconciledPayout  $reconciled  The payout, set beside the ledger.
     * @return array<string, int>
     */
    private static function amounts(ReconciledPayout $reconciled): array
    {
        $payout = $reconciled->payout;

        return [
            'gross' => $payout->gross,
            'onLedger' => $reconciled->onLedger,
            'difference' => $reconciled->difference(),
            'returned' => $payout->returned,
            'fees' => $payout->fees,
            'adjustments' => $payout->adjustments,
            'net' => $payout->net,
        ];
    }
}
