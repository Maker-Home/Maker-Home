<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\People\PersonRecords;
use App\Models\Memberships\MembershipInvitation;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Cancel an invitation to take a place on a plan (docs/design.md MEM-2, D271): a client calls it when the
 * payer, or an admin acting for them, presses Remove beside an invited adult on Manage membership. Its link
 * stops working and its place is free again. One answered or canceled already is left as it is, so the same
 * press made twice is one. Nothing is left to show, so the answer has no body.
 */
final readonly class CancelMembershipInvitation
{
    /**
     * @param  MembershipInvitations  $invitations  Cancels it.
     * @param  PersonRecords  $people  Who cancels it.
     */
    public function __construct(
        private MembershipInvitations $invitations,
        private PersonRecords $people,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipInvitation  $membershipInvitationId  The invitation the path named.
     * @return ?Refusal Nothing, or a refusal with code `inChargeElsewhere`.
     *
     * @throws \LogicException For a caller who is not a person on file, whom the scope already refused.
     */
    public function __invoke(Request $request, MembershipInvitation $membershipInvitationId): ?Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        if ($by === null) {
            throw new \LogicException('An invitation is canceled by a person on file.');
        }
        $canceled = $this->invitations->cancel($membershipInvitationId, $by);

        return $canceled instanceof Refusal ? $canceled : null;
    }
}
