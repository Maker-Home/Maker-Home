<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\PaymentVoid;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRowProblem;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\LineFigures;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\Tests\RecordedAccount;
use Plugins\WildApricot\Tests\RecordedPause;
use Plugins\WildApricot\Tests\SteppingClock;
use Plugins\WildApricot\Tests\WildApricotImportSourceTest;
use Plugins\WildApricot\WildApricotImportSource;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Ledger\RecordingPaidLineHandler;
use Tests\Support\MemoryLogger;

/**
 * Invoices and payments from a source, written through the ledger's silent writer as the import's (MIG-2, MIG-3,
 * MIG-22, MIG-23, PAY-1).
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

        $first = $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, 'inv-1'))->sole();
        $this->assertTrue($first->brought_by_import);
        $this->assertSame(LedgerInvoiceType::Renewal, $first->type);
        $this->assertSame($this->day(-30), $first->due_on);
        $this->assertSame($this->day(-30), $this->app->make(MembershipDays::class)->dayOf($first->raised_at), 'It is dated the day the source raised it, not the day it was brought.');
        $this->assertSame($currency, $first->currency);
        $this->assertSame($this->personOf($source, 'p1')->id, $first->payer_person_id);
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $first->id)->orderBy('position')->get();
        $this->assertSame([[InvoiceLineType::MembershipTerm, 'Membership term', 5000, $this->day(-30), $this->day(0)], [InvoiceLineType::Fee, 'Cubby', 1000, null, null]], $lines->map(static fn (InvoiceLine $line): array => [$line->type, $line->words, $line->amount, $line->term_starts_on, $line->term_ends_on])->all());
        $term = $lines->first();
        $this->assertNotNull($term);
        $tax = $this->stored(InvoiceLineTax::class)->where('invoice_line_id', $term->id)->sole();
        $this->assertSame(['Sales tax', 75000, 375], [$tax->name, $tax->rate_millionths, $tax->amount]);

        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-1'))->sole();
        $this->assertTrue($paid->brought_by_import);
        $this->assertSame([6375, LedgerPaymentMethod::Plugin, $this->day(-29)], [$paid->amount, $paid->method, $paid->received_on]);
        $this->assertSame(6375, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $paid->id)->sum('amount'), 'It pays the lines of the invoice it names.');
        $detail = $this->stored(ImportedPaymentDetail::class)->where('payment_id', $paid->id)->sole();
        $this->assertSame(['ch_00000000000000000001', '4242'], [$detail->provider_reference, $detail->card_last_digits]);

        $over = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-3'))->sole();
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
            self::payment('pay-1', 'p1', 6375, $this->day(-29), ['inv-1'], [ImportFields::PROVIDER_REFERENCE => 'ch_00000000000000000009', ImportFields::CARD_LAST_DIGITS => '4242']),
            ...array_slice($rows, 4),
            self::invoice('inv-3', 'p1', $this->day(-1), [['Workshop fee', 1200]]),
        ]);

        $third = $this->importFrom($source);

        $this->assertSame([1, 1], [$third->madeCount, $third->changedCount], 'The new invoice is made and the payment\'s company id is brought up to date.');
        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-1'))->sole();
        $this->assertSame('ch_00000000000000000009', $this->stored(ImportedPaymentDetail::class)->where('payment_id', $paid->id)->sole()->provider_reference);
        $this->assertSame($before[2], $this->rows('payments'));
    }

    public function test_an_invoice_the_source_changed_after_it_was_brought_is_left_as_it_was_and_refused(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-9', 'p1', $this->day(-5), [['Cubby', 1000]], [ImportFields::NUMBER => '1009']));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-9', 'p1', $this->day(-5), [['Cubby', 1500]], [ImportFields::NUMBER => '1009']));

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->refusedCount);
        $this->assertStringContainsString('changed this invoice after it was imported', $this->unplacedOf($run)[0]->reason);
        $invoice = $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, 'inv-9'))->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertSame(1000, $line->amount, 'A ledger row is never changed.');
        $entry = $this->entryOf($run, 'invoices', 'inv-9');
        $this->assertSame(['1009', PluginReferenceType::Invoice, $invoice->public_id, LedgerReferences::of($invoice->public_id), $this->personOf($source, 'p1')->public_id, 'Correct it here if it should follow', ImportStepPlace::Here], [$entry->name, $entry->recordType, $entry->record?->id->value, $entry->record?->name, $entry->person?->id->value, $entry->step, $entry->stepAt], 'Its line names its number, the invoice here and its payer.');
        $this->assertSame($this->app->make(MembershipDays::class)->momentOf($this->day(-5))->getTimestamp(), $entry->at?->getTimestamp(), 'And the day it was raised.');
        $words = fn (int $amount): string => LedgerAmounts::words(new Money($amount, $invoice->currency));
        $this->assertSame([['field' => 'lines', 'source' => '1 line', 'here' => '1 line'], ['field' => 'total', 'source' => $words(1500), 'here' => $words(1000)]], $entry->differences);
    }

    public function test_a_payment_the_source_changed_after_it_was_brought_names_its_number_its_day_and_the_payment_and_lists_what_differs(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::payment('pay-1', 'p1', 1000, $this->day(-2), [], [ImportFields::NUMBER => '2001', ImportFields::PAYMENT_METHOD => 'cash']));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::payment('pay-1', 'p1', 1200, $this->day(-2), [], [ImportFields::NUMBER => '2001', ImportFields::PAYMENT_METHOD => 'cash']));

        $run = $this->importFrom($source);

        $payment = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-1'))->sole();
        $entry = $this->entryOf($run, 'payments', 'pay-1');
        $this->assertSame(['2001', PluginReferenceType::Payment, $payment->public_id, LedgerReferences::of($payment->public_id), 'Correct it here if it should follow', ImportStepPlace::Here], [$entry->name, $entry->recordType, $entry->record?->id->value, $entry->record?->name, $entry->step, $entry->stepAt]);
        $this->assertSame($this->app->make(MembershipDays::class)->momentOf($this->day(-2))->getTimestamp(), $entry->at?->getTimestamp());
        $words = fn (int $amount): string => LedgerAmounts::words(new Money($amount, $payment->currency));
        $this->assertSame([['field' => 'amount', 'source' => $words(1200), 'here' => $words(1000)]], $entry->differences);
    }

    public function test_an_imported_payment_announces_nothing_runs_no_handler_sends_nothing_and_moves_no_date(): void
    {
        $source = $this->moneySource();
        $handler = new RecordingPaidLineHandler;
        // The billing part's own handler of a membership's term is set aside for the recording one.
        $this->swap(PaidLineHandlers::class, new PaidLineHandlers);
        $this->app->forgetInstance(Ledger::class);
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, static fn (): RecordingPaidLineHandler => $handler);
        $plan = $this->memberships->plan(1);
        $this->mapPlans($source, ['level' => $plan]);
        $member = [self::personRecord('p7', 'Pim Member'), self::membershipRecord('p7', 'p7', 'level', $this->day(-30), $this->day(0))];
        $this->held->hold($source->name(), ...$member);
        $this->importFrom($source);
        $periods = fn (): array => $this->stored(MembershipPeriod::class)->orderBy('id')->get()->map(static fn (MembershipPeriod $period): array => $period->getAttributes())->all();
        $before = $periods();
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            ...[
                ...$member,
                self::invoice('inv-7', 'p7', $this->day(-1), [['Membership term', 3000, InvoiceLineType::MembershipTerm, [$this->day(1), $this->day(30)]]]),
                self::payment('pay-7', 'p7', 3000, $this->day(0), ['inv-7']),
            ],
        );
        $hooks = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');

        $this->importFrom($source);

        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-7'))->sole();
        $this->assertSame(3000, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $paid->id)->sum('amount'), 'The term is paid in full here.');
        $this->assertSame([], $handler->lines(), 'No handler of a paid term runs.');
        $this->assertSame($hooks, $this->rows('hook_outbox'), 'No hook is written, for the membership or the money.');
        $this->assertSame($jobs, $this->rows('jobs'), 'No notice is sent.');
        $this->assertSame($before, $periods(), 'No span of any membership moves: the membership\'s days are the source\'s alone.');
    }

    public function test_a_row_holding_more_of_a_card_than_its_last_digits_is_refused_counted_and_written_nowhere(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::invoice('inv-1', 'p1', $this->day(-2), [['Cubby', 1000]]),
            self::payment('pay-whole', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::NOTE => 'Card '.self::CARD_NUMBER]),
            self::payment('pay-code', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::CARD_LAST_DIGITS => '4242 123']),
            self::payment('pay-digits', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::CARD_LAST_DIGITS => self::CARD_NUMBER]),
            self::payment(self::CARD_NUMBER, 'p1', 1000, $this->day(-1), ['inv-1']),
            self::payment('pay-company', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::PROVIDER_REFERENCE => self::CARD_NUMBER]),
            self::payment('pay-typed', 'p1', 1000, $this->day(-1), ['inv-1'], [ImportFields::NOTE => 'Visa'.self::CARD_NUMBER]),
        );
        $payments = $this->rows('payments');
        $details = $this->rows('imported_payment_details');
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->app->forgetInstance(ImportEngine::class);
        $audit = DB::table('audit_entries')->max('id');

        $run = $this->importFrom($source);

        $this->assertSame(6, $run->refusedCount);
        $this->assertSame($payments, $this->rows('payments'), 'Nothing of them is brought.');
        $this->assertSame($details, $this->rows('imported_payment_details'), 'Not even the payment company\'s id.');
        $lines = $this->unplacedOf($run);
        $this->assertSame(['pay-whole', 'pay-code', 'pay-digits', MoneyImport::WITHHELD_REFERENCE, 'pay-company', 'pay-typed'], array_map(static fn (UnplacedEntry $line): string => $line->sourceReference, $lines));
        $digits = static fn (string $text): string => (string) preg_replace('/\D/', '', $text);
        $this->assertStringNotContainsString(self::CARD_NUMBER, $digits(json_encode($log->entries(), JSON_THROW_ON_ERROR)), 'The log holds no run of the number\'s digits.');
        $entries = json_encode(DB::table('audit_entries')->where('id', '>', $audit ?? 0)->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::CARD_NUMBER, $digits($entries), 'Nor does the audit trail.');
        foreach ($lines as $line) {
            $this->assertSame(ImportRowProblem::cardDetails('This payment')->reason, $line->reason);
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
            self::invoice('inv-4', 'p1', $this->day(-2), [['Cubby', 1000]], [ImportFields::CURRENCY => 'ZZZ']),
            self::payment('pay-4', 'p1', 1000, $this->day(-1), ['inv-4']),
        );

        $run = $this->importFrom($source);

        $this->assertSame([1, 1], [$run->refusedCount, $run->unplacedCount], 'An invoice in another currency is refused, and its payment waits for it.');
        $this->assertSame('This payment pays an invoice that is not brought here, inv-4.', $this->notPlacedOf($run)[0]->reason);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-4', 'p1', $this->day(-2), [['Cubby', 1000]]), self::payment('pay-4', 'p1', 1000, $this->day(-1), ['inv-4']));

        $later = $this->importFrom($source);

        $this->assertSame(2, $later->madeCount);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-4'))->count());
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
            self::invoice('inv-a', 'p1', $this->day(-2), [['Cubby', 1000]]),
            self::invoice('inv-b', 'p2', $this->day(-2), [['Cubby', 1000]]),
        );
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::personRecord('p2', 'Pax Other'),
            self::invoice('inv-a', 'p1', $this->day(-2), [['Cubby', 1000]]),
            self::invoice('inv-b', 'p2', $this->day(-2), [['Cubby', 1000]]),
            self::invoice('inv-c', 'p1', $this->day(-1), [['Workshop fee', 700]]),
            self::invoice('inv-d', 'p2', $this->day(-1), [['Workshop fee', 700]]),
        );

        $run = $this->importFrom($source, false, $this->personOf($source, 'p1'));

        $this->assertSame(1, $run->madeCount);
        $this->assertSame(0, $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, 'inv-d'))->count());
        $this->assertSame([], array_values(array_filter($this->comparison($run), static fn (array $line): bool => str_contains($line[0], 'total'))), 'No total of one person\'s money is shown.');
    }

    public function test_a_payment_the_source_allocated_after_it_was_brought_is_refused_saying_so_and_the_ledger_is_left_as_it_was(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-1', 'p1', $this->day(-3), [['Cubby', 1000]]), self::payment('pay-1', 'p1', 1000, $this->day(-2), []));
        $this->importFrom($source);
        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-1'))->sole();
        $this->assertSame(1000, $this->stored(Credit::class)->where('from_payment_id', $paid->id)->sole()->amount, 'First read allocated to nothing, it is a credit.');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-1', 'p1', $this->day(-3), [['Cubby', 1000]]), self::payment('pay-1', 'p1', 1000, $this->day(-2), ['inv-1']));
        $allocations = $this->rows('payment_allocations');

        $run = $this->importFrom($source);

        $this->assertSame(1, $run->refusedCount);
        $this->assertSame(['payments', 'pay-1'], [$this->unplacedOf($run)[0]->type, $this->unplacedOf($run)[0]->sourceReference]);
        $this->assertStringContainsString('allocated this payment otherwise since it was imported', $this->unplacedOf($run)[0]->reason);
        $this->assertSame($allocations, $this->rows('payment_allocations'), 'No row of the ledger is written or changed.');
    }

    public function test_an_imported_lines_for_id_is_its_payers_public_id_and_its_key_names_the_plugin_by_its_public_id(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-1', 'p1', $this->day(-3), [['Cubby', 1000]]));

        $this->importFrom($source);

        $invoice = $this->stored(Invoice::class)->where('origin_key', 'import:'.$source->id->value.':invoice:inv-1')->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertSame($this->personOf($source, 'p1')->public_id, $line->for_record, 'A line is for its payer, as a fee raised by hand is.');
        $this->assertStringNotContainsString(':'.$source->recordId.':', (string) $invoice->origin_key, 'No row key is in the key.');
    }

    public function test_a_donations_payment_is_counted_apart_and_not_brought_and_credit_an_import_brought_is_neither_spent_nor_paid_out(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::payment('pay-gift', 'p1', 2500, $this->day(-2), [], [ImportFields::PAYMENT_TYPE => ImportFields::DONATION]), self::payment('pay-over', 'p1', 700, $this->day(-1), [], [ImportFields::PAYMENT_METHOD => 'cash']));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-gift'))->count());
        $this->assertSame([], $this->notPlacedOf($run), 'A donation\'s payment is not a record that waits.');
        $this->assertContains([MoneyImport::DONATIONS, 1, 0], $this->comparison($run), 'It is counted on a line of its own.');
        $payer = $this->personOf($source, 'p1');
        $this->assertSame(700, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->sole()->amount);
        $this->assertSame([], $this->app->make(LedgerReader::class)->creditsToSpend($payer), 'Credit an import brought is spent on nothing.');
        $admin = $this->stored(Person::class)->whereKeyNot($payer->id)->orderBy('id')->firstOrFail();
        $payout = $this->actors->actingAs(FakeActorContext::person(), fn (): CreditPayoutOrder|Refusal => DB::transaction(fn (): CreditPayoutOrder|Refusal => $this->app->make(Ledger::class)->orderPayout($payer, new Money(700, $this->app->make(LedgerReader::class)->currency()), LedgerExternalMethod::Cash, null, ActedBy::person($admin))));
        $this->assertInstanceOf(Refusal::class, $payout, 'Nor is it paid out.');
        $this->assertSame(RefusalCode::NotEnoughCredit, $payout->code);
    }

    public function test_an_invoice_voided_at_the_source_or_no_longer_given_has_what_was_owed_voided_here_and_what_was_paid_stays_paid(): void
    {
        $source = $this->moneySource();
        $paid = self::payment('pay-g', 'p1', 400, $this->day(-4), ['inv-g']);
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-v', 'p1', $this->day(-5), [['Cubby', 1000]]), self::invoice('inv-g', 'p1', $this->day(-5), [['Fee', 1000]]), $paid);
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-v', 'p1', $this->day(-5), [['Cubby', 1000]], [ImportFields::VOIDED_ON => $this->day(-1)]), self::invoice('inv-new', 'p1', $this->day(-1), [['Fee', 300]], [ImportFields::VOIDED_ON => $this->day(0)]), $paid);
        $payer = $this->personOf($source, 'p1');
        $adjustments = $this->rows('invoice_adjustments');

        $run = $this->importFrom($source);

        $lines = array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => in_array($line[0], ['invoices', 'payments'], true)));
        $this->assertSame([
            ['invoices', 'inv-v', 'The source voided this invoice, so what was still owed of it was voided here.', $payer->id],
            ['invoices', 'inv-g', 'The source deleted this invoice, so what was still owed of it was voided here.', $payer->id],
        ], $lines);
        $voided = $this->figuresOf($source, 'inv-v');
        $this->assertSame([true, 0], [$voided->void, $voided->owed()], 'Nothing was paid of it, so it reads void.');
        $deleted = $this->figuresOf($source, 'inv-g');
        $this->assertSame([400, 600, 0], [$deleted->paid, $deleted->voided, $deleted->owed()], 'What was paid stays paid.');
        $this->assertSame($adjustments + 2, $this->rows('invoice_adjustments'), 'Each void is a row of its own.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, 'inv-new'))->count(), 'An invoice voided at the source is not brought.');
        $comparison = $this->comparison($run);
        $this->assertContains(['invoices here that the source voided', 0, 0], $comparison);
        $this->assertContains(['invoices here that the source no longer gives', 0, 0], $comparison);
        $this->assertContains(['invoiced total', 0, 0], $comparison, 'A voided invoice adds to no total.');
        $again = $this->importFrom($source);
        $this->assertSame([], array_values(array_filter($this->differencesOf($again), static fn (array $line): bool => $line[0] === 'invoices')), 'Voided here already, it is left with no line.');
    }

    public function test_a_payment_the_source_no_longer_gives_is_voided_here_and_the_lines_it_paid_read_owed(): void
    {
        $source = $this->moneySource();
        $kept = [self::personRecord('p1', 'Pell Payer'), self::invoice('inv-a', 'p1', $this->day(-5), [['Cubby', 1000]]), self::invoice('inv-k', 'p1', $this->day(-5), [['Fee', 300]]), self::payment('pay-k', 'p1', 300, $this->day(-4), ['inv-k'])];
        $this->held->hold($source->name(), ...[...$kept, self::payment('pay-a', 'p1', 1000, $this->day(-4), ['inv-a'])]);
        $this->importFrom($source);
        $payment = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-a'))->sole();
        $this->assertSame(0, $this->figuresOf($source, 'inv-a')->owed());
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$kept);
        $allocations = $this->rows('payment_allocations');

        $run = $this->importFrom($source);

        $void = $this->stored(PaymentVoid::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([MoneyImport::DELETED, null, null], [$void->reason, $void->voided_by_person_id, $void->voided_by_integration_key_id], 'The system voids it, naming nobody.');
        $this->assertSame([0, 1000], [$this->figuresOf($source, 'inv-a')->paid, $this->figuresOf($source, 'inv-a')->owed()], 'It pays nothing, so its line reads owed again.');
        $this->assertSame($allocations, $this->rows('payment_allocations'), 'Its allocations stay as rows.');
        $this->assertContains(['payments', 'pay-a', 'The source no longer gives this payment, so it was voided here.', $payment->payer_person_id], $this->differencesOf($run));
        $this->assertContains(['payments here that the source no longer gives', 0, 0], $this->comparison($run));
    }

    public function test_a_payment_the_source_no_longer_gives_with_a_refund_made_here_is_left_and_listed(): void
    {
        $source = $this->moneySource();
        $kept = [self::personRecord('p1', 'Pell Payer'), self::invoice('inv-a', 'p1', $this->day(-5), [['Cubby', 1000]]), self::invoice('inv-k', 'p1', $this->day(-5), [['Fee', 300]]), self::payment('pay-k', 'p1', 300, $this->day(-4), ['inv-k'])];
        $this->held->hold($source->name(), ...[...$kept, self::payment('pay-a', 'p1', 1000, $this->day(-4), ['inv-a'])]);
        $this->importFrom($source);
        $payment = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-a'))->sole();
        $refund = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Ledger::class)->recordExternalRefund($payment, new Money(200, 'USD'), $this->day(-1), 'Given back at the desk.', null, ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $refund);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), ...$kept);

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(PaymentVoid::class)->where('payment_id', $payment->id)->count());
        $this->assertContains(['payments', 'pay-a', 'The source no longer gives this payment, but a refund or a dispute of it is on record here, so the import leaves it.', $payment->payer_person_id], $this->differencesOf($run));
        $this->assertContains(['payments here that the source no longer gives', 0, 1], $this->comparison($run), 'It stays a conflict.');
    }

    public function test_a_dry_run_holds_no_payers_ledger_lock_beyond_that_payers_own_records(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::personRecord('p2', 'Pax Other'), self::personRecord('p3', 'Pia Third'));
        $this->importFrom($source);
        $this->held->hold($source->name(), self::invoice('inv-1', 'p1', $this->day(-3), [['Cubby', 1000]]), self::invoice('inv-2', 'p2', $this->day(-3), [['Cubby', 1000]]), self::invoice('inv-3', 'p3', $this->day(-3), [['Cubby', 1000]]));
        $pid = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
        $other = $this->otherConnection();
        $held = [];
        DB::listen(static function (QueryExecuted $query) use ($other, $pid, &$held): void {
            if (str_starts_with($query->sql, 'insert into "invoices"')) {
                $count = $other->query("select count(*) from pg_locks where locktype = 'advisory' and pid = {$pid}");
                $held[] = $count === false ? -1 : (int) $count->fetchColumn();
            }
        });

        $this->importFrom($source, true);

        $this->assertCount(3, $held, 'Each payer\'s invoice is placed.');
        $this->assertSame([$held[0], $held[0], $held[0]], $held, 'The locks of one payer are let go before the next payer\'s records are placed.');
    }

    public function test_a_payment_split_over_two_invoices_pays_each_what_the_source_allocated_to_it(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::invoice('inv-a', 'p1', $this->day(-5), [['Cubby', 1000]], [ImportFields::PAID_AMOUNT => 400]),
            self::invoice('inv-b', 'p1', $this->day(-5), [['Fee', 1000]], [ImportFields::PAID_AMOUNT => 600]),
            self::payment('pay-split', 'p1', 1000, $this->day(-4), ['inv-a', 'inv-b'], [ImportFields::paysAmountField(0) => 400, ImportFields::paysAmountField(1) => 600]),
        );

        $run = $this->importFrom($source);

        $paid = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-split'))->sole();
        $byInvoice = [];
        foreach (['inv-a', 'inv-b'] as $reference) {
            $line = $this->stored(InvoiceLine::class)->where('invoice_id', $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, $reference))->sole()->id)->sole();
            $byInvoice[$reference] = (int) $this->stored(PaymentAllocation::class)->where('payment_id', $paid->id)->where('invoice_line_id', $line->id)->sum('amount');
        }
        $this->assertSame(['inv-a' => 400, 'inv-b' => 600], ApiTestCase::withoutTags($byInvoice), 'Both are part paid, as at the source.');
        $this->assertContains(['owed total', 1000, 1000], $this->comparison($run));
    }

    public function test_the_sources_totals_count_a_refused_rows_amount_and_say_how_many_rows_they_leave_out(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::invoice('inv-card', 'p1', $this->day(-3), [['Card '.self::CARD_NUMBER, 1200]]),
            self::payment('pay-card', 'p1', 900, $this->day(-2), [], [ImportFields::NOTE => self::CARD_NUMBER]),
            self::payment('pay-none', 'p1', 0, $this->day(-2), [], [ImportFields::AMOUNT => 'n/a']),
        );

        $run = $this->importFrom($source);

        $comparison = $this->comparison($run);
        $this->assertContains(['invoiced total', 1200, 0], $comparison, 'An amount is no card data: the source\'s total is the source\'s.');
        $this->assertContains(['paid total', 900, 0], $comparison);
        $this->assertContains(['payments the totals leave out, no amount being read of them', 1, 0], $comparison);
    }

    public function test_a_payment_the_source_holds_under_a_second_id_is_refused_naming_the_first(): void
    {
        $source = $this->moneySource();
        $this->held->hold(
            $source->name(),
            self::personRecord('p1', 'Pell Payer'),
            self::payment('pay-a', 'p1', 1000, $this->day(-2), [], [ImportFields::PROVIDER_REFERENCE => 'ch_00000000000000000042']),
            self::payment('pay-b', 'p1', 1000, $this->day(-2), [], [ImportFields::PROVIDER_REFERENCE => 'ch_00000000000000000042']),
        );

        $run = $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::payment('pay-c', 'p1', 1000, $this->day(-2), [], [ImportFields::PROVIDER_REFERENCE => 'ch_00000000000000000042']));
        $later = $this->importFrom($source);

        $this->assertSame([2, 1], [$run->madeCount, $run->refusedCount], 'The person and the first payment are made.');
        $this->assertSame('pay-b', $this->unplacedOf($run)[0]->sourceReference);
        $this->assertStringContainsString('another payment brought from the source, pay-a', $this->unplacedOf($run)[0]->reason);
        $this->assertStringContainsString('pay-a', array_values(array_filter($this->unplacedOf($later), static fn (UnplacedEntry $line): bool => $line->sourceReference === 'pay-c'))[0]->reason, 'A later run finds it too.');
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', 'like', MoneyImport::paymentKey($source->id->value, '').'%')->count());
    }

    public function test_a_full_run_of_a_source_that_reads_changes_since_reads_every_payment(): void
    {
        $source = $this->moneySource(['readsChangesSince']);
        $old = new \DateTimeImmutable('-10 days');
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::changedAt(self::payment('pay-1', 'p1', 1000, $this->day(-10), []), $old));
        $this->importFrom($source);
        $this->held->hold($source->name(), self::changedAt(self::payment('pay-old', 'p1', 500, $this->day(-10), []), $old), self::changedAt(self::payment('pay-new', 'p1', 300, $this->day(0), []), new \DateTimeImmutable));

        $second = $this->importFrom($source);

        $this->assertSame(1, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-old'))->count(), 'A full run is never given a moment.');
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-new'))->count());
        $this->assertContains(['payments', 3, 3], $this->comparison($second));
        $this->assertSame([], array_values(array_filter($this->held->requestsOf($source->name()), static fn (array $asked): bool => $asked[0]->changedSince !== null)));
    }

    public function test_an_invoice_the_source_voided_and_gives_without_its_lines_is_voided_here_not_listed_as_lacking_a_line(): void
    {
        $source = $this->moneySource();
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), self::invoice('inv-v', 'p1', $this->day(-5), [['Cubby', 1000]]));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('p1', 'Pell Payer'), new ImportedRecord(ImportType::Invoices, 'inv-v', [ImportFields::PERSON_REFERENCE => 'p1', ImportFields::RAISED_ON => $this->day(-5), ImportFields::VOIDED_ON => $this->day(-1)]), new ImportedRecord(ImportType::Invoices, 'inv-w', [ImportFields::PERSON_REFERENCE => 'p1', ImportFields::RAISED_ON => $this->day(-2), ImportFields::VOIDED_ON => $this->day(-1)]));

        $run = $this->importFrom($source);

        $this->assertSame([], $this->notPlacedOf($run), 'Neither is listed as having no line.');
        $voided = array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'invoices'));
        $this->assertSame([['invoices', 'inv-v', 'The source voided this invoice, so what was still owed of it was voided here.']], array_map(static fn (array $line): array => [$line[0], $line[1], $line[2]], $voided));
        $this->assertContains(['invoices here that the source voided', 0, 0], $this->comparison($run));
        $this->assertContains(['invoices here that the source no longer gives', 0, 0], $this->comparison($run));
    }

    public function test_invoices_and_payments_as_the_account_writes_them_are_brought_through_its_field_map(): void
    {
        $source = $this->moneySource();
        $clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $account = new RecordedAccount;
        $account->hold(RecordedAccount::contact(301, 'Ada', $clock->now()), RecordedAccount::contact(302, 'Bo', $clock->now()));
        $date = (new \DateTimeImmutable($this->day(-6)))->format('Y-m-d\T00:00:00');
        $account->holdInvoice(801, 301, $date, [
            ['Value' => 50.0, 'OrderDetailType' => 'ExtraCost', 'Notes' => 'Membership', 'Taxes' => ['Amount' => 53.75, 'CalculatedTax1' => 3.75, 'CalculatedTax2' => 0, 'NetAmount' => 50.0, 'RoundedAmount' => 53.75, 'Tax1' => ['Name' => 'Sales tax', 'PublicId' => 'T1', 'Rate' => 7.5], 'Tax2' => null]],
            ['Value' => 12.5, 'OrderDetailType' => 'ExtraCost', 'Notes' => 'Cubby', 'Taxes' => null],
        ], 40.0);
        $account->holdInvoice(802, 302, $date, [['Value' => 20.0, 'OrderDetailType' => 'ExtraCost', 'Notes' => 'Workshop', 'Taxes' => null]], 20.0);
        $account->holdPayment(901, 301, $date, 40.0, 'Credit card', 'Visa card ending with *4242', [801 => 40.0]);
        $account->holdPayment(902, 301, $date, 15.0, 'Check', '1001', []);
        $account->holdPayment(903, 302, $date, 20.0, 'Check', '1002', [802 => 20.0]);
        $account->holdPayment(904, 301, $date, 25.0, 'Check', '1003', [], 'DonationPayment');
        $plugin = new WildApricotImportSource(new PluginContext('WildApricot', new PluginSettings(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]), new MemoryPluginStore), new AccountApi($account->http, $clock, new RecordedPause($clock)));
        foreach ([ImportType::People, ImportType::Invoices, ImportType::Payments] as $type) {
            $cursor = null;
            do {
                $page = $plugin->fetch(new ImportRequest($type, $cursor));
                $this->assertInstanceOf(ImportPage::class, $page);
                $this->held->hold($source->name(), ...$page->records);
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        }

        $run = $this->importFrom($source);

        $ada = $this->personOf($source, '301');
        $invoice = $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, '801'))->sole();
        $this->assertSame($ada->id, $invoice->payer_person_id);
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->orderBy('position')->get();
        $this->assertSame([['Membership', 5000], ['Cubby', 1250]], $lines->map(static fn (InvoiceLine $line): array => [$line->words, $line->amount])->all());
        $this->assertSame([375], $this->stored(InvoiceLineTax::class)->whereIn('invoice_line_id', $lines->pluck('id')->all())->pluck('amount')->map(intval(...))->all());
        $byCard = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, '901'))->sole();
        $this->assertSame([4000, LedgerPaymentMethod::Plugin], [$byCard->amount, $byCard->method]);
        $this->assertSame(4000, (int) $this->stored(PaymentAllocation::class)->where('payment_id', $byCard->id)->where('invoice_line_id', $lines->first()?->id)->sum('amount'));
        $this->assertSame('4242', $this->stored(ImportedPaymentDetail::class)->where('payment_id', $byCard->id)->sole()->card_last_digits);
        $this->assertSame(1500, $this->stored(Credit::class)->where('payer_person_id', $ada->id)->sole()->amount, 'Money allocated to nothing is a credit.');
        $this->assertSame([], $this->notPlacedOf($run), 'A donation\'s payment is not brought, and does not wait.');
        $this->assertContains([MoneyImport::DONATIONS, 1, 0], $this->comparison($run));
        $comparison = $this->comparison($run);
        $this->assertContains(['invoices', 2, 2], $comparison);
        $this->assertContains(['invoiced total', 8625, 8625], $comparison);
        $this->assertContains(['owed total', 2625, 2625], $comparison);
        $this->assertContains(['payments', 4, 3], $comparison);
        $this->assertContains(['paid total', 10000, 7500], $comparison, 'The donation is the source\'s and not yet here.');
    }

    /**
     * A record as the source says it changed at a moment.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  \DateTimeImmutable  $changedAt  When.
     */
    private static function changedAt(ImportedRecord $record, \DateTimeImmutable $changedAt): ImportedRecord
    {
        return new ImportedRecord($record->type, $record->externalId, $record->fields, $changedAt);
    }

    /**
     * An import source of the test's own, in use, that reads people, memberships, invoices and payments.
     *
     * @param  list<string>  $more  Abilities it declares besides.
     */
    private function moneySource(array $more = []): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '3',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments', ...$more],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $enabled = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $enabled);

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
            self::invoice('inv-1', 'p1', $this->day(-30), [['Membership term', 5000, InvoiceLineType::MembershipTerm, [$this->day(-30), $this->day(0)], ['Sales tax', 75000, 375]], ['Cubby', 1000]], [ImportFields::INVOICE_TYPE => 'renewal', ImportFields::PAID_AMOUNT => 6375]),
            self::payment('pay-1', 'p1', 6375, $this->day(-29), ['inv-1'], [ImportFields::PROVIDER_REFERENCE => 'ch_00000000000000000001', ImportFields::CARD_LAST_DIGITS => '4242']),
            self::invoice('inv-2', 'p2', $this->day(-3), [['Workshop fee', 2000], ['Discount', -500]], [ImportFields::PAID_AMOUNT => 1000]),
            self::payment('pay-2', 'p2', 1000, $this->day(-2), ['inv-2'], [ImportFields::PAYMENT_METHOD => 'check']),
            self::payment('pay-3', 'p2', 500, $this->day(-1), [], [ImportFields::PAYMENT_METHOD => 'cash']),
        ];
    }

    /**
     * An invoice as a source holds it.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for its payer.
     * @param  string  $raisedOn  The day it was raised.
     * @param  list<array{0: string, 1: int, 2?: InvoiceLineType, 3?: array{0: string, 1: string}, 4?: array{0: string, 1: int, 2: int}}>  $lines  Each line: words, amount, type, term, one tax.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private static function invoice(string $externalId, string $personRef, string $raisedOn, array $lines, array $more = []): ImportedRecord
    {
        $fields = [ImportFields::PERSON_REFERENCE => $personRef, ImportFields::RAISED_ON => $raisedOn];
        foreach ($lines as $index => $line) {
            $fields[ImportFields::lineField($index, ImportFields::LINE_WORDS)] = $line[0];
            $fields[ImportFields::lineField($index, ImportFields::LINE_AMOUNT)] = $line[1];
            if (isset($line[2])) {
                $fields[ImportFields::lineField($index, ImportFields::LINE_TYPE)] = $line[2]->value;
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

        return new ImportedRecord(ImportType::Invoices, $externalId, [...$fields, ...$more]);
    }

    /**
     * A payment as a source holds it, made through a payment company unless the fields say otherwise.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  string  $receivedOn  The day it was received.
     * @param  list<string>  $pays  The source's ids of the invoices it pays.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private static function payment(string $externalId, string $personRef, int $amount, string $receivedOn, array $pays, array $more = []): ImportedRecord
    {
        $fields = [ImportFields::PERSON_REFERENCE => $personRef, ImportFields::AMOUNT => $amount, ImportFields::RECEIVED_ON => $receivedOn, ImportFields::PAYMENT_METHOD => 'plugin'];
        foreach ($pays as $index => $invoice) {
            $fields[ImportFields::paysField($index)] = $invoice;
        }

        return new ImportedRecord(ImportType::Payments, $externalId, [...$fields, ...$more]);
    }

    /**
     * What the one line of an invoice the import brought comes to now.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the invoice.
     */
    private function figuresOf(InstalledPlugin $source, string $externalId): LineFigures
    {
        $invoice = $this->stored(Invoice::class)->where('origin_key', MoneyImport::invoiceKey($source->id->value, $externalId))->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();

        return $this->app->make(LedgerReader::class)->figures([$line->id])[$line->id];
    }

    /**
     * The person here a source's person record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $reference  The source's id for the person.
     */
    private function personOf(InstalledPlugin $source, string $reference): Person
    {
        $link = DB::table('import_links')->where('plugin_id', $source->recordId)->where('type', 'person')->where('source_reference', $reference)->first();
        $this->assertNotNull($link);

        return $this->stored(Person::class)->whereKey($link->person_id)->sole();
    }
}
