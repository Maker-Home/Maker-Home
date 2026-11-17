<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\People\PersonRecords;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanPeople;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a person off a plan (docs/design.md MEM-2, MEM-17, R166): a client calls it when the payer, or an
 * admin acting for them, presses Remove beside a person on Manage membership. Today is the last day of the
 * person's place, which is kept, so who was on the plan on any day is still answered, and the person is told.
 * No money moves. The payer stays on their own plan. A person not on it is answered as one not on file. The
 * payer is asked no reauthentication; an admin is asked a recent one. The answer is the membership as its read
 * gives it.
 */
final readonly class RemoveMembershipPerson
{
    /**
     * @param  PlanPeople  $planPeople  Takes the person off.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     * @param  PersonRecords  $people  Who takes them off.
     */
    public function __construct(
        private PlanPeople $planPeople,
        private MembershipService $views,
        private PersonRecords $people,
    ) {}

    /**
     * Take them off.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @param  Person  $personId  The person the path named.
     * @return Membership|Refusal A refusal with code `notFound` for a person not on the plan, `stillDependedOn`
     *                            for its payer, or `inChargeElsewhere`.
     *
     * @throws \LogicException For a caller who is not a person on file, whom the scope already refused.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId, Person $personId): Membership|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('A person is taken off a plan by a person on file.');
        }
        $removed = $this->planPeople->remove($membershipId, $personId, $by);
        if ($removed instanceof Refusal) {
            return $removed;
        }
        $membershipId->refresh();

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
