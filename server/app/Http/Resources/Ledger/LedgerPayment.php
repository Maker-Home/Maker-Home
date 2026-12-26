<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\PaymentView;
use App\Support\PublicId;
use App\Support\Purchases\PaidPurchase;

/**
 * A payment, as the API gives it (PAY-5, PAY-10, PAY-12, PAY-13): who paid, how, how much,
 * when it was received, and the receipt's facts, each line it paid with its taxes; then each refund of it,
 * what is left of it as credit, and whether it waits for the treasurer's decision. Every field is the
 * payer's money (PRM-15), and the admin who recorded it by hand is the admin class (SEC-10). A payment of a
 * purchase names it, with where it stands and why it was not given, so a payment that could not be applied
 * says what it was for. A payment a plugin took names its charge, the dispute of that charge to a caller who
 * may read disputes, and, by the read alone, each order to refund it that is not settled yet (PAY-11,
 * PAY-16). The payer is named whole, by id and name, so it is given only to a caller who may see both.
 */
#[Example(['id' => 'Bs5kD8tL', 'reference' => 'PAY-BS5KD8', 'payerLegalName' => 'Sample Q. Member', 'method' => 'plugin', 'receivedOn' => '2030-05-04', 'note' => null, 'awaitingDecision' => false, 'broughtByImport' => false, 'recordedByPersonId' => null, 'providerReference' => 'ch_sample_8812', 'chargeId' => 'Wd8fJ5kE'])]
final readonly class LedgerPayment implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The payment's id.
     * @param  string  $reference  The short reference its receipt names it by, cut from its id.
     * @param  Reference  $payer  The person who paid, named whole.
     * @param  string  $payerLegalName  The payer's legal name as it was when the payment was recorded, which the payment keeps unchanged; for a payment recorded before the name was kept, the name as it is now. Given only to a caller who may see the payer's contact details: the payer, and an admin who reads people.
     * @param  LedgerPaymentMethod  $method  How it was made.
     * @param  Money  $amount  How much.
     * @param  string  $receivedOn  The day it was received, in the organization's time zone.
     * @param  ?string  $note  The note an admin wrote; null for none.
     * @param  list<LedgerPaidLine>  $paidLines  Each line it paid, in the order it paid them, less what a void of the line gave back of it as credit: the receipt.
     * @param  list<LedgerRefund>  $refunds  Each refund of it, the oldest first.
     * @param  Money  $refunded  What its refunds gave back.
     * @param  Money  $leftAsCredit  What of it is kept as credit to the payer: what it paid beyond what was owed, and what voids of the lines it paid gave back of it.
     * @param  bool  $awaitingDecision  Whether what is left as credit waits for the treasurer's decision: a payment that could not be applied as it was ordered, until it is refunded or released.
     * @param  bool  $broughtByImport  Whether the import brought it (MIG-22).
     * @param  ?PublicId  $recordedByPersonId  The admin who recorded it by hand; null for one the system recorded, and where an integration key did.
     * @param  ?LedgerPaymentPurchase  $purchase  The purchase whose checkout's charge it records; null for a payment of no purchase.
     * @param  ?string  $providerReference  The payment company's own id for the charge that took it: the charge's own for a payment taken here, the one an admin gave for a payment the import brought; null where none is known. Given by the read alone.
     * @param  ?PublicId  $chargeId  The charge through which a plugin here took it; null for a payment recorded by hand or brought by the import.
     * @param  ?LedgerPaymentDispute  $dispute  The newest dispute of its charge; null for none. Given only to a caller who may read disputes (`money.dispute.view`).
     * @param  ?list<LedgerPaymentRefundOrder>  $openRefundOrders  Each order to refund it that is not settled yet, the oldest first: waiting for its confirmation, or confirmed and neither given back nor failed yet. Given by the read alone.
     * @param  ?Money  $refundable  What may be refunded of it now, tax included: what is left of each line it paid, which a later line that gave back part of a line, as a change of plan's credit, takes off, and of the credit it left awaiting a decision, never more than the payment less what its refunds gave back and its refunds under way hold. The most a refund of it takes. Given by the read alone.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it by hand, where a key did; null where a person or the system did.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public string $reference,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Profile)] public string $payerLegalName,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerPaymentMethod $method,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $receivedOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $note,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $paidLines,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $refunds,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $refunded,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $leftAsCredit,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $awaitingDecision,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $broughtByImport,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $recordedByPersonId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public ?LedgerPaymentPurchase $purchase,
        /** @var string|null The payment company's own id for the charge that took it; null where none is known. Given by the read alone. */
        #[Visibility(VisibilityClass::Admin)] #[ReadAlone] public ?string $providerReference,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $chargeId,
        #[Visibility(VisibilityClass::Money)] #[ShownWith(Permission::MoneyDisputeView)] #[Derived] public ?LedgerPaymentDispute $dispute,
        /** @var list<LedgerPaymentRefundOrder> Each order to refund it that is not settled yet, the oldest first. Given by the read alone. */
        #[Visibility(VisibilityClass::Money)] #[ReadAlone] public ?array $openRefundOrders,
        /** @var Money|null What may be refunded of it now; given by the read alone. */
        #[Visibility(VisibilityClass::Admin)] #[ReadAlone] #[Derived] public ?Money $refundable,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $recordedByIntegrationKey,
    ) {}

    /**
     * The answer for a payment as read.
     *
     * @param  PaymentView  $view  The payment with what it paid.
     * @param  ?PublicId  $recordedBy  The public id of the admin who recorded it by hand.
     * @param  ?PaidPurchase  $purchase  The purchase it paid for; null for none.
     * @param  ?string  $providerReference  The payment company's own id for its charge; null for none, and in a row of a list.
     * @param  ?PublicId  $chargeId  The charge through which a plugin here took it; null for none.
     * @param  ?LedgerPaymentDispute  $dispute  The newest dispute of its charge; null for none.
     * @param  ?list<LedgerPaymentRefundOrder>  $openRefundOrders  Each order to refund it not settled yet; null in a row of a list.
     * @param  ?int  $refundable  What may be refunded of it now, in minor units; null in a row of a list.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it by hand, where a key did.
     */
    public static function of(PaymentView $view, ?PublicId $recordedBy, ?PaidPurchase $purchase, ?string $providerReference, ?PublicId $chargeId, ?LedgerPaymentDispute $dispute, ?array $openRefundOrders, ?int $refundable = null, ?Reference $recordedByIntegrationKey = null): self
    {
        $payment = $view->payment;
        $currency = $payment->currency;

        return new self(
            $payment->publicId(),
            LedgerReferences::of($payment->public_id),
            Reference::of($view->payer),
            $view->payerLegalName,
            $payment->method,
            new Money($payment->amount, $currency),
            $payment->received_on,
            $payment->note,
            array_map(LedgerPaidLine::of(...), $view->paid),
            array_map(static fn (array $refund): LedgerRefund => LedgerRefund::of($refund['refund'], $refund['amount'], $currency, $refund['disputeId'], $view->payer->publicId()), $view->refunds),
            new Money($view->refunded(), $currency),
            new Money($view->leftAsCredit(), $currency),
            $view->awaiting > 0,
            $payment->brought_by_import,
            $recordedBy,
            $purchase === null ? null : LedgerPaymentPurchase::of($purchase),
            $providerReference,
            $chargeId,
            $dispute,
            $openRefundOrders,
            $refundable === null ? null : new Money($refundable, $currency),
            $recordedByIntegrationKey,
        );
    }

    /** The person who paid. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
