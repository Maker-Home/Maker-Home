<?php

declare(strict_types=1);

namespace Tests\Feature\MoneyReports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\Money\AccountingExportReport;
use App\Services\Reports\Money\AgedReceivablesReport;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\SalesTaxReport;
use App\Services\Reports\ReportDefinitions;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Tests\Feature\Ledger\LedgerTestCase;

/**
 * The money reports as the engine runs them (docs/design.md REP-1, REP-2, REP-4, PAY-15, PAY-69, D310),
 * each figure worked out by hand: income by type counts a payment on the day it was received and moves
 * credit when it is spent or given back by a void; a line paid in parts gives each tax its share to the
 * minor unit; the tax report keeps each class and rate as the line was priced, and takes a part refund's
 * tax from what the refund gave back; the accounting file's rows add up to income by type for the same
 * period; and what is owed by age is read at a past day's end from the rows on file by then.
 *
 * Each test moves the clock to a day far from today, a different one each time, so the days its period
 * covers hold only what it wrote: the run's database keeps what every other test left.
 */
final class MoneyReportsTest extends LedgerTestCase
{
    private const string TAX = 'State tax';

    public function test_the_catalogue_holds_the_five_money_reports_with_their_permissions(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $found = [];
        foreach (['incomeByType', 'salesTax', 'agedReceivables', 'refundsAndDisputes', 'accountingExport'] as $key) {
            $definition = $definitions->find($key);
            $this->assertInstanceOf(ReportDefinition::class, $definition, $key);
            $found[$key] = [$definition->permission(), $definition->holdsPersonalData()];
        }

        $this->assertSame([
            'incomeByType' => [Permission::MoneyPaymentList, false],
            'salesTax' => [Permission::MoneyTaxTableView, false],
            'agedReceivables' => [Permission::MoneyInvoiceList, true],
            'refundsAndDisputes' => [Permission::MoneyPaymentList, true],
            'accountingExport' => [Permission::MoneyAccountingExport, true],
        ], $found);
    }

    public function test_income_by_type_counts_a_payment_on_its_day_and_moves_credit_when_it_is_spent(): void
    {
        $first = $this->startAfresh();
        $payer = $this->people->person();
        $invoice = $this->raise($payer, [[InvoiceLineType::Fee, 10000, [[self::TAX, 60000, 600]]], [InvoiceLineType::Donation, 2500, []]]);
        [$fee] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 15000);

        $this->travel(1)->days();
        $second = $this->days()->today();
        $this->assertSame(1500, $this->ledger()->spendCredit($this->raise($payer, [[InvoiceLineType::Fee, 1500, []]])));
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Half back.', [new RefundPart($fee, 5300)])));

        $month = substr($first, 0, 7);
        // 15000 paid: 10000 of the fee's price, 600 of its tax, 2500 of the donation and 1900 of no line.
        $this->assertSame([
            [$month, 'Donation', 2500, 0, 2500],
            [$month, 'Fee', 10000, 0, 10000],
            [$month, self::TAX, 600, 0, 600],
            [$month, 'Credit', 1900, 0, 1900],
        ], $this->table(IncomeByTypeReport::class, $first, $first));
        // The next day 1500 of the credit pays a fee, and half the taxed line goes back: 300 of its tax by
        // the refund's own split (5300 x 600 / 10600), 5000 of its price.
        $this->assertSame([
            [$month, 'Fee', 1500, 5000, -3500],
            [$month, self::TAX, 0, 300, -300],
            [$month, 'Credit', -1500, 0, -1500],
        ], $this->table(IncomeByTypeReport::class, $second, $second));
        $this->assertSame([
            [$month, 'Donation', 2500, 0, 2500],
            [$month, 'Fee', 11500, 5000, 6500],
            [$month, self::TAX, 600, 300, 300],
            [$month, 'Credit', 400, 0, 400],
        ], $this->table(IncomeByTypeReport::class, $first, $second));

        $totals = $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($first, $second));
        $this->assertSame(['received' => [15000], 'givenBack' => [5300], 'net' => [9700]], array_map(self::amounts(...), $totals), 'The payments, the refunds, and one less the other.');
    }

    public function test_a_line_paid_in_parts_gives_each_tax_its_share_to_the_minor_unit(): void
    {
        $first = $this->startAfresh();
        $invoice = $this->raise($this->people->person(), [[InvoiceLineType::Fee, 10000, [[self::TAX, 60000, 600]]]]);
        $this->ledgerRows->pay($invoice, 5000);
        $this->travel(1)->days();
        $second = $this->days()->today();
        $this->ledgerRows->pay($invoice, 5600);

        $month = substr($first, 0, 7);
        // 5000 of 10600: the tax's share is 5000 x 600 / 10600 = 283.02, so 283. With the rest, all 600.
        $this->assertSame([[$month, 'Fee', 4717, 0, 4717], [$month, self::TAX, 283, 0, 283]], $this->table(IncomeByTypeReport::class, $first, $first));
        $this->assertSame([[$month, 'Fee', 5283, 0, 5283], [$month, self::TAX, 317, 0, 317]], $this->table(IncomeByTypeReport::class, $second, $second));
    }

    public function test_the_tax_report_keeps_each_class_and_rate_and_takes_a_part_refunds_tax_from_the_refund(): void
    {
        $day = $this->startAfresh();
        $class = 'goods'.strtolower(substr($this->unknownId()->value, 0, 8));
        $invoice = $this->raise($this->people->person(), [
            [InvoiceLineType::Fee, 10000, [[self::TAX, 60000, 600]], $class],
            [InvoiceLineType::Fee, 10000, [[self::TAX, 70000, 700]], $class],
            [InvoiceLineType::MaterialsFee, 4000, [], $class],
            [InvoiceLineType::Donation, 1000, []],
        ]);
        [, $newRate] = $this->linesOf($invoice);
        $payment = $this->ledgerRows->pay($invoice, 26300);
        // 3570 of the 10700 line at the new rate: 3570 x 700 / 10700 = 233.55, so 234 of tax and 3336 of price.
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($newRate, 3570)])));

        $this->assertSame([
            [$class, true, 20000, 3336, null, null, null, null],
            [$class, false, 4000, 0, null, null, null, null],
            ['No class', false, 1000, 0, null, null, null, null],
            [null, null, null, null, self::TAX, '6%', 600, 0],
            [null, null, null, null, self::TAX, '7%', 700, 234],
        ], $this->table(SalesTaxReport::class, $day, $day));
        $totals = array_map(self::amounts(...), $this->app->make(SalesTaxReport::class)->moneyTotals($this->periodQuery($day, $day)));
        $this->assertSame(['sales' => [25000], 'salesGivenBack' => [3336], 'taxCollected' => [1300], 'taxGivenBack' => [234]], $totals);
        $income = array_map(self::amounts(...), $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($day, $day)));
        $this->assertSame([26300 - 3570], $income['net'], 'Sales and tax less what went back are income by type\'s net: no credit was left.');
    }

    public function test_the_accounting_file_adds_up_to_income_by_type_for_the_same_period(): void
    {
        $first = $this->startAfresh();
        $payer = $this->people->person();
        // A change of plan: what is given back of the old one, with its tax, pays part of the new one.
        $plan = $this->raise($payer, [
            [InvoiceLineType::PlanChangeCredit, -5000, [[self::TAX, 70000, -350]]],
            [InvoiceLineType::PlanChangeCharge, 10000, [[self::TAX, 70000, 700]]],
        ]);
        $planPayment = $this->ledgerRows->pay($plan);
        $fees = $this->raise($payer, [[InvoiceLineType::Fee, 3000, []]]);
        [$fee] = $this->linesOf($fees);
        $feePayment = $this->ledgerRows->pay($fees, 4000);

        $this->travel(1)->days();
        $second = $this->days()->today();
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($fees, $fee, LedgerAdjustmentType::Void, 1000, 'Part taken back.', null));
        $this->assertSame(800, $this->ledger()->spendCredit($this->raise($payer, [[InvoiceLineType::Donation, 800, []]])));
        $this->assertInstanceOf(Refund::class, $this->ledger()->recordOutsideRefund($feePayment, $this->ledgerRows->money(500), $first, 'Cash handed back.', null, null));

        $income = [];
        foreach ($this->table(IncomeByTypeReport::class, $first, $second) as [$month, $account, , , $net]) {
            $income["{$month} {$account}"] = $net;
        }
        $file = [];
        $rows = $this->app->make(AccountingExportReport::class)->rows($this->periodQuery($first, $second), 1000);
        foreach ($rows as $row) {
            $amount = $row->cells['amount'];
            $this->assertInstanceOf(Money::class, $amount);
            $day = $row->cells['day'];
            $account = $row->cells['account'];
            $this->assertIsString($day);
            $this->assertIsString($account);
            $key = substr($day, 0, 7).' '.$account;
            $file[$key] = ($file[$key] ?? 0) + $amount->amount;
        }
        ksort($income);
        ksort($file);
        $this->assertSame(array_filter($income), array_filter($file), 'Each account\'s rows of the file add up to its net in income by type.');
        $this->assertSame([8850], self::amounts($this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($first, $second))['net']));
        $this->assertSame([8850], self::amounts($this->app->make(AccountingExportReport::class)->moneyTotals($this->periodQuery($first, $second))['amount']), 'The file\'s total is income by type\'s net.');

        $month = substr($first, 0, 7);
        // Worked by hand. The plan's charge, 10700, is paid 5350 by the line that gives back and 5350 by
        // the payment: its tax 350 then 350, its price 5000 then 5000. The line that gives back moves out
        // its 5000 and its 350 of tax. The fee's payment of 4000 pays 3000 and leaves 1000 as credit; the
        // void gives 1000 back as credit; 800 of the credit pays a donation; the cash refund takes 500 of
        // the credit back, on the day it went back.
        $this->assertSame([
            "{$month} Credit" => 1000 + 1000 - 800 - 500,
            "{$month} Donation" => 800,
            "{$month} Fee" => 3000 - 1000,
            "{$month} Plan change charge" => 10000,
            "{$month} Plan change credit" => -5000,
            "{$month} ".self::TAX => 700 - 350,
        ], $income);
        $this->assertSame(5350 + 4000 - 500, array_sum($income), 'The payments less the refund.');

        $mine = array_values(array_filter($rows, static fn (ReportRowValues $row): bool => $row->personId?->value === $payer->public_id));
        $this->assertCount(count($rows), $mine, 'Every row of these days is the payer\'s.');
        $references = array_map(static fn (ReportRowValues $row): mixed => $row->cells['reference'], $mine);
        $this->assertContains($planPayment->reference, $references);
        $this->assertContains($feePayment->reference, $references);
        $refund = $this->stored(Refund::class)->where('payment_id', $feePayment->id)->sole();
        $this->assertContains($refund->reference, $references);
        $cash = array_values(array_filter($mine, static fn (ReportRowValues $row): bool => $row->cells['reference'] === $refund->reference));
        $this->assertSame([[$first, 'Credit', -500]], array_map(static fn (ReportRowValues $row): array => [$row->cells['day'], $row->cells['account'], $row->cells['amount'] instanceof Money ? $row->cells['amount']->amount : null], $cash), 'A refund recorded the next day counts on the day it went back.');
        $this->assertSame($payer->name, $mine[0]->cells['payer']);
    }

    public function test_what_is_owed_by_age_is_read_at_a_past_days_end_from_the_rows_on_file_then(): void
    {
        $first = $this->startAfresh();
        $payer = $this->people->person();
        $late = $this->ledgerRows->invoice($payer, [5000], dueInDays: -40);
        $this->ledgerRows->invoice($payer, [3000], dueInDays: 5);
        $this->ledgerRows->invoice($payer, [1200], dueInDays: -100);
        $part = $this->ledgerRows->invoice($payer, [800], dueInDays: -10);
        $this->ledgerRows->pay($part, 300);

        $this->travel(1)->days();
        $second = $this->days()->today();
        $this->ledgerRows->pay($late);
        $this->ledgerRows->invoice($payer, [700], dueInDays: 0);

        // At the first day's end: 3000 not due, 500 of 800 ten days late, 5000 forty days late, 1200 a hundred.
        $this->assertSame([$payer->name, 3000, 500, 5000, 0, 1200, 9700], $this->owedBy($payer, $first));
        // The next day the late one is paid and one more is raised, due that day: 3000 and 700 not due, 500
        // now eleven days late, 1200 a hundred and one.
        $this->assertSame([$payer->name, 3700, 500, 0, 0, 1200, 5400], $this->owedBy($payer, $second));
    }

    /**
     * Move the clock to the tenth of a month years ago, a different one each time, at noon.
     *
     * @return string The day it is then, `Y-m-d`.
     */
    private function startAfresh(): string
    {
        $this->travelTo(CarbonImmutable::now()->subDays(random_int(3650, 9000))->setDay(10)->setTime(12, 0));

        return $this->days()->today();
    }

    /**
     * The organization's days.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }

    /**
     * A query of a period, read at its last day's end.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     */
    private function periodQuery(string $from, string $to): ReportQuery
    {
        return new ReportQuery($from, $to, $this->days()->momentOf($to));
    }

    /**
     * A report's rows over a period, each cell as it is, an amount in minor units in place of its money.
     *
     * @param  class-string<ReportDefinition>  $report  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<list<string|int|bool|null>>
     */
    private function table(string $report, string $from, string $to): array
    {
        $definition = $this->app->make($report);
        $this->assertInstanceOf(ReportDefinition::class, $definition);

        return array_map(static fn (ReportRowValues $row): array => array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $row->cells)), $definition->rows($this->periodQuery($from, $to), 1000));
    }

    /**
     * The row of one payer in what is owed by age at a day's end.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $day  The day.
     * @return list<string|int|bool|null>
     */
    private function owedBy(Person $payer, string $day): array
    {
        $rows = array_values(array_filter($this->app->make(AgedReceivablesReport::class)->rows($this->periodQuery($day, $day), 100000), static fn (ReportRowValues $row): bool => $row->personId?->value === $payer->public_id));
        $this->assertCount(1, $rows);

        return array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $rows[0]->cells));
    }

    /**
     * The amounts of a list of totals, each in the tests' currency.
     *
     * @param  list<Money>  $totals  The totals.
     * @return list<int>
     */
    private static function amounts(array $totals): array
    {
        return array_values(array_map(static fn (Money $money): int => $money->amount, array_filter($totals, static fn (Money $money): bool => $money->currency === self::CURRENCY)));
    }

    /**
     * Raise an invoice of priced lines, as the pricing part would hand them over.
     *
     * @param  Person  $payer  Who pays it.
     * @param  list<array{0: InvoiceLineType, 1: int, 2: list<array{0: string, 1: int, 2: int}>, 3?: string}>  $lines  Each line's type, price before tax, taxes (name, rate in millionths, amount) and tax class.
     */
    private function raise(Person $payer, array $lines): Invoice
    {
        $priced = [];
        foreach ($lines as $place => $line) {
            $taxes = array_map(fn (array $tax): LineTax => new LineTax($tax[0], $tax[1], $this->ledgerRows->money($tax[2])), $line[2]);
            $priced[] = new PricedLine(new DueItem($line[0], $payer->public_id, 'Sample line '.($place + 1), $this->ledgerRows->money($line[1])), [], $taxes, $line[3] ?? null);
        }
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, $priced, $this->ledgerRows->day(0), reason: 'A sample invoice.'));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
