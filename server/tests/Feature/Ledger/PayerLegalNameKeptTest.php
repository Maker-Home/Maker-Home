<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\IdentityChecks\LegalNameAcceptance;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\NewRefund;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\RefundPart;
use App\Support\People\DetailsChange;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * An invoice and a payment keep their payer's legal name as it was when each was written (docs/design.md
 * MEM-13, PAY-5, P7), with the clock stopped. A later change of the legal name, by a correction or by an
 * ID check that locks it, changes neither, and an invoice or payment written afterwards keeps the new
 * name. Every writer of the ledger that returns an invoice or a payment is found by walking the ledger's
 * public methods, and each stores the name: a writer added without a case here fails. A merge moves the
 * row to the person kept and leaves the name. A payment by a household's new payer keeps its own payer's
 * name, while the invoice keeps the name of the payer it was raised for. A caller who is not shown the name is still not shown it.
 */
final class PayerLegalNameKeptTest extends LedgerTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_an_invoice_and_its_payment_keep_the_name_of_their_moment_and_later_ones_take_the_new_name(): void
    {
        $payer = $this->payer('First Legal Name');
        $invoice = $this->ledgerRows->invoice($payer, [900]);
        $payment = $this->ledgerRows->pay($invoice, 400);
        [, $admin] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->assertInstanceOf(IdentityCheck::class, $this->app->make(LegalNameAcceptance::class)->record($payer->refresh(), IdentityDocumentType::Passport, ActedBy::person($this->people->person()), 'Checked Legal Name'));
        $this->assertSame('Checked Legal Name', $payer->refresh()->legal_name, 'The ID check locked a new name.');
        $later = $this->ledgerRows->invoice($payer, [300]);
        $laterPayment = $this->ledgerRows->pay($invoice, 500);
        $this->assertInstanceOf(Person::class, $this->app->make(PersonRecords::class)->correctLegalName($payer->refresh(), 'Corrected Legal Name', 'The ID was misread.', null));

        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('raisedFor.legalName', 'First Legal Name');
        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('payerLegalName', 'First Legal Name');
        $this->callOperation('GET', '/api/v1/invoices/'.$later->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('raisedFor.legalName', 'Checked Legal Name');
        $this->callOperation('GET', '/api/v1/payments/'.$laterPayment->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('payerLegalName', 'Checked Legal Name');
        $listed = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/invoices', headers: $admin)->assertStatus(200)->json('items');
        $this->assertEqualsCanonicalizing(['First Legal Name', 'Checked Legal Name'], array_column(array_column((array) $listed, 'raisedFor'), 'legalName'));
        $newest = $this->ledgerRows->invoice($payer, [200]);
        $this->callOperation('GET', '/api/v1/invoices/'.$newest->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('raisedFor.legalName', 'Corrected Legal Name');
    }

    public function test_every_writer_of_the_ledger_stores_the_payers_legal_name_with_the_row(): void
    {
        $writers = $this->writers();
        $this->assertNotSame([], $writers);
        foreach ($writers as $writer) {
            $payer = $this->payer('Writer '.$writer.' Name');
            $row = $this->write($writer, $payer);
            $this->assertInstanceOf(Person::class, $this->app->make(PersonRecords::class)->correctLegalName($payer->refresh(), 'Changed After '.$writer, null, null));

            $this->assertSame('Writer '.$writer.' Name', $this->storedName($row), "{$writer} stores the name the payer had when it wrote the row.");
        }
    }

    public function test_a_merge_moves_the_rows_to_the_person_kept_and_leaves_the_name_they_keep(): void
    {
        $kept = $this->payer('Kept Legal Name');
        $merged = $this->payer('Merged Legal Name');
        $invoice = $this->ledgerRows->invoice($merged, [700]);
        $payment = $this->ledgerRows->pay($invoice);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertSame([$kept->id, $kept->id], [(int) DB::table('invoices')->where('id', $invoice->id)->value('payer_person_id'), (int) DB::table('payments')->where('id', $payment->id)->value('payer_person_id')]);
        $this->assertSame(['Merged Legal Name', 'Merged Legal Name'], [$this->storedName($invoice), $this->storedName($payment)]);
        [, $admin] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('payer.id', $kept->public_id)->assertJsonPath('raisedFor.id', $kept->public_id)->assertJsonPath('raisedFor.legalName', 'Merged Legal Name');
    }

    public function test_a_payment_by_the_households_new_payer_keeps_its_own_payers_name_and_the_invoice_the_name_it_was_raised_with(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        $formerName = $former->refresh()->legal_name;
        $line = new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $family['membership']->public_id, 'A term', $this->ledgerRows->money(600)));
        $invoice = $this->ledger()->raise(new NewInvoice($former, LedgerInvoiceType::Renewal, [$line], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(Households::class)->changePayer($family['household'], $new)));

        $payment = $this->ledger()->recordPayment(new NewPayment($new, $this->ledgerRows->money(600), LedgerPaymentMethod::Plugin, 'charge.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->linesOf($invoice), pluginId: $this->unknownId()->value));
        $this->assertInstanceOf(Payment::class, $payment);

        $this->assertSame([$formerName, $new->refresh()->legal_name], [$this->storedName($invoice), $this->storedName($payment)]);
        $this->assertNotSame($formerName, $new->legal_name);
    }

    public function test_after_a_households_payer_changes_the_kept_name_is_shown_only_by_the_profile_of_the_person_it_was_raised_for(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        $formerName = $former->refresh()->legal_name;
        $line = new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $family['membership']->public_id, 'A term', $this->ledgerRows->money(600)));
        $invoice = $this->ledger()->raise(new NewInvoice($former, LedgerInvoiceType::Renewal, [$line], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        [, $asFormer] = $this->signedIn(person: $former);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $asFormer)->assertStatus(200)->assertJsonPath('raisedFor.legalName', $formerName);

        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(Households::class)->changePayer($family['household'], $new)));

        // The new payer as an admin who reads every invoice and runs reports, and who may see their own profile alone.
        [, $asNew] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyInvoiceView, Permission::MoneyInvoiceView], person: $new);
        $read = $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $asNew)->assertStatus(200)
            ->assertJsonPath('payer.id', $new->public_id)->assertJsonMissingPath('raisedFor');
        $this->assertStringNotContainsString($formerName, (string) $read->getContent());
        $report = $this->callOperationFromRead('POST', '/api/v1/reports/invoiceList/runs', [], $asNew)->assertStatus(202);
        $this->assertSame('done', $report->json('state'));
        $rows = array_values(array_filter((array) $report->json('result.rows'), static fn (array $row): bool => in_array(LedgerReferences::of($invoice->public_id), array_column((array) $row['cells'], 'value'), true)));
        $this->assertCount(1, $rows, 'The new payer lists the household\'s invoice.');
        $this->assertSame([$new->public_id, null], [$rows[0]['personId'], array_column((array) $rows[0]['cells'], 'value', 'column')['payerLegalName'] ?? null]);
        $this->assertStringNotContainsString($formerName, (string) $report->getContent());
        $aged = $this->callOperationFromRead('POST', '/api/v1/reports/agedReceivables/runs', [], $asNew)->assertStatus(202);
        if ($aged->json('state') === 'waiting') {
            $this->app->call([new RunHeavyReport((string) $aged->json('id'), 100), 'handle']);
            $aged = $this->callOperation('GET', '/api/v1/reportRuns/'.$aged->json('id'), null, $asNew)->assertStatus(200);
        }
        $owed = array_values(array_filter((array) $aged->json('result.rows'), static fn (array $row): bool => ($row['personId'] ?? null) === $new->public_id));
        $this->assertCount(1, $owed);
        $this->assertSame($new->refresh()->legal_name, array_column((array) $owed[0]['cells'], 'value', 'column')['payerLegalName'] ?? null, 'The row of the new payer names the new payer, not the name kept for the former.');

        [, $admin] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('raisedFor.id', $former->public_id)->assertJsonPath('raisedFor.legalName', $formerName);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $asFormer)->assertStatus(200)
            ->assertJsonPath('payer.id', $new->public_id)->assertJsonPath('raisedFor.legalName', $formerName);
    }

    public function test_after_a_households_payer_changes_the_payment_reports_give_the_former_payers_name_only_on_rows_about_them(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        [$formerName, $newName] = [$former->refresh()->legal_name, $new->refresh()->legal_name];
        $own = $this->ledgerRows->invoice($former, [400]);
        $formerPayment = $this->ledgerRows->pay($own);
        $line = new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $family['membership']->public_id, 'A term', $this->ledgerRows->money(600)));
        $household = $this->ledger()->raise(new NewInvoice($former, LedgerInvoiceType::Renewal, [$line], $this->ledgerRows->day(0)));
        $this->assertInstanceOf(Invoice::class, $household);
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(Households::class)->changePayer($family['household'], $new)));
        $newPayment = $this->ledger()->recordPayment(new NewPayment($new, $this->ledgerRows->money(600), LedgerPaymentMethod::Plugin, 'charge.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->linesOf($household), pluginId: $this->unknownId()->value));
        $this->assertInstanceOf(Payment::class, $newPayment);
        foreach ([[$formerPayment, $own], [$newPayment, $household]] as [$payment, $invoice]) {
            $this->assertInstanceOf(Refund::class, $this->ledger()->refund(new NewRefund($payment, 'refund.'.$this->unknownId()->value, 'Part back.', [new RefundPart($this->linesOf($invoice)[0], 100)])));
        }
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MoneyAccountingExportView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        foreach (['paymentList', 'refundsAndDisputes', 'accountingExport'] as $key) {
            $names = [];
            foreach ($this->reportRows($key, $admin) as $row) {
                $person = $row['personId'] ?? null;
                if (in_array($person, [$former->public_id, $new->public_id], true)) {
                    $names[$person][] = array_column((array) $row['cells'], 'value', 'column')['payerLegalName'] ?? null;
                }
            }
            $this->assertNotSame([], $names[$former->public_id] ?? [], "{$key} has rows about the former payer.");
            $this->assertNotSame([], $names[$new->public_id] ?? [], "{$key} has rows about the new payer.");
            $this->assertSame([$formerName], array_values(array_unique($names[$former->public_id])), "{$key}: the former payer's rows give their name.");
            $this->assertSame([$newName], array_values(array_unique($names[$new->public_id])), "{$key}: the new payer's rows give theirs, never the former payer's.");
        }
    }

    public function test_a_household_adult_who_reads_the_payers_money_is_given_neither_name(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonRecords::class)->changeDetails($payer, new DetailsChange(displayName: 'Household Shown')));
        $invoice = $this->ledgerRows->invoice($payer, [500]);
        $payment = $this->ledgerRows->pay($invoice);
        $first = $payer->refresh()->legal_name;
        $this->assertInstanceOf(Person::class, $this->app->make(PersonRecords::class)->correctLegalName($payer, 'Household Later Name', null, null));
        [, $asAdult] = $this->signedIn(person: $adult);

        foreach (['/api/v1/invoices/'.$invoice->public_id, '/api/v1/payments/'.$payment->public_id] as $read) {
            $response = $this->callOperation('GET', $read, headers: $asAdult)->assertStatus(200)->assertJsonMissingPath('payerLegalName')->assertJsonMissingPath('raisedFor');
            $this->assertStringNotContainsString($first, (string) $response->getContent(), $read);
            $this->assertStringNotContainsString('Household Later Name', (string) $response->getContent(), $read);
        }
    }

    /**
     * The rows of a report run for today, worked by its job where it is heavy.
     *
     * @param  string  $key  The report's key.
     * @param  array<string, string>  $headers  The runner's headers.
     * @return list<array<string, mixed>>
     */
    private function reportRows(string $key, array $headers): array
    {
        $today = $this->ledgerRows->day(0);
        $body = in_array($key, ['accountingExport', 'refundsAndDisputes'], true) ? ['from' => $today, 'to' => $today] : [];
        $run = $this->callOperationFromRead('POST', '/api/v1/reports/'.$key.'/runs', $body, $headers)->assertStatus(202);
        if ($run->json('state') === 'waiting') {
            $this->app->call([new RunHeavyReport((string) $run->json('id'), 100), 'handle']);
            $run = $this->callOperation('GET', '/api/v1/reportRuns/'.$run->json('id'), null, $headers)->assertStatus(200);
        }
        $this->assertSame('done', $run->json('state'), $key);

        return array_values((array) $run->json('result.rows'));
    }

    /**
     * The ledger's public methods that answer an invoice or a payment, by name, found by walking the
     * class: each writes one or answers one it wrote.
     *
     * @return list<string>
     */
    private function writers(): array
    {
        $writers = [];
        foreach ((new \ReflectionClass(Ledger::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();
            $names = $type instanceof \ReflectionUnionType ? array_map(static fn (\ReflectionType $one): string => $one instanceof \ReflectionNamedType ? $one->getName() : '', $type->getTypes()) : [$type instanceof \ReflectionNamedType ? $type->getName() : ''];
            if (array_intersect($names, [Invoice::class, Payment::class]) !== []) {
                $writers[] = $method->getName();
            }
        }

        return $writers;
    }

    /**
     * Write through one writer of the ledger for a payer, as its callers do.
     *
     * @param  string  $writer  The writer's name.
     * @param  Person  $payer  The payer.
     * @return Invoice|Payment The row it answered.
     */
    private function write(string $writer, Person $payer): Invoice|Payment
    {
        $ledger = $this->ledger();
        $reference = 'ref.'.$this->unknownId()->value;
        $line = fn (InvoiceLineType $type = InvoiceLineType::Fee): PricedLine => new PricedLine(new DueItem($type, $payer->public_id, 'A line', $this->ledgerRows->money(800)));
        $row = match ($writer) {
            'raise' => $ledger->raise(new NewInvoice($payer, LedgerInvoiceType::ByHand, [$line()], $this->ledgerRows->day(0), reason: 'By hand.')),
            'recordPayment' => $ledger->recordPayment(new NewPayment($payer, $this->ledgerRows->money(800), LedgerPaymentMethod::Plugin, $reference, $this->ledgerRows->day(0), $this->linesOf($this->ledgerRows->invoice($payer, [800])), pluginId: $this->unknownId()->value)),
            'recordAwaitingDecision' => $ledger->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money(800), LedgerPaymentMethod::Plugin, $reference, $this->ledgerRows->day(0), [])),
            'recordOutsidePayment' => $ledger->recordOutsidePayment($this->ledgerRows->invoice($payer, [800]), $this->ledgerRows->money(800), LedgerOutsideMethod::Cash, $this->ledgerRows->day(0), null, ActedBy::system()),
            'voidWhole' => $ledger->voidWhole($this->ledgerRows->invoice($payer, [800]), 'Raised in error.'),
            'bringInvoice', 'bringPayment' => $this->imported($writer, $payer, $line(InvoiceLineType::MembershipTerm), $reference),
            default => $this->fail("The ledger's writer {$writer} has no case here: add one that shows it stores the payer's legal name."),
        };
        if ($row instanceof Refusal) {
            $this->fail("{$writer} was refused: {$row->devMessage}");
        }

        return $row;
    }

    /**
     * An invoice the import brings, or a payment it brings of one, written as an import run.
     *
     * @param  string  $writer  `bringInvoice` or `bringPayment`.
     * @param  Person  $payer  The payer.
     * @param  PricedLine  $line  The invoice's one line.
     * @param  string  $reference  The import's reference.
     */
    private function imported(string $writer, Person $payer, PricedLine $line, string $reference): Invoice|Payment|Refusal
    {
        $this->actors->actAs(self::importActor());
        try {
            $invoice = $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::Renewal, [$line], $this->ledgerRows->day(0), originKey: 'import.invoice.'.$reference));
            if ($writer === 'bringInvoice' || $invoice instanceof Refusal) {
                return $invoice;
            }

            return $this->ledger()->bringPayment(new NewPayment($payer, $this->ledgerRows->money(800), LedgerPaymentMethod::Plugin, 'import.payment.'.$reference, $this->ledgerRows->day(0), $this->linesOf($invoice)));
        } finally {
            $this->actors->actAs(FakeActorContext::person());
        }
    }

    /**
     * The payer's legal name a row keeps, read from the database.
     *
     * @param  Invoice|Payment  $row  The invoice or the payment.
     */
    private function storedName(Invoice|Payment $row): ?string
    {
        $name = DB::table($row->getTable())->where('id', $row->id)->value('payer_legal_name');

        return is_string($name) ? $name : null;
    }

    /**
     * A new payer with a legal name of the test's own.
     *
     * @param  string  $legalName  The legal name.
     */
    private function payer(string $legalName): Person
    {
        $person = $this->app->make(PersonRecords::class)->setLegalName($this->people->person(), $legalName);
        $this->assertInstanceOf(Person::class, $person);

        return $person->refresh();
    }
}
