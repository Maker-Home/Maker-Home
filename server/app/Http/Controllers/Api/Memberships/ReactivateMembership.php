<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\PersonRecords;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a cancellation back (docs/design.md MEM-9, PAY-28): its payer, or an admin acting for them, keeps a
 * canceled membership until its last day has passed, and it renews again as it did. The payer is asked no
 * reauthentication; an admin is asked a recent one. No hook is announced, and every adult on the plan is
 * told. One not canceled is answered as it stands, so the same press made twice is one. The answer is the
 * membership as its read gives it.
 */
final readonly class ReactivateMembership
{
    /**
     * @param  Memberships  $memberships  Takes the cancellation back.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  PersonRecords  $people  Who keeps it.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipService $views,
        private PersonRecords $people,
    ) {}

    /**
     * Keep it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `inChargeElsewhere` while the import source is in charge
     *                            of it, or `membershipEnded` for one that has ended.
     *
     * @throws \LogicException For a caller who is not a person on file, whom the scope and the reauthentication
     *                         asked of anyone acting by a role already refused.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('A cancellation is taken back by a person on file.');
        }
        $kept = $this->memberships->reactivate($membershipId, $by);

        return $kept instanceof Refusal ? $kept : Membership::of($this->views->views([$kept])[0]);
    }
}
