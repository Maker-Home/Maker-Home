<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\PersonRecords;
use App\Http\Requests\Memberships\EndMembershipRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * End an assigned membership early (docs/design.md MEM-11): whoever may assign a membership ends one
 * before the end it has, at once or from a later day, with a reason that is for admins only. A wrong
 * assignment is ended and assigned again. The end is announced as `membership.ended`. Who may, and the
 * fresh proof it asks for, are the API layer's, as for an assignment.
 *
 * The operation is for a person only, so the caller always names the admin who ends it.
 */
final readonly class EndMembership
{
    /**
     * @param  Memberships  $memberships  Writes the end.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipService $views,
        private PersonRecords $people,
    ) {}

    /**
     * End it.
     *
     * @param  EndMembershipRequest  $request  The reason and the new last day.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `malformed` naming `endsOn` for a day before
     *                            yesterday, `endOnlyEarlier` for a day after the end it has or for one
     *                            that has ended already, `notAssigned` for a membership no admin
     *                            assigned, or `inChargeElsewhere` while the import source is in charge
     *                            of it. An end at once sent again once it has come is answered with the
     *                            membership as it stands.
     *
     * @throws \LogicException When the caller names no person on file, which a call for a person only
     *                         that passed the fresh proof never does.
     */
    public function __invoke(EndMembershipRequest $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('endMembership is for a person only, and the caller is a person on file.');
        }
        $ended = $this->memberships->end($membershipId, $request->endsOn(), $request->reason(), $by);
        if ($ended instanceof Refusal) {
            return $ended;
        }

        return Membership::of($this->views->views([$ended])[0]);
    }
}
