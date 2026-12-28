<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Activity\ActivityType;
use App\Enums\Billing\AccountInclude;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\PaymentInclude;
use App\Enums\SettingGroup;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\CreditVoid;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Ledger\AccountInvoicesInclude;
use App\Services\Ledger\AccountPaymentsInclude;
use App\Services\Ledger\CreditPayoutOrderPathResolver;
use App\Services\Ledger\InvoiceActivitySource;
use App\Services\Ledger\InvoicePathResolver;
use App\Services\Ledger\InvoiceRecordResource;
use App\Services\Ledger\InvoiceSearchSource;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\LedgerReferenceHolder;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Ledger\PayerLegalNameColumns;
use App\Services\Ledger\PayerLegalNames;
use App\Services\Ledger\PayerListVisibility;
use App\Services\Ledger\PayerVisibility;
use App\Services\Ledger\PaymentActivitySource;
use App\Services\Ledger\PaymentPaidLinesInclude;
use App\Services\Ledger\PaymentPathResolver;
use App\Services\Ledger\PaymentRecordResource;
use App\Services\Ledger\PaymentRefundsInclude;
use App\Services\Ledger\PaymentsAwaitingDecision;
use App\Services\Ledger\PaymentSearchSource;
use App\Services\Ledger\PayoutOrders;
use App\Services\Ledger\PayoutReauthenticationWords;
use App\Services\Ledger\ReceiptSentences;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerSettings;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

/**
 * The ledger part (PAY-5, PAY-12, PAY-13, PAY-16, PAY-19, PAY-41, PAY-42, P7): invoices,
 * payments, refunds, credits and payouts of credit, written by {@see Ledger} alone and read through
 * {@see LedgerReader}, every figure derived from the rows when asked.
 *
 * An order to pay credit out waits a set time, a setting. The treasurer's task list holds the payments
 * kept as credit awaiting a decision ({@see PaymentsAwaitingDecision}). The reauthentication's page is
 * given the words of a payout order, its amount and its payer, so the person proving knows what they
 * confirm (SEC-59), to a person who may confirm it and be given its payer alone (SEC-10).
 */
final class LedgerServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PaidLineHandlers::class);
        $this->app->singleton(ReceiptSentences::class);
        $this->app->singleton(LedgerReader::class);
        $this->app->singleton(Ledger::class);
        $this->app->singleton(LedgerNotices::class);
        $this->app->singleton(PayerLegalNameColumns::class);
        $this->app->singleton(AccountInvoicesInclude::class);
        $this->app->singleton(PaymentPaidLinesInclude::class);
        $this->app->singleton(PaymentRefundsInclude::class);
        $this->app->singleton(AccountPaymentsInclude::class);
        $this->app->singleton(CreditPayoutOrderPathResolver::class);
        $this->app->singleton(InvoicePathResolver::class);
        $this->app->singleton(InvoiceSearchSource::class);
        $this->app->singleton(LedgerPeriods::class);
        $this->app->singleton(LedgerReferenceHolder::class);
        $this->app->singleton(PayerLegalNames::class);
        $this->app->singleton(PayerListVisibility::class);
        $this->app->singleton(PayerVisibility::class);
        $this->app->singleton(PaymentPathResolver::class);
        $this->app->singleton(PaymentSearchSource::class);
        $this->app->singleton(PaymentsAwaitingDecision::class);
        $this->app->singleton(PayoutOrders::class);
        $this->app->singleton(PayoutReauthenticationWords::class);
        $this->app->singleton(InvoiceRecordResource::class);
    }

    /**
     * Declare the settings with their floors, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(Credit::class, $recordNames->withReference(Credit::class, static fn (Credit $credit): string => LedgerAmounts::words(new Money($credit->amount, $credit->currency)), ' for ', 'payer_person_id'));
        $recordNames->addNamedBy(CreditPayoutOrder::class, $recordNames->withReference(CreditPayoutOrder::class, static fn (CreditPayoutOrder $order): string => LedgerAmounts::words(new Money($order->amount, $order->currency)), ' to ', 'payer_person_id'));
        $recordNames->addNamedBy(Refund::class, $recordNames->byReference(Refund::class, 'payment_id'));
        $recordNames->addNamedBy(InvoiceAdjustment::class, $recordNames->byWayOf(InvoiceAdjustment::class, 'invoice_line_id', 'invoice_id'));
        $recordNames->addNamedBy(InvoiceLinePriceChange::class, $recordNames->byWayOf(InvoiceLinePriceChange::class, 'invoice_line_id', 'invoice_id'));
        $recordNames->addNamedBy(InvoiceLineTax::class, $recordNames->byWayOf(InvoiceLineTax::class, 'invoice_line_id', 'invoice_id'));
        $recordNames->addThroughParent(CreditPayout::class, CreditRelease::class, CreditVoid::class, PaymentVoid::class, RefundCredit::class, RefundLine::class);
        $this->app->make(RecordIncludes::class)->add(AccountInclude::Invoices, fn (): RecordInclude => $this->app->make(AccountInvoicesInclude::class));
        $this->app->make(RecordIncludes::class)->add(AccountInclude::Payments, fn (): RecordInclude => $this->app->make(AccountPaymentsInclude::class));
        $this->app->make(RecordIncludes::class)->add(PaymentInclude::PaidLines, fn (): RecordInclude => $this->app->make(PaymentPaidLinesInclude::class));
        $this->app->make(RecordIncludes::class)->add(PaymentInclude::Refunds, fn (): RecordInclude => $this->app->make(PaymentRefundsInclude::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Invoices, fn (): SearchSource => $this->app->make(InvoiceSearchSource::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Payments, fn (): SearchSource => $this->app->make(PaymentSearchSource::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('invoiceId', fn (): PathRecordResolver => $this->app->make(InvoicePathResolver::class));
        $paths->register('paymentId', fn (): PathRecordResolver => $this->app->make(PaymentPathResolver::class));
        $paths->registerResource(InvoiceRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(InvoiceRecordResource::class));
        $paths->registerResource(PaymentRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(PaymentRecordResource::class));
        $paths->register('creditPayoutOrderId', fn (): PathRecordResolver => $this->app->make(CreditPayoutOrderPathResolver::class));

        $caller = function (): Caller {
            try {
                return Caller::of($this->app->make(Request::class));
            } catch (\LogicException) {
                return Caller::nobody();
            }
        };
        $this->app->make(ActivitySources::class)->add(ActivityType::Invoice, fn (): ActivitySource => $this->app->make(InvoiceActivitySource::class, ['caller' => $caller]));
        $this->app->make(ActivitySources::class)->add(ActivityType::Payment, fn (): ActivitySource => $this->app->make(PaymentActivitySource::class, ['caller' => $caller]));

        $this->app->make(PersonFieldRecords::class)->add(Invoice::class, Payment::class);
        $this->nameInTheTrail();
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(LedgerReferenceHolder::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::PaymentsWithNoMember, 'Unmatched payments', [TaskListKey::PaymentsWithNoMember->startingRole()], fn (): TaskListReader => $this->app->make(PaymentsAwaitingDecision::class)));

        foreach (LedgerSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::Financials);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (LedgerNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->afterResolving(ReauthenticationWords::class, function (ReauthenticationWords $words): void {
            $words->describe('creditPayoutOrderId', fn (string $orderId, Caller $caller): ?string => $this->app->make(PayoutReauthenticationWords::class)->words($orderId, $caller));
        });
    }

    /**
     * Name the ledger's records in the audit trail (AUD-7): a payment by its amount and the day it
     * was received, an invoice by its payer and the day it is due, and a line and an allocation through the
     * invoice and the payment they belong to.
     */
    private function nameInTheTrail(): void
    {
        $names = $this->app->make(AuditRecordNames::class);
        $names->addNamedBy(Payment::class, static function (array $payments): array {
            /** @var list<Payment> $payments */
            $named = [];
            foreach ($payments as $payment) {
                $named[$payment->public_id] = LedgerAmounts::words(new Money($payment->amount, $payment->currency)).' on '.AuditRecordNames::dayWords($payment->received_on);
            }

            return $named;
        });
        $names->addNamedBy(Invoice::class, static function (array $invoices) use ($names): array {
            /** @var list<Invoice> $invoices */
            $payers = $names->namesByRowKey(Person::class, array_map(static fn (Invoice $invoice): int => $invoice->payer_person_id, $invoices));
            $named = [];
            foreach ($invoices as $invoice) {
                $due = 'due '.AuditRecordNames::dayWords($invoice->due_on);
                $named[$invoice->public_id] = isset($payers[$invoice->payer_person_id]) ? $payers[$invoice->payer_person_id].', '.$due : ucfirst($due);
            }

            return $named;
        });
        $names->addThroughParent(InvoiceLine::class, PaymentAllocation::class);
    }
}
