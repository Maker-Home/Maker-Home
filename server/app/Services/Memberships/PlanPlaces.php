<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * The places on a plan that covers more than one person (docs/design.md MEM-2, MEM-3, D271): how many more
 * people it takes, worked out each time from the plan it is on, a change of plan that waits, the people on it
 * and the invitations that hold a place (P6); and the announcement of a person put on it. The caller holds
 * the membership's row, so a count is never raced.
 */
final readonly class PlanPlaces
{
    /**
     * @param  HouseholdRepository  $households  The people in the household.
     * @param  MembershipPlans  $plans  The plan it is on and the change of plan waiting.
     * @param  MembershipStatusService  $statuses  Whether the membership stands as a member's.
     * @param  MembershipAnnouncements  $announcements  Announces a person put on the plan.
     * @param  MembershipDays  $days  Today, and the moment now.
     */
    public function __construct(
        private HouseholdRepository $households,
        private MembershipPlans $plans,
        private MembershipStatusService $statuses,
        private MembershipAnnouncements $announcements,
        private MembershipDays $days,
    ) {}

    /**
     * How many more people a plan takes now: what the plan it is on covers, or a change of plan that waits
     * where that covers fewer, less the people on it and, for a person added or invited, the invitations that
     * hold a place. An invitation accepted is weighed against the people alone: it held its place, and where
     * a smaller plan since leaves fewer places than invitations, the first accepted takes the place.
     *
     * @param  Membership  $stored  The membership as stored, under its lock.
     * @param  ?Household  $household  Its household; null where it covers none yet, which is its payer alone.
     * @param  bool  $withInvitations  Whether the invitations that hold a place are counted.
     */
    public function left(Membership $stored, ?Household $household, bool $withInvitations): int
    {
        $covered = $this->plans->now($stored)->people_covered;
        $waiting = $this->plans->waiting([$stored], $this->days->today())[$stored->id] ?? null;
        if ($waiting !== null) {
            $to = Plan::query()->whereKey($waiting->to_plan_id)->first();
            $covered = $to === null ? $covered : min($covered, $to->people_covered);
        }
        $people = $household === null ? 1 : count($this->households->getPeople($household));
        if (! $withInvitations) {
            return $covered - $people;
        }
        $holding = MembershipInvitation::query()->where('membership_id', $stored->id)
            ->whereNull('accepted_at')->whereNull('declined_at')->whereNull('canceled_at')
            ->where('expires_at', '>', $this->days->now())->count();

        return $covered - $people - $holding;
    }

    /**
     * The refusal for a plan that takes no more people.
     */
    public function full(): Refusal
    {
        return new Refusal(RefusalCode::HouseholdFull, 'This plan has no place for another person. Take someone off, or change to a plan that covers more people.', 'The people on the plan and the invitations that wait fill it, now or under a change of plan that waits (MEM-2, MEM-3).');
    }

    /**
     * The household a membership covers; null where it covers none yet.
     *
     * @param  Membership  $stored  The membership.
     */
    public function householdOf(Membership $stored): ?Household
    {
        return $stored->household_id === null ? null : Household::query()->whereKey($stored->household_id)->first();
    }

    /**
     * Announce a person put on a plan the way joining announces a new member, while the membership stands as
     * a member's: `membership.started`, naming them, once for their place, with the joining. While its first
     * term waits for a program, the joining alone, and the start when the term starts (MEM-24).
     *
     * @param  Membership  $stored  The membership.
     * @param  Person  $person  The person, who holds their place.
     */
    public function announceJoined(Membership $stored, Person $person): void
    {
        $place = $this->households->findMember($person);
        if ($place === null) {
            return;
        }
        if (! $this->statuses->getMembershipStatusesAt([$stored], $this->days->now())[$stored->id]->isMember()) {
            if ($this->statuses->getDetailsByMembership([$stored])[$stored->id]->firstTermWaitsOn($this->days->today(), false)) {
                $this->announcements->announceJoined($stored, $this->days->today(), $person, 'place:'.$place->public_id);
            }

            return;
        }
        $this->announcements->announceOnce($stored, HookName::MembershipStarted, $this->days->today(), 'place:'.$place->public_id, $person);
    }
}
