<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\NamedLock;
use App\Contracts\People\Households;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SettingsReader;
use App\Contracts\SignInPages\SetUpLinks;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipInvitationResponse;
use App\Enums\Memberships\MembershipInvitationState;
use App\Enums\Memberships\Standing;
use App\Jobs\Memberships\SendPlanPeopleNotice;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\PeopleAnnouncements;
use App\Services\People\StandingPeople;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Memberships\InvitationView;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\PlanPeopleSettings;
use App\Support\Memberships\PlanPersonAsk;
use App\Support\People\AgeBand;
use App\Support\People\NewPerson;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * Invitations to take a place on a plan that covers more than one person (docs/design.md MEM-2, D271,
 * AGE-1, PRM-10, SEC-16): the one place one is made, sent again, canceled and answered.
 *
 * An adult the payer adds is sent an invitation, which holds a place until it runs out, after the setting
 * `membershipInvitationSeconds` from when it was last sent. Inviting an address that has one waiting, or one
 * run out, sends that one again with a new time. Its link proves the address. Accepting gives the place to the
 * record that signs in with the address, whose address is then confirmed, or else to a new person made from the
 * legal name given, with the address as their confirmed sign-in address and their set-up link asked for. They give their date of birth as they
 * accept, which is written where their record holds none: it is held to the band they were invited in, on the
 * day they were invited (`ageBandMismatch`), and to the date on record (`dateOfBirthConflict`). A person
 * already on a plan is `householdConflict`. A person who pays for a membership of their own that has not
 * ended is refused `alreadyMember` here: ending that membership as they accept is not built yet (D272).
 * The payer is told of the answer.
 *
 * Every change holds the payer, and the person accepting where one is on file, then the membership's row; an
 * accept then takes the lock of the address as a sign-in address and reads again who signs in with it, so two
 * accepts of one address on two plans take turns and the second finds the person the first made; then the
 * invitation's row. Two answers of one invitation take turns, so it is answered once, and two accepts of the
 * last place on a plan cannot both take it. The order is the one adding a child takes.
 */
final readonly class MembershipInvitations
{
    /** How long an accept waits for another change of the same address, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction of each change.
     * @param  MembershipService  $memberships  Holds the membership, and the memberships a person pays for.
     * @param  StandingService  $standings  Where those stand.
     * @param  PlanPlaces  $places  The places a plan has left, and the announcement of a person put on it.
     * @param  PlanPeopleReader  $reader  An invitation with what its answer names.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     * @param  Households  $households  The place a person holds, and the one given.
     * @param  PersonRecords  $people  Makes a new person, and writes a date of birth given.
     * @param  SignInAddresses  $signIns  Who signs in with the address, and a new person's first address.
     * @param  SetUpLinks  $setUpLinks  Asks for a new person's set-up link.
     * @param  PersonAges  $ages  The bands, and an age on a day.
     * @param  PeopleAnnouncements  $peopleHooks  Announces a person on record put on the plan.
     * @param  SettingsReader  $settings  How long an invitation waits.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  MembershipDays  $days  The moment now.
     * @param  NamedLock  $locks  Holds the address while an accept reads who signs in with it.
     * @param  StandingPeople  $standing  Holds a person who came to sign in with the address meanwhile.
     * @param  KeyColumns  $keyColumns  Writes who invited a person.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipService $memberships,
        private StandingService $standings,
        private PlanPlaces $places,
        private PlanPeopleReader $reader,
        private MembershipPlans $plans,
        private Households $households,
        private PersonRecords $people,
        private SignInAddresses $signIns,
        private SetUpLinks $setUpLinks,
        private PersonAges $ages,
        private PeopleAnnouncements $peopleHooks,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private NamedLock $locks,
        private StandingPeople $standing,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * An invitation by its public id.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?MembershipInvitation
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return MembershipInvitation::query()->where('public_id', $publicId)->first();
    }

    /**
     * An invitation with what its answer names.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     *
     * @throws \LogicException When its membership is not on file.
     */
    public function view(MembershipInvitation $invitation): InvitationView
    {
        $membership = Membership::query()->whereKey($invitation->membership_id)->first() ?? throw new \LogicException('An invitation names its membership.');
        $payer = Person::query()->whereKey($membership->personKey())->firstOrFail();

        return $this->reader->invitationView($invitation, $membership, $payer, $this->plans->now($membership));
    }

    /**
     * The invitation of an address to a membership that has not been answered or canceled, run out or not,
     * locked until the transaction ends; null where there is none.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  string  $email  The address, ignoring case.
     */
    public function openFor(Membership $stored, string $email): ?MembershipInvitation
    {
        return MembershipInvitation::query()->where('membership_id', $stored->id)->whereRaw('lower(email) = lower(?)', [$email])
            ->whereNull('accepted_at')->whereNull('declined_at')->whereNull('canceled_at')->lockForUpdate()->first();
    }

    /**
     * Invite an adult, or send the invitation an address has again with a new time, inside the caller's
     * transaction, which holds the membership.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  PlanPersonAsk  $ask  What the payer gave, with an email.
     * @param  ActedBy  $by  Who invites: a person, or an integration key.
     * @param  ?MembershipInvitation  $before  The invitation the address has that was not answered, under its lock.
     *
     * @throws \LogicException When no email was given.
     */
    public function invite(Membership $stored, PlanPersonAsk $ask, ActedBy $by, ?MembershipInvitation $before): MembershipInvitation
    {
        if ($ask->email === null) {
            throw new \LogicException('An invitation goes to an email address.');
        }
        $expires = CarbonImmutable::instance($this->days->now())->utc()->addSeconds($this->settings->integer(PlanPeopleSettings::INVITATION_SECONDS));
        $invitation = $before ?? new MembershipInvitation([
            'membership_id' => $stored->id,
            'email' => trim($ask->email),
            ...$this->keyColumns->columns($by, 'membership_invitations', 'invited'),
            'accepted_at' => null,
            'declined_at' => null,
            'canceled_at' => null,
            'person_id' => null,
        ]);
        $invitation->fill([
            'legal_name' => trim($ask->legalName),
            'age_band' => $ask->ageBand,
            'expires_at' => $expires,
        ]);
        $invitation->save();
        $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::INVITED, $invitation->public_id, $expires->format(PlanPeopleNotices::MOMENT_FORMAT)));

        return $invitation;
    }

    /**
     * Cancel an invitation that has not been answered. One answered or canceled already is left as it is.
     *
     * @param  MembershipInvitation  $invitation  The invitation the path named.
     * @param  ActedBy  $by  Who cancels it: a person, or an integration key; recorded nowhere but the audit trail.
     * @return true|Refusal A refusal with code `inChargeElsewhere` while the import source bills the membership.
     *
     * @throws RecordGone When the payer or the caller was merged into another person.
     */
    public function cancel(MembershipInvitation $invitation, ActedBy $by): true|Refusal
    {
        return $this->database->transaction(function () use ($invitation, $by): true|Refusal {
            $membership = Membership::query()->whereKey($invitation->membership_id)->firstOrFail();
            $held = $this->memberships->heldForPeople($membership, $by->person, false);
            if ($held instanceof Refusal) {
                return $held;
            }
            $stored = MembershipInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if ($stored->accepted_at === null && $stored->declined_at === null && $stored->canceled_at === null) {
                $stored->canceled_at = CarbonImmutable::instance($this->days->now())->utc();
                $stored->save();
            }

            return true;
        });
    }

    /**
     * Accept or decline an invitation.
     *
     * @param  MembershipInvitation  $invitation  The invitation the path named.
     * @param  MembershipInvitationResponse  $response  The answer.
     * @param  ?string  $dateOfBirth  The date of birth given, `Y-m-d`; needed to accept.
     * @return MembershipInvitation|Refusal The invitation as it now stands, or a refusal with code `linkRefused`
     *                                      for one answered, canceled or run out; `malformed` for an accept with
     *                                      no date of birth; `ageBandMismatch`; `dateOfBirthConflict`;
     *                                      `householdConflict`; `alreadyMember`; `householdFull`;
     *                                      `membershipEnded` or `inChargeElsewhere`.
     *
     * @throws RecordGone When the payer or the person accepting was merged into another.
     * @throws \RuntimeException When another change holds the address for longer than the wait.
     */
    public function respond(MembershipInvitation $invitation, MembershipInvitationResponse $response, ?string $dateOfBirth): MembershipInvitation|Refusal
    {
        if ($response === MembershipInvitationResponse::Accepted && $dateOfBirth === null) {
            return StandardRefusals::malformed(['dateOfBirth' => 'Give your date of birth to accept.'], 'An adult gives their date of birth as they accept (MEM-2, AGE-1).');
        }

        return $this->database->transaction(function () use ($invitation, $response, $dateOfBirth): MembershipInvitation|Refusal {
            $accepting = $response === MembershipInvitationResponse::Accepted ? $this->signIns->holderOf($invitation->email) : null;
            $membership = Membership::query()->whereKey($invitation->membership_id)->firstOrFail();
            $held = $this->memberships->heldForPeople($membership, $accepting, $response === MembershipInvitationResponse::Accepted);
            if ($held instanceof Refusal) {
                return $held;
            }
            [$stored] = $held;
            if ($response === MembershipInvitationResponse::Accepted) {
                $accepting = $this->holderUnderLock($invitation->email, $accepting);
            }
            $locked = MembershipInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            if ($locked->stateAt($this->days->now()) !== MembershipInvitationState::Pending) {
                return new Refusal(RefusalCode::LinkRefused, 'This invitation was answered or canceled, or it has run out. Ask the person who invited you to send it again.', 'An invitation is answered once, while it waits (MEM-2).');
            }
            $now = CarbonImmutable::instance($this->days->now())->utc();
            if ($response === MembershipInvitationResponse::Declined) {
                $locked->declined_at = $now;
                $locked->save();
                $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::DECLINED, $locked->public_id, $locked->public_id));
                $invitation->setRawAttributes($locked->getAttributes(), true);

                return $locked;
            }
            $accepted = $this->accept($stored, $locked, (string) $dateOfBirth, $accepting);
            if ($accepted instanceof Refusal) {
                return $accepted;
            }
            $locked->accepted_at = $now;
            $locked->person_id = $accepted->id;
            $locked->save();
            $this->places->announceJoined($stored, $accepted);
            $this->jobs->dispatch(new SendPlanPeopleNotice(PlanPeopleNotices::ACCEPTED, $locked->public_id, $locked->public_id));
            $invitation->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }

    /**
     * The person who signs in with an address, read again under the address's lock, which is taken after the
     * people and the membership, as adding a child takes them; one who came to hold it since the first reading,
     * as another accept made them, is held as well.
     *
     * @param  string  $email  The address.
     * @param  ?Person  $read  Who held it at the first reading, held already.
     *
     * @throws \RuntimeException When another change holds the address for longer than the wait.
     * @throws RecordGone When the person now holding it was merged into another.
     */
    private function holderUnderLock(string $email, ?Person $read): ?Person
    {
        if (! $this->locks->takeForTransaction(SignInAddresses::LOCK_PREFIX.mb_strtolower($email), self::LOCK_WAIT_SECONDS, $this->database)) {
            throw new \RuntimeException('Another change of this address did not finish in time.');
        }
        $holder = $this->signIns->holderOf($email);
        if ($holder !== null && $holder->id !== $read?->id) {
            $this->standing->hold($holder);
        }

        return $holder;
    }

    /**
     * Give the place to the person who accepts, inside the transaction that holds the membership and the
     * invitation.
     *
     * @param  Membership  $stored  The membership, under its lock.
     * @param  MembershipInvitation  $invitation  The invitation, under its lock.
     * @param  string  $dateOfBirth  The date of birth given, `Y-m-d`.
     * @param  ?Person  $accepting  The person who signs in with the address, held; null for none.
     * @return Person|Refusal The person who took the place.
     */
    private function accept(Membership $stored, MembershipInvitation $invitation, string $dateOfBirth, ?Person $accepting): Person|Refusal
    {
        $given = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth, new \DateTimeZone('UTC'));
        if ($given === false) {
            return StandardRefusals::malformed(['dateOfBirth' => 'Give your date of birth as a day.']);
        }
        $onRecord = $accepting?->date_of_birth;
        if ($onRecord !== null && $onRecord !== $given->format('Y-m-d')) {
            return new Refusal(RefusalCode::DateOfBirthConflict, 'That date of birth is not the one on your record. Ask an admin to correct it if it is wrong.', 'The date of birth given differs from the one on record (MEM-2, PRM-10).', ['dateOfBirth' => 'Not the date on your record.']);
        }
        $mismatch = $this->bandMismatch($invitation, $given);
        if ($mismatch !== null) {
            return $mismatch;
        }
        if ($accepting !== null) {
            $refusal = $this->refusalFor($accepting);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $household = $this->places->householdOf($stored);
        if ($household === null) {
            throw new \LogicException('An invitation is sent once its membership covers a household.');
        }
        if ($this->places->left($stored, $household, false) < 1) {
            return $this->places->full();
        }
        // The place names whoever sent the invitation, a person or an integration key.
        $inviter = $invitation->invited_by_integration_key_id === null
            ? ActedBy::person(Person::query()->whereKey($invitation->invited_by_person_id)->firstOrFail())
            : ActedBy::key(IntegrationKey::query()->whereKey($invitation->invited_by_integration_key_id)->firstOrFail());
        $person = $accepting ?? $this->newPerson($invitation, $given);
        $placed = $this->households->addToPlan($household, $person, $invitation->age_band, $inviter);
        if ($placed instanceof Refusal) {
            return $placed;
        }
        if ($accepting === null) {
            $this->households->noteLinkAsked($household, $person);
            $this->setUpLinks->send($person);
        } else {
            // The invitation's link proved the address, as it does for a new person.
            $this->signIns->confirm($person, $invitation->email);
            if ($onRecord === null) {
                $this->people->giveDateOfBirth($person, $given);
            }
            $this->peopleHooks->updated($person, ['householdId']);
        }

        return $person;
    }

    /**
     * A new person made from the legal name given, with the address as their confirmed sign-in address and the
     * one messages go to: the invitation's link proved it.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  \DateTimeImmutable  $dateOfBirth  The date of birth given.
     */
    private function newPerson(MembershipInvitation $invitation, \DateTimeImmutable $dateOfBirth): Person
    {
        $person = $this->people->create(new NewPerson($invitation->legal_name, $dateOfBirth, $invitation->email, emailConfirmed: true));
        $this->signIns->giveFirst($person, $invitation->email);
        $this->signIns->confirm($person, $invitation->email);

        return $person;
    }

    /**
     * The refusal for a date of birth outside the band the person was invited in, on the day they were.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     * @param  \DateTimeImmutable  $dateOfBirth  The date of birth.
     */
    private function bandMismatch(MembershipInvitation $invitation, \DateTimeImmutable $dateOfBirth): ?Refusal
    {
        $bands = array_values(array_filter($this->ages->bands(), static fn (AgeBand $band): bool => $band->from === $invitation->age_band));
        $band = $bands[0] ?? new AgeBand($invitation->age_band, null);
        $age = $this->ages->ageOn(new Person(['date_of_birth' => $dateOfBirth->format('Y-m-d')]), $invitation->created_at);
        if ($age !== null && $band->contains($age)) {
            return null;
        }

        return new Refusal(RefusalCode::AgeBandMismatch, 'That date of birth is not in the age group you were invited in. Ask the person who invited you to invite you again in the right age group.', 'The age on the day of the invitation falls outside its age band (MEM-2, D271).', ['dateOfBirth' => 'Not in the age group you were invited in.']);
    }

    /**
     * Why a person on file does not take a place: one in a household already, or one who pays for a
     * membership of their own that has not ended, whose end as they accept is not built yet (D272).
     *
     * @param  Person  $person  The person.
     */
    private function refusalFor(Person $person): ?Refusal
    {
        if ($this->households->placeOf($person) !== null) {
            return new Refusal(RefusalCode::HouseholdConflict, 'You are already on a membership plan with other people, so you cannot take this place.', 'A person holds one place in a household at a time (MEM-2).');
        }
        $own = array_values(array_filter(
            array_map(static fn (MembershipView $view): Membership => $view->membership, $this->memberships->notEndedFor($person)),
            static fn (Membership $membership): bool => $membership->payer_person_id === $person->id,
        ));
        $inForce = array_filter($own === [] ? [] : $this->standings->ownStandingsAt($own, $this->days->now()), static fn (Standing $standing): bool => in_array($standing, [Standing::Pending, Standing::Good, Standing::Grace], true));
        if ($inForce !== []) {
            return new Refusal(RefusalCode::AlreadyMember, 'You pay for a membership of your own, so you cannot take this place yet. Ask an admin to end your membership first.', 'A person who pays for a membership that has not ended is not moved onto another payer\'s plan here (D272).');
        }

        return null;
    }
}
