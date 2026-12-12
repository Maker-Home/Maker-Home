<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Memberships\MembershipInvitationState;
use App\Enums\Memberships\MembershipPersonState;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\Memberships\InvitationView;
use App\Support\Memberships\OwnMembershipEnding;
use App\Support\Memberships\PlanPersonView;

/**
 * Reads the other people on memberships' plans and their invitations (docs/design.md MEM-2, D271, D273), for
 * the membership's read: each person who holds a place in its household now beside its payer, with the band
 * they were added as and where they stand with their own sign-in, worked out each time (P6); and each
 * invitation pending, declined or run out, the latest sent to each address. It reads every membership asked
 * in a fixed number of statements.
 */
final readonly class PlanPeopleReader
{
    /**
     * @param  HouseholdRepository  $households  The places held now.
     * @param  SignInSessionRepository  $sessions  Who of them has signed in.
     * @param  MembershipDays  $days  The moment it is now.
     */
    public function __construct(
        private HouseholdRepository $households,
        private SignInSessionRepository $sessions,
        private MembershipDays $days,
    ) {}

    /**
     * The people and the invitations of each membership, by its row key.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  array<int, Person>  $payers  The person each belongs to now, its payer, by the membership's row key.
     * @param  array<int, Plan>  $plans  The plan each is on today, by the membership's row key.
     * @return array<int, array{people: list<PlanPersonView>, invitations: list<InvitationView>}>
     */
    public function read(array $memberships, array $payers, array $plans): array
    {
        $read = [];
        foreach ($memberships as $membership) {
            $read[$membership->id] = ['people' => [], 'invitations' => []];
        }
        if ($memberships === []) {
            return $read;
        }
        $householdKeys = array_values(array_unique(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $memberships), static fn (?int $key): bool => $key !== null)));
        $places = $this->households->getMembersByHousehold($householdKeys);
        $personKeys = [];
        foreach ($places as $held) {
            foreach ($held as $place) {
                $personKeys[] = $place->person_id;
            }
        }
        $people = $personKeys === [] ? [] : Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        $signedIn = array_flip($this->sessions->listEverSignedIn(array_keys($people)));
        $now = $this->days->now();
        $open = MembershipInvitation::query()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))
            ->whereNull('accepted_at')->whereNull('canceled_at')->orderBy('created_at')->orderBy('id')->get();
        $latest = [];
        foreach ($open as $invitation) {
            $latest[$invitation->membership_id][mb_strtolower($invitation->email)] = $invitation;
        }
        foreach ($memberships as $membership) {
            $payer = $payers[$membership->id];
            $belongsTo = $payer->publicId();
            $views = [];
            foreach ($membership->household_id === null ? [] : $places[$membership->household_id] ?? [] as $place) {
                $person = $people[$place->person_id] ?? null;
                if (! $person instanceof Person || $person->id === $payer->id) {
                    continue;
                }
                $state = match (true) {
                    isset($signedIn[$person->id]) => MembershipPersonState::SignedIn,
                    $place->link_asked_at !== null => MembershipPersonState::LinkSent,
                    default => MembershipPersonState::Added,
                };
                $views[] = new PlanPersonView($person, $place->added_as_age_band, $state, $belongsTo);
            }
            usort($views, static fn (PlanPersonView $a, PlanPersonView $b): int => [$a->person->display_name, $a->person->id] <=> [$b->person->display_name, $b->person->id]);
            $invitations = [];
            foreach ($latest[$membership->id] ?? [] as $invitation) {
                $invitations[] = new InvitationView($invitation, $membership->publicId(), $payer, $plans[$membership->id], $invitation->stateAt($now));
            }
            usort($invitations, static fn (InvitationView $a, InvitationView $b): int => [$a->invitation->created_at, $a->invitation->id] <=> [$b->invitation->created_at, $b->invitation->id]);
            $read[$membership->id] = ['people' => $views, 'invitations' => $invitations];
        }

        return $read;
    }

    /**
     * One invitation with what its answer names.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  Membership  $membership  Its membership.
     * @param  Person  $payer  The person the membership belongs to now.
     * @param  Plan  $plan  The plan it is on today.
     * @param  ?OwnMembershipEnding  $ownMembership  The membership of their own that the person invited ends by
     *                                               accepting, for the invitation's own link; null otherwise.
     */
    public function invitationView(MembershipInvitation $invitation, Membership $membership, Person $payer, Plan $plan, ?OwnMembershipEnding $ownMembership = null): InvitationView
    {
        return new InvitationView($invitation, $membership->publicId(), $payer, $plan, $invitation->stateAt($this->days->now()), $ownMembership);
    }

    /**
     * Whether an invitation still holds its place: it waits for its answer and has not run out.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     */
    public function holdsPlace(MembershipInvitation $invitation): bool
    {
        return $invitation->stateAt($this->days->now()) === MembershipInvitationState::Pending;
    }
}
