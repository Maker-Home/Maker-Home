<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipPeople;

use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanPeople;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a person off a plan (docs/design.md MEM-2, MEM-17, R166): a client calls it when the payer, or an
 * admin acting for them, presses Remove beside a person on Manage membership. Today is the last day of the
 * person's place, which is kept, so who was on the plan on any day is still answered, and the person is told.
 * No money moves. The payer stays on their own plan. A person not on it is answered as one not on file. The
 * payer is asked no reauthentication; an admin is asked a recent one. The answer is the membership as its read
 * gives it. An integration key given the permission takes a person off as an admin does (API-22).
 */
final readonly class RemoveMembershipPerson
{
    /**
     * @param  PlanPeople  $planPeople  Takes the person off.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     */
    public function __construct(
        private PlanPeople $planPeople,
        private MembershipService $views,
        private ActedByCaller $actors,
    ) {}

    /**
     * Take them off.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @param  Person  $personId  The person the path named.
     * @return Membership|Refusal A refusal with code `notFound` for a person not on the plan, `stillDependedOn`
     *                            for its payer, `inChargeElsewhere`, or `noCredential` for a caller who is
     *                            neither a person on file nor a key.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId, Person $personId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $removed = $this->planPeople->remove($membershipId, $personId, $by);
        if ($removed instanceof Refusal) {
            return $removed;
        }
        $membershipId->refresh();

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
