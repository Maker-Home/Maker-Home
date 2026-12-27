<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\PaymentReports\RefundOrderInclude;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PaymentReports\RefundOrderView;
use App\Support\PublicId;

/**
 * An order to give money of a payment back, as the API gives it (PAY-10, SEC-59): the
 * payment, the amount, why, and where it stands, from waiting for its
 * confirmation, or lapsed once it waited too long, worked out when it is read, to given back or failed at
 * the payment company, whether it is stuck there, and whether the paid-through day moves back with it.
 * What goes back of each line is an include of its read.
 * Every field is the payer's money (PRM-15), and who ordered and who confirmed it are
 * the admin class (SEC-10). The payer is named whole, by id and name, so it is given only to a caller who
 * may see both.
 */
#[Example(['id' => 'Bs5kD8tL', 'paymentId' => 'Kq7m8sHd', 'reason' => 'Class canceled for lack of an instructor.', 'state' => 'awaitingConfirmation', 'stuck' => false, 'orderedAt' => '2030-05-04T18:30:00Z', 'confirmedAt' => null, 'settledAt' => null, 'givenBackOn' => null, 'failureReason' => null, 'refundId' => null, 'movesPaidThroughBack' => false, 'orderedByPersonId' => null, 'confirmedByPersonId' => null, 'reportedOutcome' => null])]
final readonly class PaymentReportsRefundOrder implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The order's id.
     * @param  Reference  $payer  The person the money goes back to, named whole.
     * @param  PublicId  $paymentId  The payment it gives back of.
     * @param  Money  $amount  What goes back in all, tax included.
     * @param  Money  $creditAmount  What of it is taken of credit, and not of the lines the payment paid: the whole of a refund of a payment that could not be applied, which paid no line, and the whole of the refund a move down made now orders of the credit the change left; nothing otherwise.
     * @param  string  $reason  Why.
     * @param  PaymentReportsRefundState  $state  Where it stands now.
     * @param  bool  $stuck  Whether it is stuck: sent or pending at its payment company past the setting's age since it was first sent, so an admin may settle it by hand.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     * @param  ?\DateTimeInterface  $confirmedAt  When it was confirmed; null while it waits.
     * @param  ?\DateTimeInterface  $settledAt  When it came to stand where it does for good; null while it does not.
     * @param  ?string  $givenBackOn  The day the money went back, in the organization's time zone; null unless it did.
     * @param  ?PaymentFailureReason  $failureReason  Why it failed; null unless it failed.
     * @param  ?PublicId  $refundId  The refund on the ledger; null unless the money went back.
     * @param  bool  $movesPaidThroughBack  Whether the admin answered that the member's paid-through day moves back once the money went back.
     * @param  ?PublicId  $orderedByPersonId  The admin who ordered it; null for a refund the system ordered itself.
     * @param  ?PublicId  $confirmedByPersonId  The admin who confirmed it; null while it waits, and for a refund the system confirmed itself.
     * @param  ?Reference  $orderedByIntegrationKey  The integration key that ordered it, where a key did; null where a person or the system did.
     * @param  ?Reference  $confirmedByIntegrationKey  The integration key that confirmed it, where a key did; null where a person or the system did, and while it waits.
     * @param  ?PaymentStatus  $reportedOutcome  What a later report of the payment company said that contradicts how it was settled here, until an admin settles it by hand; null where none did.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<RefundOrderInclude>  $includable  Every include this caller may be given for this order, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<RefundOrderInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] #[References('person')] public Reference $payer,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $paymentId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $creditAmount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public string $reason,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PaymentReportsRefundState $state,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Derived] public bool $stuck,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $orderedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $confirmedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $settledAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $givenBackOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PaymentFailureReason $failureReason,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $refundId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public bool $movesPaidThroughBack,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $orderedByPersonId,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $confirmedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $orderedByIntegrationKey,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $confirmedByIntegrationKey,
        #[Visibility(VisibilityClass::Admin)] public ?PaymentStatus $reportedOutcome,
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(RefundOrderInclude::class)] public ?array $included = null,
        /** @var list<RefundOrderInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(RefundOrderInclude::class)] public ?array $includable = null,
        /** @var list<RefundOrderInclude> */
        #[Visibility(VisibilityClass::Money)] #[IncludeDependent(RefundOrderInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The order with what its read gives beside it for the includes named.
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
     * The includes of an order among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<RefundOrderInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof RefundOrderInclude));
    }

    /**
     * The answer for an order, as read.
     *
     * @param  RefundOrderView  $view  The order with its people and where it stands.
     */
    public static function of(RefundOrderView $view): self
    {
        $order = $view->order;

        return new self(
            $order->publicId(),
            Reference::of($view->payer),
            $view->paymentId,
            new Money($order->amount, $order->currency),
            new Money($order->credit_amount, $order->currency),
            $order->reason,
            $view->state,
            $view->stuck,
            $order->ordered_at,
            $order->confirmed_at,
            $order->settled_at,
            $order->given_back_on,
            $order->failure_reason,
            $view->refundId,
            $order->moves_paid_through_back,
            $view->orderedBy,
            $view->confirmedBy,
            $view->orderedByKey,
            $view->confirmedByKey,
            $order->reported_outcome,
        );
    }

    /** The person the money goes back to. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payer->id;
    }
}
