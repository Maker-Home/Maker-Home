<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipInvitations;

use App\Models\Memberships\MembershipInvitation;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\MembershipInvitations;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Cancel an invitation to take a place on a plan (docs/design.md MEM-2, D271): a client calls it when the
 * payer, or an admin acting for them, presses Remove beside an invited adult on Manage membership. Its link
 * stops working and its place is free again. One answered or canceled already is left as it is, so the same
 * press made twice is one. Nothing is left to show, so the answer has no body. An integration key given the
 * permission cancels one as an admin does (API-22).
 */
final readonly class CancelMembershipInvitation
{
    /**
     * @param  MembershipInvitations  $invitations  Cancels it.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     */
    public function __construct(
        private MembershipInvitations $invitations,
        private ActedByCaller $actors,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipInvitation  $membershipInvitationId  The invitation the path named.
     * @return ?Refusal Nothing, or a refusal with code `inChargeElsewhere`, or `noCredential` for a caller who
     *                  is neither a person on file nor a key.
     */
    public function __invoke(Request $request, MembershipInvitation $membershipInvitationId): ?Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $canceled = $this->invitations->cancel($membershipInvitationId, $by);

        return $canceled instanceof Refusal ? $canceled : null;
    }
}
