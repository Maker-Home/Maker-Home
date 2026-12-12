<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a cancellation back (docs/design.md MEM-9, PAY-28): its payer, or an admin acting for them, keeps a
 * canceled membership until its last day has passed, and it renews again as it did. The payer is asked no
 * reauthentication; an admin is asked a recent one. No hook is announced, and every adult on the plan is
 * told. One not canceled is answered as it stands, so the same press made twice is one. The answer is the
 * membership as its read gives it. An integration key given the permission keeps one as an admin does, and
 * who canceled it is cleared (API-22).
 */
final readonly class ReactivateMembership
{
    /**
     * @param  MembershipRepository  $memberships  Takes the cancellation back.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     */
    public function __construct(
        private MembershipRepository $memberships,
        private MembershipService $views,
        private ActedByCaller $actors,
    ) {}

    /**
     * Keep it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `inChargeElsewhere` while the import source is in charge
     *                            of it, `membershipEnded` for one that has ended, or `noCredential` for a
     *                            caller who is neither a person on file nor a key.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $kept = $this->memberships->reactivate($membershipId, $by);

        return $kept instanceof Refusal ? $kept : Membership::of($this->views->views([$kept])[0]);
    }
}
