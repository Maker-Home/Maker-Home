<?php

declare(strict_types=1);

namespace Tests\Feature\MoneyReports;

use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Items\Reports\IncomeByItemReport;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\LedgerReader;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\ExternalSales;
use App\Services\ReadIn\ExternalSalesReport;
use App\Services\ReadIn\ExternalSalesTable;
use App\Services\ReadIn\Reconciliation;
use App\Services\Reports\Board\BoardSummaryReport;
use App\Services\Reports\Money\AccountingExportReport;
use App\Services\Reports\Money\AgedReceivablesReport;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\RefundsAndDisputesReport;
use App\Services\Reports\Money\SalesTaxReport;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;

/**
 * The sales read in from a payment company outside this system in the money reports, each figure worked out by hand: a
 * sale counts once beside the ledger's rows, under accounts of its own, and only to a reader with the permission that
 * reads those sales (PAY-61, PAY-63, PAY-64, PAY-18, PAY-69, PAY-15, REP-1).
 */
final class ExternalSalesInMoneyReportsTest extends PaymentReportsTestCase
{
    /** @var list<string> The months the tests of the run started in, `Y-m`. */
    private static array $months = [];

    public function test_a_register_sale_counts_in_each_report_on_its_day_and_its_refund_on_the_day_it_went_back(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $unpaid = $this->people->person();
        $this->ledgerRows->pay($this->raise($payer, InvoiceLineType::Fee, 5000), 5000);
        $this->raise($unpaid, InvoiceLineType::Fee, 700);
        $owedBefore = $this->rowsOf(AgedReceivablesReport::class, $first, $first);
        $byItemBefore = $this->rowsOf(IncomeByItemReport::class, $first, $first);

        $soldAt = CarbonImmutable::now()->toDateTimeImmutable();
        $saleId = $this->sell($plugin, 2000, tax: 140, donation: 500, at: $soldAt);
        $month = substr($first, 0, 7);

        $sold = [[$month, 'Donation', 500, 0, 500], [$month, 'Fee', 5000, 0, 5000], [$month, 'Sales at a register', 1360, 0, 1360], [$month, 'Tax collected at a register', 140, 0, 140]];
        $this->assertSame($sold, $this->table(IncomeByTypeReport::class, $first, $first), 'The price is the amount less its tax and its donation, so the parts add up to its amount.');
        $this->assertSame([Permission::MoneyExternalSaleView, null, Permission::MoneyExternalSaleView, Permission::MoneyExternalSaleView], $this->shownWith(IncomeByTypeReport::class, $first, $first), 'A row of the register\'s asks its permission; the ledger\'s asks none.');
        $this->assertSame([
            ['No class', false, 5000, 0, null, null, null, null],
            ['Sales at a register', true, 1360, 0, null, null, null, null],
            ['Sales at a register', false, 500, 0, null, null, null, null],
            [null, null, null, null, 'Collected at a register', null, 140, 0],
        ], $this->table(SalesTaxReport::class, $first, $first), 'Its price is taxable, its donation untaxed, its tax has no rate.');
        $this->assertEquals($owedBefore, $this->rowsOf(AgedReceivablesReport::class, $first, $first), 'A sale is owed nothing and pays nothing.');
        $this->assertEquals($byItemBefore, $this->rowsOf(IncomeByItemReport::class, $first, $first), 'A sale is of no item.');

        $file = $this->app->make(AccountingExportReport::class)->rows($this->periodQuery($first, $first), 1000);
        $ofSale = array_values(array_filter($file, static fn (ReportRowValues $row): bool => $row->cells['providerReference'] === $saleId));
        $this->assertSame([
            [null, null, null, $plugin->name(), null, null, 'Sales at a register', 'Front desk', 1360],
            [null, null, null, $plugin->name(), null, null, 'Tax collected at a register', 'Front desk', 140],
            [null, null, null, $plugin->name(), null, null, 'Donation', 'Front desk', 500],
        ], array_map(static fn (ReportRowValues $row): array => [$row->personId?->value, $row->cells['payer'], $row->cells['method'], $row->cells['company'], $row->cells['reference'], $row->cells['invoice'], $row->cells['account'], $row->cells['words'], self::cents($row->cells['amount'])], $ofSale), 'A sale of nobody is about nobody, with the company and its id and no invoice.');
        $this->assertSame(array_fill(0, 3, Permission::MoneyExternalSaleView), array_map(static fn (ReportRowValues $row): ?Permission => $row->shownWith, $ofSale), 'Each asks the permission that reads the sales.');

        $board = $this->boardIncome($first, $first);
        $this->assertSame(['Donation' => 500, 'Fee' => 5000, 'Sales at a register' => 1360, 'Tax collected at a register' => 140, 'Total' => 7000], array_map(static fn (array $line): int => $line[0], $board));
        $this->assertSame([Permission::MoneyExternalSaleView, Permission::MoneyPaymentView, Permission::MoneyExternalSaleView, Permission::MoneyExternalSaleView, Permission::MoneyExternalSaleView], array_values(array_map(static fn (array $line): ?Permission => $line[1], $board)), 'The total over the register\'s lines asks their permission too.');

        // In the next month, 800 of it is given back: 56 of its tax and the whole of its donation.
        $this->travelTo(CarbonImmutable::now()->addMonthsNoOverflow(1)->setDay(15));
        $later = $this->days()->today();
        $this->sell($plugin, 2000, tax: 140, donation: 500, at: $soldAt, givenBack: 800, givenBackTax: 56, givenBackDonation: 500, id: $saleId);
        $next = substr($later, 0, 7);

        $this->assertSame($sold, $this->table(IncomeByTypeReport::class, $first, $first), 'The sale\'s day is as it was: a refund counts on the day it went back.');
        $this->assertSame([[$next, 'Donation', 0, 500, -500], [$next, 'Sales at a register', 0, 244, -244], [$next, 'Tax collected at a register', 0, 56, -56]], $this->table(IncomeByTypeReport::class, $later, $later));
        $this->assertSame([
            ['Sales at a register', true, 0, 244, null, null, null, null],
            ['Sales at a register', false, 0, 500, null, null, null, null],
            [null, null, null, null, 'Collected at a register', null, 0, 56],
        ], $this->table(SalesTaxReport::class, $later, $later));
        $refunds = $this->app->make(RefundsAndDisputesReport::class)->rows($this->periodQuery($later, $later), 1000);
        $this->assertSame([[null, $later, 'Refund at a register', null, 'Front desk', 800, Permission::MoneyExternalSaleView]], array_map(static fn (ReportRowValues $row): array => [$row->personId?->value, $row->cells['day'], $row->cells['type'], $row->cells['payment'], $row->cells['reason'], self::cents($row->cells['refunded']), $row->shownWith], $refunds));
        $this->assertSame([], $this->app->make(RefundsAndDisputesReport::class)->rows($this->periodQuery($first, $first), 1000), 'Nothing was given back on the sale\'s day.');

        // Over both months, income by type and the accounting file agree, month by month and in all.
        foreach ([[$first, $first], [$later, $later], [$first, $later]] as [$from, $to]) {
            $net = $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($from, $to))['net'];
            $this->assertEquals($net, $this->app->make(AccountingExportReport::class)->moneyTotals($this->periodQuery($from, $to))['amount'], $from.' to '.$to);
        }
        $this->assertEquals(new Money(5000 + 2000 - 800, 'USD'), $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($first, $later))['net']);
        $byAccount = [];
        foreach ($this->app->make(AccountingExportReport::class)->rows($this->periodQuery($first, $later), 1000) as $row) {
            $day = $row->cells['day'];
            $account = $row->cells['account'];
            $this->assertIsString($day);
            $this->assertIsString($account);
            $key = substr($day, 0, 7).' '.$account;
            $byAccount[$key] = ($byAccount[$key] ?? 0) + (int) self::cents($row->cells['amount']);
        }
        $this->assertSame([$month.' Fee' => 5000, $month.' Sales at a register' => 1360, $month.' Tax collected at a register' => 140, $month.' Donation' => 500, $next.' Sales at a register' => -244, $next.' Tax collected at a register' => -56, $next.' Donation' => -500], $byAccount, 'The file\'s rows of an account and a month add up to that row of income by type.');
    }

    public function test_an_invoice_paid_elsewhere_counts_under_the_invoice_accounts_beside_a_register_sale_and_the_totals_over_both_hold(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $soldAt = CarbonImmutable::now()->toDateTimeImmutable();
        $this->sell($plugin, 2000, tax: 140, donation: 500, at: $soldAt);
        $invoiceId = $this->sell($plugin, 5350, tax: 350, donation: 300, at: $soldAt, channel: ExternalSaleChannel::Invoice);
        $month = substr($first, 0, 7);

        $this->assertSame([
            [$month, 'Donation', 800, 0, 800],
            [$month, 'Sales at a register', 1360, 0, 1360],
            [$month, 'Invoices paid elsewhere', 4700, 0, 4700],
            [$month, 'Tax collected at a register', 140, 0, 140],
            [$month, 'Tax collected on invoices elsewhere', 350, 0, 350],
        ], $this->table(IncomeByTypeReport::class, $first, $first), 'An invoice\'s price and tax have accounts of their own; a donation of either is a donation.');
        $this->assertSame(array_fill(0, 5, Permission::MoneyExternalSaleView), $this->shownWith(IncomeByTypeReport::class, $first, $first));
        $this->assertSame([
            ['Sales at a register', true, 1360, 0, null, null, null, null],
            ['Sales at a register', false, 500, 0, null, null, null, null],
            ['Invoices paid elsewhere', true, 4700, 0, null, null, null, null],
            ['Invoices paid elsewhere', false, 300, 0, null, null, null, null],
            [null, null, null, null, 'Collected at a register', null, 140, 0],
            [null, null, null, null, 'Collected on invoices elsewhere', null, 350, 0],
        ], $this->table(SalesTaxReport::class, $first, $first));
        $ofInvoice = array_values(array_filter($this->app->make(AccountingExportReport::class)->rows($this->periodQuery($first, $first), 1000), static fn (ReportRowValues $row): bool => $row->cells['providerReference'] === $invoiceId));
        $this->assertSame([['Invoices paid elsewhere', 4700], ['Tax collected on invoices elsewhere', 350], ['Donation', 300]], array_map(static fn (ReportRowValues $row): array => [$row->cells['account'], self::cents($row->cells['amount'])], $ofInvoice));
        $this->assertSame(['Donation' => 800, 'Sales at a register' => 1360, 'Invoices paid elsewhere' => 4700, 'Tax collected at a register' => 140, 'Tax collected on invoices elsewhere' => 350, 'Total' => 7350], array_map(static fn (array $line): int => $line[0], $this->boardIncome($first, $first)));

        // In the next month, 1070 of the invoice is given back, 70 of it tax.
        $this->travelTo(CarbonImmutable::now()->addMonthsNoOverflow(1)->setDay(15));
        $later = $this->days()->today();
        $next = substr($later, 0, 7);
        $this->sell($plugin, 5350, tax: 350, donation: 300, at: $soldAt, givenBack: 1070, givenBackTax: 70, id: $invoiceId, channel: ExternalSaleChannel::Invoice);

        $this->assertSame([[$next, 'Invoices paid elsewhere', 0, 1000, -1000], [$next, 'Tax collected on invoices elsewhere', 0, 70, -70]], $this->table(IncomeByTypeReport::class, $later, $later));
        $this->assertSame([
            ['Invoices paid elsewhere', true, 0, 1000, null, null, null, null],
            [null, null, null, null, 'Collected on invoices elsewhere', null, 0, 70],
        ], $this->table(SalesTaxReport::class, $later, $later));
        $refunds = $this->app->make(RefundsAndDisputesReport::class)->rows($this->periodQuery($later, $later), 1000);
        $this->assertSame([['Refund of an invoice paid elsewhere', 1070, Permission::MoneyExternalSaleView]], array_map(static fn (ReportRowValues $row): array => [$row->cells['type'], self::cents($row->cells['refunded']), $row->shownWith], $refunds));
        $this->assertSame(['Invoices paid elsewhere' => -1000, 'Tax collected on invoices elsewhere' => -70], $this->fileByAccount($later, $later));

        foreach ([[$first, $first, 2000 + 5350], [$later, $later, -1070], [$first, $later, 2000 + 5350 - 1070]] as [$from, $to, $net]) {
            $this->assertEquals(new Money($net, 'USD'), $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($from, $to))['net'], 'Income by type counts both channels, '.$from.' to '.$to);
            $this->assertEquals(new Money($net, 'USD'), $this->app->make(AccountingExportReport::class)->moneyTotals($this->periodQuery($from, $to))['amount'], 'The accounting file counts both channels, '.$from.' to '.$to);
        }
    }

    public function test_a_members_register_sale_names_them_in_the_accounting_file_by_their_legal_name_as_it_is_now(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($member)?->value;
        $saleId = $this->sell($plugin, 900, address: $address);

        $rows = array_values(array_filter($this->app->make(AccountingExportReport::class)->rows($this->periodQuery($first, $first), 1000), static fn (ReportRowValues $row): bool => $row->cells['providerReference'] === $saleId));
        $fresh = $this->stored(Person::class)->whereKey($member->id)->sole();

        $this->assertSame([[$member->public_id, $fresh->display_name, $fresh->legal_name, 'Sales at a register', 900]], array_map(static fn (ReportRowValues $row): array => [$row->personId?->value, $row->cells['payer'], $row->cells['payerLegalName'], $row->cells['account'], self::cents($row->cells['amount'])], $rows));
    }

    public function test_a_reader_without_the_permission_that_reads_register_sales_is_given_none_of_their_rows_and_no_total_over_them(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $this->ledgerRows->pay($this->raise($this->people->person(), InvoiceLineType::Fee, 3000), 3000);
        $this->sell($plugin, 1000, tax: 70);
        $period = ['from' => $first, 'to' => $first];

        // A key holds the one without the other.
        $without = $this->keyWith([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);
        $told = $this->callOperation('POST', '/api/v1/reports/incomeByType/runs', $period, $without)->assertStatus(202);
        $this->assertRespondsAsDeclared($told);
        $this->assertSame(['Fee'], $this->accountsOf((array) $told->json('result.rows')));
        $this->assertSame([], array_values(array_filter((array) $told->json('result.totals'), static fn (array $total): bool => in_array($total['column'], ['received', 'refunded', 'net'], true))), 'A total over a row the reader is not given is withheld.');

        $with = $this->keyWith([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyExternalSaleView]);
        $shown = $this->callOperation('POST', '/api/v1/reports/incomeByType/runs', $period, $with)->assertStatus(202);
        $this->assertSame(['Fee', 'Sales at a register', 'Tax collected at a register'], $this->accountsOf((array) $shown->json('result.rows')));
        $this->assertNotSame([], array_values(array_filter((array) $shown->json('result.totals'), static fn (array $total): bool => $total['column'] === 'net')));
    }

    public function test_a_cut_accounting_export_gives_no_total_to_a_key_without_the_permission_that_reads_register_sales(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $this->ledgerRows->pay($this->raise($this->people->person(), InvoiceLineType::Fee, 3000), 3000);
        $this->ledgerRows->pay($this->raise($this->people->person(), InvoiceLineType::Fee, 4000), 4000);
        $this->sell($plugin, 1000, tax: 70);
        // On a day the ledger's rows come before the register's, so the two rows kept are both the ledger's.
        $this->settings->set(ReportsSettings::ROW_LIMIT, 2);
        $period = ['from' => $first, 'to' => $first];
        $held = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MoneyAccountingExportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView];

        $without = $this->callOperation('POST', '/api/v1/reports/accountingExport/runs', $period, $this->keyWith($held))->assertStatus(202);
        $this->assertRespondsAsDeclared($without);
        $this->assertSame([true, 2], [$without->json('result.truncated'), $without->json('result.rowCount')]);
        $this->assertSame(['Fee', 'Fee'], $this->accountsOf((array) $without->json('result.rows')));
        $this->assertSame([], array_values(array_filter((array) $without->json('result.totals'), static fn (array $total): bool => $total['column'] === 'amount')), 'The total of the whole period holds the register\'s sale past the cut.');

        $with = $this->callOperation('POST', '/api/v1/reports/accountingExport/runs', $period, $this->keyWith([...$held, Permission::MoneyExternalSaleView]))->assertStatus(202);
        $this->assertSame([[7000 + 1000, 'USD']], array_map(static fn (array $total): array => [$total['value'], $total['currency']], array_values(array_filter((array) $with->json('result.totals'), static fn (array $total): bool => $total['column'] === 'amount'))));
    }

    public function test_a_sale_the_ledger_comes_to_hold_after_it_was_read_in_counts_once(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $invoice = $this->raise($payer, InvoiceLineType::Fee, 2000);
        $saleId = $this->sell($plugin, 2000);
        $month = substr($first, 0, 7);
        $this->assertSame([[$month, 'Sales at a register', 2000, 0, 2000]], $this->table(IncomeByTypeReport::class, $first, $first));

        // A payment of a subscription the company runs itself lands after the day's reading, under the sale's id.
        $paid = $this->ledger()->recordPayment(new NewPayment($payer, new Money(2000, 'USD'), LedgerPaymentMethod::Plugin, LegacySubscriptionPayments::reference($plugin, $saleId), $first, array_values(array_filter($this->app->make(LedgerReader::class)->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0)), pluginId: $plugin->id->value));
        $this->assertNotInstanceOf(Refusal::class, $paid);

        $this->assertSame([[$month, 'Fee', 2000, 0, 2000]], $this->table(IncomeByTypeReport::class, $first, $first), 'The money is the ledger\'s, counted once.');
        $this->assertSame([['No class', false, 2000, 0, null, null, null, null]], $this->table(SalesTaxReport::class, $first, $first));
        $this->assertSame([], $this->rowsOf(ExternalSalesReport::class, $first, $first));
        $this->assertEquals(new Money(2000, 'USD'), $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($first, $first))['net']);
    }

    public function test_a_later_reading_that_gives_back_tax_alone_nets_to_nothing_in_its_month_and_every_report_agrees(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $soldAt = CarbonImmutable::now()->toDateTimeImmutable();
        $month = substr($first, 0, 7);
        // Sold for 1080 with 80 of tax, and given back whole that month, the company saying no tax of it.
        $saleId = $this->sell($plugin, 1080, tax: 80, at: $soldAt);
        $this->sell($plugin, 1080, tax: 80, at: $soldAt, givenBack: 1080, id: $saleId);
        // In the next month a reading says 80 of what was given back was tax.
        $this->travelTo(CarbonImmutable::now()->addMonthsNoOverflow(1)->setDay(15));
        $later = $this->days()->today();
        $next = substr($later, 0, 7);
        $this->sell($plugin, 1080, tax: 80, at: $soldAt, givenBack: 1080, givenBackTax: 80, id: $saleId);

        $this->assertSame([[$month, 'Sales at a register', 1000, 1080, -80], [$month, 'Tax collected at a register', 80, 0, 80]], $this->table(IncomeByTypeReport::class, $first, $first));
        $this->assertSame([[$next, 'Sales at a register', 0, -80, 80], [$next, 'Tax collected at a register', 0, 80, -80]], $this->table(IncomeByTypeReport::class, $later, $later), 'The price given back is taken back as tax: the month nets to nothing.');
        $this->assertSame([
            ['Sales at a register', true, 1000, 1080, null, null, null, null],
            [null, null, null, null, 'Collected at a register', null, 80, 0],
        ], $this->table(SalesTaxReport::class, $first, $first));
        $this->assertSame([
            ['Sales at a register', true, 0, -80, null, null, null, null],
            [null, null, null, null, 'Collected at a register', null, 0, 80],
        ], $this->table(SalesTaxReport::class, $later, $later));
        $refunds = $this->app->make(RefundsAndDisputesReport::class)->rows($this->periodQuery($later, $later), 1000);
        $this->assertSame([0], array_map(static fn (ReportRowValues $row): ?int => self::cents($row->cells['refunded']), $refunds), 'No more money went back.');

        foreach ([[$first, $first, 0], [$later, $later, 0], [$first, $later, 0]] as [$from, $to, $net]) {
            $this->assertEquals(new Money($net, 'USD'), $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($from, $to))['net'], $from.' to '.$to);
            $this->assertEquals(new Money($net, 'USD'), $this->app->make(AccountingExportReport::class)->moneyTotals($this->periodQuery($from, $to))['amount'], $from.' to '.$to);
        }
        $this->assertSame(['Sales at a register' => 80, 'Tax collected at a register' => -80], $this->fileByAccount($later, $later));
    }

    public function test_income_by_type_lists_a_sale_read_in_another_currency_with_its_own_and_totals_the_organizations_alone(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $this->sell($plugin, 2000, tax: 140);
        $this->sell($plugin, 3000, currency: 'EUR');

        $rows = array_map(static fn (ReportRowValues $row): array => [$row->cells['account'], $row->cells['net'] instanceof Money ? [$row->cells['net']->currency, $row->cells['net']->amount] : null], $this->rowsOf(IncomeByTypeReport::class, $first, $first));
        $this->assertContains(['Sales at a register', ['EUR', 3000]], $rows, 'The sale read in euros is a row of its own, in its own currency.');
        $this->assertContains(['Sales at a register', ['USD', 1860]], $rows);
        $this->assertEquals(new Money(2000, 'USD'), $this->app->make(IncomeByTypeReport::class)->moneyTotals($this->periodQuery($first, $first))['net'], 'The total is over the dollars alone.');
    }

    public function test_sales_tax_lists_a_sale_read_in_another_currency_with_its_own_and_totals_the_organizations_alone(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $this->sell($plugin, 2000, tax: 140);
        $this->sell($plugin, 3000, currency: 'EUR');

        $sales = array_values(array_filter(array_map(static fn (ReportRowValues $row): ?array => $row->cells['sales'] instanceof Money ? [$row->cells['sales']->currency, $row->cells['sales']->amount] : null, $this->rowsOf(SalesTaxReport::class, $first, $first))));
        $this->assertEqualsCanonicalizing([['USD', 1860], ['EUR', 3000]], $sales, 'The sale read in euros is a row of its own, in its own currency.');
        $totals = $this->app->make(SalesTaxReport::class)->moneyTotals($this->periodQuery($first, $first));
        $this->assertEquals([new Money(1860, 'USD'), new Money(140, 'USD')], [$totals['sales'], $totals['taxCollected']], 'The totals are over the dollars alone.');
    }

    public function test_the_accounting_file_lists_a_sale_read_in_another_currency_with_its_own_and_totals_the_organizations_alone(): void
    {
        $first = $this->startAfresh();
        $plugin = $this->fakePlugin();
        $this->sell($plugin, 2000, tax: 140);
        $euros = $this->sell($plugin, 3000, currency: 'EUR');

        $file = $this->app->make(AccountingExportReport::class)->rows($this->periodQuery($first, $first), 1000);
        $ofEuros = array_values(array_filter($file, static fn (ReportRowValues $row): bool => $row->cells['providerReference'] === $euros));
        $this->assertEquals([new Money(3000, 'EUR')], array_map(static fn (ReportRowValues $row): mixed => $row->cells['amount'], $ofEuros), 'The sale read in euros is listed in its own currency.');
        $this->assertEquals(new Money(2000, 'USD'), $this->app->make(AccountingExportReport::class)->moneyTotals($this->periodQuery($first, $first))['amount'], 'The total is over the dollars alone.');
    }

    public function test_while_the_tables_of_the_sales_are_not_there_yet_the_money_reports_count_the_ledger_alone(): void
    {
        $first = $this->startAfresh();
        $this->ledgerRows->pay($this->raise($this->people->person(), InvoiceLineType::Fee, 2500), 2500);
        $month = substr($first, 0, 7);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE external_sale_refunds');
                DB::statement('DROP TABLE external_sales');
            });
            $this->tableAsked();

            $this->assertSame([[$month, 'Fee', 2500, 0, 2500]], $this->table(IncomeByTypeReport::class, $first, $first));
            $this->assertSame([], $this->rowsOf(RefundsAndDisputesReport::class, $first, $first));
            $this->assertSame([], $this->app->make(Reconciliation::class)->payouts($this->periodQuery($first, $first)));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('external_sales'), 'Nothing asked of a table that is not there.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * Ask anew whether the tables of the sales are there: a new guard, and the services that hold one made again.
     */
    private function tableAsked(): void
    {
        $this->swap(ExternalSalesTable::class, new ExternalSalesTable($this->app->make(ConnectionResolverInterface::class)));
        foreach ([LedgerPeriods::class, Reconciliation::class, IncomeByTypeReport::class, RefundsAndDisputesReport::class] as $holding) {
            $this->app->forgetInstance($holding);
        }
    }

    /**
     * Write a sale taken at the register, as the reading does, in cents of dollars: now, or at a moment
     * given, and with what was given back of it so far, changed now.
     *
     * @param  InstalledPlugin  $plugin  The plugin that reported it.
     * @param  int  $amount  What was taken.
     * @param  ?int  $tax  The tax collected.
     * @param  ?int  $donation  What of it was a donation.
     * @param  ?string  $address  The customer's email address.
     * @param  ?\DateTimeImmutable  $at  When it was taken; now when not given.
     * @param  ?int  $givenBack  What was given back so far.
     * @param  ?int  $givenBackTax  The tax given back.
     * @param  ?int  $givenBackDonation  What of the donation was given back.
     * @param  ?string  $id  The company's id for it; a new one when not given.
     * @param  ExternalSaleChannel  $channel  The channel it was taken on: the register unless given.
     * @param  string  $currency  The currency the company read it in: the organization's unless given.
     * @return string The company's id for it.
     */
    private function sell(InstalledPlugin $plugin, int $amount, ?int $tax = null, ?int $donation = null, ?string $address = null, ?\DateTimeImmutable $at = null, ?int $givenBack = null, ?int $givenBackTax = null, ?int $givenBackDonation = null, ?string $id = null, ExternalSaleChannel $channel = ExternalSaleChannel::Register, string $currency = 'USD'): string
    {
        $this->assertNotNull($plugin->recordId);
        $id ??= 'REGISTER'.strtoupper(bin2hex(random_bytes(6)));
        $money = static fn (?int $cents): ?Money => $cents === null ? null : new Money($cents, $currency);
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $payment = new ExternalPayment($id, null, new Money($amount, $currency), $money($tax), $at ?? $now, 'Front desk', $address, null, $money($givenBack), $money($givenBackTax), $money($donation), $money($givenBackDonation), $givenBack === null ? null : $now, $channel);
        $this->assertNotSame([], $this->app->make(ExternalSales::class)->record($plugin->recordId, $payment), 'The reading writes it.');

        return $id;
    }

    /**
     * The accounting file's amounts of a period, added up by account.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return array<string, int>
     */
    private function fileByAccount(string $from, string $to): array
    {
        $byAccount = [];
        foreach ($this->app->make(AccountingExportReport::class)->rows($this->periodQuery($from, $to), 1000) as $row) {
            $account = $row->cells['account'];
            $this->assertIsString($account);
            $byAccount[$account] = ($byAccount[$account] ?? 0) + (int) self::cents($row->cells['amount']);
        }

        return $byAccount;
    }

    /**
     * An invoice of one line raised by hand today.
     *
     * @param  Person  $payer  Who pays it.
     * @param  InvoiceLineType  $type  The line's type.
     * @param  int  $amount  Its price, in cents.
     */
    private function raise(Person $payer, InvoiceLineType $type, int $amount): Invoice
    {
        $line = new PricedLine(new DueItem($type, $payer->public_id, 'Sample line', $this->ledgerRows->money($amount)), [], []);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, [$line], $this->ledgerRows->day(0), reason: 'A sample invoice.'));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /**
     * The board summary's lines of the income for a period: each account's net for the period and the
     * permission its line asks, by the line's name.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return array<string, array{0: int, 1: ?Permission}>
     */
    private function boardIncome(string $from, string $to): array
    {
        $lines = [];
        foreach ($this->app->make(BoardSummaryReport::class)->rows($this->periodQuery($from, $to), 1000) as $row) {
            if ($row->cells['section'] === BoardSummaryReport::INCOME && $row->cells['period'] === BoardSummaryReport::THIS_PERIOD) {
                $line = $row->cells['line'];
                $this->assertIsString($line);
                $lines[$line] = [(int) self::cents($row->cells['amount']), $row->shownWith];
            }
        }

        return $lines;
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function keyWith(array $permissions): array
    {
        $held = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.bin2hex(random_bytes(4)),
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The accounts of a run's rows, as the answer gives them.
     *
     * @param  array<int, mixed>  $rows  The answer's rows.
     * @return list<string>
     */
    private function accountsOf(array $rows): array
    {
        $accounts = [];
        foreach ($rows as $row) {
            foreach ((array) (is_array($row) ? ($row['cells'] ?? []) : []) as $cell) {
                if (is_array($cell) && ($cell['column'] ?? null) === 'account') {
                    $accounts[] = (string) $cell['value'];
                }
            }
        }

        return $accounts;
    }

    /**
     * A report's rows for a period, each a list of its cells, an amount by its minor units.
     *
     * @param  class-string<ReportDefinition>  $report  The report's class.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<list<mixed>>
     */
    private function table(string $report, string $from, string $to): array
    {
        return array_map(static fn (ReportRowValues $row): array => array_values(array_map(static fn (mixed $cell): mixed => $cell instanceof Money ? $cell->amount : $cell, $row->cells)), $this->rowsOf($report, $from, $to));
    }

    /**
     * The permission each of a report's rows asks for a period.
     *
     * @param  class-string<ReportDefinition>  $report  The report's class.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<?Permission>
     */
    private function shownWith(string $report, string $from, string $to): array
    {
        return array_map(static fn (ReportRowValues $row): ?Permission => $row->shownWith, $this->rowsOf($report, $from, $to));
    }

    /**
     * A report's rows for a period, as its definition gives them.
     *
     * @param  class-string<ReportDefinition>  $report  The report's class.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<ReportRowValues>
     */
    private function rowsOf(string $report, string $from, string $to): array
    {
        $definition = $this->app->make($report);
        $this->assertInstanceOf(ReportDefinition::class, $definition);

        return $definition->rows($this->periodQuery($from, $to), 1000);
    }

    /**
     * The query of a period, at the end of its last day.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     */
    private function periodQuery(string $from, string $to): ReportQuery
    {
        return new ReportQuery($from, $to, $this->days()->momentOf($to));
    }

    /**
     * Move the clock to noon of the tenth of a month far from today that no other test of the run took,
     * and give its day.
     */
    private function startAfresh(): string
    {
        do {
            $moment = CarbonImmutable::now()->subDays(random_int(9200, 14000))->setDay(10)->setTime(12, 0);
        } while (in_array($moment->format('Y-m'), self::$months, true) || in_array($moment->addMonthNoOverflow()->format('Y-m'), self::$months, true) || in_array($moment->subMonthNoOverflow()->format('Y-m'), self::$months, true));
        self::$months[] = $moment->format('Y-m');
        $this->travelTo($moment);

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
     * The minor units of a cell of money; null for an empty one.
     *
     * @param  string|int|bool|Money|null  $cell  The cell.
     */
    private static function cents(string|int|bool|Money|null $cell): ?int
    {
        return $cell instanceof Money ? $cell->amount : null;
    }
}
