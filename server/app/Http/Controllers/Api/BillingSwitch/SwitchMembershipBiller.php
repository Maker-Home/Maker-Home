<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BillingSwitch;

use App\Http\Requests\BillingSwitch\SwitchMembershipBillerRequest;
use App\Http\Resources\BillingSwitch\BillerSwitch;
use App\Models\Memberships\Membership;
use App\Services\BillingSwitch\BillerSwitches;
use App\Services\BillingSwitch\BillerSwitchList;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Switch a membership's biller, or hand it back (docs/design.md MIG-14, MIG-16, MIG-7, PAY-33): the one
 * step that moves who bills a membership between the import source and this system, so it is never billed
 * by both or by neither. To this system, it is switched only when nothing refuses it now: refreshed from
 * the source in the last 15 minutes, no run of the source under way, the renewal there stopped, and a
 * card saved by the payer unless the membership renews by invoice, a subscription at a payment company
 * holds it, or a reason is given. Its billing day is written from the day after the source's last paid
 * day, and its first term here is billed from that day; nothing is charged at the switch. Handed back,
 * it needs a reason, its link to the source, nothing invoiced here unpaid, a refresh in the last 15
 * minutes, no run of the source under way, and the source's last paid day on or after the last day
 * paid here. Setting the biller it has writes nothing. The answer is the membership's row of the list of
 * the move. An integration key given the permission switches as an admin does, and the trail names the
 * key.
 */
final readonly class SwitchMembershipBiller
{
    /**
     * @param  BillerSwitches  $switches  Makes the switch.
     * @param  BillerSwitchList  $list  The answer, and whose rows the caller may see.
     * @param  ActedByCaller  $actors  Who switches: the caller's person, or an integration key.
     */
    public function __construct(
        private BillerSwitches $switches,
        private BillerSwitchList $list,
        private ActedByCaller $actors,
    ) {}

    /**
     * Switch it.
     *
     * @param  SwitchMembershipBillerRequest  $request  Who bills it from today, and why.
     * @param  Membership  $membershipId  The membership the path named.
     * @return BillerSwitch|Refusal A refusal: `permissionMissing` naming the permission that shows the first
     *                              class the caller may not see of its payer's name and money or its
     *                              holder's name; `notFound` for a membership gone meanwhile; `unavailable` while a billing
     *                              run of the payer holds it; `sourceRecordStale`, `runInProgress`,
     *                              `sourceStillRenews`, `noSavedMethod` or `invalidArgument` naming `membership`
     *                              to this system; `invalidArgument` naming `reason` or `membership`,
     *                              `sourceRecordStale` or `runInProgress`, back to the source.
     */
    public function __invoke(SwitchMembershipBillerRequest $request, Membership $membershipId): BillerSwitch|Refusal
    {
        $caller = Caller::of($request);
        if ($this->actors->of($caller) === null) {
            return StandardRefusals::noCredential();
        }
        $hidden = $this->list->hiddenOfMembership($caller, $membershipId);
        if ($hidden !== null) {
            return RecordPermissions::notPermitted($request, $hidden);
        }
        $switched = $this->switches->set($membershipId, $request->billedBy(), $request->reason());
        if ($switched instanceof Refusal) {
            return $switched;
        }

        return $this->list->rows([$switched], $caller)[0] ?? StandardRefusals::notFound();
    }
}
