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
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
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
 * of them is what the step for records asks of a membership ({@see FieldPresence::classesToGive()}). An
 * integration key given the permission assigns one as an admin does: a sponsored membership names the key
 * as who assigned it (API-22), and until the migration that keeps the key has run, a key's sponsored
 * membership is refused as unavailable. On a family plan the person's household
 * must fit: it is covered only by a plan that covers at least as many people as it holds, and is refused
 * with `stillDependedOn` otherwise. An end before today is refused.
 */
final readonly class AssignMembership
{
    /**
     * @param  Memberships  $memberships  Writes the membership.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  PersonRecords  $people  The person given it.
     * @param  PlanService  $plans  The plan.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the person given it.
     * @param  ActedByCaller  $actors  Who assigns it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a membership keeps the key yet.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipService $views,
        private PersonRecords $people,
        private PlanService $plans,
        private PermissionAnswer $permissions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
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
     *                            its first term cannot be priced; `noCredential` for a caller who is
     *                            neither a person on file nor a key; `unavailable` for a key's sponsored
     *                            membership while the update that keeps the key has not run.
     *
     * @throws \LogicException When a sponsored membership's input holds no reason, which its checks never
     *                         let through.
     */
    public function __invoke(AssignMembershipRequest $request): Membership|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        if ($request->withoutCharge()) {
            $pending = $this->keyColumns->refusal($by, 'assign sponsored memberships', ['memberships.assigned_by_integration_key_id']);
            if ($pending !== null) {
                return $pending;
            }
        }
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
