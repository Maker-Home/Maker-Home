<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipInclude;
use App\Enums\Memberships\MembershipStatus;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Resources\Reference;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\Memberships\MembershipView;
use App\Support\PublicId;

/**
 * A membership, as the API gives it (MEM-6, MEM-11, MIG-25): one person's holding of a
 * plan over time. Its dates are records; its start and paid-through day are derived from its spans and
 * its status from them, its plan's grace period and its holder's suspensions, when it is
 * asked. A household's membership is the household's, and is answered as its payer's now (MEM-2). Every
 * field is that person's account; whether it is sponsored is too, and why it was sponsored and who
 * did it are the admin class (SEC-10), and so are why an admin ended it early, why its renewal is held (PAY-6) and an admin's extension of its grace (PAY-26); how it renews, by invoice or charged, is money (PAY-13). Its
 * plan is the plan it is on today, as the changes of plan in effect make it (MEM-7).
 */
#[Example(['id' => 'Bs5kD8tL', 'householdId' => null, 'startedOn' => '2030-01-15', 'paidThrough' => '2030-06-14', 'firstTermStartsBy' => null, 'endsOn' => null, 'canceledAt' => null, 'status' => 'good', 'assignedWithoutCharge' => false, 'endReason' => null, 'inChargeElsewhere' => false, 'lastBroughtAt' => null, 'renewalHoldReasons' => [], 'renewsByInvoice' => false, 'freeMonthsLeft' => 0, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class Membership implements PersonRecordResource, ShownForRecord
{
    /**
     * @param  PublicId  $id  The membership's id.
     * @param  Reference  $person  Who it belongs to now: its holder, or for a membership that covers a household the person who pays for the household now (MEM-2).
     * @param  Reference  $plan  Its plan.
     * @param  ?PublicId  $householdId  The household it covers, where it covers one.
     * @param  ?string  $startedOn  The day the membership started. Null while it is pending.
     * @param  ?string  $paidThrough  The last day that is paid for. Null for a membership without charge that has no end, and for one whose first term has not started (MEM-24).
     * @param  ?Reference  $firstTermStartsAfterProgram  The program its holder completes before its first term starts, and the day it is paid through counts from (MEM-24). Null once the first term has started, and for a membership whose plan names none.
     * @param  ?string  $firstTermStartsBy  The day its first term starts at the latest, where the holder has not completed the program by then: the first day of cover plus the limit on the first term's start, as the setting `firstTermStartsWithinDays` stands now (MEM-24). Null once the first term has started, for a membership whose first term does not wait, and where the setting sets no limit.
     * @param  ?string  $endsOn  The last day the membership runs, where it has one: the day an admin or its assignment set, and for one canceled the later of its last paid day and the day it was canceled (MEM-9, MEM-11).
     * @param  ?\DateTimeInterface  $canceledAt  When it was canceled, while the cancellation stands; the payer or an admin takes it back (reactivateMembership) until its last day has passed.
     * @param  MembershipStatus  $status  Where it stands now.
     * @param  bool  $assignedWithoutCharge  True for a sponsored membership, which an admin assigned without charge: it is never invoiced and does not renew. False for one that is paid for, an admin's assignment to be paid among them (MEM-11).
     * @param  ?MembershipAssignment  $assignment  Why an admin or an integration key sponsored it and who did. Null for a membership that is paid for.
     * @param  ?string  $endReason  Why an admin ended it early, as they wrote it. Null where nobody did (MEM-9, MEM-11).
     * @param  ?MembershipGraceExtension  $graceExtension  An admin's extension of its grace in force today, with the reason: grace runs to the later of its day and the plan's own grace. Null where none is in force (PAY-26).
     * @param  bool  $inChargeElsewhere  True while the import source is in charge of this membership's dates and status, which are then read-only here (MIG-25).
     * @param  ?\DateTimeInterface  $lastBroughtAt  When the import source last brought this membership: the end of its last finished run, of the whole source or one that brought its holder or its household's payer up to date. Null while this system bills it, or when no run that is kept has brought it.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why the billing schedule does not renew it by itself now, each reason that holds it; empty where nothing does. A hold for a term refunded or voided lasts until an admin resumes it (clearRenewalHold) or the membership ends.
     * @param  bool  $renewsByInvoice  True where what falls due for it is invoiced and told to its payer, who pays it by hand, and nothing of it is charged to a saved method (setRenewalByInvoice); false where its renewal is charged to the payer's saved method (PAY-13).
     * @param  int  $freeMonthsLeft  How many free months it has left, worked out now: the months given and not taken back, less those its renewals have used. Each covers one renewal, which is then charged nothing (giveFreeMonths, PAY-73).
     * @param  ?MembershipPlanChange  $pendingPlanChange  The change of plan waiting to take effect: pending while its charge is under way, or scheduled for the next billing day, when it can still be removed. Null for none.
     * @param  ?list<MembershipPerson>  $people  Each other person on its plan now, beside its payer, by name: who they are, the age group they were added in and where they stand with their own sign-in. Given by the read alone, to a caller who may add people to the plan and take them off (MEM-2).
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?MembershipRecord  $record  The membership itself, which the permission of those two is asked of; not a field of the answer.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<MembershipInclude>  $includable  Every include this caller may be given for this membership, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<MembershipInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('plan')] public Reference $plan,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $householdId,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $startedOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] #[Derived] public ?string $paidThrough,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] #[References('program')] public ?Reference $firstTermStartsAfterProgram,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] #[Derived] public ?string $firstTermStartsBy,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $endsOn,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $canceledAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public MembershipStatus $status,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public bool $assignedWithoutCharge,
        #[Visibility(VisibilityClass::Admin)] public ?MembershipAssignment $assignment,
        #[Visibility(VisibilityClass::Admin)] public ?string $endReason,
        #[Visibility(VisibilityClass::Admin)] public ?MembershipGraceExtension $graceExtension,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public bool $inChargeElsewhere,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $lastBroughtAt,
        /** @var list<RenewalHoldReason> Why the billing schedule does not renew it by itself now, each reason that holds it; empty where nothing does. A hold for a term refunded or voided lasts until an admin resumes it (clearRenewalHold) or the membership ends. */
        #[Visibility(VisibilityClass::Admin)] #[AtMost(RenewalHoldReason::class)] public array $renewalHoldReasons,
        #[Visibility(VisibilityClass::Money)] public bool $renewsByInvoice,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public int $freeMonthsLeft,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?MembershipPlanChange $pendingPlanChange,
        /** @var list<MembershipPerson> Each other person on its plan now, beside its payer, by name: who they are, the age group they were added in and where they stand with their own sign-in. Given by the read alone, to a caller who may add people to the plan and take them off (MEM-2). */
        #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[ShownWith(Permission::MembersMembershipAddPerson, Permission::MembersMembershipMineAddPerson, Permission::MembersMembershipPersonDelete)] #[AtMost(PlanFields::MOST_PEOPLE_COVERED)] public ?array $people,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $updatedAt,
        private ?MembershipRecord $record = null,
        #[Visibility(VisibilityClass::Money)] public ?Money $givenBack = null,
        #[Visibility(VisibilityClass::Money)] public ?Money $heldAsCredit = null,
        /** @var array<string, object> */
        #[Visibility(VisibilityClass::Account)] #[IncludeDependent(MembershipInclude::class)] public ?array $included = null,
        /** @var list<MembershipInclude> */
        #[Visibility(VisibilityClass::Account)] #[IncludeDependent(MembershipInclude::class)] public ?array $includable = null,
        /** @var list<MembershipInclude> */
        #[Visibility(VisibilityClass::Account)] #[IncludeDependent(MembershipInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The membership with what its read gives beside it for the includes named.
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
     * The includes of a membership among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<MembershipInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof MembershipInclude));
    }

    /**
     * The answer of a cancel while the first term waited (MEM-24): the membership as read, with what went back and
     * what became credit.
     *
     * @param  MembershipView  $view  The membership with what it names and its status.
     * @param  Money  $givenBack  What went back to the methods that paid.
     * @param  Money  $heldAsCredit  What became credit.
     */
    public static function canceledBeforeStart(MembershipView $view, Money $givenBack, Money $heldAsCredit): self
    {
        return clone (self::of($view), ['givenBack' => $givenBack, 'heldAsCredit' => $heldAsCredit]);
    }

    /**
     * The answer for a membership as read.
     *
     * @param  MembershipView  $view  The membership with what it names and its status.
     */
    public static function of(MembershipView $view): self
    {
        $membership = $view->membership;
        $assignment = null;
        if ($membership->isSponsored() && ($view->assignedById !== null || $view->assignedByIntegrationKey !== null)) {
            $assignment = new MembershipAssignment((string) $membership->assignment_reason, $view->assignedById, $view->assignedByIntegrationKey, $view->holder->publicId());
        }

        return new self(
            $membership->publicId(),
            Reference::of($view->holder),
            Reference::of($view->plan),
            $view->householdId,
            $view->details->startedOn(),
            $view->details->paidThrough(),
            $view->waitingFirstTerm === null ? null : $view->firstTermProgram,
            $view->waitingFirstTerm?->startsBy,
            $view->details->lastDay(),
            $membership->canceled_at,
            $view->status,
            $membership->isSponsored(),
            $assignment,
            $membership->end_reason,
            $view->graceExtension === null ? null : MembershipGraceExtension::of($view->graceExtension, $view->holder->publicId()),
            $membership->isInChargeElsewhere(),
            $view->lastBroughtAt,
            $view->renewalHoldReasons,
            $view->renewsByInvoice,
            $view->freeMonthsLeft,
            $view->pendingPlanChange === null ? null : MembershipPlanChange::of($view->pendingPlanChange),
            array_map(MembershipPerson::of(...), $view->people),
            $membership->created_at,
            $membership->updated_at,
            $membership,
        );
    }

    /**
     * The membership, which the permission of the fields shown with one is asked of.
     */
    #[\Override]
    public function shownFor(): ?MembershipRecord
    {
        return $this->record;
    }

    /**
     * Who it belongs to now: its holder, or its household's payer.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
