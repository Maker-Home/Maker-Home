<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Http\Requests\Memberships\EndMembershipRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * End a membership early (docs/design.md MEM-9, MEM-11, R197): whoever may assign a membership ends
 * one, assigned or paid for and billed here, before the end it has, at once or from a later day, with a
 * reason that is for admins only. A wrong assignment is ended and assigned again. Ending moves no money:
 * a refund is an act of its own. The end is announced as `membership.ended`.
 *
 * An integration key given the permission ends one as an admin does (API-22). The end records nobody but
 * the audit trail's actor.
 */
final readonly class EndMembership
{
    /**
     * @param  MembershipRepository  $memberships  Writes the end.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     */
    public function __construct(
        private MembershipRepository $memberships,
        private MembershipService $views,
        private ActedByCaller $actors,
    ) {}

    /**
     * End it.
     *
     * @param  EndMembershipRequest  $request  The reason and the new last day.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `invalidArgument` naming `endsOn` for a day before
     *                            yesterday, `endOnlyEarlier` for a day after the end it has or for one
     *                            that has ended already, or `inChargeElsewhere` while the import source
     *                            is in charge of it. An end at once sent again once it has come is answered with the
     *                            membership as it stands. `noCredential` for a caller who is neither a
     *                            person on file nor a key.
     */
    public function __invoke(EndMembershipRequest $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $ended = $this->memberships->end($membershipId, $request->endsOn(), $request->reason(), $by);
        if ($ended instanceof Refusal) {
            return $ended;
        }

        return Membership::of($this->views->views([$ended])[0]);
    }
}
