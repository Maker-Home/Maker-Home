<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\Ledger\InvoiceLine;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Ledger\InvoiceView;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\LineView;
use App\Support\PublicId;

/**
 * An invoice, as the API gives it (PAY-5, PAY-13, PAY-19, MEM-2, P6): whose it is, where it came
 * from, why, its lines, what paid it, and what it comes to now, worked out from the ledger's rows when it
 * is read: its total, its tax, what was paid, what is still owed, where it stands and whether it is
 * overdue. Every field is the payer's money (PRM-15): a person under 18 on the account reads none of it,
 * and the admin who raised it by hand is the admin class (SEC-10). The payer is named whole, by id and
 * name, so it is given only to a caller who may see both. Read alone, it also says what of the payer's
 * credit would come off paying it with the saved method now, and what the method would be charged (PAY-32),
 * which payInvoiceWithSavedMethod is sent as `expectedTotal`.
 */
#[Example(['id' => 'Bs5kD8tL', 'reference' => 'INV-BS5KD8', 'reassigned' => false, 'type' => 'renewal', 'state' => 'paid', 'reason' => null, 'raisedAt' => '2030-05-04T06:00:00Z', 'dueOn' => '2030-05-15', 'overdue' => false, 'broughtByImport' => false, 'checkoutUse' => 'recurringCharges', 'raisedByPersonId' => null])]
final readonly class LedgerInvoice implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The invoice's id.
     * @param  string  $reference  The short reference it is named by to people, cut from its id.
     * @param  Reference  $payer  The person it belongs to now, named whole: once nothing is owed on it and money paid it, whoever paid it last, for good; otherwise who owes it now, a household's present payer for its membership.
     * @param  LedgerInvoiceRaisedFor  $raisedFor  The person it was raised for, with the legal name the invoice keeps of them. Given only to a caller who may see that person's contact details: that person, and an admin who reads people. A household's invoice passes to the household's new payer, who may be someone else and is not given it for that.
     * @param  bool  $reassigned  Whether it belongs to someone other than the person it was raised for, as an invoice of a household's membership does once it passed to the household's new payer. It says nothing of who that was.
     * @param  LedgerInvoiceType  $type  Where it came from.
     * @param  LedgerInvoiceState  $state  Where it stands now.
     * @param  ?string  $reason  Why, as an admin wrote it; null for one the system raised.
     * @param  \DateTimeInterface  $raisedAt  When it was raised.
     * @param  string  $dueOn  The day it is due, in the organization's time zone.
     * @param  bool  $overdue  Whether something is owed on it past its due day.
     * @param  list<LedgerInvoiceLine>  $lines  Its lines, in their order.
     * @param  Money  $total  What its lines come to with their taxes, those that give back taken off.
     * @param  Money  $tax  Its taxes, added up.
     * @param  Money  $paid  What was received for it: payments and account credit spent on its lines, less what voids gave back. What its own lines that give back paid of its other lines is not counted, since `total` already takes those lines off.
     * @param  Money  $owed  What is still owed on it.
     * @param  list<LedgerInvoicePayment>  $payments  What each payment paid of it, the oldest first.
     * @param  bool  $broughtByImport  Whether the import brought it (MIG-22).
     * @param  PaymentPluginUse  $checkoutUse  What its payer's own checkout of it is for, the use listPaymentPlugins is asked with: recurringCharges where a line has a term, of a membership, a service or a recurring donation, and singlePayments otherwise. A checkout that saves the method asks recurringCharges, and one for someone else adminCharges, whatever this says.
     * @param  ?PublicId  $raisedByPersonId  The admin who raised it by hand; null for one the system raised, and where an integration key did.
     * @param  ?Reference  $raisedByIntegrationKey  The integration key that raised it by hand, where a key did; null where a person or the system did.
     * @param  ?Money  $creditApplied  What of the payer's credit would come off paying it with the saved method now: the least of the credit they may spend and what the lines that would be charged owe. Read alone; null in a row.
     * @param  ?Money  $amountDue  What the payer's saved method would be charged for it now, the credit taken off, which payInvoiceWithSavedMethod is sent as expectedTotal. Read alone; null in a row.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public string $reference,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Money)] public LedgerInvoiceRaisedFor $raisedFor,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $reassigned,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerInvoiceType $type,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerInvoiceState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $reason,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $raisedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $dueOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public bool $overdue,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $lines,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $total,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $tax,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $paid,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $owed,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $payments,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $broughtByImport,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PaymentPluginUse $checkoutUse,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $raisedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $raisedByIntegrationKey,
        /** @var Money */
        #[Visibility(VisibilityClass::Money)] #[ReadAlone] #[Derived] public ?Money $creditApplied = null,
        /** @var Money */
        #[Visibility(VisibilityClass::Money)] #[ReadAlone] #[Derived] public ?Money $amountDue = null,
    ) {}

    /**
     * The answer for an invoice as read.
     *
     * @param  InvoiceView  $view  The invoice with its lines and what they come to.
     * @param  ?array{credit: int, due: int}  $credit  What of the payer's credit would come off paying it now, and what would be charged, in minor units; null for a row of a list.
     */
    public static function of(InvoiceView $view, ?array $credit = null): self
    {
        $invoice = $view->invoice;
        $currency = $invoice->currency;

        return new self(
            $invoice->publicId(),
            LedgerReferences::of($invoice->public_id),
            Reference::of($view->payer),
            new LedgerInvoiceRaisedFor($view->raisedFor->publicId(), $view->payerLegalName),
            $view->payer->id !== $view->raisedFor->id,
            $invoice->type,
            $view->state(),
            $invoice->reason,
            $invoice->raised_at,
            $invoice->due_on,
            $view->overdue(),
            array_map(static fn (LineView $line): LedgerInvoiceLine => LedgerInvoiceLine::of($line, $invoice->publicId(), $currency), $view->lines),
            new Money($view->total(), $currency),
            new Money($view->tax(), $currency),
            new Money($view->paid(), $currency),
            new Money($view->owed(), $currency),
            array_map(LedgerInvoicePayment::of(...), $view->payments),
            $invoice->brought_by_import,
            PaymentPluginUse::forCheckout(false, false, array_map(static fn (LineView $line): InvoiceLine => $line->line, $view->lines)),
            $view->raisedBy?->publicId(),
            $view->raisedByIntegrationKey,
            $credit === null ? null : new Money($credit['credit'], $currency),
            $credit === null ? null : new Money($credit['due'], $currency),
        );
    }

    /** The person it belongs to now. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
