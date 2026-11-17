<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\PlanChangeState;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Format;
use App\Support\Memberships\PlanChangeView;
use App\Support\PublicId;

/**
 * A change of a membership's plan, as the API gives it (docs/design.md MEM-7, PAY-40, PAY-41, PAY-44): the
 * plan it moves from and to, where it stands, and the day it takes effect. A change to a dearer plan of the
 * same term length is made at once: it is pending while its charge is under way, which a client follows by
 * `chargeId` with readCharge, and is applied when the charge succeeds or failed when it does not, in which case
 * the plan has not changed and its invoice is void. Any other change is scheduled for the next billing day,
 * and can be removed until then (removeMembershipPlanChange). It is part of the record of the person its
 * membership belongs to: the account class, which the payer and an admin who may see it read.
 */
final readonly class MembershipPlanChange implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The change's id.
     * @param  PublicId  $membershipId  The membership whose plan it changes.
     * @param  PlanSummary  $fromPlan  The plan it moves from.
     * @param  PlanSummary  $toPlan  The plan it moves to.
     * @param  PlanChangeState  $state  Where it stands.
     * @param  string  $effectiveOn  The day it takes effect: today for a change made at once, and the day its charge succeeded once it is applied; the next billing day for one scheduled.
     * @param  ?PublicId  $invoiceId  The invoice of its two lines, the credit for the old plan's days still to come and the charge for the new plan over the same days, for a change made at once; null for one on the next billing day.
     * @param  ?PublicId  $chargeId  The charge ordered for it, to follow with readCharge; null where nothing was charged.
     * @param  \DateTimeInterface  $createdAt  When it was asked for.
     * @param  PublicId  $belongsTo  The person its membership belongs to now; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $membershipId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanSummary $fromPlan,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanSummary $toPlan,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanChangeState $state,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $effectiveOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $invoiceId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $chargeId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        private PublicId $belongsTo,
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
            PlanSummary::of($view->from),
            PlanSummary::of($view->to),
            $view->change->state,
            $view->change->effective_on,
            $view->invoiceId,
            $view->chargeId,
            $view->change->created_at,
            $view->belongsTo,
        );
    }

    /**
     * The person its membership belongs to now.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->belongsTo;
    }
}
