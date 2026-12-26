<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\PlanChangeState;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Memberships\PlanChangeView;
use App\Support\PublicId;

/**
 * A change of a membership's plan, as the API gives it (MEM-7, PAY-40, PAY-41, PAY-44): the
 * plan it moves from and to, where it stands, and the day it takes effect. A change made at once is pending while
 * its charge is under way, which a client follows by `chargeId` with readCharge, and is applied when the charge
 * succeeds or failed when it does not, in which case the plan has not changed and its invoice is void; one that
 * owes nothing, as a move down made now, is applied at once; where the difference of a move down made now goes
 * back to the payment method that paid the present term, its refund is followed by `refundOrderId`. A move down an admin lets the member finish the
 * paid term with is scheduled for the day after the paid-through day, and an admin can remove it until then
 * (removeMembershipPlanChange). It is part of the record of the person its membership belongs to: the account
 * class, which the payer and an admin who may see it read. The answer of the change itself holds the membership
 * as its read gives it, with its new tag.
 */
#[Example(['id' => 'Bs5kD8tL', 'membershipId' => 'Jx4pS9mC', 'state' => 'applied', 'effectiveOn' => '2030-05-04', 'invoiceId' => 'Zr2gY6nB', 'chargeId' => 'Wd8fJ5kE', 'refundOrderId' => null, 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class MembershipPlanChange implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The change's id.
     * @param  PublicId  $membershipId  The membership whose plan it changes.
     * @param  Reference  $fromPlan  The plan it moves from.
     * @param  Reference  $toPlan  The plan it moves to.
     * @param  PlanChangeState  $state  Where it stands.
     * @param  string  $effectiveOn  The day it takes effect: today for a change made at once, and the day its charge succeeded once it is applied; the day after the paid-through day for one scheduled.
     * @param  ?PublicId  $invoiceId  The invoice of its two lines, the credit for the old plan's days still to come and the charge for the new plan, for a change made at once; null for one scheduled.
     * @param  ?PublicId  $chargeId  The charge ordered for it, to follow with readCharge; null where nothing was charged.
     * @param  ?PublicId  $refundOrderId  The refund of the difference a move down made now ordered and confirmed to the payment method that paid the present term, to follow with readRefundOrder; null where none was ordered.
     * @param  \DateTimeInterface  $createdAt  When it was asked for.
     * @param  PublicId  $belongsTo  The person its membership belongs to now; not a field of the answer.
     * @param  ?Membership  $membership  The membership as readMembership gives it, with its new tag, in the answer of the change; null where the change is given inside the membership.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $membershipId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('plan')] public Reference $fromPlan,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('plan')] public Reference $toPlan,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanChangeState $state,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $effectiveOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $invoiceId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $chargeId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $refundOrderId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        private PublicId $belongsTo,
        /** @var ?Membership The membership as readMembership gives it, with its new tag, in the answer of the change; null where the change is given inside the membership. */
        #[Visibility(VisibilityClass::Account)] #[ReadAlone] public ?Membership $membership = null,
    ) {}

    /**
     * The answer for a change as read.
     *
     * @param  PlanChangeView  $view  The change with what it names.
     */
    public static function of(PlanChangeView $view): self
    {
        return new self(
            $view->change->publicId(),
            $view->membershipId,
            Reference::of($view->from),
            Reference::of($view->to),
            $view->change->state,
            $view->change->effective_on,
            $view->invoiceId,
            $view->chargeId,
            $view->change->refund_order_id === null ? null : $view->change->refundOrder?->publicId(),
            $view->change->created_at,
            $view->belongsTo,
        );
    }

    /**
     * The change with its membership, as the change's own answer gives it.
     *
     * @param  Membership  $membership  The membership as its read gives it now.
     */
    public function withMembership(Membership $membership): self
    {
        return new self($this->id, $this->membershipId, $this->fromPlan, $this->toPlan, $this->state, $this->effectiveOn, $this->invoiceId, $this->chargeId, $this->refundOrderId, $this->createdAt, $this->belongsTo, $membership);
    }

    /**
     * The person its membership belongs to now.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->belongsTo;
    }
}
