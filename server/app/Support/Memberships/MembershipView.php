<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipStatus;
use App\Http\Resources\Reference;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * A membership with everything an answer about it names (docs/design.md MEM-6): its holder, its plan,
 * the public ids of its household and of whoever assigned it, its facts, its status at the moment it
 * was read, when the import source last brought it, why its renewal is held, whether it renews by invoice, the change of plan waiting, the other people on its plan with its invitations, how many free months it has left, and its first term where it waits for a program.
 */
final readonly class MembershipView
{
    /**
     * @param  Membership  $membership  The membership.
     * @param  Person  $holder  Who holds it.
     * @param  Plan  $plan  Its plan today.
     * @param  ?PublicId  $householdId  The household it covers, if any.
     * @param  ?PublicId  $assignedById  The admin who assigned it, if a person assigned it.
     * @param  MembershipDetails  $details  Its spans and end.
     * @param  MembershipStatus  $status  Its status at the moment read.
     * @param  ?\DateTimeImmutable  $lastBroughtAt  When the import source last brought it; null when never, or billed here.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why the billing schedule does not renew it by itself now; empty where nothing holds it.
     * @param  ?PlanChangeView  $pendingPlanChange  The change of plan pending its charge or scheduled for the next billing day; null for none.
     * @param  list<PlanPersonView>  $people  Each other person on its plan now, beside its payer.
     * @param  list<InvitationView>  $invitations  Its invitations pending, declined or run out, the latest of each address.
     * @param  ?Reference  $assignedByIntegrationKey  The integration key that assigned it, if a key assigned it.
     * @param  ?GraceExtensionView  $graceExtension  An admin's extension of its grace in force today; null for none.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice, paid by hand and never charged to a saved method.
     * @param  int  $freeMonthsLeft  How many free months it has left, worked out when read.
     * @param  ?WaitingFirstTerm  $waitingFirstTerm  Its first term, where it waits for the plan's program (MEM-24); null otherwise.
     * @param  ?Reference  $firstTermProgram  The program its waiting first term starts after, where the plan still names one; null otherwise.
     */
    public function __construct(
        public Membership $membership,
        public Person $holder,
        public Plan $plan,
        public ?PublicId $householdId,
        public ?PublicId $assignedById,
        public MembershipDetails $details,
        public MembershipStatus $status,
        public ?\DateTimeImmutable $lastBroughtAt = null,
        public array $renewalHoldReasons = [],
        public ?PlanChangeView $pendingPlanChange = null,
        public array $people = [],
        public array $invitations = [],
        public ?Reference $assignedByIntegrationKey = null,
        public ?GraceExtensionView $graceExtension = null,
        public bool $renewsByInvoice = false,
        public int $freeMonthsLeft = 0,
        public ?WaitingFirstTerm $waitingFirstTerm = null,
        public ?Reference $firstTermProgram = null,
    ) {}
}
