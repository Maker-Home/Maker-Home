<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\PayerLegalNames;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Invoices outstanding by age (docs/design.md REP-4, REP-1, REP-2, PAY-5): for each payer, what they owed
 * at the end of a day, by how many days past its invoice's due day, as the ledger's reader states each
 * line's figures from the rows on file by then ({@see LedgerPeriods::owedAt()}). It needs the permission
 * that lists the invoices and names each payer, so it holds personal data. A row tells what its payer
 * owed, which is of the class `money` (SEC-10). Its payer's legal name is the one kept by the newest of
 * the invoices it owed on that were raised for that payer, as that invoice was made (MEM-13). It reads
 * lines, so the sales read in from a register, which owe nothing and pay no invoice (PAY-63), are not in it.
 */
final readonly class AgedReceivablesReport implements ReportDefinition
{
    /** The bands of days past the due day, by column: the first and last day of each, null for no end. */
    private const array BANDS = ['notDue' => [null, 0], 'days1To30' => [1, 30], 'days31To60' => [31, 60], 'days61To90' => [61, 90], 'over90' => [91, null]];

    /**
     * @param  LedgerPeriods  $periods  The ledger at a day's end.
     * @param  PayerLegalNames  $legalNames  The payer's legal name each invoice keeps.
     */
    public function __construct(
        private LedgerPeriods $periods,
        private PayerLegalNames $legalNames,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'agedReceivables';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Aged receivables';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'What each payer owed at the end of a day, by how many days it was past its invoice\'s due day.';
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
            new ReportNumber('Payer', 'Who pays the invoice now: a household\'s present payer for its membership, the payer it was raised for otherwise.'),
            new ReportNumber('Owed', 'What is owed of a line at the end of the day: its price with tax, less what voids took off it, what was waived and what was paid, never below nothing, read from the rows on file by that day\'s end. A refund leaves what is owed as it was.'),
            new ReportNumber('Not due', 'Owed of invoices whose due day is the day of the report or later.'),
            new ReportNumber('1 to 30 days', 'Owed of invoices due 1 to 30 days before the day of the report.'),
            new ReportNumber('31 to 60 days', 'Owed of invoices due 31 to 60 days before.'),
            new ReportNumber('61 to 90 days', 'Owed of invoices due 61 to 90 days before.'),
            new ReportNumber('Over 90 days', 'Owed of invoices due more than 90 days before.'),
            new ReportNumber('Total', 'Everything the payer owed at the end of the day.'),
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
            new ReportColumn('payer', 'Payer', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('payerLegalName', 'Payer\'s legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('notDue', 'Not due', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('days1To30', '1 to 30 days', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('days31To60', '31 to 60 days', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('days61To90', '61 to 90 days', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('over90', 'Over 90 days', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('total', 'Total', ReportColumnType::Money, VisibilityClass::Money, true),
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
     * The permission that lists the invoices.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInvoiceView];
    }

    /**
     * It names each payer.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is heavy: it reads every charging line ever raised, so it is run by the worker.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
    }

    /**
     * A row tells what its payer owed.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells what was owed then, of the class its rows already ask.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Each band's total and the whole over every payer, each currency apart.
     *
     * @param  ReportQuery  $query  The day.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $amounts = [];
        foreach ($this->payers($query) as $payer) {
            foreach ([...array_keys(self::BANDS), 'total'] as $column) {
                $amounts[$column][] = $payer[$column];
            }
        }

        return array_map(static fn (array $ofColumn): array => MoneyReportWords::added($ofColumn), $amounts);
    }

    /**
     * A row for each payer and currency that owed something, the most owed first.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $payers = array_slice($this->payers($query), 0, $limit + 1);
        $people = Person::query()->whereIn('id', array_map(static fn (array $payer): int => $payer['payerKey'], $payers))->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', array_merge([], ...array_map(static fn (array $payer): array => $payer['invoiceKeys'], $payers)))->get()->all();
        $rows = [];
        foreach ($payers as $payer) {
            $person = $people->get($payer['payerKey']);
            if (! $person instanceof Person) {
                continue;
            }
            $cells = ['payer' => $person->display_name, 'payerLegalName' => $this->legalNameOf($payer['invoiceKeys'], $invoices, $person)];
            foreach ([...array_keys(self::BANDS), 'total'] as $column) {
                $cells[$column] = $payer[$column];
            }
            $rows[] = new ReportRowValues($person->publicId(), $cells);
        }

        return $rows;
    }

    /**
     * What each payer owed at the day's end, by band, the most owed first, then by payer.
     *
     * @param  ReportQuery  $query  The day.
     * @return list<array{payerKey: int, currency: string, invoiceKeys: list<int>, notDue: Money, days1To30: Money, days31To60: Money, days61To90: Money, over90: Money, total: Money}>
     */
    private function payers(ReportQuery $query): array
    {
        $day = new \DateTimeImmutable($query->to);
        $payers = [];
        foreach ($this->periods->owedAt($query->to) as $line) {
            $key = "{$line->payerKey}\0{$line->currency}";
            $nothing = new Money(0, $line->currency);
            $owed = new Money($line->owed, $line->currency);
            $payers[$key] ??= ['payerKey' => $line->payerKey, 'currency' => $line->currency, 'invoiceKeys' => [], 'notDue' => $nothing, 'days1To30' => $nothing, 'days31To60' => $nothing, 'days61To90' => $nothing, 'over90' => $nothing, 'total' => $nothing];
            $late = $line->dueOn >= $query->to ? 0 : (int) (new \DateTimeImmutable($line->dueOn))->diff($day)->days;
            foreach (self::BANDS as $column => [$first, $last]) {
                if (($first === null || $late >= $first) && ($last === null || $late <= $last)) {
                    $payers[$key][$column] = $payers[$key][$column]->plus($owed);
                }
            }
            $payers[$key]['total'] = $payers[$key]['total']->plus($owed);
            if (! in_array($line->invoiceKey, $payers[$key]['invoiceKeys'], true)) {
                $payers[$key]['invoiceKeys'][] = $line->invoiceKey;
            }
        }
        usort($payers, static fn (array $one, array $other): int => [$other['total']->amount, $one['payerKey'], $one['currency']] <=> [$one['total']->amount, $other['payerKey'], $other['currency']]);

        return $payers;
    }

    /**
     * The payer's legal name a row gives: the one kept by the newest of its invoices raised for the row's
     * own payer, by when each was raised and then by when it was written; the payer's legal name as it is
     * now where none was, as for a household's invoices raised for its former payer.
     *
     * @param  list<int>  $keys  The row keys of the invoices the row owed on.
     * @param  array<int, Invoice>  $invoices  Every row's invoices, as read.
     * @param  Person  $person  The row's payer, whose name stands in while the column's migration is pending.
     */
    private function legalNameOf(array $keys, array $invoices, Person $person): string
    {
        $newest = null;
        foreach ($invoices as $invoice) {
            if (in_array($invoice->id, $keys, true) && $invoice->payer_person_id === $person->id && ($newest === null || [$invoice->raised_at, $invoice->id] > [$newest->raised_at, $newest->id])) {
                $newest = $invoice;
            }
        }

        return $newest === null ? $person->legal_name : $this->legalNames->of($newest, $person);
    }
}
