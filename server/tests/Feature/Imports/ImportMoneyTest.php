<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ProviderState;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipDays;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRowProblem;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Ledger\RecordingPaidLineHandler;

/**
 * Invoices and payments from a source (docs/design.md MIG-2, MIG-3, MIG-22, MIG-23, PAY-1): each written
 * through the ledger's silent writer as the import's, announcing nothing, running no handler of a paid
 * line and moving no date; a second run brings only what changed; the comparison's totals owed and paid
 * match what the source's own rows come to; and a row that holds more of a card than its last four
 * digits is refused, counted and written nowhere.
 */
final class ImportMoneyTest extends ImportsTestCase
{
    /** A card's number that passes the card check, as a source might hold one by mistake. */
    private const string CARD_NUMBER = '4111111111111111';

    public function test_invoices_and_payments_are_brought_as_the_imports_with_their_lines_taxes_and_card_hint(): void
    {
        $source = $this->moneySource();
        $currency = $this->app->make(LedgerReader::class)->currency();
        $this->held->hold($source->name(), ...$this->sourceRows());

        $run = $this->importFrom($source);

        $first = $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey((int) $source->recordId, 'inv-1'))->sole();
        $this->assertTrue($first->brought_by_import);
        $this->assertSame(LedgerInvoiceKind::Renewal, $first->kind);
        $this->assertSame($this->day(-30), $first->due_on);
        $this->assertSame($this->day(-30), $this->app->make(MembershipDays::class)->dayOf($first->raised_at), 'It is dated the day the source raised it, not the day it was brought.');
        $this->assertSame($currency, $first->currency);
        $this->assertSame($this->personOf($source, 'p1')->id, $first->payer_person_id);
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $first->id)->orderBy('position')->get();
        $this->assertSame([[InvoiceLineKind::MembershipTerm, 'Membership term', 5000, $this->day(-30), $this->day(0)], [InvoiceLineKind::Fee, 'Locker', 1000, null, null]], $lines->map(static fn (InvoiceLine $line): array => [$line->kind, $line->words, $line->amount, $line->term_starts_on, $line->term_ends_on])->all());
        $term = $lines->first();
        $this->assertNotNull($term);
        $tax = $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $term->id)->sole();
        $this->assertSame(['Sales tax', 75000, 375], [$tax->name, $tax->rate_millionths, $tax->amount]);

        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey((int) $source->recordId, 'pay-1'))->sole();
        $this->assertTrue($paid->brought_by_import);
        $this->assertSame([6375, LedgerPaymentMethod::Provider, $this->day(-29)], [$paid->amount, $paid->method, $paid->received_on]);
        $this->assertSame(6375, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $paid->id)->sum('amount'), 'It pays the lines of the invoice it names.');
        $detail = $this->stored(ImportedPaymentDetail::class)->where('payment_id', $paid->id)->sole();
        $this->assertSame(['ch_00000000000000000001', '4242'], [$detail->company_reference, $detail->card_last_digits]);

        $over = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey((int) $source->recordId, 'pay-3'))->sole();
        $credit = $this->stored(Credit::class)->where('from_payment_id', $over->id)->sole();
        $this->assertSame([500, true], [$credit->amount, $credit->brought_by_import], 'What a payment pays beyond what its invoice owes is a credit, the import\'s.');
        $this->assertSame([7, 0, 0, 0], [$run->madeCount, $run->changedCount, $run->unplacedCount, $run->refusedCount]);
    }

    public function test_the_comparisons_totals_owed_and_paid_match_what_the_sources_rows_come_to(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), ...$this->sourceRows());

        $run = $this->importFrom($source);

        // As the source writes them: inv-1 is 5000 + 375 tax + 1000 = 6375, paid 6375; inv-2 is 2000 - 500 = 1500, paid 1000; and 500 paid towards nothing.
        $comparison = $this->comparison($run);
        $this->assertContains(['invoices', 2, 2], $comparison);
        $this->assertContains(['invoiced total', 7875, 7875], $comparison);
        $this->assertContains(['owed total', 500, 500], $comparison);
        $this->assertContains(['payments', 3, 3], $comparison);
        $this->assertContains(['paid total', 7875, 7875], $comparison);
        $this->assertContains(['invoices here that the source no longer gives', 0, 0], $comparison);
    }

    public function test_a_second_run_brings_only_what_changed(): void
    {
        $source = $this->moneySource();
        $rows = $this->sourceRows();
        $this->held->hold($source->name(), ...$rows);
        $this->importFrom($source);
        $counts = fn (): array => [$this->rows('invoices'), $this->rows('invoice_lines'), $this->rows('payments'), $this->rows('payment_allocations'), $this->rows('credits')];
        $before = $counts();

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 7], [$again->madeCount, $again->changedCount, $again->unchangedCount], 'Nothing is written a second time.');
        $this->assertSame($before, $counts());

        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...[
            ...array_slice($rows, 0, 3),
            self::payment('pay-1', 'p1', 6375, $this->day(-29), ['inv-1'], [ImportFields::COMPANY_REFERENCE => 'ch_00000000000000000009', ImportFields::CARD_LAST_DIGITS => '4242']),
            ...array_slice($rows, 4),
            self::invoice('inv-3', 'p1', $this->day(-1), [['Workshop fee', 1200]]),
        ]);

        $third = $this->importFrom($source);

        $this->assertSame([1, 1], [$third->madeCount, $third->changedCount], 'The new invoice is made and the payment\'s company id is brought up to date.');
        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey((int) $source->recordId, 'pay-1'))->sole();
        $this->assertSame('ch_00000000000000000009', $this->stored(ImportedPaymentDetail::class)->where('payment_id', $paid->id)->sole()->company_reference);
        $this->assertSame($before[2], $this->rows('payments'));
    }

    public function test_an_invoice_the_source_changed_after_it_was_brought_is_left_as_it_was_and_refused(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-9', 'p1', $this->day(-5), [['Locker', 1000]]));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-9', 'p1', $this->day(-5), [['Locker', 1500]]));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->refusedCount);
        $this->assertStringContainsString('changed it after it was brought', $this->unplacedOf($run)[0]->reason);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey((int) $source->recordId, 'inv-9'))->sole()->id)->sole();
        $this->assertSame(1000, $line->amount, 'A ledger row is never changed.');
    }

    public function test_an_imported_payment_announces_nothing_runs_no_handler_sends_nothing_and_moves_no_date(): void
    {
        $source = $this->moneySource();
        $handler = new RecordingPaidLineHandler;
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineKind::ClassSeat, static fn (): RecordingPaidLineHandler => $handler);
        $plan = $this->memberships->plan(1);
        $this->mapPlans($source, ['level' => $plan]);
        $this->held->hold(
            $source->name(),
            self::personRecord('p7', 'Pim Member'),
            self::membershipRecord('p7', 'p7', 'level', $this->day(-30), $this->day(0)),
            self::invoice('inv-7', 'p7', $this->day(-1), [['A class seat', 3000, InvoiceLineKind::ClassSeat]]),
            self::payment('pay-7', 'p7', 3000, $this->day(0), ['inv-7']),
        );
        $hooks = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');
        $periods = $this->rows('membership_periods');

        $this->importFrom($source);

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey((int) $source->recordId, 'pay-7'))->count());
        $this->assertSame([], $handler->lines(), 'No handler of a paid line runs.');
        $this->assertSame($hooks, $this->rows('hook_outbox'), 'No hook is written, for the membership or the money.');
        $this->assertSame($jobs, $this->rows('jobs'), 'No notice is sent.');
        $this->assertSame($periods + 1, $this->rows('membership_periods'), 'The membership\'s span is the source\'s alone.');
        $span = $this->stored(MembershipPeriod::class)->where('paid_through', $this->day(0))->orderByDesc('id')->first();
        $this->assertNotNull($span);
        $this->assertSame($this->day(0), $span->paid_through, 'The payment moves no paid-through day.');
    }

    public function test_a_row_holding_more_of_a_card_than_its_last_digits_is_refused_counted_and_written_nowhere(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::invoice('inv-1', 'p1', $this->day(-2), [['Locker', 1000]]),
            self::payment('pay-whole', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::NOTE => 'Card '.self::CARD_NUMBER]),
            self::payment('pay-code', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::CARD_LAST_DIGITS => '4242 123']),
            self::payment('pay-digits', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::CARD_LAST_DIGITS => self::CARD_NUMBER]),
            self::payment(self::CARD_NUMBER, 'p1', 1000, $this->day(-1), ['inv-1']),
        );
        $payments = $this->rows('payments');

        $run = $this->importFrom($source);

        $this->assertSame(4, $run->refusedCount);
        $this->assertSame($payments, $this->rows('payments'), 'Nothing of them is brought.');
        $lines = $this->unplacedOf($run);
        $this->assertSame(['pay-whole', 'pay-code', 'pay-digits', MoneyImport::WITHHELD_REFERENCE], array_map(static fn (UnplacedEntry $line): string => $line->sourceReference, $lines));
        foreach ($lines as $line) {
            $this->assertSame(ImportRowProblem::cardDetails()->reason, $line->reason);
        }
        $stored = json_encode(DB::table('import_unplaced_records')->where('import_run_id', $run->id)->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::CARD_NUMBER, $stored, 'The run\'s lines carry nothing of the row.');
    }

    public function test_a_payment_of_an_invoice_not_yet_brought_is_listed_and_brought_by_a_later_run(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::invoice('inv-4', 'p1', $this->day(-2), [['Locker', 1000]], [ImportFields::CURRENCY => 'ZZZ']),
            self::payment('pay-4', 'p1', 1000, $this->day(-1), ['inv-4']),
        );

        $run = $this->importFrom($source);

        $this->assertSame([1, 1], [$run->refusedCount, $run->unplacedCount], 'An invoice in another currency is refused, and its payment waits for it.');
        $this->assertSame('It pays an invoice that is not brought here, inv-4.', $this->notPlacedOf($run)[0]->reason);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-4', 'p1', $this->day(-2), [['Locker', 1000]]), self::payment('pay-4', 'p1', 1000, $this->day(-1), ['inv-4']));

        $later = $this->importFrom($source);

        $this->assertSame(2, $later->madeCount);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey((int) $source->recordId, 'pay-4'))->count());
    }

    public function test_a_dry_run_writes_no_money_no_job_and_no_hook_and_reports_what_a_real_run_would(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), ...$this->sourceRows());
        $counts = fn (): array => [$this->rows('invoices'), $this->rows('payments'), $this->rows('credits'), $this->rows('imported_payment_details'), $this->rows('jobs'), $this->rows('hook_outbox')];
        $before = $counts();

        $run = $this->importFrom($source, true);

        $this->assertSame($before, $counts());
        $this->assertSame(7, $run->madeCount, 'It says what a real run would make.');
        $this->assertContains(['paid total', 7875, 7875], $this->comparison($run));
    }

    public function test_a_refresh_of_one_person_brings_their_money_alone_and_counts_no_totals(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::personRecord('p2', 'Pax Other'),
            self::invoice('inv-a', 'p1', $this->day(-2), [['Locker', 1000]]),
            self::invoice('inv-b', 'p2', $this->day(-2), [['Locker', 1000]]),
        );
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::personRecord('p2', 'Pax Other'),
            self::invoice('inv-a', 'p1', $this->day(-2), [['Locker', 1000]]),
            self::invoice('inv-b', 'p2', $this->day(-2), [['Locker', 1000]]),
            self::invoice('inv-c', 'p1', $this->day(-1), [['Workshop fee', 700]]),
            self::invoice('inv-d', 'p2', $this->day(-1), [['Workshop fee', 700]]),
        );

        $run = $this->importFrom($source, false, $this->personOf($source, 'p1'));

        $this->assertSame(1, $run->madeCount);
        $this->assertSame(0, $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey((int) $source->recordId, 'inv-d'))->count());
        $this->assertSame([], array_values(array_filter($this->comparison($run), static fn (array $line): bool => str_contains($line[0], 'total'))), 'No total of one person\'s money is shown.');
    }

    /**
     * An import source of the test's own, in use, that reads people, memberships, invoices and payments.
     */
    private function moneySource(): InstalledProvider
    {
        $name = $this->folders->place([
            'capability' => 'importSource',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(ProviderFolders::class, new ProviderFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(ProviderRegistry::class);
        $installed = null;
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === $name) {
                $installed = $provider;
            }
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(ProviderAdministration::class);
        $enabled = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledProvider|Refusal => DB::transaction(static fn (): InstalledProvider|Refusal => $administration->changeState($installed, ProviderState::InUse)));
        $this->assertInstanceOf(InstalledProvider::class, $enabled);

        return $enabled;
    }

    /**
     * Two people's invoices and payments, as a source writes its rows: a renewal with a taxed term and a
     * fee, paid in full by card; an invoice with a discount, paid in part by check; and money paid
     * towards no invoice, which is a credit.
     *
     * @return list<ImportedRecord>
     */
    private function sourceRows(): array
    {
        return [
            self::personRecord('p1', 'Pell Payer'),
            self::personRecord('p2', 'Pax Other'),
            self::invoice('inv-1', 'p1', $this->day(-30), [['Membership term', 5000, InvoiceLineKind::MembershipTerm, [$this->day(-30), $this->day(0)], ['Sales tax', 75000, 375]], ['Locker', 1000]], [ImportFields::INVOICE_KIND => 'renewal', ImportFields::PAID_AMOUNT => 6375]),
            self::payment('pay-1', 'p1', 6375, $this->day(-29), ['inv-1'], [ImportFields::COMPANY_REFERENCE => 'ch_00000000000000000001', ImportFields::CARD_LAST_DIGITS => '4242']),
            self::invoice('inv-2', 'p2', $this->day(-3), [['Workshop fee', 2000], ['Discount', -500]], [ImportFields::PAID_AMOUNT => 1000]),
            self::payment('pay-2', 'p2', 1000, $this->day(-2), ['inv-2'], [ImportFields::PAYMENT_METHOD => 'check']),
            self::payment('pay-3', 'p2', 500, $this->day(-1), [], [ImportFields::PAYMENT_METHOD => 'cash']),
        ];
    }

    /**
     * An invoice as a source holds it.
     *
     * @param  string  $outsideId  The source's id.
     * @param  string  $personRef  The source's id for its payer.
     * @param  string  $raisedOn  The day it was raised.
     * @param  list<array{0: string, 1: int, 2?: InvoiceLineKind, 3?: array{0: string, 1: string}, 4?: array{0: string, 1: int, 2: int}}>  $lines  Each line: words, amount, kind, term, one tax.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private static function invoice(string $outsideId, string $personRef, string $raisedOn, array $lines, array $more = []): ImportedRecord
    {
        $fields = [ImportFields::PERSON_REFERENCE => $personRef, ImportFields::RAISED_ON => $raisedOn];
        foreach ($lines as $index => $line) {
            $fields[ImportFields::lineField($index, ImportFields::LINE_WORDS)] = $line[0];
            $fields[ImportFields::lineField($index, ImportFields::LINE_AMOUNT)] = $line[1];
            if (isset($line[2])) {
                $fields[ImportFields::lineField($index, ImportFields::LINE_KIND)] = $line[2]->value;
            }
            if (isset($line[3])) {
                $fields[ImportFields::lineField($index, ImportFields::LINE_STARTS_ON)] = $line[3][0];
                $fields[ImportFields::lineField($index, ImportFields::LINE_ENDS_ON)] = $line[3][1];
            }
            if (isset($line[4])) {
                $fields[ImportFields::taxField($index, 0, ImportFields::TAX_NAME)] = $line[4][0];
                $fields[ImportFields::taxField($index, 0, ImportFields::TAX_RATE)] = $line[4][1];
                $fields[ImportFields::taxField($index, 0, ImportFields::TAX_AMOUNT)] = $line[4][2];
            }
        }

        return new ImportedRecord(ImportKind::Invoices, $outsideId, [...$fields, ...$more]);
    }

    /**
     * A payment as a source holds it, made through a payment company unless the fields say otherwise.
     *
     * @param  string  $outsideId  The source's id.
     * @param  string  $personRef  The source's id for who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  string  $receivedOn  The day it was received.
     * @param  list<string>  $pays  The source's ids of the invoices it pays.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private static function payment(string $outsideId, string $personRef, int $amount, string $receivedOn, array $pays, array $more = []): ImportedRecord
    {
        $fields = [ImportFields::PERSON_REFERENCE => $personRef, ImportFields::AMOUNT => $amount, ImportFields::RECEIVED_ON => $receivedOn, ImportFields::PAYMENT_METHOD => 'provider'];
        foreach ($pays as $index => $invoice) {
            $fields[ImportFields::paysField($index)] = $invoice;
        }

        return new ImportedRecord(ImportKind::Payments, $outsideId, [...$fields, ...$more]);
    }

    /**
     * The person here a source's person record is linked to.
     *
     * @param  InstalledProvider  $source  The source.
     * @param  string  $reference  The source's id for the person.
     */
    private function personOf(InstalledProvider $source, string $reference): Person
    {
        $link = DB::table('import_links')->where('provider_id', $source->recordId)->where('kind', 'person')->where('source_reference', $reference)->first();
        $this->assertNotNull($link);

        return $this->stored(Person::class)->whereKey($link->person_id)->sole();
    }
}
