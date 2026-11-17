<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Memberships\AssignMembershipRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Contract\FieldPresence;
use App\Support\Refusal;

/**
 * Assign a membership (docs/design.md MEM-11, MEM-5, D309), from the admin's form for a person: a
 * sponsored one, without charge, with a recorded reason and an optional end, started today with no
 * invoice; or one to be paid, opened pending with an invoice for its first term from today raised to
 * whoever pays for the person, the payer's credit spent on it and nothing charged. On a plan that needs
 * approval the admin's assignment is the approval. A person whom a membership that is pending, good or in
 * grace already covers is refused with `alreadyMember`. A person who has never signed in is sent the link
 * that sets up their sign-in (API-13). It is refused without an `Idempotency-Key`, since one to be paid
 * raises an invoice: a second press or a retry after an unsure answer is answered with the first
 * membership and assigns no second one (API-4, R64).
 *
 * A person or a plan that does not exist, or a person merged into another, is `unknownReference`. So is
 * a person of whom the caller may not see what a membership needs, exactly as one that does not exist,
 * before anything is written (R129, SEC-10): the answer would hold that person whole, and what it needs
 * of them is what the step for records asks of a membership ({@see FieldPresence::classesToGive()}). The operation is for a
 * person only, so the caller always names the admin who assigns. On a family plan the person's household
 * must fit: it is covered only by a plan that covers at least as many people as it holds, and is refused
 * with `stillDependedOn` otherwise. An end before today is refused.
 */
final readonly class AssignMembership
{
    /**
     * @param  Memberships  $memberships  Writes the membership.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  PersonRecords  $people  The person given it, and the admin.
     * @param  PlanService  $plans  The plan.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the person given it.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipService $views,
        private PersonRecords $people,
        private PlanService $plans,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Assign it.
     *
     * @param  AssignMembershipRequest  $request  The person, the plan, whether it is sponsored, the reason and the end.
     * @return Membership|Refusal A refusal with code `unknownReference` for a person or plan not on file,
     *                            `malformed` naming `endsOn` for an end before today, `alreadyMember`
     *                            where a membership already covers the person, `stillDependedOn` on a
     *                            family plan that covers fewer people than the person's household holds,
     *                            or, for one to be paid, `priceUnavailable` or `currencyRefused` where
     *                            its first term cannot be priced.
     *
     * @throws \LogicException When the caller names no person on file, which a call for a person only
     *                         that passed the reauthentication never does, or a sponsored membership's
     *                         input holds no reason, which its checks never let through.
     */
    public function __invoke(AssignMembershipRequest $request): Membership|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('assignMembership is for a person only, and the caller is a person on file.');
        }
        $caller = Caller::of($request);
        $holder = $this->people->find($request->personId());
        if ($holder !== null && ! $this->shown($holder, $caller)) {
            $holder = null;
        }
        $plan = $this->plans->find($request->planId());
        if ($holder === null || $plan === null) {
            $fields = array_filter(['personId' => $holder === null ? 'No such person.' : null, 'planId' => $plan === null ? 'No such plan.' : null]);

            return new Refusal(RefusalCode::UnknownReference, 'That person or plan was not found.', 'personId or planId names no record; fields says which.', $fields);
        }
        $membership = $request->withoutCharge()
            ? $this->memberships->assign($holder, $plan, $request->reason() ?? throw new \LogicException('A sponsored membership\'s input holds its reason.'), $request->endsOn(), $by)
            : $this->memberships->assignToPay($holder, $plan, $by);
        if ($membership instanceof Refusal) {
            return $membership;
        }

        return Membership::of($this->views->views([$membership])[0]);
    }

    /**
     * Whether the caller may be given a membership of the person: they see every class of the person that
     * a membership's answer needs, as the step for records asks it of `readMembership` and `endMembership`.
     *
     * @param  Person  $holder  The person given it.
     * @param  Caller  $caller  Who is calling.
     */
    private function shown(Person $holder, Caller $caller): bool
    {
        $seen = $this->permissions->visibleClasses($caller, $holder->publicId());

        $values = static fn (array $classes): array => array_map(static fn (VisibilityClass $class): string => $class->value, $classes);

        return array_diff($values(FieldPresence::classesToGive(Membership::class)), $values($seen)) === [];
    }
}
