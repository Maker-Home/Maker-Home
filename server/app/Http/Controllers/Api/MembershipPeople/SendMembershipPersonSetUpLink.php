<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipPeople;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Requests\MembershipPeople\SendMembershipPersonSetUpLinkRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanPeople;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;

/**
 * Send a person on a plan their link to set up their sign-in again (docs/design.md MEM-2, D273, MEM-20,
 * SEC-14, SEC-16): a client calls it when the payer, or an admin acting for them, presses Send again beside a
 * person who has not signed in yet, giving an address only to a child added to the plan who was never given
 * one; once a link was asked, it goes to the address on record and no address changes, and an adult's address
 * is their own (MEM-21). A person who has signed in already
 * is sent nothing. The answer, and the time it takes, are the
 * same whether or not the address is on file: one another record signs in with is not given, and nothing goes
 * to it. An address given is counted against its own limit as any mail to an address a person typed is. The
 * payer is asked no reauthentication; an admin is asked a recent one. The answer is the membership as its read
 * gives it. An integration key given the permission asks for one as an admin does, and an address of the
 * key's maker is refused as the caller's own (API-22).
 */
final readonly class SendMembershipPersonSetUpLink
{
    /**
     * @param  PlanPeople  $planPeople  Asks for the link.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  TargetLimit  $targets  Counts the address typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     */
    public function __construct(
        private PlanPeople $planPeople,
        private MembershipService $views,
        private ActedByCaller $actors,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Send it.
     *
     * @param  SendMembershipPersonSetUpLinkRequest  $request  The address to send it to, where one is given.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @param  Person  $personId  The person the path named.
     * @return Membership|Refusal A refusal with code `notFound` for a person not on the plan or its payer,
     *                            `invalidArgument`, `membershipEnded`, `inChargeElsewhere` or `overLimit`;
     *                            `noCredential` for a caller who is neither a person on file nor a key.
     */
    public function __invoke(SendMembershipPersonSetUpLinkRequest $request, MembershipRecord $membershipId, Person $personId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $email = $request->email();
        if ($email !== null) {
            $over = $this->targets->countTarget(RateLimitClass::SignedInMember, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $sent = $this->planPeople->sendSetUpLink($membershipId, $personId, $email, $by);
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $membershipId->refresh();

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
