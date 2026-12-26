<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Payments\ChargeView;
use App\Support\PublicId;

/**
 * A charge of a person's money, as the API gives it (PAY-16, PAY-21): whose, where it
 * stands and whether it is stuck, how much, what it pays, and, once it is settled, the payment it made
 * or why it failed. A client
 * that ordered one reads it until it is settled. Every field is the payer's money (PRM-15), the payer is
 * named whole, and the admin who ordered it for the payer is the admin class (SEC-10, PAY-19). A purchase's
 * charge names its purchase, and names no payer until the purchase's buyer is on record: such a charge is
 * read only by a caller who may read any charge, and each field is given as that caller sees every person's.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'succeeded', 'stuck' => false, 'description' => 'Sample Workshop membership', 'paymentMethodId' => 'Hn6bT2sW', 'orderedAt' => '2030-05-04T18:30:00Z', 'settledAt' => '2030-05-04T18:30:04Z', 'paymentId' => 'Fy7nG3wR', 'failureReason' => null, 'orderedByPersonId' => null, 'reportedOutcome' => null, 'purchaseId' => null])]
final readonly class PaymentsCharge implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The charge's id.
     * @param  ?Reference  $payer  Whose money; null for a purchase's charge whose buyer is not on record yet.
     * @param  PaymentsChargeState  $state  Where it stands: ordered, sending and pending are still to settle.
     * @param  bool  $stuck  Whether it is stuck: sent or pending at its payment company past the setting's age since it was first sent, so an admin may settle it by hand.
     * @param  Money  $amount  How much.
     * @param  string  $description  What it is for, as the payer's statement may show it.
     * @param  list<PaymentsChargeLine>  $lines  What it pays, in order.
     * @param  ?PublicId  $paymentMethodId  The saved method it is charged to; null for one a payer's entry gave.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     * @param  ?\DateTimeInterface  $settledAt  When it was settled for good; null while it is not.
     * @param  ?PublicId  $paymentId  The payment it made on the ledger; null unless it succeeded.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; null unless it failed.
     * @param  ?PublicId  $orderedByPersonId  The admin who ordered it for the payer; null where the payer or the system did.
     * @param  ?Reference  $orderedByIntegrationKey  The integration key that ordered it for the payer, where a key did; null otherwise.
     * @param  ?PaymentStatus  $reportedOutcome  What a later report of the payment company said that contradicts how it was settled here, until an admin settles it by hand; null where none did.
     * @param  ?PublicId  $purchaseId  The purchase whose checkout's charge it is; null for a charge of no purchase.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[Derived] #[References('person')] public ?Reference $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PaymentsChargeState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public bool $stuck,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public string $description,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public array $lines,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $paymentMethodId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $orderedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $settledAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $paymentId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PaymentFailureReason $failureReason,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $orderedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $orderedByIntegrationKey,
        #[Visibility(VisibilityClass::Admin)] public ?PaymentStatus $reportedOutcome,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $purchaseId,
    ) {}

    /**
     * The answer for a charge as read.
     *
     * @param  ChargeView  $view  The charge with what it pays.
     */
    public static function of(ChargeView $view): self
    {
        $charge = $view->charge;

        return new self(
            $charge->publicId(),
            $view->payer === null ? null : Reference::of($view->payer),
            $charge->state,
            $view->stuck,
            new Money($charge->amount, $charge->currency),
            $charge->description,
            array_map(static fn (array $line): PaymentsChargeLine => new PaymentsChargeLine($line['invoiceId'], $line['lineId'], new Money($line['amount'], $charge->currency)), $view->lines),
            $view->paymentMethodId,
            $charge->ordered_at,
            $charge->settled_at,
            $view->paymentId,
            $charge->failure_reason,
            $view->orderedById,
            $view->orderedByKey,
            $charge->reported_outcome,
            $view->purchaseId,
        );
    }

    /** The person whose money it is; null for a purchase's charge whose buyer is not on record yet. */
    #[\Override]
    public function personId(): ?PublicId
    {
        return $this->payer?->id;
    }
}
