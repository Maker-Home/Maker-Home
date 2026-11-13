<?php

declare(strict_types=1);

namespace App\Services\People;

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
use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\People\PersonView;
use App\Support\People\ReachablePoint;

/**
 * Reads together what an answer says about a person (docs/design.md MEM-1, MEM-13, SEC-10), for one
 * caller. Which of its fields leave is the answer writer's, by each field's visibility class; what is
 * read here is only which other people the answer names: a guardian, a young person or a household's
 * person is named only to a caller who may see that person's name, as the permission function says.
 *
 * The ways to reach a person are the address messages go to by email and their chat accounts. The
 * sign-in address is not among them, since it is of another visibility class, and a phone number is no
 * channel a message travels on, so it stands as a field of its own.
 */
final readonly class PersonViews
{
    /**
     * @param  PersonRecords  $people  The contact points.
     * @param  SignInAddresses  $signIns  The sign-in address.
     * @param  Guardianships  $guardianships  Guardians and the young people they answer for.
     * @param  Households  $households  The household.
     * @param  Suspensions  $suspensions  The suspension that holds.
     * @param  ChatAccounts  $chatAccounts  Accounts at chat transports.
     * @param  SecondFactorStates  $secondFactors  Whether a second factor is set up.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge.
     * @param  PermissionAnswer  $permissions  Whose names the caller may see.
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
    ) {}

    /**
     * Everything about one person, for a caller.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function of(Person $person, Caller $caller): PersonView
    {
        $email = $this->people->email($person);
        $points = [];
        if ($email !== null) {
            $points[] = new ReachablePoint(Channel::Email, null, $email->value, $email->not_working_reason, null);
        }
        $suspension = $this->suspensions->current($person);
        $suspendedBy = $suspension === null ? null : Person::query()->whereKey($suspension->suspended_by_person_id)->first();

        return new PersonView(
            $person,
            $email?->value,
            $this->people->phone($person)?->value,
            [...$points, ...$this->chatAccounts->of($person)],
            $this->nameable($this->guardianships->guardiansOf($person), $caller),
            $this->nameable($this->guardianships->youngPeopleOf($person), $caller),
            $this->charge->isInChargeElsewhere($person),
            $this->signIns->of($person)?->value,
            $this->secondFactors->isSetUp($person),
            $this->households->of($person)?->publicId(),
            $suspension,
            $suspendedBy?->publicId(),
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
