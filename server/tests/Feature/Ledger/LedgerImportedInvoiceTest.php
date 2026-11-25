<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerLineState;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\People\Person;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * An invoice an import brought (docs/design.md MIG-14, MIG-22, MIG-23): while its source is on it is
 * billed there, so it takes no payment recorded by hand here and has no credit spent on it, as the
 * ledger's one answer to that says; once the source is off it can be paid or waived here,
 * and a line of it paid in full that way runs no handler, since a line an import brought names no record
 * of this system's.
 */
final class LedgerImportedInvoiceTest extends LedgerTestCase
{
    private TestPluginFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folders = new TestPluginFolders;
        $this->app->instance(HeldRecords::class, new HeldRecords);
    }

    public function test_an_imported_invoice_is_billed_at_its_source_while_the_source_is_on(): void
    {
        $source = $this->source();
        $invoice = $this->imported($source, $this->people->person());
        $raisedHere = $this->ledgerRows->invoice(amounts: [5000]);
        $reader = $this->app->make(LedgerReader::class);

        $this->assertTrue($reader->billedAtSource($invoice));
        $this->assertFalse($reader->billedAtSource($raisedHere), 'An invoice raised here is billed here.');
        $this->changeState($source, PluginState::Off);
        $this->assertFalse($reader->billedAtSource($invoice), 'A source that is off bills nothing.');
    }

    public function test_while_its_source_bills_it_an_imported_invoice_takes_no_payment_by_hand_and_no_credit(): void
    {
        $source = $this->source();
        $payer = $this->people->person();
        $invoice = $this->imported($source, $payer);
        $this->assertInstanceOf(Credit::class, $this->ledger()->giveCredit($payer, $this->ledgerRows->money(1000), 'Goodwill.'));
        $payments = fn (): int => $this->stored(Payment::class)->where('payer_person_id', $payer->id)->count();

        $outside = $this->ledger()->recordOutsidePayment($invoice, $this->ledgerRows->money(5000), LedgerOutsideMethod::Cash, $this->ledgerRows->day(0), null, ActedBy::system());
        $spent = $this->ledger()->spendCredit($invoice);

        foreach ([$outside, $spent] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::InChargeElsewhere, $answer->code);
        }
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(0, $payments());
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $this->linesOf($invoice)))->count());
        $this->assertSame([5000, 1000], [$reader->view($invoice)->owed(), $reader->balance($payer)->inCredit->amount]);

        [, $as] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $body = ['method' => 'cash', 'amount' => ['amount' => 5000, 'currency' => self::CURRENCY], 'receivedOn' => $this->ledgerRows->day(0)];
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->assertSame(0, $payments());
    }

    public function test_credit_released_passes_over_an_imported_invoice_its_source_bills(): void
    {
        $source = $this->source();
        $payer = $this->people->person();
        $invoice = $this->imported($source, $payer);
        $payment = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money(1000), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $payment);

        $this->assertInstanceOf(CreditRelease::class, $this->ledger()->releaseCredit($payment, 'The payer may spend it.', ActedBy::person($this->people->person())));

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([5000, 1000], [$reader->view($invoice)->owed(), $reader->spendableTotal($payer)], 'Its source bills it, so the credit stays to spend.');
    }

    public function test_once_its_source_is_off_an_imported_line_paid_in_full_here_runs_no_handler(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::MembershipTerm);
        $source = $this->source();
        $payer = $this->people->person();
        $paid = $this->imported($source, $payer);
        $waived = $this->imported($source, $payer);
        $voided = $this->imported($source, $payer);
        $this->changeState($source, PluginState::Off);
        $reader = $this->app->make(LedgerReader::class);
        $stateOf = static fn (Invoice $invoice): LedgerLineState => $reader->figures([$reader->linesOf($invoice)[0]->id])[$reader->linesOf($invoice)[0]->id]->state();

        $this->assertInstanceOf(Payment::class, $this->ledger()->recordOutsidePayment($paid, $this->ledgerRows->money(5000), LedgerOutsideMethod::Cash, $this->ledgerRows->day(0), null, ActedBy::system()));
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($waived, $this->linesOf($waived)[0], LedgerAdjustmentType::Waive, 5000, 'Forgiven.', ActedBy::system()));
        $this->assertInstanceOf(Payment::class, $this->ledger()->recordOutsidePayment($voided, $this->ledgerRows->money(3000), LedgerOutsideMethod::Cash, $this->ledgerRows->day(0), null, ActedBy::system()));
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($voided, $this->linesOf($voided)[0], LedgerAdjustmentType::Void, 2000, 'Part taken back.', ActedBy::system()));

        $this->assertSame([LedgerLineState::Paid, LedgerLineState::Paid, LedgerLineState::Paid], [$stateOf($paid), $stateOf($waived), $stateOf($voided)]);
        $this->assertSame([], $handler->paid, 'A line an import brought names nothing of this system\'s to carry out.');
    }

    /**
     * An import source placed in a folder of the test's own and switched on.
     */
    private function source(): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed);

        return $this->changeState($installed, PluginState::InUse);
    }

    /**
     * Switch a source on or off, as an admin does.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  PluginState  $state  Its new state.
     */
    private function changeState(InstalledPlugin $source, PluginState $state): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);
        $this->app->forgetInstance(PluginRegistry::class);
        $current = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $source->name()) {
                $current = $plugin;
            }
        }
        $this->assertNotNull($current);
        $changed = DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($current, $state));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);

        return $changed;
    }

    /**
     * An invoice the import brought from a source under the import's own key, one term line of 5000 still
     * owed, keyed as the import keys its lines.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  Person  $payer  Its payer.
     */
    private function imported(InstalledPlugin $source, Person $payer): Invoice
    {
        $key = MoneyImport::invoiceKey($source->id->value, 'inv-'.$this->unknownId()->value);
        $line = new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $key, 'Membership term', $this->ledgerRows->money(5000)));
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import');
        $invoice = $this->actors->actingAs($import, fn (): Invoice|Refusal => $this->ledger()->bringInvoice(new NewInvoice($payer, LedgerInvoiceType::Renewal, [$line], $this->ledgerRows->day(-30), originKey: $key)));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
