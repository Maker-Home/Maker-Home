<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Ledger\PaymentInclude;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\PaymentView;
use App\Support\PublicId;
use App\Support\Purchases\PaidPurchase;

/**
 * A payment, as the API gives it (PAY-5, PAY-10, PAY-12, PAY-13): who paid, how, how much,
 * when it was received, and the receipt's facts; then what its refunds gave back, what is left of it as credit, and
 * whether it waits for the treasurer's decision. Each line it paid and each refund of it are includes of its read. Every field is the
 * payer's money (PRM-15), and the admin who recorded it by hand is the admin class (SEC-10). A payment of a
 * purchase names it, with where it stands and why it was not given, so a payment that could not be applied
 * says what it was for. A payment a plugin took names its charge, the dispute of that charge to a caller who
 * may read disputes, and, by the read alone, each order to refund it that is not settled yet (PAY-11,
 * PAY-16). A payment an import brought whose record the source deleted is voided, with when and why, and
 * pays nothing (PAY-5, MIG-3). The payer is named whole, by id and name, so it is given only to a caller who may see both.
 */
#[Example(['id' => 'Bs5kD8tL', 'reference' => 'PAY-BS5KD8', 'payerLegalName' => 'Sample Q. Member', 'method' => 'plugin', 'receivedOn' => '2030-05-04', 'note' => null, 'awaitingDecision' => false, 'broughtByImport' => false, 'recordedByPersonId' => null, 'providerReference' => 'ch_sample_8812', 'chargeId' => 'Wd8fJ5kE', 'voidedAt' => null, 'voidReason' => null])]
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
     * @param  Money  $refunded  What its refunds gave back.
     * @param  Money  $leftAsCredit  What of it is kept as credit to the payer: what it paid beyond what was owed, and what voids of the lines it paid gave back of it.
     * @param  bool  $awaitingDecision  Whether what is left as credit waits for the treasurer's decision: a payment that could not be applied as it was ordered, until it is refunded or released.
     * @param  bool  $broughtByImport  Whether the import brought it (MIG-22).
     * @param  ?PublicId  $recordedByPersonId  The admin who recorded it by hand; null for one the system recorded, and where an integration key did.
     * @param  ?LedgerPaymentPurchase  $purchase  The purchase whose checkout's charge it records; null for a payment of no purchase.
     * @param  ?string  $providerReference  The payment company's own id for the charge that took it: the charge's own for a payment taken here, the one an admin gave for a payment the import brought; null where none is known. Given by the read alone.
     * @param  ?PublicId  $chargeId  The charge through which a plugin here took it; null for a payment recorded by hand or brought by the import.
     * @param  ?LedgerPaymentDispute  $dispute  The newest dispute of its charge; null for none. Given only to a caller who may read disputes (`money.dispute.view`).
     * @param  ?Money  $refundable  What may be refunded of it now, tax included: what is left of each line it paid, which a later line that gave back part of a line, as a change of plan's credit, takes off, and of the credit it left awaiting a decision, never more than the payment less what its refunds gave back and its refunds under way hold. The most a refund of it takes. Given by the read alone.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it by hand, where a key did; null where a person or the system did.
     * @param  ?\DateTimeInterface  $voidedAt  When it was voided, after which it pays nothing and leaves no credit; null where it stands.
     * @param  ?string  $voidReason  Why it was voided; null where it stands.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<PaymentInclude>  $includable  Every include this caller may be given for this payment, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<PaymentInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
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
        /** @var Money|null What may be refunded of it now; given by the read alone. */
        #[Visibility(VisibilityClass::Admin)] #[ReadAlone] #[Derived] public ?Money $refundable,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $recordedByIntegrationKey,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $voidedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $voidReason,
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(PaymentInclude::class)] public ?array $included = null,
        /** @var list<PaymentInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(PaymentInclude::class)] public ?array $includable = null,
        /** @var list<PaymentInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(PaymentInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The payment with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a payment among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<PaymentInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof PaymentInclude));
    }

    /**
     * The answer for a payment as read.
     *
     * @param  PaymentView  $view  The payment with what it paid.
     * @param  ?PublicId  $recordedBy  The public id of the admin who recorded it by hand.
     * @param  ?PaidPurchase  $purchase  The purchase it paid for; null for none.
     * @param  ?string  $providerReference  The payment company's own id for its charge; null for none, and in a row of a list.
     * @param  ?PublicId  $chargeId  The charge through which a plugin here took it; null for none.
     * @param  ?LedgerPaymentDispute  $dispute  The newest dispute of its charge; null for none.
     * @param  ?int  $refundable  What may be refunded of it now, in minor units; null in a row of a list.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it by hand, where a key did.
     */
    public static function of(PaymentView $view, ?PublicId $recordedBy, ?PaidPurchase $purchase, ?string $providerReference, ?PublicId $chargeId, ?LedgerPaymentDispute $dispute, ?int $refundable = null, ?Reference $recordedByIntegrationKey = null): self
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
            new Money($view->refunded(), $currency),
            new Money($view->leftAsCredit(), $currency),
            $view->awaiting > 0,
            $payment->brought_by_import,
            $recordedBy,
            $purchase === null ? null : LedgerPaymentPurchase::of($purchase),
            $providerReference,
            $chargeId,
            $dispute,
            $refundable === null ? null : new Money($refundable, $currency),
            $recordedByIntegrationKey,
            $view->void?->created_at,
            $view->void?->reason,
        );
    }

    /** The person who paid. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
