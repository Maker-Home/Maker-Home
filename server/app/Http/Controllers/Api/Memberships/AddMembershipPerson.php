<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\People\PersonRecords;
use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Requests\Memberships\AddMembershipPersonRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanPeople;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Caller;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Add a person to a plan that covers more than one person (docs/design.md MEM-2, D271, D124, AGE-1, R166,
 * SEC-14, SEC-16): a client calls it when the payer, or an admin acting for them, gives a person's first name,
 * last name, email address and age group on Manage membership. A child, in an age group that ends by 18, is on
 * the plan at once, with the payer as their guardian; an address given becomes the one they sign in with, and
 * the link to set up their sign-in is sent to it. An adult is sent an invitation to accept, which holds a place
 * on the plan until it runs out; an address invited before is sent its invitation again, with a new time. No
 * money moves. The answer, and the time it takes, are the same whether or not the address is on file, and the
 * address is counted against its own limit as any mail to an address a person typed is. The people on the plan
 * and the invitations that wait fill it, under its plan and a change of plan that waits. The payer is asked no
 * reauthentication; an admin is asked a recent one. The answer is the membership as its read gives it.
 */
final readonly class AddMembershipPerson
{
    /**
     * @param  PlanPeople  $planPeople  Adds the person.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     * @param  PersonRecords  $people  Who adds them.
     * @param  TargetLimit  $targets  Counts the address typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     */
    public function __construct(
        private PlanPeople $planPeople,
        private MembershipService $views,
        private PersonRecords $people,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Add them.
     *
     * @param  AddMembershipPersonRequest  $request  The person's names, email and age group.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `ageBandUnknown`, `malformed`, `householdFull`,
     *                            `householdConflict`, `guardianNotAdult`, `membershipEnded`, `inChargeElsewhere`
     *                            or `overLimit`.
     *
     * @throws \LogicException For a caller who is not a person on file, whom the scope already refused.
     */
    public function __invoke(AddMembershipPersonRequest $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('A person is added to a plan by a person on file.');
        }
        $email = $request->email();
        if ($email !== null) {
            $over = $this->targets->limitTarget(RateLimitClass::SignedInMember, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $added = $this->planPeople->add($membershipId, $request->ask(), $by);
        if ($added instanceof Refusal) {
            return $added;
        }
        $membershipId->refresh();

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
