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
 * Cancel a membership (docs/design.md MEM-9, PAY-28): its payer, or an admin acting for them, cancels it at
 * once, and it runs to the later of its last paid day and today and then ends. Nothing more is charged and
 * no money moves: a refund is an act of its own. The payer is asked no reauthentication, since the act can be
 * taken back until the last day; an admin is asked a recent one. Announced as `membership.canceled`, and
 * every adult on the plan is told. One canceled already is answered as it stands, so the same press made twice
 * is one. The answer is the membership as its read gives it, with its last day as `endsOn`.
 */
final readonly class CancelMembership
{
    /**
     * @param  Memberships  $memberships  Writes the cancellation.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  PersonRecords  $people  Who cancels.
     */
    public function __construct(
        private Memberships $memberships,
        private MembershipService $views,
        private PersonRecords $people,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `inChargeElsewhere` while the import source is in charge
     *                            of it, `membershipEnded` for one that has ended, or `notRenewing` for one an
     *                            admin assigned, which is ended instead.
     *
     * @throws \LogicException For a caller who is not a person on file, whom the scope and the reauthentication
     *                         asked of anyone acting by a role already refused.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('A membership is canceled by a person on file.');
        }
        $canceled = $this->memberships->cancel($membershipId, $by);

        return $canceled instanceof Refusal ? $canceled : Membership::of($this->views->views([$canceled])[0]);
    }
}
