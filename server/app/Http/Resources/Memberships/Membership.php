<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\Standing;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Format;
use App\Support\Memberships\MembershipView;
use App\Support\PublicId;

/**
 * A membership, as the API gives it (docs/design.md MEM-6, MEM-11, MIG-25): one person's holding of a
 * plan over time. Its dates are records; its start and paid-through day are derived from its spans and
 * its standing from them, its pauses, its plan's grace period and its holder's suspensions, when it is
 * asked. Every field is the holder's account; of its assignment, the reason and who assigned it are the
 * admin class (SEC-10).
 */
final readonly class Membership implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The membership's id.
     * @param  PersonSummary  $person  Its holder.
     * @param  PlanSummary  $plan  Its plan.
     * @param  ?PublicId  $householdId  The household it covers, where it covers one.
     * @param  ?string  $startedOn  The day the membership started. Null while it is pending.
     * @param  ?string  $paidThrough  The last day that is paid for. Null for a membership without charge that has no end.
     * @param  ?string  $endsOn  The day the membership ends, where one is set.
     * @param  ?\DateTimeInterface  $canceledAt  When it was canceled, where it was.
     * @param  Standing  $standing  Where it stands now.
     * @param  ?MembershipAssignment  $assignment  Why it was assigned without charge, where it was.
     * @param  bool  $inChargeElsewhere  True while the import source is in charge of this membership's dates and standing, which are then read-only here (MIG-25).
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PlanSummary $plan,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $householdId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $startedOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $paidThrough,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $endsOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $canceledAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public Standing $standing,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?MembershipAssignment $assignment,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public bool $inChargeElsewhere,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a membership as read.
     *
     * @param  MembershipView  $view  The membership with what it names and its standing.
     */
    public static function of(MembershipView $view): self
    {
        $membership = $view->membership;
        $assignment = null;
        if ($membership->assignment_kind !== null && $view->assignedById !== null) {
            $assignment = new MembershipAssignment($membership->assignment_kind, (string) $membership->assignment_reason, $view->assignedById, $membership->end_reason, $view->holder->publicId());
        }

        return new self(
            $membership->publicId(),
            PersonSummary::of($view->holder),
            PlanSummary::of($view->plan),
            $view->householdId,
            $view->facts->startedOn(),
            $view->facts->paidThrough(),
            $membership->ends_on,
            $membership->canceled_at,
            $view->standing,
            $assignment,
            $membership->isInChargeElsewhere(),
            $membership->created_at,
            $membership->updated_at,
        );
    }

    /**
     * The holder.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
