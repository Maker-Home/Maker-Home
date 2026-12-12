<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PlanChildren;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipInvitationState;
use App\Jobs\Memberships\SendPlanPeopleNotice;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PeopleAnnouncements;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\PlanPersonAsk;
use App\Support\People\AgeBand;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The other people on a plan that covers more than one person (docs/design.md MEM-2, D124, D271, D273,
 * AGE-1, AGE-8, R166, SEC-16): the payer, or an admin acting for them, adds a child or invites an adult, asks
 * for a child's link to set up their sign-in again, and takes a person off. No money moves for any of it.
 *
 * A child is on the plan at once: a record is made from the legal name given, the payer is their guardian, and the place
 * keeps the band they were added as, which is never their age. An address given becomes their first sign-in
 * address, unconfirmed, and their set-up link is asked for; the payer's own is refused, and one another record
 * signs in with is not given, yet the link is asked for all the same and the worker sends it nowhere, so the
 * answer and the work are the same whatever the address. An adult is invited ({@see MembershipInvitations}).
 * The people on the plan and the invitations that wait fill it, under the plan it is on and under a change of
 * plan that waits, whichever covers fewer. The first person added makes the household, of the payer alone,
 * which the membership then covers.
 *
 * Every change holds the payer and the caller, then the membership's row, so two changes of one plan take
 * turns and a count of its places is never raced. A person put on the plan is announced the way joining
 * announces a new member, `membership.started` naming them, while the membership stands as a member's; a
 * person taken off has today as their last day, is announced as `person.updated` and is told.
 */
final readonly class PlanPeople
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  MembershipService  $memberships  Holds the membership, and lets it cover the household.
     * @param  HouseholdRepository  $households  The household and its places.
     * @param  PersonRepository  $people  Makes a child's record.
     * @param  SignInAddressRepository  $signIns  A child's sign-in address, and the caller's own.
     * @param  GuardianshipRepository  $guardians  Makes the payer a child's guardian.
     * @param  SetUpLinks  $setUpLinks  Asks for a set-up link.
     * @param  PlanChildren  $children  Which band makes a child.
     * @param  PersonAges  $ages  The bands as set now.
     * @param  PeopleAnnouncements  $peopleHooks  Announces a person taken off.
     * @param  PlanPlaces  $places  The places a plan has left, and the announcement of a person put on it.
     * @param  MembershipInvitations  $invitations  Invites an adult.
     * @param  SignInSessionRepository  $sessions  Whether a person has signed in.
     * @param  Dispatcher  $jobs  Pushes the notice of a taking off.
     * @param  MembershipDays  $days  Today, and the moment now.
     * @param  IntegrationKeyService  $integrationKeys  The maker of an integration key that acts, whose own address a key may not give.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipService $memberships,
        private HouseholdRepository $households,
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private GuardianshipRepository $guardians,
        private SetUpLinks $setUpLinks,
        private PlanChildren $children,
        private PersonAges $ages,
        private PeopleAnnouncements $peopleHooks,
        private PlanPlaces $places,
        private MembershipInvitations $invitations,
        private SignInSessionRepository $sessions,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private IntegrationKeyService $integrationKeys,
    ) {}

    /**
     * Add a child to a plan, or invite an adult.
     *
     * @param  Membership  $membership  The membership the path named.
     * @param  PlanPersonAsk  $ask  The legal name, the address and the age band given.
     * @param  ActedBy  $by  Who adds them: the payer, an admin acting for them, or an integration key.
     * @return true|Refusal A refusal with code `ageBandUnknown` for a band that starts no band as set now;
     *                      `invalidArgument` for an adult with no email or an address of the caller's or the payer's
     *                      own, a key's maker's standing for the caller's; `householdFull` where the plan holds no more people; `inChargeElsewhere`,
     *                      `membershipEnded` or `householdConflict` as the membership and the household refuse;
     *                      `guardianNotAdult` for a child where the payer is not 18 or more by a recorded date of birth.
     *
     * @throws RecordGone When the payer or the caller was merged into another person.
     */
    public function add(Membership $membership, PlanPersonAsk $ask, ActedBy $by): true|Refusal
    {
        $bands = array_map(static fn (AgeBand $band): int => $band->from, $this->ages->listBands());
        if (! in_array($ask->ageBand, $bands, true)) {
            $named = implode(', ', $bands);

            return new Refusal(RefusalCode::AgeBandUnknown, "No age group starts at {$ask->ageBand}. The age groups start at {$named}.", "ageBand {$ask->ageBand} starts no age band; the bands start at {$named}.", ['ageBand' => 'Choose one of the age groups.']);
        }
        $child = $this->children->isChildBand($ask->ageBand);
        if (! $child && $ask->email === null) {
            return StandardRefusals::invalidArgument(['email' => 'An adult is invited by their email address.'], 'An adult is invited, and an invitation goes to an email address.');
        }

        return $this->connections->connection()->transaction(function () use ($membership, $ask, $by, $child): true|Refusal {
            $held = $this->memberships->heldForPeople($membership, $by->person, true);
            if ($held instanceof Refusal) {
                return $held;
            }
            [$stored, $payer] = $held;
            if ($ask->email !== null && $this->isOwnAddress($ask->email, $payer, ...$this->owners($by))) {
                return StandardRefusals::invalidArgument(['email' => 'Give the person\'s own email address, not yours.'], 'Each person signs in with an address of their own (D124).');
            }
            $household = $this->householdFor($stored, $payer);
            if ($household instanceof Refusal) {
                return $household;
            }
            $invitedBefore = $child || $ask->email === null ? null : $this->invitations->openFor($stored, $ask->email);
            // An invitation sent again holds the place it held, and one run out holds a place again.
            $holdsPlace = $invitedBefore?->stateAt($this->days->now()) === MembershipInvitationState::Pending;
            if (! $holdsPlace && $this->places->left($stored, $household, true) < 1) {
                return $this->places->full();
            }
            if (! $child && $ask->email !== null) {
                $this->invitations->invite($stored, $ask, $by, $invitedBefore);

                return true;
            }

            return $this->addChild($stored, $household, $payer, $ask, $by);
        });
    }

    /**
     * Take a person off a plan: today is the last day of their place, and they are told.
     *
     * @param  Membership  $membership  The membership the path named.
     * @param  Person  $person  The person the path named.
     * @param  ActedBy  $by  Who takes them off: a person, or an integration key; recorded nowhere but the audit trail.
     * @return true|Refusal A refusal with code `notFound` for a person not on the plan, exactly as one not on
     *                      file; `stillDependedOn` for the payer; or `inChargeElsewhere`.
     *
     * @throws RecordGone When the payer, the caller or the person was merged into another.
     */
    public function remove(Membership $membership, Person $person, ActedBy $by): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $person, $by): true|Refusal {
            $held = $this->memberships->heldForPeople($membership, $by->person, false);
            if ($held instanceof Refusal) {
                return $held;
            }
            [$stored, $payer] = $held;
            $household = $this->places->householdOf($stored);
            if ($household === null || ! $this->isOn($household, $person)) {
                return StandardRefusals::notFound();
            }
            if ($person->id === $payer->id) {
                return new Refusal(RefusalCode::StillDependedOn, 'The person who pays stays on the plan. To end it, cancel the membership.', 'The payer is not taken off their own plan (MEM-2).');
            }
            $removed = $this->households->remove($household, $person);
            if ($removed instanceof Refusal) {
                return $removed;
            }
            $this->peopleHooks->updated($person, ['householdId']);
            $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::REMOVED, $stored->public_id, $person->public_id.'.'.$this->days->today()));

            return true;
        });
    }

    /**
     * Ask for a person's link to set up their sign-in again, giving an address to a child added to the plan who
     * was never given one; once a link was asked for, it goes to the address on record, and no address changes.
     * A person who has signed in already is sent nothing, and the membership is answered as it stands.
     *
     * @param  Membership  $membership  The membership the path named.
     * @param  Person  $person  The person the path named.
     * @param  ?string  $email  The address to give; null to send to the one they have.
     * @param  ActedBy  $by  Who asks: a person, or an integration key; recorded nowhere but the audit trail.
     * @return true|Refusal A refusal with code `notFound` for a person not on the plan or its payer;
     *                      `invalidArgument` for an address given to a person not added as a child, or once a link
     *                      was asked for them, for an address of the caller's (a key's maker's) or the payer's own, for an address given where theirs is confirmed,
     *                      or for none where none was ever given; `inChargeElsewhere` or `membershipEnded`.
     *
     * @throws RecordGone When the payer, the caller or the person was merged into another.
     */
    public function sendSetUpLink(Membership $membership, Person $person, ?string $email, ActedBy $by): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $person, $email, $by): true|Refusal {
            $held = $this->memberships->heldForPeople($membership, $by->person, true);
            if ($held instanceof Refusal) {
                return $held;
            }
            [$stored, $payer] = $held;
            $household = $this->places->householdOf($stored);
            $place = $this->households->findMember($person);
            if ($household === null || $person->id === $payer->id || $place?->household_id !== $household->id) {
                return StandardRefusals::notFound();
            }
            // An adult's sign-in address is theirs, or an admin's to change after seeing their ID (MEM-21).
            if ($email !== null && ($place->added_as_age_band === null || ! $this->children->isChildBand($place->added_as_age_band))) {
                return StandardRefusals::invalidArgument(['email' => 'Only a child added to the plan is given an email address here. An adult sets their own.'], 'The payer gives a sign-in address only to a person added as a child (MEM-2, MEM-21, PRM-15).');
            }
            // An address is given once, so no second address replaces the first and no mailbox is told of a
            // change that would show whether another record signs in with one of them (SEC-16). A wrong one is
            // corrected by taking the child off and adding them again, or by an admin (MEM-21).
            if ($email !== null && $place->link_asked_at !== null) {
                return StandardRefusals::invalidArgument(['email' => 'An email address was given already. To use another, remove this person and add them again.'], 'An address is given once; after a link was asked, Send again sends to the address on record (MEM-2, SEC-16).');
            }
            if ($this->sessions->listEverSignedIn([$person->id]) !== []) {
                return true;
            }
            $address = $this->signIns->findForPerson($person);
            if ($email !== null) {
                if ($this->isOwnAddress($email, $payer, ...$this->owners($by))) {
                    return StandardRefusals::invalidArgument(['email' => 'Give the person\'s own email address, not yours.'], 'Each person signs in with an address of their own (D124).');
                }
                if ($address?->confirmed_at !== null) {
                    return StandardRefusals::invalidArgument(['email' => 'Their email address is confirmed, so only they change it.'], 'A confirmed sign-in address is the person\'s own to change (MEM-20).');
                }
                // An address another record signs in with is not given, and the answer is the same (SEC-16).
                $this->signIns->setUnconfirmedAddress($person, $email);
            } elseif ($address === null && $place->link_asked_at === null) {
                // Once a link was asked for, one is asked again whatever became of the address given, so the
                // answer never tells whether another record signs in with it (SEC-16).
                return StandardRefusals::invalidArgument(['email' => 'Give an email address to send the link to.'], 'The person has no sign-in address, so the link is sent to one given.');
            }
            $this->households->noteLinkAsked($household, $person);
            $this->setUpLinks->send($person);

            return true;
        });
    }

    /**
     * Make the child's record and give them their place, with the payer as guardian.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  Household  $household  Its household.
     * @param  Person  $payer  The payer.
     * @param  PlanPersonAsk  $ask  What was given.
     * @param  ActedBy  $by  Who adds them: a person, or an integration key.
     */
    private function addChild(Membership $stored, Household $household, Person $payer, PlanPersonAsk $ask, ActedBy $by): true|Refusal
    {
        $child = $this->people->create(new NewPerson($ask->legalName));
        $guardian = $this->guardians->addPlanChild($payer, $child);
        if ($guardian instanceof Refusal) {
            return $guardian;
        }
        $placed = $this->households->addToPlan($household, $child, $ask->ageBand, $by);
        if ($placed instanceof Refusal) {
            return $placed;
        }
        if ($ask->email !== null) {
            // An address another record signs in with is not given, and the link is asked for all the same,
            // so the answer and the work are alike whatever the address (SEC-16).
            $this->signIns->setFirstAddress($child, $ask->email);
            $this->households->noteLinkAsked($household, $child);
            $this->setUpLinks->send($child);
        }
        $this->places->announceJoined($stored, $child);

        return true;
    }

    /**
     * The household a membership covers, made of its payer alone for its first other person.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  Person  $payer  The payer.
     */
    private function householdFor(Membership $stored, Person $payer): Household|Refusal
    {
        $household = $this->places->householdOf($stored);
        if ($household !== null) {
            return $household;
        }
        $made = $this->households->findForPerson($payer) ?? $this->households->create($payer);
        if ($made instanceof Refusal) {
            return $made;
        }
        if ($made->payer_person_id !== $payer->id) {
            return new Refusal(RefusalCode::HouseholdConflict, 'The person who pays is on another person\'s plan, so nobody is added to this one.', 'The payer holds a place in a household another person pays for.');
        }
        $this->memberships->coverHousehold($stored, $made);

        return $made;
    }

    /**
     * Whether a person holds a place in a household now.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     */
    private function isOn(Household $household, Person $person): bool
    {
        return $this->households->findMember($person)?->household_id === $household->id;
    }

    /**
     * The person whose own address the one who acts may not give as another's: the person who acts, or the
     * maker of an integration key, which acts within its maker's authority; nobody where a key's maker is not
     * on file.
     *
     * @param  ActedBy  $by  Who acts.
     * @return list<Person>
     */
    private function owners(ActedBy $by): array
    {
        if ($by->person !== null) {
            return [$by->person];
        }
        if ($by->key === null) {
            return [];
        }
        $maker = $this->integrationKeys->makersOf([$by->key])[$by->key->id] ?? null;

        return $maker === null ? [] : [$maker];
    }

    /**
     * Whether an address is the caller's own or the payer's, as a sign-in address or the one messages go
     * to, ignoring case.
     *
     * @param  string  $email  The address given.
     * @param  Person  ...$people  The caller and the payer.
     */
    private function isOwnAddress(string $email, Person ...$people): bool
    {
        foreach ($people as $person) {
            foreach ([$this->signIns->findForPerson($person)?->value, $this->people->getEmail($person)?->value] as $own) {
                if ($own !== null && mb_strtolower($own) === mb_strtolower($email)) {
                    return true;
                }
            }
        }

        return false;
    }
}
