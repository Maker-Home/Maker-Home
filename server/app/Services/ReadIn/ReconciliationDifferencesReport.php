<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Accounting\AccountingFeedDifferences;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The differences of the reconciliation, declared as a report (docs/design.md PAY-14, REP-1, REP-3): each
 * place in a period where what a payment company reports and the ledger do not agree, with its type, and
 * the payment here and its payer where there is one. One plugin's, or every one's. A payment company that
 * lists its own charges and refunds is compared payment by payment. How many payments could be the same as
 * an unmatched one is given only to a reader who may see every payment; any other is told only that one
 * could. A row with a payer is about that
 * person and tells that they paid, which is of the class `money`, so it is kept only for a caller who sees
 * that class on them (SEC-10, REP-7). Worked out each time it is run ({@see Reconciliation}); nothing of it
 * is stored.
 */
final readonly class ReconciliationDifferencesReport implements ReportDefinition
{
    /**
     * @param  Reconciliation  $reconciliation  Names the differences.
     * @param  AccountingFeedDifferences  $feed  What a payment company's own connection wrote in the books, matched to the ledger (QBO-9).
     */
    public function __construct(
        private Reconciliation $reconciliation,
        private AccountingFeedDifferences $feed,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'reconciliationDifferences';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Reconciliation differences';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each place in a period where what a payment company reports and the ledger do not agree, with its type.';
    }

    /**
     * What each type of difference means.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('notOnLedger', 'A charge that a payout paid out in the period carried, or a charge or refund a payment company listed in the period, that is not on the ledger: its ID is not that of a charge taken here through the same payment company, nor the ID given for an imported payment, nor that of a refund that succeeded here. A possible match with it says that imported payments with no ID of the company, of the same amount and day, could be it.'),
            new ReportNumber('notPaidOut', 'A payment taken through a payment company and received in the period, whose charge is in no payout of that company read by the end of the period.'),
            new ReportNumber('notListed', 'A payment received in the period, or a refund given back in it, at a payment company that lists its charges and refunds, which that list does not hold. Only a day the list is read to the end of is compared. A possible match with an imported payment says that listed charges of the same amount and day could be it.'),
            new ReportNumber('matchedByAmount', 'A charge a payment company listed and an imported payment with no ID of the company, matched by their amount and day alone, since they are the only two of that amount and day.'),
            new ReportNumber('amountDiffers', 'A payout paid out in the period whose gross is not what the payments on the ledger for its charges came to, or a listed charge or refund whose amount is not the ledger\'s. Both amounts are shown.'),
            new ReportNumber('reportUnmatched', 'A report from a payment company, made in the period, that matched no charge here and is kept until it does or until it is let go.'),
            new ReportNumber('reportContradicts', 'A report from a payment company, received in the period, that says otherwise than how a charge or a refund was settled here, until an admin settles it by hand.'),
            new ReportNumber('readingBehind', 'A payment company whose payouts, or whose listed charges and refunds, are not read up to the end of the period now, so payments near its end may not be paid out or listed yet. The reference says which: payouts, or transactions for the listed charges and refunds. The date is how far they are read. A payment or refund on a day the list is not read to the end of is not named as not listed.'),
            new ReportNumber('notInBooks', 'A payment taken through a payment company whose sales the accounting plugin does not post, received in the period, that the company\'s own connection did not write in its clearing account in the books: none matches it by the company\'s reference and amount, nor alone by its day and amount (QBO-9).'),
            new ReportNumber('inBooksNotOnLedger', 'An entry the company\'s own connection wrote in its clearing account in the books in the period that matches no payment here, by reference and amount or alone by day and amount (QBO-9).'),
            new ReportNumber('notReported', 'A payment company in use that reports neither payouts nor its charges and refunds, so nothing of it can be compared.'),
            new ReportNumber('Reported', 'The amount the payment company reported, where it reported one.'),
            new ReportNumber('On the ledger', 'The amount on the ledger: the payment\'s, a refund\'s, or what the payments for a payout\'s charges came to.'),
            new ReportNumber('Possible match', 'Whether an unmatched listed charge or imported payment with no ID of the company could be one of the other side of the same amount and day, so none of them was matched by amount.'),
            new ReportNumber('Possible matches', 'How many of the other side, of the same amount and day, an unmatched listed charge or imported payment with no ID of the company could be. It is shown only to a reader who may see every payment.'),
            new ReportNumber('A past period', 'A run for a past period shows the payouts read, and the payments recorded, by its end, every payment an import brought by the day it was received, whenever it was imported, and every charge and refund a payment company listed in the period, whenever the list was read. The kept reports, the reports that contradict, how far payouts and listed transactions are read and the payment companies in use are shown as they stand now, since nothing records them as they stood then.'),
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
        return [new ReportParameter('pluginId', 'Only the differences of the payment plugin of this ID.')];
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
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('day', 'Date', ReportColumnType::Date),
            new ReportColumn('company', 'Payment company', ReportColumnType::Text),
            new ReportColumn('providerReference', 'Reference', ReportColumnType::Text),
            new ReportColumn('payment', 'Payment', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('payer', 'Payer', ReportColumnType::Text),
            new ReportColumn('ledgerAmount', 'On the ledger', ReportColumnType::Money, VisibilityClass::Money),
            new ReportColumn('reportedAmount', 'Reported', ReportColumnType::Money),
            new ReportColumn('possibleMatch', 'Possible match', ReportColumnType::Boolean),
            // How many payments of that amount came in that day tells of payments the row does not name.
            new ReportColumn('possibleMatches', 'Possible matches', ReportColumnType::Integer, shownWith: Permission::MoneyPaymentView),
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
     * It names payers.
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
     * A row with a payer tells that they paid.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past period tells nothing more of a person than its rows do.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It totals no column: the amounts of different types do not add up.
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
     * The differences of the period: those of a plugin as a whole first, then by day and type.
     *
     * @param  ReportQuery  $query  The period, and the plugin to keep to.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach (array_slice([...$this->reconciliation->differences($query), ...$this->feed->differences($query)], 0, $limit + 1) as $difference) {
            $rows[] = new ReportRowValues($difference->payerId, [
                'type' => $difference->type->value,
                'day' => $difference->day,
                'company' => $difference->pluginName,
                'providerReference' => $difference->providerReference,
                'payment' => $difference->paymentId,
                'payer' => $difference->payerName,
                'ledgerAmount' => $difference->ledgerAmount,
                'reportedAmount' => $difference->reportedAmount,
                'possibleMatch' => $difference->possibleMatches !== null,
                'possibleMatches' => $difference->possibleMatches,
            ]);
        }

        return $rows;
    }
}
