<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipPeople;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Requests\MembershipPeople\AddMembershipPersonRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanPeople;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Add a person to a plan that covers more than one person (docs/design.md MEM-2, D271, D124, AGE-1, R166,
 * SEC-14, SEC-16): a client calls it when the payer, or an admin acting for them, gives a person's legal name,
 * email address and age group on Manage membership. A child, in an age group that ends by 18, is on
 * the plan at once, with the payer as their guardian; an address given becomes the one they sign in with, and
 * the link to set up their sign-in is sent to it. An adult is sent an invitation to accept, which holds a place
 * on the plan until it runs out; an address invited before is sent its invitation again, with a new time. No
 * money moves. The answer, and the time it takes, are the same whether or not the address is on file, and the
 * address is counted against its own limit as any mail to an address a person typed is. The people on the plan
 * and the invitations that wait fill it, under its plan and a change of plan that waits. The payer is asked no
 * reauthentication; an admin is asked a recent one. The answer is the membership as its read gives it.
 * An integration key given the permission adds a person as an admin does: the invitation, and the place a
 * child is given or an invitation is taken up into, name the key (API-22), and an address of the key's
 * maker is refused as the caller's own. Until the migrations that keep the key have run, a key is refused
 * as unavailable.
 */
final readonly class AddMembershipPerson
{
    /**
     * @param  PlanPeople  $planPeople  Adds the person.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether an invitation and a place keep the key yet.
     * @param  TargetLimit  $targets  Counts the address typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     */
    public function __construct(
        private PlanPeople $planPeople,
        private MembershipService $views,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Add them.
     *
     * @param  AddMembershipPersonRequest  $request  The person's legal name, email and age group.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `ageBandUnknown`, `invalidArgument`, `householdFull`,
     *                            `householdConflict`, `guardianNotAdult`, `membershipEnded`, `inChargeElsewhere`
     *                            or `overLimit`; `noCredential` for a caller who is neither a person on
     *                            file nor a key; `unavailable` for a key while the updates that keep it
     *                            have not run.
     */
    public function __invoke(AddMembershipPersonRequest $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'add people to plans', ['membership_invitations.invited_by_integration_key_id', 'household_members.added_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $email = $request->email();
        if ($email !== null) {
            $over = $this->targets->countTarget(RateLimitClass::SignedInMember, RateLimitTarget::typedAddress($email, $this->fingerprints));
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
