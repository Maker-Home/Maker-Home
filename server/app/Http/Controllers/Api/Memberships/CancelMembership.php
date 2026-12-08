<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Cancel a membership (docs/design.md MEM-9, PAY-28): its payer, or an admin acting for them, cancels it at
 * once, and it runs to the later of its last paid day and today and then ends. A membership whose first term
 * waits for a course starts that term today, so it runs a whole term from today and then ends (MEM-24). Nothing more is charged and
 * no money moves: a refund is an act of its own. The payer is asked no reauthentication, since the act can be
 * taken back until the last day; an admin is asked a recent one. Announced as `membership.canceled`, and
 * every adult on the plan is told. One canceled already is answered as it stands, so the same press made twice
 * is one. The answer is the membership as its read gives it, with its last day as `endsOn`. An
 * integration key given the permission cancels one as an admin does, and the membership names the key as
 * who canceled it (API-22); until the migration that keeps the key has run, a key is refused as
 * unavailable.
 */
final readonly class CancelMembership
{
    /**
     * @param  FirstTermStarts  $memberships  Writes the cancellation, a first term that waits started first.
     * @param  MembershipService  $views  Reads it back for the answer.
     * @param  ActedByCaller  $actors  Who acts: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the membership keeps the key yet.
     */
    public function __construct(
        private FirstTermStarts $memberships,
        private MembershipService $views,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @return Membership|Refusal A refusal with code `inChargeElsewhere` while the import source is in charge
     *                            of it, `membershipEnded` for one that has ended, or `notRenewing` for one an
     *                            admin assigned, which is ended instead; `noCredential` for a caller who is
     *                            neither a person on file nor a key; `unavailable` for a key while the
     *                            update that keeps it has not run.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId): Membership|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'cancel memberships', ['memberships.canceled_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $canceled = $this->memberships->cancel($membershipId, $by);

        return $canceled instanceof Refusal ? $canceled : Membership::of($this->views->views([$canceled])[0]);
    }
}
