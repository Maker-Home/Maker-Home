<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Items\Reports\IncomeByItemReport;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\OutsideSalesTable;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\MoneyReportWords;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Income by item (docs/design.md SVC-7, REP-1, REP-4, D310), each figure worked out by hand: the price of
 * a line for a holding, or for an item paid once, counts for its item on the day the money moved, a refund
 * on the day it went back, taxes and credit are left out, each currency is a row and a total of its own,
 * the net adds up to what income by type counts of the same lines, it is refused without the permission
 * that lists the payments, and it reads the items in the same number of statements for one line and for
 * fifty.
 *
 * Each test moves the clock to a day far from today, in a month of its own, so the days its period covers
 * hold only what it wrote: the run's database keeps what every other test left.
 */
final class IncomeByItemReportTest extends RecurringItemsTestCase
{
    /** @var list<string> The months the tests of the run started in, `Y-m`. */
    private static array $months = [];

    public function test_a_take_paid_counts_on_its_day_and_its_refund_on_the_day_it_went_back(): void
    {
        $paidOn = $this->startAfresh();
        [$item, $holding] = $this->holding();
        $payer = $this->people->person();
        $invoice = $this->raise($payer, [[InvoiceLineType::ItemTerm, $holding->public_id, 6000, []]]);
        $payment = $this->ledgerRows->pay($invoice);
        $this->travel(3)->days();
        $refundedOn = $this->days()->today();
        [$line] = $this->linesOf($invoice);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($line, 1500)])));

        $this->assertSame([[$item->name, 'USD', 6000, 0, 6000]], $this->rowsOf($paidOn, $paidOn, [$item]));
        $this->assertSame([], $this->rowsOf($this->dayAfter($paidOn, 1), $this->dayAfter($paidOn, 2), [$item]), 'Nothing moved in the days beside.');
        $this->assertSame([], $this->rowsOf($this->dayAfter($paidOn, -5), $this->dayAfter($paidOn, -1), [$item]));
        $this->assertSame([[$item->name, 'USD', 0, 1500, -1500]], $this->rowsOf($refundedOn, $refundedOn, [$item]));
        $this->assertSame([[$item->name, 'USD', 6000, 1500, 4500]], $this->rowsOf($paidOn, $refundedOn, [$item]));
    }

    public function test_a_take_paid_once_is_named_by_its_item_and_taxes_and_credit_are_left_out(): void
    {
        $day = $this->startAfresh();
        $once = $this->items->soldOnce(2500);
        [$item, $holding] = $this->holding();
        $payer = $this->people->person();
        $invoice = $this->raise($payer, [
            [InvoiceLineType::Fee, $once->public_id, 2500, [['State tax', 70000, 175]]],
            [InvoiceLineType::ItemTerm, $holding->public_id, 6000, [['State tax', 70000, 420]]],
            [InvoiceLineType::Fee, $payer->public_id, 1000, []],
        ]);
        $this->ledgerRows->pay($invoice, 2500 + 175 + 6000 + 420 + 1000 + 700);

        $this->assertSame(self::sorted([[$item->name, 'USD', 6000, 0, 6000], [$once->name, 'USD', 2500, 0, 2500]]), $this->rowsOf($day, $day, [$once, $item]), 'The price before tax of each, and no row for the fee of no item.');
        $totals = $this->report()->moneyTotals($this->periodQuery($day, $day));
        $this->assertSame(['received' => [8500], 'refunded' => [0], 'net' => [8500]], ApiTestCase::withoutTags(array_map(self::amounts(...), $totals)), 'Neither the taxes (595), the fee of no item (1000) nor the credit the payment left (700).');
    }

    public function test_each_currency_is_a_row_and_a_total_of_its_own(): void
    {
        $day = $this->startAfresh();
        [$item, $holding] = $this->holding();
        $payer = $this->people->person();
        $this->ledgerRows->pay($this->raise($payer, [[InvoiceLineType::ItemTerm, $holding->public_id, 6000, []]]));
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'EUR');
        try {
            $this->ledgerRows->pay($this->raise($payer, [[InvoiceLineType::ItemTerm, $holding->public_id, 3000, []]]));
        } finally {
            $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, self::CURRENCY);
        }

        $this->assertSame([[$item->name, 'EUR', 3000, 0, 3000], [$item->name, 'USD', 6000, 0, 6000]], $this->rowsOf($day, $day, [$item]));
        $net = array_map(static fn (Money $money): array => [$money->currency, $money->amount], $this->report()->moneyTotals($this->periodQuery($day, $day))['net']);
        $this->assertSame([['EUR', 3000], ['USD', 6000]], $net);
    }

    public function test_the_net_is_what_income_by_type_counts_of_the_lines_of_items(): void
    {
        $first = $this->startAfresh();
        [, $holding] = $this->holding();
        $donation = $this->items->donation(2500);
        $once = $this->items->soldOnce(1200);
        $payer = $this->people->person();
        $invoice = $this->raise($payer, [
            [InvoiceLineType::ItemTerm, $holding->public_id, 6000, [['State tax', 70000, 420]]],
            [InvoiceLineType::Donation, $donation->public_id, 2500, []],
            [InvoiceLineType::Donation, $payer->public_id, 800, []],
            [InvoiceLineType::Fee, $payer->public_id, 1000, []],
            [InvoiceLineType::Fee, $once->public_id, 1200, []],
        ]);
        $payment = $this->ledgerRows->pay($invoice, 6000 + 420 + 2500 + 800 + 1000 + 1200 + 300);
        $this->travel(1)->days();
        $last = $this->days()->today();
        [$term] = $this->linesOf($invoice);
        $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($term, 1070)])));

        $byType = 0;
        $accounts = [MoneyReportWords::type(InvoiceLineType::ItemTerm), MoneyReportWords::type(InvoiceLineType::Donation), MoneyReportWords::type(InvoiceLineType::Fee)];
        foreach ($this->app->make(IncomeByTypeReport::class)->rows($this->periodQuery($first, $last), 1000) as $row) {
            $net = $row->cells['net'];
            if (in_array($row->cells['account'], $accounts, true) && $net instanceof Money) {
                $byType += $net->amount;
            }
        }
        // Of the refund's 1070, 1000 is of the term's price and 70 of its tax.
        $this->assertSame(6000 - 1000 + 2500 + 1200, $byType - 800 - 1000, 'Income by type counts the donation and the fee of no item too, and the item paid once as a fee.');
        $this->assertSame([6000 - 1000 + 2500 + 1200], self::amounts($this->report()->moneyTotals($this->periodQuery($first, $last))['net']));
    }

    public function test_it_is_refused_without_the_permission_that_lists_the_payments_and_given_with_it(): void
    {
        $day = $this->startAfresh();
        [$item, $holding] = $this->holding();
        $this->ledgerRows->pay($this->raise($this->people->person(), [[InvoiceLineType::ItemTerm, $holding->public_id, 6000, []]]));
        $this->travelBack();
        $period = ['from' => $day, 'to' => $day];

        $this->callOperation('POST', '/api/v1/reports/incomeByItem/runs', $period, $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]))
            ->assertStatus(403)->assertJsonPath('error.permission', Permission::MoneyPaymentView->value);

        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);
        $keys = array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $key)->assertStatus(200)->json('items'), 'key');
        $this->assertContains('incomeByItem', $keys);
        $given = $this->callOperation('POST', '/api/v1/reports/incomeByItem/runs', $period, $key)->assertStatus(202);
        $this->assertAnswersAsDeclared($given);
        $mine = [];
        foreach ((array) $given->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if ($cells['item'] === $item->name) {
                $mine[] = [$row['personId'], $cells['received'], $cells['net']];
            }
        }
        $this->assertSame([[null, 6000, 6000]], $mine, 'A key given the permission runs it; the row names nobody.');
    }

    public function test_the_items_are_read_in_the_same_statements_for_one_line_and_for_fifty(): void
    {
        $one = $this->startAfresh();
        [, $holding] = $this->holding();
        $this->ledgerRows->pay($this->raise($this->people->person(), [[InvoiceLineType::ItemTerm, $holding->public_id, 6000, []]]));
        // Whether the table of the sales read in is there is asked once a process, before either count.
        $this->assertTrue($this->app->make(OutsideSalesTable::class)->isThere());
        $forOne = $this->statementsOf($one);

        $fifty = $this->startAfresh();
        $records = [];
        for ($made = 0; $made < 5; $made++) {
            $records[] = [InvoiceLineType::ItemTerm, $this->holding()[1]->public_id];
            $records[] = [InvoiceLineType::Fee, $this->items->soldOnce(1000)->public_id];
        }
        $lines = [];
        for ($place = 0; $place < 50; $place++) {
            [$type, $record] = $records[$place % count($records)];
            $lines[] = [$type, $record, 100 + $place, []];
        }
        $this->ledgerRows->pay($this->raise($this->people->person(), $lines));
        $this->assertCount(10, $this->report()->rows($this->periodQuery($fifty, $fifty), 1000));

        $this->assertSame($forOne, $this->statementsOf($fifty));
    }

    /**
     * A new item with no numbered units and a holding of it brought for someone.
     *
     * @return array{0: Item, 1: RecurringItem}
     */
    private function holding(): array
    {
        $item = $this->items->item(numbered: false);

        return [$item, $this->holdings->brought($this->people->person(), $this->yearly($item), null)];
    }

    /**
     * Raise an invoice of priced lines, as the pricing part would hand them over.
     *
     * @param  Person  $payer  Who pays it.
     * @param  list<array{0: InvoiceLineType, 1: string, 2: int, 3: list<array{0: string, 1: int, 2: int}>}>  $lines  Each line's type, what it is for, price before tax and taxes (name, rate in millionths, amount).
     */
    private function raise(Person $payer, array $lines): Invoice
    {
        $priced = [];
        foreach ($lines as $place => $line) {
            $taxes = array_map(fn (array $tax): LineTax => new LineTax($tax[0], $tax[1], $this->ledgerRows->money($tax[2])), $line[3]);
            $priced[] = new PricedLine(new DueItem($line[0], $line[1], 'Sample line '.($place + 1), $this->ledgerRows->money($line[2])), [], $taxes);
        }
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, $priced, $this->ledgerRows->day(0), reason: 'A sample invoice.'));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /**
     * The rows of some items over a period: each one's name, currency, and received, refunded and net in
     * minor units.
     *
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @param  list<Item>  $items  The items.
     * @return list<array{0: mixed, 1: ?string, 2: ?int, 3: ?int, 4: ?int}>
     */
    private function rowsOf(string $from, string $to, array $items): array
    {
        $names = array_map(static fn (Item $item): string => $item->name, $items);
        $rows = array_filter($this->report()->rows($this->periodQuery($from, $to), 1000), static fn (ReportRowValues $row): bool => in_array($row->cells['item'], $names, true));
        $amount = static fn (mixed $cell): ?int => $cell instanceof Money ? $cell->amount : null;

        return array_values(array_map(static fn (ReportRowValues $row): array => [
            $row->cells['item'],
            $row->cells['net'] instanceof Money ? $row->cells['net']->currency : null,
            $amount($row->cells['received']),
            $amount($row->cells['refunded']),
            $amount($row->cells['net']),
        ], $rows));
    }

    /**
     * Rows in the order of their item's name, as the report gives them, since the names are random.
     *
     * @param  list<array{0: mixed, 1: ?string, 2: ?int, 3: ?int, 4: ?int}>  $rows  The rows.
     * @return list<array{0: mixed, 1: ?string, 2: ?int, 3: ?int, 4: ?int}>
     */
    private static function sorted(array $rows): array
    {
        usort($rows, static fn (array $one, array $other): int => [$one[0], $one[1]] <=> [$other[0], $other[1]]);

        return $rows;
    }

    /**
     * How many statements the report's rows take over one day.
     *
     * @param  string  $day  The day.
     */
    private function statementsOf(string $day): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->report()->rows($this->periodQuery($day, $day), 1000);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * The report.
     */
    private function report(): IncomeByItemReport
    {
        return $this->app->make(IncomeByItemReport::class);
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
     * A day some days from another.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on: below nothing for before.
     */
    private function dayAfter(string $day, int $days): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day)?->addDays($days)->format('Y-m-d') ?? throw new \LogicException('Not a day.');
    }

    /**
     * Move the clock to the tenth of a month some years ago, at noon, in a month no other test of the run
     * started in, so the days a test reads hold only what it wrote. The month is counted back from the
     * present moment, the clock put back first, so a test that starts afresh twice stays as near; and it is
     * never so far back that a later test reading the whole ledger from its earliest payment, the payment
     * plugins' transactions among them, reads decades of it.
     *
     * @return string The day it is then, `Y-m-d`.
     */
    private function startAfresh(): string
    {
        $this->travelBack();
        do {
            $moment = CarbonImmutable::now()->subDays(random_int(1500, 4000))->setDay(10)->setTime(12, 0);
        } while (! $this->claim($moment->format('Y-m')));
        $this->travelTo($moment);

        return $this->days()->today();
    }

    /**
     * Claim a month for a test, where no other test of the run claimed one within two months of it.
     *
     * @param  string  $month  The month, `Y-m`.
     * @return bool Whether it was claimed.
     */
    private function claim(string $month): bool
    {
        $index = static fn (string $one): int => 12 * (int) substr($one, 0, 4) + (int) substr($one, 5, 2);
        foreach (self::$months as $used) {
            if (abs($index($used) - $index($month)) <= 2) {
                return false;
            }
        }
        self::$months[] = $month;

        return true;
    }

    /**
     * The amounts of a list of totals in the tests' currency.
     *
     * @param  list<Money>  $totals  The totals.
     * @return list<int>
     */
    private static function amounts(array $totals): array
    {
        return array_values(array_map(static fn (Money $money): int => $money->amount, array_filter($totals, static fn (Money $money): bool => $money->currency === self::CURRENCY)));
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        $held = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The organization's days.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}
