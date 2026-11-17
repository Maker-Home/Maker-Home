<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Enums\Memberships\PlanChangeState;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;

/**
 * Removes the change of plan a membership has scheduled for its next billing day, where it has one that has
 * not taken effect (docs/design.md MEM-7, MEM-9): canceling and ending a membership remove it, inside their
 * own transaction and with the membership's row held, so the canceled or ended membership is never renewed
 * at a plan it was to move to. A change pending its charge is left to its charge.
 */
final readonly class ScheduledPlanChanges
{
    /**
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(private MembershipDays $days) {}

    /**
     * Remove it, through the audit path.
     *
     * @param  Membership  $stored  The membership, its row held by the caller's transaction.
     */
    public function remove(Membership $stored): void
    {
        $scheduled = MembershipPlanChange::query()->where('membership_id', $stored->id)->where('state', PlanChangeState::Scheduled->value)
            ->where('effective_on', '>', $this->days->today())->orderBy('id')->lockForUpdate()->get();
        foreach ($scheduled as $change) {
            $change->state = PlanChangeState::Removed;
            $change->save();
        }
    }
}
