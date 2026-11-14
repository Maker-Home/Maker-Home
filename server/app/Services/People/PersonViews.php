<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\ChatAccounts;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\People\GuardianView;
use App\Support\People\PersonView;
use App\Support\People\ReachablePoint;

/**
 * Reads together what an answer says about a person (docs/design.md MEM-1, MEM-13, SEC-10), for one
 * caller. Which of its fields leave is the answer writer's, by each field's visibility class; what is
 * read here is only which other people the answer names: a guardian, a child or a household's person
 * is named only to a caller who may see that person's name, as the permission function says. Each
 * guardian comes with the ways to reach them, which leave only to a caller who may see the guardian's
 * contact details, their child among them (D186).
 *
 * The ways to reach a person are the address messages go to by email and their chat accounts. The
 * sign-in address is not among them, since it is of another visibility class, and a phone number is no
 * channel a message travels on, so it stands as a field of its own. Whether the email address works is
 * the do-not-send list's answer, which every send obeys (MSG-6); the reason stored on the point is
 * read only where the list has none.
 *
 * A person's standing is derived as it is read, by the memberships part's one answer (MEM-6): the best
 * of the memberships that cover them, as holder or through their household, and suspended while they
 * are. Whether it leaves is the visibility class `account`, the class of the person's memberships.
 */
final readonly class PersonViews
{
    /**
     * @param  PersonRecords  $people  The contact points.
     * @param  SignInAddresses  $signIns  The sign-in address.
     * @param  Guardianships  $guardianships  Guardians and the children they answer for.
     * @param  Households  $households  The household.
     * @param  Suspensions  $suspensions  The suspension that holds.
     * @param  ChatAccounts  $chatAccounts  Accounts at chat transports.
     * @param  SecondFactorStates  $secondFactors  Whether a second factor is set up.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge, and when it last brought the person.
     * @param  PermissionAnswer  $permissions  Whose names the caller may see.
     * @param  DoNotSend  $doNotSend  Whether the email address may be sent to.
     * @param  MembershipStandings  $standings  Where the person stands now.
     */
    public function __construct(
        private PersonRecords $people,
        private SignInAddresses $signIns,
        private Guardianships $guardianships,
        private Households $households,
        private Suspensions $suspensions,
        private ChatAccounts $chatAccounts,
        private SecondFactorStates $secondFactors,
        private ContactDetailsCharge $charge,
        private PermissionAnswer $permissions,
        private DoNotSend $doNotSend,
        private MembershipStandings $standings,
    ) {}

    /**
     * Everything about one person, for a caller.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function of(Person $person, Caller $caller): PersonView
    {
        return $this->built($person, $caller, $this->standings->personNow($person)->standing);
    }

    /**
     * Everything about each of some people, for a caller, in their order: a page of a list, with
     * everyone's standing derived in one pass (MEM-6).
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @return list<PersonView>
     */
    public function many(array $people, Caller $caller): array
    {
        $standings = $this->standings->peopleNow($people);

        return array_map(fn (Person $person): PersonView => $this->built($person, $caller, $standings[$person->id] ?? null), $people);
    }

    /**
     * Everything about one person, for a caller, with their standing as derived.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     * @param  ?Standing  $standing  Where they stand now; null for nowhere.
     */
    private function built(Person $person, Caller $caller, ?Standing $standing): PersonView
    {
        $email = $this->people->email($person);
        $points = [];
        if ($email !== null) {
            $points[] = new ReachablePoint(Channel::Email, null, $email->value, $this->doNotSend->reasonFor($email->value) ?? $email->not_working_reason, null);
        }
        $suspension = $this->suspensions->current($person);
        $suspendedBy = $suspension === null ? null : Person::query()->whereKey($suspension->suspended_by_person_id)->first();

        return new PersonView(
            $person,
            $email?->value,
            $this->people->phone($person)?->value,
            [...$points, ...$this->chatAccounts->of($person)],
            array_map(fn (Person $guardian): GuardianView => new GuardianView($guardian, $this->people->email($guardian)?->value, $this->people->phone($guardian)?->value), $this->nameable($this->guardianships->guardiansOf($person), $caller)),
            $this->nameable($this->guardianships->childrenOf($person), $caller),
            $this->charge->isInChargeElsewhere($person),
            $this->charge->lastBroughtAt($person),
            $this->signIns->of($person)?->value,
            $this->secondFactors->isSetUp($person),
            $this->households->of($person)?->publicId(),
            $suspension,
            $suspendedBy?->publicId(),
            $standing,
            $email !== null && ($email->for_sign_in || $email->confirmed_at !== null),
            $this->chatAccounts->untiedOf($person),
        );
    }

    /**
     * The people of a list whose name the caller may see, in its order.
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @return list<Person>
     */
    public function nameable(array $people, Caller $caller): array
    {
        return array_values(array_filter($people, fn (Person $person): bool => $this->mayName($person, $caller)));
    }

    /**
     * Whether the caller may see a person's name.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function mayName(Person $person, Caller $caller): bool
    {
        return in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
    }
}
