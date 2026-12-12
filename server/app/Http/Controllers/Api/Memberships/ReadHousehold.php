<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Http\Resources\People\Household;
use App\Models\People\Household as HouseholdRecord;
use App\Services\People\CallingPerson;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read one household (docs/design.md MEM-2, PRM-15, D142, D187): the payer, the people paid for
 * together and the plan the account is on now, derived as it is read. Every person on the household's account reads it, a person under 18 on it among them, and
 * an admin who may see every account; who reaches it is the permission function's alone. The answer is
 * the account of the caller where they are one of its people, and the payer's otherwise.
 */
final readonly class ReadHousehold
{
    /**
     * @param  HouseholdRepository  $households  The household's people.
     * @param  CallingPerson  $callers  The caller's person, where there is one.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  MembershipStatuses  $standings  The plan the account is on now.
     */
    public function __construct(
        private HouseholdRepository $households,
        private CallingPerson $callers,
        private PersonMentions $mentions,
        private MembershipStatuses $standings,
    ) {}

    /**
     * The household.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  HouseholdRecord  $householdId  The household the path named.
     */
    public function __invoke(Request $request, HouseholdRecord $householdId): Household
    {
        $caller = Caller::of($request);
        $payer = $this->households->getPayer($householdId);
        $people = $this->households->getPeople($householdId);
        $callerPerson = $this->callers->find($request);
        $seenThrough = $payer;
        foreach ($people as $person) {
            if ($callerPerson !== null && $person->id === $callerPerson->id) {
                $seenThrough = $person;
            }
        }

        return Household::of($householdId->publicId(), $payer, $this->mentions->givenAmong($people, $caller), $this->standings->getHouseholdPlanNow($householdId), $seenThrough);
    }
}
